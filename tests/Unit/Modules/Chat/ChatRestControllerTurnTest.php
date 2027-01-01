<?php

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Chat;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\DB\ConversationStore;
use Plume\Modules\Chat\ChatRestController;
use Plume\Modules\Chat\NullTurnObserver;
use Plume\Modules\Chat\TurnContext;
use Plume\Modules\Chat\TurnObserver;
use Plume\Providers\CompletionRequest;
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
 * The observer sequence of send_message(), split into prepare / run / finish steps.
 *
 * Kept apart from ChatRestControllerTest, which pins the JSON behaviour and must
 * stay unchanged by the split.
 */
class ChatRestControllerTurnTest extends TestCase {

	private ToolRegistry $tool_registry;
	private ToolExecutor $tool_executor;
	private RecordingTurnObserver $observer;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// The post's state has its own integration tests.
		\Patchwork\redefine( 'Plume\\Content\\PostState::of', fn() => [] );
		\Plume\Tiers\WorkerConfig::reset_memo();
		WorkerAnswers::unreachable();
		Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
		Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_option' )->justReturn( 'claude' );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		$this->tool_registry = $this->createMock( ToolRegistry::class );
		$this->tool_registry->method( 'get_available' )->willReturn( [] );
		$this->tool_executor = $this->createMock( ToolExecutor::class );
		$this->observer      = new RecordingTurnObserver();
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

