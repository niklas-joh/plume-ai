<?php

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Chat;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\DB\ConversationStore;
use Plume\Modules\Chat\ChatRestController;
use Plume\Modules\Chat\PlanGuard;
use Plume\Modules\Chat\TurnObserver;
use Plume\Modules\Chat\TurnResult;
use Plume\Providers\CompletionResponse;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderFactory;
use Plume\Providers\ProviderInterface;
use Plume\Telemetry\Telemetry;
use Plume\Tests\Helpers\RecordingTurnObserver;
use Plume\Tests\Helpers\WpdbStubFactory;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolRegistry;
use Plume\Voice\VoiceInjector;
use Plume\Tests\Helpers\WorkerAnswers;
use PHPUnit\Framework\TestCase;

/**
 * The terminal state guard inside run_turn(): every exit of the loop, with a scripted provider.
 *
 * Kept apart from ChatRestControllerTest, ChatRestControllerTurnTest and ChatRestControllerStreamTest,
 * which must pass unchanged. Every case also pins the number of provider calls, because the guard
 * must never add one.
 */
class ChatRestControllerTerminalGuardTest extends TestCase {

	private const PLAN_PENDING = [
		'id'          => 'abc12345',
		'status'      => 'pending_approval',
		'plan_type'   => 'create',
		'title'       => 'Why speed matters',
		'post_status' => 'draft',
	];

	private ToolRegistry $tool_registry;
	private ToolExecutor $tool_executor;
	private RecordingTurnObserver $observer;
	private int $provider_calls = 0;
	private int $user_id        = 1;

	/** @var array<string, mixed> */
	private array $transients = [];

	/** @var array<string, array<string, mixed>> Tool results by tool name. */
	private array $tool_results = [];

