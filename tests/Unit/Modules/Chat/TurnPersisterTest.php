<?php

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Chat;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\DB\ConversationStore;
use Plume\Modules\Chat\TurnContext;
use Plume\Modules\Chat\TurnPersister;
use Plume\Modules\Chat\TurnResult;
use Plume\Providers\CompletionResponse;
use Plume\Providers\ProviderInterface;
use Plume\Tests\Helpers\WpdbStubFactory;
use Plume\Tests\Helpers\WorkerAnswers;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Plume\Modules\Chat\TurnPersister
 * @since NEXT_VERSION
 */
class TurnPersisterTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		\Plume\Tiers\WorkerConfig::reset_memo();
		WorkerAnswers::unreachable();

		// WP utility functions used throughout the call chain.
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( 'wp_cache_delete' )->justReturn( true );

		// CreditStatus → UsageTracker::get_usage → TierManager::get_user_tier.
		Functions\when( 'get_option' )->justReturn( 'free' );
		Functions\when( 'get_transient' )->justReturn( false );
		// UsageTracker::get_usage reads the user's meta counter.
		Functions\when( 'get_user_meta' )->justReturn( 0 );
		// set_transient is called to cache the credit limit and optionally for pending-plan key.
		Functions\when( 'set_transient' )->justReturn( true );
		// ModelLabels::for_id may hit get_option on a cache miss; stub it.
		Functions\when( 'esc_html' )->returnArg();

		global $wpdb;
		$wpdb = WpdbStubFactory::create(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb = WpdbStubFactory::create(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		Monkey\tearDown();
		parent::tearDown();
	}

	// ── helpers ──────────────────────────────────────────────────────────────

	private function response( string $content = 'Reply text', string $model = 'claude-sonnet', int $prompt = 10, int $completion = 5, int $credits = 3 ): CompletionResponse {
		return new CompletionResponse( $content, $model, $prompt, $completion, [], null, 0, 0, $credits );
	}

	private function turn_result( ?array $pending_plan = null, int $credits = 3, array $post_actions = [], array $steps = [], array $tools_called = [] ): TurnResult {
		return new TurnResult(
			final_response:     $this->response(),
			pending_plan:       $pending_plan,
			tools_called:       $tools_called,
			post_actions:       $post_actions,
			credits:            $credits,
			prompt_tokens:      10,
			completion_tokens:  5,
			turn_status:        TurnResult::COMPLETE,
			cache_read_tokens:  0,
			cache_write_tokens: 0,
			steps:              $steps,
		);
	}

	private function context( ConversationStore $store, int $user_id = 1, int $conv_id = 42 ): TurnContext {
		$provider = $this->createMock( ProviderInterface::class );
		return new TurnContext(
			conv_id:         $conv_id,
			user_id:         $user_id,
			user_message_id: 7,
			store:           $store,
			provider:        $provider,
			provider_slug:   'claude',
			model:           'claude-sonnet',
			surface:         'admin_chat',
			system:          '',
			messages:        [],
		);
	}

	private function store( int $message_id = 5 ): ConversationStore {
		$store = $this->createMock( ConversationStore::class );
		$store->method( 'add_message' )->willReturn( $message_id );
		return $store;
	}

	// ── happy path ───────────────────────────────────────────────────────────

	public function test_happy_path_returns_expected_body_keys(): void {
		$body = TurnPersister::finish_turn( $this->context( $this->store( 5 ) ), $this->turn_result() );

		$this->assertArrayHasKey( 'content', $body );
		$this->assertArrayHasKey( 'model', $body );
		$this->assertArrayHasKey( 'model_label', $body );
		$this->assertArrayHasKey( 'credits', $body );
		$this->assertArrayHasKey( 'prompt_tokens', $body );
		$this->assertArrayHasKey( 'completion_tokens', $body );
		$this->assertArrayHasKey( 'pending_plan', $body );
		$this->assertArrayHasKey( 'tools_called', $body );
		$this->assertArrayHasKey( 'post_actions', $body );
		$this->assertArrayHasKey( 'credit_status', $body );
		$this->assertArrayHasKey( 'steps', $body );
	}

	public function test_only_a_reply_that_stopped_short_is_marked_unfinished(): void {
		$whole = TurnPersister::finish_turn( $this->context( $this->store() ), $this->turn_result() );
		$this->assertArrayNotHasKey( 'unfinished', $whole );

		$store = $this->createMock( ConversationStore::class );
		$store->expects( $this->once() )->method( 'add_message' )
			->with( 42, 'assistant', 'Reply text', 'claude-sonnet', 15, [ 'unfinished' => true ] )
			->willReturn( 5 );
		$cut = new TurnResult(
			final_response:    $this->response(),
			pending_plan:      null,
			tools_called:      [],
			post_actions:      [],
			credits:           3,
			prompt_tokens:     10,
			completion_tokens: 5,
			turn_status:       TurnResult::CUT_OFF,
		);

		$this->assertTrue( TurnPersister::finish_turn( $this->context( $store ), $cut )['unfinished'] );
		$this->assertTrue( TurnPersister::is_unfinished( '{"unfinished":true}' ) );
		$this->assertFalse( TurnPersister::is_unfinished( null ) );
		$this->assertFalse( TurnPersister::is_unfinished( '{not json' ) );
	}

	public function test_happy_path_id_is_included_when_insert_succeeds(): void {
		$body = TurnPersister::finish_turn( $this->context( $this->store( 5 ) ), $this->turn_result() );

		$this->assertSame( 5, $body['id'] );
	}

	public function test_happy_path_reply_values_are_forwarded(): void {
		$store = $this->store( 1 );
		$result = new TurnResult(
			final_response:     new CompletionResponse( 'Hello world', 'claude-haiku', 20, 10, [], null, 50, 25, 7 ),
			pending_plan:       null,
			tools_called:       [ 'get_post_content', 'get_post_content' ],
			post_actions:       [],
			credits:            7,
			prompt_tokens:      20,
			completion_tokens:  10,
			turn_status:        TurnResult::COMPLETE,
			cache_read_tokens:  50,
			cache_write_tokens: 25,
		);

		$body = TurnPersister::finish_turn( $this->context( $store ), $result );

		$this->assertSame( 'Hello world', $body['content'] );
		$this->assertSame( 'claude-haiku', $body['model'] );
		$this->assertSame( 7, $body['credits'] );
		$this->assertSame( 20, $body['prompt_tokens'] );
		$this->assertSame( 10, $body['completion_tokens'] );
		$this->assertNull( $body['pending_plan'] );
		// Unique tool names only, preserving duplicates-removed output.
		$this->assertSame( [ 'get_post_content' ], $body['tools_called'] );
	}

	// ── failed insert ────────────────────────────────────────────────────────

	public function test_id_is_absent_when_insert_fails(): void {
		$body = TurnPersister::finish_turn( $this->context( $this->store( 0 ) ), $this->turn_result() );

		$this->assertArrayNotHasKey( 'id', $body );
	}

	// ── pending plan ─────────────────────────────────────────────────────────

	public function test_set_transient_is_called_when_pending_plan_has_id(): void {
		$stored = [];
		Functions\when( 'set_transient' )->alias(
			static function ( $key, $value ) use ( &$stored ) {
				$stored[ $key ] = $value;
				return true;
			}
		);

		TurnPersister::finish_turn(
			$this->context( $this->store( 5 ), user_id: 3, conv_id: 99 ),
			$this->turn_result( pending_plan: [ 'id' => 'plan-abc', 'plan_type' => 'update' ] )
		);

		$expected_key = TurnPersister::conv_pending_plan_key( 3, 99 );
		$this->assertArrayHasKey( $expected_key, $stored );
		$this->assertSame( 'plan-abc', $stored[ $expected_key ] );
	}

	public function test_pending_plan_is_in_the_body(): void {
		$plan = [ 'id' => 'plan-abc', 'plan_type' => 'update' ];

		$body = TurnPersister::finish_turn(
			$this->context( $this->store( 5 ) ),
			$this->turn_result( pending_plan: $plan )
		);

		$this->assertSame( $plan, $body['pending_plan'] );
	}

	// ── missing / empty plan id ───────────────────────────────────────────────

	public function test_no_transient_when_pending_plan_is_null(): void {
		$transient_calls = [];
		Functions\when( 'set_transient' )->alias(
			static function ( $key ) use ( &$transient_calls ) {
				$transient_calls[] = $key;
				return true;
			}
		);

		TurnPersister::finish_turn( $this->context( $this->store( 5 ) ), $this->turn_result( pending_plan: null ) );

		$plan_transient_calls = array_filter(
			$transient_calls,
			static fn( $k ) => str_starts_with( (string) $k, 'plume_conv_pending_plan_' )
		);
		$this->assertEmpty( $plan_transient_calls, 'No pending-plan transient should be written when pending_plan is null.' );
	}

	public function test_no_transient_when_pending_plan_has_empty_id(): void {
		$transient_calls = [];
		Functions\when( 'set_transient' )->alias(
			static function ( $key ) use ( &$transient_calls ) {
				$transient_calls[] = $key;
				return true;
			}
		);

		TurnPersister::finish_turn(
			$this->context( $this->store( 5 ) ),
			$this->turn_result( pending_plan: [ 'id' => '', 'plan_type' => 'update' ] )
		);

		$plan_transient_calls = array_filter(
			$transient_calls,
			static fn( $k ) => str_starts_with( (string) $k, 'plume_conv_pending_plan_' )
		);
		$this->assertEmpty( $plan_transient_calls, 'No pending-plan transient should be written when id is empty.' );
	}

	// ── usage logging ─────────────────────────────────────────────────────────

	public function test_add_message_receives_merged_meta_and_usage(): void {
		$stored_args = [];
		$store       = $this->createMock( ConversationStore::class );
		$store->method( 'add_message' )->willReturnCallback(
			static function ( ...$args ) use ( &$stored_args ) {
				$stored_args = $args;
				return 1;
			}
		);

		TurnPersister::finish_turn(
			$this->context( $store, user_id: 1, conv_id: 42 ),
			new TurnResult(
				final_response:     new CompletionResponse( 'Reply', 'claude-sonnet', 10, 5, [], null, 20, 10, 3 ),
				pending_plan:       null,
				tools_called:       [],
				post_actions:       [],
				credits:            3,
				prompt_tokens:      10,
				completion_tokens:  5,
				turn_status:        TurnResult::COMPLETE,
				cache_read_tokens:  20,
				cache_write_tokens: 10,
			)
		);

		// add_message( conv_id, role, content, model, tokens, meta, usage ).
		$this->assertSame( 42, $stored_args[0] );
		$this->assertSame( 'assistant', $stored_args[1] );
		$this->assertSame( 'Reply', $stored_args[2] );
		$this->assertSame( 'claude-sonnet', $stored_args[3] );
		$this->assertSame( 15, $stored_args[4], 'tokens = prompt + completion' );
		$this->assertSame( [], $stored_args[5], 'No post actions and no steps, so no meta.' );
		$expected_usage = [
			'prompt_tokens'      => 10,
			'completion_tokens'  => 5,
			'cache_read_tokens'  => 20,
			'cache_write_tokens' => 10,
			'credits_charged'    => 3,
		];
		$this->assertSame( $expected_usage, $stored_args[6] );
	}

	public function test_zero_credits_still_calls_add_message(): void {
		$store = $this->createMock( ConversationStore::class );
		$store->expects( $this->once() )->method( 'add_message' )->willReturn( 1 );

		TurnPersister::finish_turn( $this->context( $store ), $this->turn_result( credits: 0 ) );
	}

	// ── conv_pending_plan_key ─────────────────────────────────────────────────

	public function test_conv_pending_plan_key_format(): void {
		$this->assertSame(
			'plume_conv_pending_plan_3_99',
			TurnPersister::conv_pending_plan_key( 3, 99 )
		);
	}
}