	private function controller( ConversationStore $store, ProviderInterface $provider ): ChatRestController {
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

	private function store( array $saved = [] ): ConversationStore {
		$store = $this->createMock( ConversationStore::class );
		$store->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
		$store->method( 'get_messages' )->willReturn( [] );
		$store->method( 'add_message' )->willReturnCallback(
			static function ( ...$args ) use ( &$saved ) {
				$saved[] = $args;
				return count( $saved );
			}
		);
		return $store;
	}

	/** @param CompletionResponse[]|\Throwable[] $script Returned (or thrown) in order. */
	private function provider( array $script, bool $tools = true ): ProviderInterface {
		$provider = $this->createMock( ProviderInterface::class );
		$provider->method( 'is_available' )->willReturn( true );
		$provider->method( 'supports_tools' )->willReturn( $tools );
		$provider->method( 'complete' )->willReturnCallback(
			static function () use ( &$script ) {
				$next = array_shift( $script );
				if ( $next instanceof \Throwable ) {
					throw $next;
				}
				return $next;
			}
		);
		return $provider;
	}

	private function tool_call( string $name, array $args = [], int $credits = 0 ): CompletionResponse {
		return new CompletionResponse(
			content:         '',
			model:           'claude-3-5-sonnet',
			prompt_tokens:   1,
			completion_tokens: 1,
			credits_charged: $credits,
			raw:             [ 'content' => [] ],
			tool_call:       [ 'id' => 'tc_' . $name, 'name' => $name, 'arguments' => $args ],
		);
	}

	private function text( string $content = 'Hello' ): CompletionResponse {
		return new CompletionResponse( $content, 'claude-3-5-sonnet', 10, 5, 2 );
	}

	private function send( ChatRestController $controller ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST' );
		$request->set_url_params( [ 'id' => '10' ] );
		$request->set_body_params( [ 'content' => 'Hi', 'provider' => 'claude', 'model' => '' ] );
		return $controller->send_message( $request );
	}

	public function test_a_rejected_request_never_opens_the_observer(): void {
		$store = $this->createMock( ConversationStore::class );
		$store->method( 'get_conversation' )->willReturn( [ 'user_id' => 999 ] );

		$response = $this->send( $this->controller( $store, $this->provider( [] ) ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( [], $this->observer->events );
	}

	public function test_an_unavailable_provider_never_opens_the_observer(): void {
		$provider = $this->createMock( ProviderInterface::class );
		$provider->method( 'is_available' )->willReturn( false );

		$store = $this->store();
		$request = new \WP_REST_Request( 'POST' );
		$request->set_url_params( [ 'id' => '10' ] );
		$request->set_body_params( [ 'content' => 'Hi', 'provider' => 'ollama', 'model' => '' ] );

		$response = $this->controller( $store, $provider )->send_message( $request );

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( [], $this->observer->events );
	}

	public function test_a_message_the_chat_already_holds_is_not_stored_or_run_again(): void {
		$store = $this->createMock( ConversationStore::class );
		$store->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
		$store->method( 'get_messages' )->willReturn( [ [ 'role' => 'user', 'content' => 'Hi', 'meta' => '{"request_id":"abc12345-x"}' ] ] );
		$store->expects( $this->never() )->method( 'add_message' );
		$provider = $this->provider( [] );
		$provider->expects( $this->never() )->method( 'complete' );

		$request = new \WP_REST_Request( 'POST' );
		$request->set_url_params( [ 'id' => '10' ] );
		$request->set_body_params( [ 'content' => 'Hi', 'provider' => 'claude', 'model' => '', 'request_id' => 'abc12345-x' ] );
		$response = $this->controller( $store, $provider )->send_message( $request );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'message_already_received', $response->data['code'] );
		$this->assertSame( [], $this->observer->events );
	}

	public function test_a_turn_that_crashes_leaves_no_question_behind_so_it_can_be_sent_again(): void {
		$store = $this->store();
		$store->expects( $this->once() )->method( 'delete_message' )->with( 10, 1 );
		$provider = $this->provider( [ new \RuntimeException( 'boom' ) ] );

		$this->expectException( \RuntimeException::class );
		$this->send( $this->controller( $store, $provider ) );
	}

	public function test_a_direct_reply_opens_then_finishes_with_the_response_body(): void {
		$response = $this->send( $this->controller( $this->store(), $this->provider( [ $this->text( 'Hi there' ) ] ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Hi there', $response->data['content'] );
		$this->assertSame( [ 'on_run_open', 'on_done' ], $this->observer->names() );
		$this->assertSame( $response->data, $this->observer->events[1][1], 'done carries exactly the JSON body.' );
		$this->assertSame( 'complete', $this->observer->events[1][2] );

		$context = $this->observer->events[0][1];
		$this->assertInstanceOf( TurnContext::class, $context );
		$this->assertSame( 10, $context->conv_id );
		$this->assertSame( 1, $context->user_id );
		$this->assertSame( 1, $context->user_message_id );
		$this->assertSame( 'claude', $context->provider_slug );
	}

	public function test_each_tool_is_reported_as_a_step_and_the_loop_continuation_as_a_reset(): void {
		$this->tool_executor->method( 'execute' )->willReturn( [ 'content' => 'x' ] );
		$provider = $this->provider(
			[
				$this->tool_call( 'get_post_content', [ 'post_id' => 1 ] ),
				$this->text( 'Done' ),
			]
		);

		$this->send( $this->controller( $this->store(), $provider ) );

		$this->assertSame(
			[
				[ 'on_step_start', 1, 'get_post_content' ],
				[ 'on_step_end', 1, 'get_post_content', true ],
				[ 'on_text_reset' ],
			],
			array_slice( $this->observer->events, 1, 3 )
		);
		$this->assertSame( [ 'on_run_open', 'on_step_start', 'on_step_end', 'on_text_reset', 'on_done' ], $this->observer->names() );
	}

	public function test_a_tool_error_ends_its_step_not_ok(): void {
		$this->tool_executor->method( 'execute' )->willReturn( [ 'error' => 'Nope' ] );
		$provider = $this->provider(
			[
				$this->tool_call( 'get_post_content', [ 'post_id' => 1 ] ),
				$this->text( 'Sorry' ),
			]
		);

		$this->send( $this->controller( $this->store(), $provider ) );

		$this->assertSame( [ 'on_step_end', 1, 'get_post_content', false ], $this->observer->events[2] );
	}

	public function test_each_step_ends_with_its_label_and_is_stored_and_returned(): void {
		$this->tool_executor->method( 'execute' )->willReturnOnConsecutiveCalls(
			[ 'title' => 'Spring sale' ],
			[ 'error' => 'Nothing found' ]
		);
		$saved    = [];
		$provider = $this->provider(
			[
				$this->tool_call( 'get_post_content', [ 'post_id' => 4 ] ),
				$this->tool_call( 'search_posts', [ 'query' => 'tea' ] ),
				$this->text( 'Done' ),
			]
		);

		$response = $this->send( $this->controller( $this->recording_store( $saved ), $provider ) );

		$this->assertSame( [ 'Reading “Spring sale”', 'Searching your posts for “tea”' ], $this->observer->step_labels );
		$stored = [
			[
				'tool'    => 'get_post_content',
				'ok'      => true,
				'subject' => 'Spring sale',
			],
			[
				'tool'    => 'search_posts',
				'ok'      => false,
				'subject' => 'tea',
			],
		];
		$this->assertSame( 'assistant', $saved[1][1] );
		$this->assertSame( $stored, $saved[1][5]['steps'], 'Steps are kept in the reply meta.' );
		$this->assertSame(
			[
				[
					'tool'  => 'get_post_content',
					'label' => 'Reading “Spring sale”',
					'ok'    => true,
				],
				[
					'tool'  => 'search_posts',
					'label' => 'Searching your posts for “tea”',
					'ok'    => false,
				],
			],
			$response->data['steps']
		);
		$this->assertSame( 2, $response->data['id'] );
	}

	public function test_a_refused_second_seo_proposal_is_a_step_that_did_not_work(): void {
		$this->tool_executor->expects( $this->once() )->method( 'execute' )->willReturn(
			[
				'id'         => 'p1',
				'status'     => 'pending_approval',
				'plan_type'  => 'seo',
				'post_id'    => 4,
				'post_title' => 'Launch',
			]
		);
		$two_calls = new CompletionResponse(
			content:           '',
			model:             'claude-3-5-sonnet',
			prompt_tokens:     1,
			completion_tokens: 1,
			credits_charged:   0,
			raw:               [
				'content' => [
					[ 'type' => 'tool_use', 'id' => 'a', 'name' => 'generate_seo_meta', 'input' => [ 'post_id' => 4 ] ],
					[ 'type' => 'tool_use', 'id' => 'b', 'name' => 'generate_seo_meta', 'input' => [ 'post_id' => 5 ] ],
				],
			],
			tool_call:         [ 'id' => 'a', 'name' => 'generate_seo_meta', 'arguments' => [ 'post_id' => 4 ] ],
		);

		$response = $this->send( $this->controller( $this->store(), $this->provider( [ $two_calls ] ) ) );

		$this->assertSame(
			[
				[ 'on_step_start', 1, 'generate_seo_meta' ],
				[ 'on_step_end', 1, 'generate_seo_meta', true ],
				[ 'on_step_start', 1, 'generate_seo_meta' ],
				[ 'on_step_end', 1, 'generate_seo_meta', false ],
			],
			array_slice( $this->observer->events, 1, 4 )
		);
		$this->assertSame( [ 'Writing SEO details for “Launch”', 'Writing SEO details' ], $this->observer->step_labels );
		$this->assertSame( [ true, false ], array_column( $response->data['steps'], 'ok' ) );
		$this->assertSame( [ 'generate_seo_meta', 'generate_seo_meta' ], array_column( $response->data['steps'], 'tool' ) );
		$this->assertSame( "I've prepared the changes for your review.\n\n" . self::HELD_BACK, $response->data['content'] );
	}

	private const HELD_BACK = 'Only one change can wait for your review at a time. Once you have approved or dismissed this one, ask me for the rest.';

	/** @since NEXT_VERSION */
	public function test_a_second_post_plan_is_held_back_and_the_reply_says_so(): void {
		$this->tool_executor->expects( $this->once() )->method( 'execute' )->willReturn(
			[ 'id' => 'p1', 'status' => 'pending_approval', 'plan_type' => 'create' ]
		);
		$response = $this->send(
			$this->controller(
				$this->store(),
				$this->provider(
					[ $this->tool_calls( [ [ 'plan_post', [ 'analysis' => 'Two new posts.' ] ], [ 'plan_post', [ 'analysis' => 'The other.' ] ] ] ) ]
				)
			)
		);

		$this->assertSame( 'p1', $response->data['pending_plan']['id'] );
		$this->assertSame( [ true, false ], array_column( $response->data['steps'], 'ok' ) );
		$this->assertSame( "Two new posts.\n\n" . self::HELD_BACK, $response->data['content'] );
	}

	/** SEO runs last, so a cheap proposal listed first cannot push out a rewrite already paid for. */
	public function test_a_rewrite_waits_and_seo_listed_before_it_never_runs(): void {
		$ran = [];
		$this->tool_executor->method( 'execute' )->willReturnCallback(
			static function ( string $name ) use ( &$ran ): array {
				$ran[] = $name;
				return [ 'id' => 'p1', 'status' => 'pending_approval', 'plan_type' => 'update', 'post_id' => 12 ];
			}
		);

		$response = $this->send(
			$this->controller(
				$this->store(),
				$this->provider(
					[ $this->tool_calls( [ [ 'generate_seo_meta', [ 'post_id' => 12 ] ], [ 'plan_update', [ 'post_id' => 12 ] ] ] ) ]
				)
			)
		);

		$this->assertSame( [ 'plan_update' ], $ran );
		$this->assertSame( 'update', $response->data['pending_plan']['plan_type'] );
		$this->assertStringContainsString( self::HELD_BACK, $response->data['content'] );
	}

	/** @since NEXT_VERSION */
	public function test_seo_still_runs_after_an_applied_rewrite(): void {
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'get_post' )->justReturn( null );
		$ran = [];
		$this->tool_executor->method( 'execute' )->willReturnCallback(
			static function ( string $name ) use ( &$ran ): array {
				$ran[] = $name;
				return 'plan_update' === $name
					? [ 'id' => 'p1', 'status' => 'applied', 'plan_type' => 'update', 'post_id' => 12 ]
					: [ 'post_id' => 12, 'applied' => [ 'meta_title' ] ];
			}
		);

		$response = $this->send(
			$this->controller(
				$this->store(),
				$this->provider(
					[ $this->tool_calls( [ [ 'generate_seo_meta', [ 'post_id' => 12 ] ], [ 'plan_update', [ 'post_id' => 12 ] ] ] ) ]
				)
			)
		);

		$this->assertSame( [ 'plan_update', 'generate_seo_meta' ], $ran );
		$this->assertSame( "I've made the changes.", $response->data['content'] );
	}

	public function test_a_turn_without_tools_has_no_steps_and_no_step_meta(): void {
		$saved = [];

		$response = $this->send( $this->controller( $this->recording_store( $saved ), $this->provider( [ $this->text( 'Hi' ) ] ) ) );

		$this->assertSame( [], $response->data['steps'] );
		$this->assertArrayNotHasKey( 'steps', $saved[1][5] );
	}

	/**
	 * A model can end a turn with no words. The line claims nothing, and says which case it was.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_an_empty_reply_without_a_step_gets_a_fixed_line(): void {
		$saved = [];

		$response = $this->send( $this->controller( $this->recording_store( $saved ), $this->provider( [ $this->text( " \n " ) ] ) ) );

		$this->assertSame( 'I had no answer for that. Please try asking in another way.', $response->data['content'] );
		$this->assertSame( $response->data['content'], $saved[1][2] );
	}

	/** @since NEXT_VERSION */
	public function test_an_empty_reply_after_a_step_points_at_the_steps(): void {
		$this->tool_executor->method( 'execute' )->willReturn( [ 'name' => 'Site' ] );
		$provider = $this->provider( [ $this->tool_call( 'get_site_info' ), $this->text( '' ) ] );

		$response = $this->send( $this->controller( $this->store(), $provider ) );

		$this->assertSame( 'I have no more to add after those steps.', $response->data['content'] );
	}

	/** @return array<string, array{0: array<string, mixed>, 1: string}> */
	public static function changes_without_analysis(): array {
		return [
			'staged plan'    => [ [ 'status' => 'pending_approval', 'id' => 'p1', 'plan_type' => 'update' ], "I've prepared the changes for your review." ],
			'applied change' => [ [ 'status' => 'applied' ], "I've made the changes." ],
		];
	}

	/**
	 * A staged or applied change ends the turn in one call and keeps its own line.
	 *
	 * @since NEXT_VERSION
	 * @dataProvider changes_without_analysis
	 */
	public function test_a_change_without_analysis_keeps_its_own_line( array $result, string $line ): void {
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'get_post' )->justReturn( null );
		$this->tool_executor->method( 'execute' )->willReturn( $result );

		$response = $this->send( $this->controller( $this->store(), $this->provider( [ $this->tool_call( 'plan_update', [ 'post_id' => 4 ] ) ] ) ) );

		$this->assertSame( $line, $response->data['content'] );
	}

	/**
	 * A plan refused for its version gets a new read and one more try, which makes one card.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_refused_version_is_read_again_and_makes_one_card(): void {
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'get_post' )->justReturn( null );
		$this->tool_executor->expects( $this->exactly( 3 ) )->method( 'execute' )->willReturnOnConsecutiveCalls(
			[ 'error' => 'This post has changed since it was read, or was not read for editing.' ],
			[ 'id' => 4, 'content' => "=== block 1 ===\nBody.", 'base_version' => 'abcd1234' ],
			[ 'id' => 'p1', 'status' => 'pending_approval', 'plan_type' => 'update', 'post_id' => 4 ]
		);

		$response = $this->send(
			$this->controller(
				$this->store(),
				$this->provider(
					[
						$this->tool_call( 'plan_update', [ 'post_id' => 4 ] ),
						$this->tool_call( 'get_post_content', [ 'post_id' => 4, 'for_edit' => true ] ),
						$this->tool_call( 'plan_update', [ 'post_id' => 4, 'base_version' => 'abcd1234' ] ),
					]
				)
			)
		);

		$this->assertSame( 'p1', $response->data['pending_plan']['id'] );
	}

	/** The chat's model never saw a website's words, so the reply about the page is fixed. */
	public function test_a_page_from_a_website_is_told_of_in_fixed_words(): void {
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'get_post' )->justReturn( null );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		$this->tool_executor->method( 'execute' )->willReturn(
			[
				'status'    => 'page_ready',
				'id'        => 'list1',
				'title'     => 'About us',
				'sections'  => 2,
				'from_site' => 'hilltop.example.com',
				'note'      => 'first_part_read',
			]
		);
		$call = $this->tool_call(
			'plan_page',
			[
				'title'        => 'About us',
				'from_address' => 'https://www.hilltop.example.com/about',
				'analysis'     => 'It sells bread.',
			]
		);

		$response = $this->send( $this->controller( $this->store(), $this->provider( [ $call ] ) ) );

		$this->assertSame( 'I have written a new page from the words on hilltop.example.com. Open it to check it in the editor. Its links and pictures were not copied. That page is long, so only the first part of it was read.', $response->data['content'] );
		$this->assertSame( 'hilltop.example.com', $response->data['page_card']['from_site'] );
		$this->assertSame( 'Reading hilltop.example.com', $response->data['steps'][0]['label'] );
	}

	/** Each address is a paid request, so a failed one is not run again for the same message. */
	public function test_one_address_is_tried_once_for_each_message(): void {
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'get_post' )->justReturn( null );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		$this->tool_executor->expects( $this->once() )->method( 'execute' )->willReturn( [ 'error' => 'hilltop.example.com did not let Plume read it.' ] );
		$call = $this->tool_call( 'plan_page', [ 'title' => 'About us', 'from_address' => 'hilltop.example.com' ] );

		$response = $this->send( $this->controller( $this->store(), $this->provider( [ $call, $call, $this->text( 'Paste the words here.' ) ] ) ) );

		$this->assertSame( 'Paste the words here.', $response->data['content'] );
	}

	/** The fields left out of an applied change are named, whatever else the same turn did. */
	public function test_the_note_on_fields_not_saved_survives_a_proposal_that_waits_in_the_same_turn(): void {
		$this->tool_executor->method( 'execute' )->willReturnOnConsecutiveCalls(
			[
				'status'    => 'applied',
				'not_saved' => 'Not saved, because you are not allowed to edit them: subtitle.',
			],
			[
				'status'    => 'pending_approval',
				'id'        => 'p1',
				'plan_type' => 'update',
			]
		);
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'get_post' )->justReturn( null );
		$two_calls = new CompletionResponse(
			content:           '',
			model:             'claude-3-5-sonnet',
			prompt_tokens:     1,
			completion_tokens: 1,
			credits_charged:   0,
			raw:               [
				'content' => [
					[ 'type' => 'tool_use', 'id' => 'a', 'name' => 'plan_update', 'input' => [ 'post_id' => 4 ] ],
					[ 'type' => 'tool_use', 'id' => 'b', 'name' => 'plan_update', 'input' => [ 'post_id' => 5 ] ],
				],
			],
			tool_call:         [ 'id' => 'a', 'name' => 'plan_update', 'arguments' => [ 'post_id' => 4 ] ],
		);
		$saved = [];

		$response = $this->send( $this->controller( $this->recording_store( $saved ), $this->provider( [ $two_calls ] ) ) );

		$this->assertSame(
			"I've prepared the changes for your review.\n\nNot saved, because you are not allowed to edit them: subtitle.",
			$response->data['content']
		);
		$this->assertSame( $response->data['content'], $saved[1][2], 'The stored reply carries the note too.' );
	}