	/** @var string[] */
	private array $offered = [ 'plan_post', 'plan_update', 'get_post_content' ];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		\Plume\Tiers\WorkerConfig::reset_memo();
		WorkerAnswers::unreachable();
		$this->provider_calls = 0;
		$this->user_id        = 1;
		$this->transients     = [];
		$this->tool_results   = [];

		Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
		Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_option' )->justReturn( 'claude' );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		// An applied plan builds post actions, which prime the post cache before reading each post.
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'get_post' )->justReturn( null );
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'get_transient' )->alias(
			fn( $key ) => $this->transients[ (string) $key ] ?? false
		);
		Functions\when( 'set_transient' )->alias(
			function ( $key, $value ) {
				$this->transients[ (string) $key ] = $value;
				return true;
			}
		);

		$this->tool_registry = $this->createMock( ToolRegistry::class );
		$this->tool_registry->method( 'get_available' )->willReturnCallback(
			fn() => array_map( static fn( string $name ): array => [ 'name' => $name ], $this->offered )
		);
		$this->tool_executor = $this->createMock( ToolExecutor::class );
		$this->tool_executor->method( 'execute' )->willReturnCallback(
			fn( string $name ) => $this->tool_results[ $name ] ?? [ 'content' => 'x' ]
		);
		$this->observer = new RecordingTurnObserver();
		global $wpdb;
		$wpdb = WpdbStubFactory::create(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb = WpdbStubFactory::create(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		Telemetry::reset();
		Monkey\tearDown();
		parent::tearDown();
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	private function fixture( string $name ): string {
		return trim( (string) file_get_contents( dirname( __DIR__, 3 ) . '/fixtures/chat-terminal-guard/' . $name . '.txt' ) );
	}

	private function controller( string $user_message, ProviderInterface $provider ): ChatRestController {
		Functions\when( 'get_current_user_id' )->justReturn( $this->user_id );

		$store = $this->createMock( ConversationStore::class );
		$store->method( 'get_conversation' )->willReturn( [ 'user_id' => $this->user_id ] );
		$store->method( 'get_messages' )->willReturn( [ [ 'role' => 'user', 'content' => $user_message ] ] );
		$store->method( 'add_message' )->willReturn( 1 );

		$factory = $this->createMock( ProviderFactory::class );
		$factory->method( 'resolve_text_slug' )->willReturnArgument( 0 );
		$factory->method( 'make' )->willReturn( $provider );

		$voice = $this->createMock( VoiceInjector::class );
		$voice->method( 'build_system_prompt' )->willReturn( '' );

		return new class( $this->tool_registry, $this->tool_executor, $store, $factory, $voice, $this->observer ) extends ChatRestController {
			public function __construct(
				ToolRegistry $tr,
				ToolExecutor $te,
				private ConversationStore $store_override,
				private ProviderFactory $factory_override,
				private VoiceInjector $voice_override,
				private TurnObserver $observer_override,
			) {
				parent::__construct( $tr, $te );
			}
			protected function make_store(): ConversationStore {
				return $this->store_override;
			}
			protected function make_provider_factory(): ProviderFactory {
				return $this->factory_override;
			}
			protected function current_tier(): string {
				return 'free';
			}
			protected function make_voice_injector(): VoiceInjector {
				return $this->voice_override;
			}
			protected function make_turn_observer( \WP_REST_Request $request ): TurnObserver {
				return $this->observer_override;
			}
		};
	}

	/** @param CompletionResponse[]|\Throwable[] $script Returned (or thrown) in order. */
	private function provider( array $script ): ProviderInterface {
		$provider = $this->createMock( ProviderInterface::class );
		$provider->method( 'is_available' )->willReturn( true );
		$provider->method( 'supports_tools' )->willReturn( true );
		$provider->method( 'complete' )->willReturnCallback(
			function () use ( &$script ) {
				++$this->provider_calls;
				$next = array_shift( $script );
				if ( $next instanceof \Throwable ) {
					throw $next;
				}
				return $next;
			}
		);
		return $provider;
	}

	private function tool_call( string $name, array $args = [] ): CompletionResponse {
		return new CompletionResponse(
			content:           '',
			model:             'claude-3-5-sonnet',
			prompt_tokens:     1,
			completion_tokens: 1,
			credits_charged:   0,
			raw:               [ 'content' => [] ],
			tool_call:         [ 'id' => 'tc_' . $name, 'name' => $name, 'arguments' => $args ],
		);
	}

	private function text( string $content ): CompletionResponse {
		return new CompletionResponse( $content, 'claude-3-5-sonnet', 10, 5, 0 );
	}

	/** Send one message and return the JSON body the browser would get. */
	private function send( string $user_message, array $script, int $context_post_id = 0 ): array {
		if ( $context_post_id > 0 ) {
			$post             = new \WP_Post();
			$post->post_title = 'A post';
			Functions\when( 'get_post' )->justReturn( $post );
			Functions\when( 'current_user_can' )->justReturn( true );
			Functions\when( 'esc_attr' )->returnArg();
		}
		$request = new \WP_REST_Request( 'POST' );
		$request->set_url_params( [ 'id' => '10' ] );
		$request->set_body_params(
			[
				'content'         => $user_message,
				'provider'        => 'claude',
				'model'           => '',
				'context_post_id' => $context_post_id,
			]
		);
		$response = $this->controller( $user_message, $this->provider( $script ) )->send_message( $request );
		$this->assertSame( 200, $response->get_status() );
		return $response->data;
	}

	private function turn_status(): string {
		$done = end( $this->observer->events );
		$this->assertSame( 'on_done', $done[0] );
		return $done[2];
	}

	// -------------------------------------------------------------------------
	// A reply that reached the output limit
	// -------------------------------------------------------------------------

	private function cut_off( string $content, ?array $tool_call = null ): CompletionResponse {
		return new CompletionResponse(
			content:           $content,
			model:             'claude-3-5-sonnet',
			prompt_tokens:     10,
			completion_tokens: 8192,
			raw:               [ 'stop_reason' => 'max_tokens' ],
			tool_call:         $tool_call,
		);
	}

	public function test_a_cut_off_reply_says_it_stops_early(): void {
		$body = $this->send( 'Explain permalinks', [ $this->cut_off( 'A permalink is the' ) ] );

		$this->assertStringStartsWith( "A permalink is the\n\n", $body['content'] );
		$this->assertStringContainsString( 'length limit', $body['content'] );
		$this->assertSame( TurnResult::CUT_OFF, $this->turn_status() );
	}

	public function test_a_cut_off_tool_call_is_not_run_and_the_person_is_told(): void {
		$this->tool_executor->expects( $this->never() )->method( 'execute' );

		$body = $this->send(
			'Rewrite this post',
			[ $this->cut_off( '', [ 'id' => 'tc_1', 'name' => 'plan_update', 'arguments' => [] ] ) ],
			224
		);

		$this->assertStringContainsString( 'too long to finish', $body['content'] );
		$this->assertSame( 1, $this->provider_calls, 'No second paid call is made.' );
		$this->assertSame( TurnResult::CUT_OFF, $this->turn_status() );
	}

	public function test_a_cut_off_article_is_never_staged_as_a_post(): void {
		$this->tool_executor->expects( $this->never() )->method( 'stage_prose_post' );

		$this->send( 'Write a post about composting', [ $this->cut_off( $this->fixture( 'prose-create-article' ) ) ] );

		$this->assertSame( TurnResult::CUT_OFF, $this->turn_status() );
	}

	// -------------------------------------------------------------------------
	// An edit is one call: the plan arrives with its body, there is no staged draft to finish
	// -------------------------------------------------------------------------

	public function test_one_plan_update_call_stages_the_plan_and_ends_the_turn(): void {
		$this->tool_results['plan_update'] = [ 'id' => 'abc12345', 'status' => 'pending_approval', 'plan_type' => 'update', 'post_id' => 224 ];

		$body = $this->send(
			'Improve the wording of post ID 224.',
			[ $this->tool_call( 'plan_update', [ 'post_id' => 224, 'analysis' => 'The analysis.', 'changes' => 'Tighter intro.', 'content' => 'New body.' ] ) ]
		);

		$this->assertSame( 'abc12345', $body['pending_plan']['id'] );
		$this->assertSame( 'The analysis.', $body['content'] );
		$this->assertSame( 1, $this->provider_calls );
	}

	// -------------------------------------------------------------------------
	// A refused plan: the guard stays out of the correction
	// -------------------------------------------------------------------------

	public function test_a_refused_then_corrected_plan_stages_nothing_from_prose(): void {
		$this->tool_executor = $this->createMock( ToolExecutor::class );
		$this->tool_executor->method( 'execute' )->willReturnOnConsecutiveCalls( [ 'error' => 'A title is required.' ], self::PLAN_PENDING );
		$this->tool_executor->expects( $this->never() )->method( 'stage_prose_post' );

		$body = $this->send(
			'Write me a post about site speed',
			[ $this->tool_call( 'plan_post' ), $this->tool_call( 'plan_post', [ 'analysis' => 'The analysis.' ] ) ]
		);

		$this->assertSame( 'abc12345', $body['pending_plan']['id'] );
		$this->assertSame( 'The analysis.', $body['content'] );
		$this->assertSame( 2, $this->provider_calls );
	}

	/** Refused plan calls still count as called, or the guard would stage a post from the explanation. */
	public function test_a_twice_refused_plan_followed_by_article_text_stages_nothing(): void {
		$article                         = $this->fixture( 'prose-create-article' );
		$this->tool_results['plan_post'] = [ 'error' => 'Insufficient permissions.' ];
		$this->tool_executor->expects( $this->never() )->method( 'stage_prose_post' );

		$body = $this->send(
			'Write me a post about site speed',
			[ $this->tool_call( 'plan_post' ), $this->tool_call( 'plan_post' ), $this->text( $article ) ]
		);

		$this->assertSame( $article, $body['content'] );
		$this->assertNull( $body['pending_plan'] );
		$this->assertSame( 3, $this->provider_calls );
	}

	// -------------------------------------------------------------------------
	// 1b: a claim that a plan was staged when none was
	// -------------------------------------------------------------------------

	public function test_1b_claim_with_nothing_staged(): void {
		$body = $this->send( 'Improve the wording of this post.', [ $this->text( "I've submitted the plan for your review." ) ], 224 );

		$this->assertSame( PlanGuard::failure_notice(), $body['content'] );
		$this->assertNull( $body['pending_plan'] );
		$this->assertSame( 1, $this->provider_calls );
	}

	public function test_1b_claim_is_stripped_but_a_long_answer_survives(): void {
		$answer = 'The introduction is clear and the second section could be shorter.';

		$body = $this->send( 'Improve the wording of this post.', [ $this->text( $answer . " I've submitted the plan for your review." ) ], 224 );

		$this->assertSame( $answer . "\n\n" . PlanGuard::failure_notice(), $body['content'] );
		$this->assertSame( 1, $this->provider_calls );
	}

	public function test_1b_does_not_fire_when_a_plan_was_applied(): void {
		$this->tool_results['plan_update'] = [ 'id' => 'abc12345', 'status' => 'applied', 'plan_type' => 'update', 'post_id' => 224 ];

		$body = $this->send(
			'Improve the wording of post ID 224.',
			[ $this->tool_call( 'plan_update', [ 'post_id' => 224, 'analysis' => "I've updated the post.", 'content' => 'New body.' ] ) ]
		);

		$this->assertSame( "I've updated the post.", $body['content'] );
		$this->assertSame( 1, $this->provider_calls );
	}

	public function test_1b_does_not_fire_with_a_live_pending_plan_but_does_with_a_stale_pointer(): void {
		$text = "I've submitted the plan for your review.";

		$this->transients['plume_conv_pending_plan_1_10'] = 'abc12345';
		$this->transients['plume_plan_1_abc12345']        = self::PLAN_PENDING;
		$live = $this->send( 'Improve the wording of this post.', [ $this->text( $text ) ], 224 );
		$this->assertSame( $text, $live['content'], 'A live plan means the claim is true.' );

		unset( $this->transients['plume_plan_1_abc12345'] );
		$this->observer = new RecordingTurnObserver();
		$stale          = $this->send( 'Improve the wording of this post.', [ $this->text( $text ) ], 224 );
		$this->assertSame( PlanGuard::failure_notice(), $stale['content'], 'A stale pointer does not switch the guard off.' );
	}

	// -------------------------------------------------------------------------
	// 1c: a post written as prose
	// -------------------------------------------------------------------------

	public function test_1c_create_article_as_bare_text_stages_and_opens_the_drawer(): void {
		$article = $this->fixture( 'prose-create-article' );
		$this->tool_executor->expects( $this->once() )->method( 'stage_prose_post' )
			->with( 'Why Site Speed Matters for Your Visitors', $this->isType( 'string' ), 'post', 1 )
			->willReturn( self::PLAN_PENDING );

		$body = $this->send( 'Write me a post about site speed', [ $this->text( $article ) ] );

		$this->assertSame( 'abc12345', $body['pending_plan']['id'] );
		$this->assertSame( $article . "\n\n" . PlanGuard::prose_staged_line(), $body['content'] );
		$this->assertSame( 'abc12345', $this->transients['plume_conv_pending_plan_1_10'] );
		$this->assertSame( 1, $this->provider_calls );
	}

	public function test_1c_a_german_request_for_a_post_written_as_text_stages_it(): void {
		$article = $this->fixture( 'measured-post-de-short' );
		$this->tool_executor->expects( $this->once() )->method( 'stage_prose_post' )
			->with( $this->isType( 'string' ), $this->isType( 'string' ), 'post', 1 )
			->willReturn( self::PLAN_PENDING );

		$body = $this->send( 'Schreib einen Blogbeitrag darüber, warum Ladezeit wichtig ist.', [ $this->text( $article ) ] );

		$this->assertSame( 'abc12345', $body['pending_plan']['id'] );
		$this->assertSame( $article . "\n\n" . PlanGuard::prose_staged_line(), $body['content'] );
	}

	public function test_1c_the_first_prompt_with_a_list_of_topic_ideas_stages_nothing(): void {
		$ideas = $this->fixture( 'measured-create-topic-ideas' );
		$this->tool_executor->expects( $this->never() )->method( 'stage_prose_post' );

		$body = $this->send( 'Help me write a new blog post. What topic should we start with?', [ $this->text( $ideas ) ] );

		$this->assertSame( $ideas, $body['content'] );
		$this->assertEmpty( $body['pending_plan'] ?? null );
	}

	public function test_1c_a_german_request_with_a_post_attached_stages_nothing(): void {
		$article = $this->fixture( 'measured-post-de-short' );
		$this->tool_executor->expects( $this->never() )->method( 'stage_prose_post' );

		$body = $this->send( 'Schreib einen Blogbeitrag darüber, warum Ladezeit wichtig ist.', [ $this->text( $article ) ], 224 );
		$this->assertStringStartsWith( $article, $body['content'] );
		$this->assertEmpty( $body['pending_plan'] ?? null );
	}

	public function test_1c_a_german_request_does_nothing_when_the_kill_switch_is_off(): void {
		Monkey\Filters\expectApplied( 'plume_chat_terminal_guard' )->once()->andReturn( false );
		$this->tool_executor->expects( $this->never() )->method( 'stage_prose_post' );

		$article = $this->fixture( 'measured-post-de-short' );
		$body    = $this->send( 'Schreib einen Blogbeitrag darüber, warum Ladezeit wichtig ist.', [ $this->text( $article ) ] );
		$this->assertSame( $article, $body['content'] );
	}

	public function test_1c_create_staging_refused_leaves_the_reply_unchanged(): void {
		$article = $this->fixture( 'prose-create-article' );
		$this->tool_executor->expects( $this->once() )->method( 'stage_prose_post' )->willReturn( null );

		$body = $this->send( 'Write me a post about site speed', [ $this->text( $article ) ] );

		$this->assertSame( $article, $body['content'] );
		$this->assertNull( $body['pending_plan'] );
	}

	public function test_1c_update_intent_appends_the_offer_and_stages_nothing(): void {
		$article = $this->fixture( 'prose-create-article' );
		$this->tool_executor->expects( $this->never() )->method( 'stage_prose_post' );

		$body = $this->send( 'Rewrite this post to be clearer', [ $this->text( $article ) ], 224 );

		$this->assertSame( $article . "\n\n" . PlanGuard::offer_update_line(), $body['content'] );
		$this->assertNull( $body['pending_plan'] );
	}

	public function test_1c_no_intent_does_nothing(): void {
		$article = $this->fixture( 'prose-create-article' );
		$this->tool_executor->expects( $this->never() )->method( 'stage_prose_post' );

		$body = $this->send( 'Tell me about herons', [ $this->text( $article ) ] );

		$this->assertSame( $article, $body['content'] );
		$this->assertNull( $body['pending_plan'] );
	}

	public function test_1c_conversational_200_words_does_nothing_even_with_a_create_intent(): void {
		$text = $this->fixture( 'prose-conversational-200' );
		$this->tool_executor->expects( $this->never() )->method( 'stage_prose_post' );

		$body = $this->send( 'Write me a post about site speed', [ $this->text( $text ) ] );

		$this->assertSame( $text, $body['content'] );
		$this->assertNull( $body['pending_plan'] );
		$this->assertSame( 1, $this->provider_calls );
	}

	public function test_1c_create_passes_the_turns_user_id(): void {
		$this->user_id = 7;
		$this->tool_executor->expects( $this->once() )->method( 'stage_prose_post' )
			->with( $this->anything(), $this->anything(), 'post', 7 )
			->willReturn( self::PLAN_PENDING );

		$this->send( 'Write me a post about site speed', [ $this->text( $this->fixture( 'prose-create-article' ) ) ] );
	}

	public function test_1c_a_page_request_stages_a_page(): void {
		$this->user_id = 7;
		$this->tool_executor->expects( $this->once() )->method( 'stage_prose_post' )
			->with( $this->anything(), $this->anything(), 'page', 7 )
			->willReturn( self::PLAN_PENDING );

		$this->send( 'Write a new page about our team', [ $this->text( $this->fixture( 'prose-create-article' ) ) ] );
	}

	public function test_1c_a_staged_plan_is_pending_approval_and_never_applied(): void {
		$this->tool_executor->method( 'stage_prose_post' )->willReturn( self::PLAN_PENDING );
		$staged = $this->send( 'Write me a post about site speed', [ $this->text( $this->fixture( 'prose-create-article' ) ) ] );
		$this->assertSame( 'pending_approval', $staged['pending_plan']['status'] );
		$this->assertSame( [], $staged['post_actions'] );
	}

	public function test_1c_an_applied_result_is_treated_as_a_refusal(): void {
		$article = $this->fixture( 'prose-create-article' );
		$this->tool_executor->method( 'stage_prose_post' )->willReturn( [ 'id' => 'abc12345', 'status' => 'applied', 'post_id' => 5 ] );

		$body = $this->send( 'Write me a post about site speed', [ $this->text( $article ) ] );

		$this->assertSame( $article, $body['content'] );
		$this->assertNull( $body['pending_plan'] );
	}

	public function test_a_stop_between_calls_ends_the_turn_as_stopped_and_stages_nothing(): void {
		$this->observer->stop = true;
		$this->tool_results['plan_update'] = [ 'error' => 'A description of changes is required.' ];

		// Stop is polled before the second call, so the turn ends as stopped with no plan.
		$provider = $this->provider( [ $this->tool_call( 'plan_update', [ 'post_id' => 224, 'analysis' => 'The analysis.' ] ), $this->text( 'Never reached.' ) ] );
		$request = new \WP_REST_Request( 'POST' );
		$request->set_url_params( [ 'id' => '10' ] );
		$request->set_body_params( [ 'content' => 'Improve post 224', 'provider' => 'claude', 'model' => '' ] );
		$this->controller( 'Improve post 224', $provider )->send_message( $request );

		$this->assertSame( 'stopped', $this->turn_status() );
		$this->assertSame( 1, $this->provider_calls );
	}

	public function test_the_guard_accepts_an_unstubbed_stage_prose_post_mock(): void {
		$article = $this->fixture( 'prose-create-article' );

		// No stage_prose_post stub: PHPUnit returns null for a nullable return type, a refusal.
		$body = $this->send( 'Write me a post about site speed', [ $this->text( $article ) ] );

		$this->assertSame( $article, $body['content'] );
		$this->assertNull( $body['pending_plan'] );
	}

	public function test_1c_write_tools_off_does_nothing(): void {
		$this->offered = [ 'get_post_content' ];
		$article       = $this->fixture( 'prose-create-article' );
		$this->tool_executor->expects( $this->never() )->method( 'stage_prose_post' );

		$body = $this->send( 'Write me a post about site speed', [ $this->text( $article ) ] );

		$this->assertSame( $article, $body['content'] );
	}

	public function test_1c_after_a_real_plan_tool_does_nothing(): void {
		$article = $this->fixture( 'prose-create-article' );
		$this->tool_results['plan_post'] = [ 'error' => 'A post title is required.' ];
		$this->tool_executor->expects( $this->never() )->method( 'stage_prose_post' );

		$body = $this->send( 'Write me a post about site speed', [ $this->tool_call( 'plan_post', [] ), $this->text( $article ) ] );

		$this->assertSame( $article, $body['content'] );
		$this->assertSame( 2, $this->provider_calls );
	}

	public function test_1c_does_not_stack_on_a_live_pending_plan(): void {
		$article = $this->fixture( 'prose-create-article' );
		$this->transients['plume_conv_pending_plan_1_10'] = 'abc12345';
		$this->transients['plume_plan_1_abc12345']        = self::PLAN_PENDING;
		$this->tool_executor->expects( $this->never() )->method( 'stage_prose_post' );

		$body = $this->send( 'Write me a post about site speed', [ $this->text( $article ) ] );

		$this->assertSame( $article, $body['content'] );
	}

	// -------------------------------------------------------------------------
	// Switches and payload
	// -------------------------------------------------------------------------

	public function test_kill_switch_filter_false_restores_todays_behaviour(): void {
		Monkey\Filters\expectApplied( 'plume_chat_terminal_guard' )->once()->andReturn( false );
		$this->tool_executor->expects( $this->never() )->method( 'stage_prose_post' );

		$claim = $this->send( 'Improve the wording of this post.', [ $this->text( "I've submitted the plan for your review." ) ], 224 );
		$this->assertSame( "I've submitted the plan for your review.", $claim['content'] );
	}

	public function test_the_done_payload_carries_the_rewritten_content(): void {
		$body = $this->send( 'Improve the wording of this post.', [ $this->text( "I've submitted the plan for your review." ) ], 224 );

		$done = end( $this->observer->events );
		$this->assertSame( 'on_done', $done[0] );
		$this->assertSame( PlanGuard::failure_notice(), $done[1]['content'] );
		$this->assertSame( $body, $done[1] );
	}
}