	public function test_running_out_of_steps_finishes_with_step_limit(): void {
		$this->tool_executor->method( 'execute' )->willReturn( [ 'name' => 'Site' ] );
		$provider = $this->provider( array_fill( 0, 5, $this->tool_call( 'get_site_info' ) ) );

		$response = $this->send( $this->controller( $this->store(), $provider ) );

		$done = end( $this->observer->events );
		$this->assertSame( 'on_done', $done[0] );
		$this->assertSame( 'step_limit', $done[2] );
		$this->assertStringContainsString( 'maximum number of steps', $done[1]['content'] );
		$this->assertSame( $response->data, $done[1] );
	}

	public function test_a_mid_turn_credit_limit_finishes_with_credit_limit(): void {
		$this->tool_executor->method( 'execute' )->willReturn( [ 'posts' => [] ] );
		$provider = $this->provider(
			[
				$this->tool_call( 'get_recent_posts', [], 3 ),
				new ProviderException( 'Monthly usage limit reached.', 'claude', 0, [], null, 'rate_limit_exceeded' ),
			]
		);

		$response = $this->send( $this->controller( $this->store(), $provider ) );

		$this->assertSame( 200, $response->get_status() );
		$done = end( $this->observer->events );
		$this->assertSame( [ 'on_done', $response->data, 'credit_limit' ], $done );
		$this->assertStringContainsString( 'usage limit', $response->data['content'] );
	}

	public function test_a_provider_failure_reports_the_json_error(): void {
		$store = $this->createMock( ConversationStore::class );
		$store->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
		$store->method( 'get_messages' )->willReturn( [] );
		$store->method( 'add_message' )->willReturn( 77 );
		$store->expects( $this->once() )->method( 'delete_message' )->with( 10, 77 );

		$provider = $this->provider( [ new ProviderException( 'Slow down', 'claude', 429, [], null, 'rate_limit_exceeded' ) ], false );

		$response = $this->send( $this->controller( $store, $provider ) );

		$this->assertSame( 429, $response->get_status() );
		$this->assertSame( [ 'on_run_open', 'on_error' ], $this->observer->names() );
		$error = $this->observer->events[1];
		$this->assertSame( [ 'rate_limit_exceeded', 'Slow down', 429 ], array_slice( $error, 1, 3 ) );
		$this->assertSame( (int) $response->get_headers()['Retry-After'], $error[4] );
	}

	public function test_a_provider_403_reports_502_without_retry_after(): void {
		$provider = $this->provider( [ new ProviderException( 'Forbidden', 'claude', 403 ) ], false );

		$response = $this->send( $this->controller( $this->store(), $provider ) );

		$this->assertSame( 502, $response->get_status() );
		$this->assertSame( [ 'provider_error', 'Forbidden', 502, null ], array_slice( $this->observer->events[1], 1 ) );
	}

	public function test_done_payload_keeps_post_actions_and_stores_them(): void {
		$saved = [];
		$store = $this->createMock( ConversationStore::class );
		$store->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
		$store->method( 'get_messages' )->willReturn( [] );
		$store->method( 'add_message' )->willReturnCallback(
			static function ( ...$args ) use ( &$saved ) {
				$saved[] = $args;
				return count( $saved );
			}
		);
		$this->tool_executor->method( 'execute' )->willReturn( [ 'post_id' => 7, 'applied' => [ 'meta_title' ] ] );

		$post = new \WP_Post();
		$post->post_type   = 'post';
		$post->post_status = 'publish';
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'wp_strip_all_tags' )->returnArg();
		Functions\when( 'get_the_title' )->justReturn( 'Launch' );
		Functions\when( 'get_edit_post_link' )->justReturn( 'https://example.test/edit' );

		$provider = $this->provider(
			[
				$this->tool_call( 'generate_seo_meta', [ 'post_id' => 7 ] ),
				$this->text( 'Done' ),
			]
		);

		$response = $this->send( $this->controller( $store, $provider ) );

		$this->assertSame( 'seo_applied', $response->data['post_actions'][0]['action'] );
		$this->assertSame( $response->data, end( $this->observer->events )[1] );
		$this->assertSame(
			[
				'post_actions' => [ [ 'action' => 'seo_applied', 'post_id' => 7 ] ],
				'steps'        => [ [ 'tool' => 'generate_seo_meta', 'ok' => true, 'subject' => '' ] ],
			],
			$saved[1][5]
		);
	}

	/**
	 * A ConversationStore mock that records every add_message() call's arguments.
	 *
	 * @param array<int, array> $saved Filled by reference: [0] is the user message, [1] the reply.
	 */
	private function recording_store( array &$saved ): ConversationStore {
		$store = $this->createMock( ConversationStore::class );
		$store->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
		$store->method( 'get_messages' )->willReturn( [] );
		$store->method( 'add_message' )->willReturnCallback(
			static function ( ...$args ) use ( &$saved ) {
				$saved[] = $args;
				return count( $saved );
			}
		);
		return $store;
	}

	/**
	 * A provider response with every usage figure set, as a tool call or as bare text.
	 *
	 * @param string|null $tool Tool name, or null for a bare text reply.
	 * @param int[]       $u    Prompt, completion, cache read, cache write, credits charged.
	 */
	private function counted( ?string $tool, array $u ): CompletionResponse {
		return new CompletionResponse(
			content:            null === $tool ? 'Plain reply' : '',
			model:              'claude-3-5-sonnet',
			prompt_tokens:      $u[0],
			completion_tokens:  $u[1],
			cache_read_tokens:  $u[2],
			cache_write_tokens: $u[3],
			credits_charged:    $u[4],
			raw:                [ 'content' => [] ],
			tool_call:          null === $tool ? null : [ 'id' => 'tc_' . $tool, 'name' => $tool, 'arguments' => [] ],
		);
	}

	/**
	 * The reply is stored with the usage summed over every provider call of the turn, while
	 * tokens keeps its old meaning. This also guards a later extra provider call (a retry)
	 * from being left out of the accumulators.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_the_reply_is_stored_with_the_usage_summed_across_the_turn(): void {
		$saved = [];
		$this->tool_executor->method( 'execute' )->willReturn( [ 'name' => 'Site' ] );
		$provider = $this->provider(
			[
				$this->counted( 'get_site_info', [ 100, 10, 1000, 100, 3 ] ),
				$this->counted( 'get_recent_posts', [ 200, 20, 2000, 0, 3 ] ),
				$this->counted( null, [ 300, 30, 3000, 5, 4 ] ),
			]
		);

		$this->send( $this->controller( $this->recording_store( $saved ), $provider ) );

		$this->assertCount( 2, $saved );
		$reply = $saved[1];
		$this->assertSame( 'assistant', $reply[1] );
		$this->assertSame( 660, $reply[4], 'tokens is still prompt + completion, cache excluded.' );
		$this->assertSame(
			[
				'prompt_tokens'      => 600,
				'completion_tokens'  => 60,
				'cache_read_tokens'  => 6000,
				'cache_write_tokens' => 105,
				'credits_charged'    => 10,
			],
			$reply[6]
		);
	}

	/**
	 * Running out of steps stores everything accumulated up to the stop.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_step_limit_turn_stores_the_sums_so_far(): void {
		$saved = [];
		$this->tool_executor->method( 'execute' )->willReturn( [ 'name' => 'Site' ] );
		$provider = $this->provider( array_fill( 0, 5, $this->counted( 'get_site_info', [ 2, 1, 3, 4, 1 ] ) ) );

		$this->send( $this->controller( $this->recording_store( $saved ), $provider ) );

		$this->assertSame(
			[
				'prompt_tokens'      => 10,
				'completion_tokens'  => 5,
				'cache_read_tokens'  => 15,
				'cache_write_tokens' => 20,
				'credits_charged'    => 5,
			],
			$saved[1][6]
		);
	}

	/**
	 * A mid-turn credit-limit exit stores what the earlier, billed calls added up to.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_credit_limit_turn_stores_the_sums_so_far(): void {
		$saved = [];
		$this->tool_executor->method( 'execute' )->willReturn( [ 'posts' => [] ] );
		$provider = $this->provider(
			[
				$this->counted( 'get_recent_posts', [ 40, 4, 7, 8, 3 ] ),
				new ProviderException( 'Monthly usage limit reached.', 'claude', 0, [], null, 'rate_limit_exceeded' ),
			]
		);

		$this->send( $this->controller( $this->recording_store( $saved ), $provider ) );

		$this->assertSame(
			[
				'prompt_tokens'      => 40,
				'completion_tokens'  => 4,
				'cache_read_tokens'  => 7,
				'cache_write_tokens' => 8,
				'credits_charged'    => 3,
			],
			$saved[1][6]
		);
	}

	/**
	 * A single bare-text call on BYOK reports no credits and no cache: zeros are stored, never NULL.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_bare_text_byok_reply_stores_zeros(): void {
		$saved    = [];
		$provider = $this->provider( [ $this->counted( null, [ 12, 6, 0, 0, 0 ] ) ] );

		$this->send( $this->controller( $this->recording_store( $saved ), $provider ) );

		$this->assertSame(
			[
				'prompt_tokens'      => 12,
				'completion_tokens'  => 6,
				'cache_read_tokens'  => 0,
				'cache_write_tokens' => 0,
				'credits_charged'    => 0,
			],
			$saved[1][6]
		);
	}

	/**
	 * User rows stay NULL in the usage columns: the user message is saved without usage.
	 * The client contract is untouched, so the response keys do not change either.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_the_user_row_has_no_usage_and_the_response_keys_are_known(): void {
		$saved    = [];
		$provider = $this->provider( [ $this->counted( null, [ 1, 1, 1, 1, 1 ] ) ] );

		$response = $this->send( $this->controller( $this->recording_store( $saved ), $provider ) );

		$this->assertSame( 'user', $saved[0][1] );
		// The mock reports defaults too, so an unset meta and usage arrive as empty arrays.
		$this->assertSame( [], $saved[0][5], 'The user message carries no meta.' );
		$this->assertSame( [], $saved[0][6], 'The user message carries no usage.' );
		$this->assertSame(
			[ 'content', 'model', 'model_label', 'credits', 'prompt_tokens', 'completion_tokens', 'pending_plan', 'tools_called', 'post_actions', 'credit_status', 'steps', 'id' ],
			array_keys( $response->data )
		);
	}

	public function test_the_default_observer_is_the_null_observer(): void {
		$controller = new ChatRestController( $this->tool_registry, $this->tool_executor );
		$method     = new \ReflectionMethod( $controller, 'make_turn_observer' );

		$this->assertInstanceOf( NullTurnObserver::class, $method->invoke( $controller, new \WP_REST_Request( 'POST' ) ) );
	}

	/**
	 * Sends a message with a surface and context post, recording what reached the provider.
	 *
	 * @param string                $surface  Surface param ('' for none).
	 * @param CompletionResponse[]  $script   Provider replies, in order.
	 * @param array<int, array>     $tools    What the tool registry returns.
	 * @return array{requests: CompletionRequest[], instructions: string[], response: \WP_REST_Response}
	 */
	private function send_recorded( string $surface, array $script, array $tools ): array {
		$requests     = [];
		$instructions = [];

		$this->tool_registry = $this->createMock( ToolRegistry::class );
		$this->tool_registry->method( 'get_available' )->willReturn( $tools );

		$provider = $this->createMock( ProviderInterface::class );
		$provider->method( 'is_available' )->willReturn( true );
		$provider->method( 'supports_tools' )->willReturn( true );
		$provider->method( 'complete' )->willReturnCallback(
			static function ( CompletionRequest $req ) use ( &$requests, &$script ) {
				$requests[] = $req;
				return array_shift( $script );
			}
		);

		$factory = $this->createMock( ProviderFactory::class );
		$factory->method( 'resolve_text_slug' )->willReturnArgument( 0 );
		$factory->method( 'make' )->willReturn( $provider );

		// The instruction handed to the voice injector is the part that differs per surface.
		// The stub stands for the voice guidelines, which every prompt starts with.
		$voice = $this->createMock( VoiceInjector::class );
		$voice->method( 'build_system_prompt' )->willReturnCallback(
			static function ( string $instruction ) use ( &$instructions ): string {
				$instructions[] = $instruction;
				return trim( "Voice guidelines.\n\n" . $instruction );
			}
		);

		$controller = new class( $this->tool_registry, $this->tool_executor, $this->store(), $factory, $voice, $this->observer ) extends ChatRestController {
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

		$request = new \WP_REST_Request( 'POST' );
		$request->set_url_params( [ 'id' => '10' ] );
		$request->set_body_params(
			[
				'content'         => 'Shorten this',
				'provider'        => 'claude',
				'model'           => '',
				'surface'         => $surface,
				'context_post_id' => 55,
			]
		);

		// Sent first: the closures fill $requests and $instructions while it runs.
		$response = $controller->send_message( $request );

		return [
			'requests'     => $requests,
			'instructions' => $instructions,
			'response'     => $response,
		];
	}

	public function test_editor_block_is_a_toolless_text_edit_in_one_call(): void {
		Functions\expect( 'get_post' )->never();
		Functions\expect( 'get_bloginfo' )->never();

		$out = $this->send_recorded(
			'editor_block',
			[ $this->text( '[plume-rewrite]Shorter.[/plume-rewrite]' ) ],
			[ [ 'name' => 'plan_update' ] ]
		);

		$this->assertCount( 1, $out['requests'], 'One provider call, no tool loop.' );
		$req = $out['requests'][0];
		$this->assertSame( [], $req->tools );
		$this->assertSame( 'chat', $req->metadata['feature'] );
		$this->assertSame( 'editor_block', $req->metadata['surface'] );
		$this->assertStringContainsString( 'text editor', $req->system );
		$this->assertStringNotContainsString( 'plan_update', $req->system );
		// context_post_id is ignored: no get_post (expectation above) and no extra system text.
		$this->assertStringNotContainsString( 'Current context', $req->system );
		$this->assertStringNotContainsString( 'get_post_content', $req->system );
		$this->assertSame( 200, $out['response']->get_status() );
		$this->assertSame( '[plume-rewrite]Shorter.[/plume-rewrite]', $out['response']->data['content'] );
	}

	/** @return array<string, array{0: string}> */
	public static function chat_surfaces(): array {
		return [
			'no surface'  => [ '' ],
			'admin chat'  => [ 'admin_chat' ],
			'editor chat' => [ 'editor_chat' ],
		];
	}

	/**
	 * @dataProvider chat_surfaces
	 */
	public function test_every_other_surface_keeps_its_tools_and_gets_no_tool_rule( string $surface ): void {
		Functions\when( 'get_post' )->justReturn( false );

		$out = $this->send_recorded(
			$surface,
			[ $this->text( 'Hi' ) ],
			[ [ 'name' => 'plan_update' ] ]
		);

		$req = $out['requests'][0];
		$this->assertNotSame( [], $req->tools );
		$this->assertSame( [ '' ], $out['instructions'], 'Chat adds no instruction of its own.' );
		$this->assertStringNotContainsString( 'Tool rule', $req->system );
		$this->assertStringNotContainsString( 'chat_response', $req->system );
		$this->assertStringNotContainsString( 'text editor', $req->system );
	}

	public function test_chat_puts_the_site_brief_between_the_voice_guidelines_and_the_context_line(): void {
		$post             = new \WP_Post();
		$post->post_title = 'A post';
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'get_bloginfo' )->alias( static fn( $show ) => 'name' === $show ? 'Hollow Oak Pottery' : 'https://hollow-oak.example' );
		Functions\when( 'wp_get_theme' )->justReturn( new class() {
			public function get( string $key ): string {
				return 'Twenty Twenty-Five';
			}
		} );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $v ) => strip_tags( (string) $v ) );
		Functions\when( 'wp_count_posts' )->justReturn( (object) [ 'publish' => 3 ] );
		Functions\when( 'get_terms' )->justReturn( [] );
		Functions\when( 'get_posts' )->justReturn( [] );

		$out = $this->send_recorded(
			'admin_chat',
			[ $this->text( 'Hi' ) ],
			[ [ 'name' => 'plan_update' ] ]
		);

		$system = $out['requests'][0]->system;
		$this->assertStringContainsString( 'Name: Hollow Oak Pottery', $system );
		$this->assertGreaterThan( strpos( $system, 'Voice guidelines.' ), strpos( $system, 'Site brief' ), 'The brief follows the voice guidelines.' );
		$this->assertGreaterThan( strpos( $system, 'Site brief' ), strpos( $system, 'Use the site brief above' ), 'The rule follows the brief.' );
		$this->assertGreaterThan( strpos( $system, 'Use the site brief above' ), strpos( $system, 'Current context' ), 'The per conversation line is last.' );
	}

	public function test_chat_without_a_readable_site_runs_as_before(): void {
		Functions\when( 'get_post' )->justReturn( false );
		Functions\when( 'get_bloginfo' )->alias(
			static function () {
				throw new \RuntimeException( 'database gone' );
			}
		);

		$out = $this->send_recorded(
			'admin_chat',
			[ $this->text( 'Hi' ) ],
			[ [ 'name' => 'plan_update' ] ]
		);

		$this->assertStringNotContainsString( 'Site brief', $out['requests'][0]->system );
		$this->assertStringStartsWith( 'Voice guidelines.', $out['requests'][0]->system );
		$this->assertSame( 200, $out['response']->get_status() );
	}

	// ── A refused plan ────────────────────────────────────────────────────────

	private const PLAN_HINT = 'If the reason can be corrected, correct it and call the tool once more.';

	/** @return array<int, array{name: string}> The three plan tools and one read tool. */
	private function chat_tools(): array {
		return array_map(
			static fn( string $name ): array => [ 'name' => $name ],
			[ 'plan_post', 'plan_update', 'submit_post_content', 'get_post_content' ]
		);
	}

	/**
	 * One response asking for several tools at once.
	 *
	 * @param array<int, array{0: string, 1?: array<string, mixed>}> $calls Tool name and arguments per call.
	 */
	private function tool_calls( array $calls ): CompletionResponse {
		$blocks = [];
		foreach ( $calls as $i => $call ) {
			$blocks[] = [ 'type' => 'tool_use', 'id' => 'tu_' . $i, 'name' => $call[0], 'input' => $call[1] ?? [] ];
		}
		return new CompletionResponse(
			content:           '',
			model:             'claude-3-5-sonnet',
			prompt_tokens:     1,
			completion_tokens: 1,
			raw:               [ 'content' => $blocks ],
			tool_call:         [ 'id' => 'tu_0', 'name' => $calls[0][0], 'arguments' => $calls[0][1] ?? [] ],
		);
	}

	/** @since NEXT_VERSION */
	public function test_a_refused_plan_can_be_corrected_once(): void {
		Functions\when( 'get_post' )->justReturn( false );
		$this->tool_executor->method( 'execute' )->willReturnOnConsecutiveCalls(
			[ 'error' => 'A title is required.' ],
			[ 'id' => 'p1', 'status' => 'pending_approval', 'plan_type' => 'create' ]
		);

		$out = $this->send_recorded(
			'admin_chat',
			[ $this->tool_call( 'plan_post', [], 3 ), $this->tool_call( 'plan_post', [], 4 ) ],
			$this->chat_tools()
		);

		$this->assertCount( 2, $out['requests'] );
		$this->assertSame( $this->chat_tools(), $out['requests'][1]->tools, 'The plan tools are still offered for the correction.' );
		$this->assertSame( 'p1', $out['response']->data['pending_plan']['id'] );
		$this->assertSame( 7, $out['response']->data['credits'] );
	}

	/** @since NEXT_VERSION */
	public function test_after_two_refused_rounds_no_plan_tool_is_offered(): void {
		Functions\when( 'get_post' )->justReturn( false );
		$this->tool_executor->method( 'execute' )->willReturn( [ 'error' => 'Insufficient permissions.' ] );

		$out = $this->send_recorded(
			'admin_chat',
			[
				// Two refusals in one response are one round, so one correction is still left.
				$this->tool_calls( [ [ 'plan_post' ], [ 'plan_update' ] ] ),
				$this->tool_call( 'plan_post' ),
				$this->text( 'You cannot edit that post.' ),
			],
			$this->chat_tools()
		);

		$this->assertCount( 3, $out['requests'] );
		$this->assertSame( $this->chat_tools(), $out['requests'][1]->tools );
		$this->assertSame( [ [ 'name' => 'get_post_content' ] ], $out['requests'][2]->tools );
		$this->assertSame( 'You cannot edit that post.', $out['response']->data['content'] );
	}

	/** @since NEXT_VERSION */
	public function test_only_the_first_refusal_tells_the_model_to_try_again(): void {
		Functions\when( 'get_post' )->justReturn( false );
		$this->tool_executor->method( 'execute' )->willReturn( [ 'error' => 'A title is required.' ] );

		$out = $this->send_recorded(
			'admin_chat',
			[ $this->tool_call( 'plan_post' ), $this->tool_call( 'plan_post' ), $this->text( 'Sorry.' ) ],
			$this->chat_tools()
		);

		$this->assertSame( 1, substr_count( (string) json_encode( $out['requests'][1]->messages ), self::PLAN_HINT ) );
		$this->assertSame( 1, substr_count( (string) json_encode( $out['requests'][2]->messages ), self::PLAN_HINT ) );
		$this->assertSame( 2, substr_count( (string) json_encode( $out['requests'][2]->messages ), 'A title is required.' ) );
	}

	public function test_a_change_that_failed_beside_one_that_waits_is_mentioned(): void {
		$this->tool_executor->method( 'execute' )->willReturnOnConsecutiveCalls(
			[ 'error' => 'A title is required.' ],
			[ 'id' => 'p1', 'status' => 'pending_approval', 'plan_type' => 'create' ]
		);

		$response = $this->send(
			$this->controller(
				$this->store(),
				$this->provider( [ $this->tool_calls( [ [ 'plan_post' ], [ 'plan_post', [ 'analysis' => 'A new post.' ] ] ] ) ] )
			)
		);

		$this->assertSame( "A new post.\n\nNot every change could be made. Ask for anything missing on its own and I will tell you why.", $response->data['content'] );
	}

	/** @since NEXT_VERSION */
	public function test_a_seo_error_beside_an_applied_plan_is_mentioned(): void {
		$this->tool_executor->method( 'execute' )->willReturnOnConsecutiveCalls(
			[ 'id' => 'p1', 'status' => 'applied', 'plan_type' => 'create' ],
			[ 'error' => 'Post not found.' ]
		);

		$response = $this->send(
			$this->controller(
				$this->store(),
				$this->provider( [ $this->tool_calls( [ [ 'generate_seo_meta', [ 'post_id' => 1 ] ], [ 'plan_post', [ 'analysis' => 'A new post.' ] ] ] ) ] )
			)
		);

		$this->assertSame( "A new post.\n\nNot every change could be made. Ask for anything missing on its own and I will tell you why.", $response->data['content'] );
	}

	// ── A failure after part of the turn ──────────────────────────────────────

	/** @return array<string, array{0: ProviderException}> */
	public static function provider_failures(): array {
		return [
			'timeout'                  => [ new ProviderException( 'Timed out', 'claude' ) ],
			'forbidden'                => [ new ProviderException( 'Forbidden', 'claude', 403 ) ],
			'429 with another code'    => [ new ProviderException( 'Slow down', 'claude', 429, [], null, 'throttled' ) ],
			'service unavailable, 503' => [ new ProviderException( 'Unavailable', 'claude', 503 ) ],
		];
	}

	/**
	 * A change that was saved is never thrown away with the question: that would invite a paid repeat.
	 *
	 * @since NEXT_VERSION
	 * @dataProvider provider_failures
	 */
	public function test_a_failure_after_a_saved_change_finishes_with_what_was_done( ProviderException $failure ): void {
		$this->stub_saved_post( 'Launch' );
		$this->tool_executor->expects( $this->once() )->method( 'execute' )->willReturn( [ 'post_id' => 7, 'applied' => [ 'meta_title' ] ] );
		$saved  = [];
		$store = $this->recording_store( $saved );
		$store->expects( $this->never() )->method( 'delete_message' );
		// The last entry would be returned by a further call, which must not be made.
		$provider = $this->provider( [ $this->tool_call( 'generate_seo_meta', [ 'post_id' => 7 ], 3 ), $failure, $this->text( 'Never sent' ) ] );

		$response = $this->send( $this->controller( $store, $provider ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ 'on_done', $response->data, 'interrupted' ], end( $this->observer->events ) );
		$this->assertStringContainsString( 'I saved the SEO details for “Launch”, but the AI service stopped', $response->data['content'] );
		$this->assertSame( $response->data['content'], $saved[1][2] );
		$this->assertSame( [ [ 'action' => 'seo_applied', 'post_id' => 7 ] ], $saved[1][5]['post_actions'] );
		$this->assertSame( [ 'generate_seo_meta' ], array_column( $saved[1][5]['steps'], 'tool' ) );
		$this->assertSame( 'seo_applied', $response->data['post_actions'][0]['action'] );
		$this->assertSame( 3, $saved[1][6]['credits_charged'] );
	}

	/** Nothing on the site to protect, so the error and Retry stay as they are. */
	public function test_a_failure_after_only_a_read_still_reports_the_error(): void {
		$this->tool_executor->method( 'execute' )->willReturn( [ 'name' => 'Site' ] );
		$store = $this->store();
		$store->expects( $this->once() )->method( 'delete_message' )->with( 10, 1 );
		$provider = $this->provider( [ $this->tool_call( 'get_site_info' ), new ProviderException( 'Unavailable', 'claude', 503 ) ] );

		$response = $this->send( $this->controller( $store, $provider ) );

		$this->assertSame( 503, $response->get_status() );
		$this->assertSame( 'on_error', end( $this->observer->events )[0] );
	}

	/** Stubs what reading a saved post's title and editor link needs. */
	private function stub_saved_post( string $title ): void {
		$post              = new \WP_Post();
		$post->post_type   = 'post';
		$post->post_status = 'publish';
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'wp_strip_all_tags' )->returnArg();
		Functions\when( 'get_the_title' )->justReturn( $title );
		Functions\when( 'get_edit_post_link' )->justReturn( 'https://example.test/edit' );
		Functions\when( 'wp_get_list_item_separator' )->justReturn( ', ' );
	}
}
