<?php

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Chat;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Plume\DB\ConversationStore;
use Plume\Modules\Chat\ChatRestController;
use Plume\Modules\Chat\NullTurnObserver;
use Plume\Modules\Chat\SseTurnObserver;
use Plume\Modules\Chat\TurnObserver;
use Plume\Providers\CompletionRequest;
use Plume\Providers\CompletionResponse;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderFactory;
use Plume\Providers\ProviderInterface;
use Plume\Providers\StreamControl;
use Plume\Providers\StreamEvent;
use Plume\Rest\SseEmitter;
use Plume\Telemetry\Telemetry;
use Plume\Tests\Helpers\RecordingTurnObserver;
use Plume\Tests\Helpers\WpdbStubFactory;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolRegistry;
use Plume\Voice\VoiceInjector;
use Plume\Tests\Helpers\WorkerAnswers;
use PHPUnit\Framework\TestCase;

/**
 * The streamed turn: negotiation, parity with the JSON path, Stop outcomes and
 * a dropped connection (spec §3, §6, §11 Q2).
 */
class ChatRestControllerStreamTest extends TestCase {

	private ToolRegistry $tool_registry;
	private ToolExecutor $tool_executor;
	private TurnObserver $observer;
	/** @var array<int, array> add_message() calls. */
	private array $saved = [];
	/** @var string[] Tools the executor ran. */
	private array $executed = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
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
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'wp_json_encode' )->alias( static fn( $data, $flags = 0 ) => json_encode( $data, $flags ) );
		$this->tool_registry = $this->createMock( ToolRegistry::class );
		$this->tool_registry->method( 'get_available' )->willReturn( [ [ 'name' => 'get_post_content' ] ] );
		$this->tool_executor = $this->createMock( ToolExecutor::class );
		$this->observer      = new RecordingTurnObserver();
		$this->observer->stream = true;
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb = WpdbStubFactory::create(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		Telemetry::reset();
		ignore_user_abort( false );
		Monkey\tearDown();
		parent::tearDown();
	}

	private function controller( ProviderInterface $provider, ?ConversationStore $store = null ): ChatRestController {
		$factory = $this->createMock( ProviderFactory::class );
		$factory->method( 'resolve_text_slug' )->willReturnArgument( 0 );
		$factory->method( 'make' )->willReturn( $provider );
		$voice = $this->createMock( VoiceInjector::class );
		$voice->method( 'build_system_prompt' )->willReturn( '' );
		$this->tool_executor->method( 'execute' )->willReturnCallback(
			function ( string $name, array $input = [] ) {
				$this->executed[] = $name;
				if ( 'plan_page' === $name ) {
					return empty( $input['sections'] )
						? [ 'status' => 'page_rules', 'rules' => 'The rules.' ]
						: [ 'status' => 'page_ready', 'id' => str_repeat( 'a', 24 ), 'title' => 'Contact us', 'sections' => 1 ];
				}
				if ( in_array( $name, [ 'plan_post', 'plan_update' ], true ) ) {
					return [
						'status'    => 'pending_approval',
						'id'        => 'plan-1',
						'plan_type' => 'plan_post' === $name ? 'new' : 'update',
					];
				}
				if ( 'generate_seo_meta' === $name ) {
					return [ 'post_id' => 7, 'applied' => [ 'meta_title' ] ];
				}
				return [ 'ok' => true ];
			}
		);

		return new class( $this->tool_registry, $this->tool_executor, $store ?? $this->store(), $factory, $voice, $this->observer ) extends ChatRestController {
			public function __construct(
				ToolRegistry $tr,
				ToolExecutor $te,
				private ConversationStore $s,
				private ProviderFactory $f,
				private VoiceInjector $v,
				private TurnObserver $o,
			) {
				parent::__construct( $tr, $te );
			}
			protected function make_store(): ConversationStore {
				return $this->s;
			}
			protected function make_provider_factory(): ProviderFactory {
				return $this->f;
			}
			protected function current_tier(): string {
				return 'free';
			}
			protected function make_voice_injector(): VoiceInjector {
				return $this->v;
			}
			protected function make_turn_observer( \WP_REST_Request $request ): TurnObserver {
				return $this->o;
			}
		};
	}

	private function store(): ConversationStore {
		$store = $this->createMock( ConversationStore::class );
		$store->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
		$store->method( 'get_messages' )->willReturn( [] );
		$store->method( 'add_message' )->willReturnCallback(
			function ( ...$args ) {
				$this->saved[] = $args;
				return count( $this->saved );
			}
		);
		$store->expects( $this->never() )->method( 'delete_message' );
		return $store;
	}

	private function response( string $name = '', array $args = [], int $credits = 2, string $content = '' ): CompletionResponse {
		$call = '' === $name ? null : [ 'id' => 'tc_' . $name, 'name' => $name, 'arguments' => $args ];
		return new CompletionResponse(
			content:           $content,
			model:             'claude-sonnet',
			prompt_tokens:     3,
			completion_tokens: 4,
			credits_charged:   $credits,
			raw:               [ 'content' => [] ],
			tool_call:         $call,
		);
	}

	/** Stream events of a tool call whose JSON arguments arrive in small pieces. */
	private function tool_events( string $name, array $args ): array {
		$events = [ StreamEvent::tool_start( 0, 'tc_' . $name, $name ) ];
		foreach ( str_split( (string) json_encode( $args ), 4 ) as $piece ) {
			$events[] = StreamEvent::tool_args_delta( 0, $piece );
		}
		return $events;
	}

	/** Stream events of a plain reply that arrives in small pieces. */
	private function text_events( string $text ): array {
		return array_map( static fn( string $piece ) => StreamEvent::text_delta( $piece ), mb_str_split( $text, 4 ) );
	}

	/**
	 * A streaming provider: each script entry is [ events, response ]. When the control
	 * asks to stop after an event, the response comes back partial, as the providers do.
	 *
	 * @param array<int, array{0: StreamEvent[], 1: CompletionResponse|\Throwable}> $script A Throwable is thrown after its events.
	 */
	private function streaming_provider( array $script, bool $streams = true ): ProviderInterface {
		$provider = $this->createMock( ProviderInterface::class );
		$provider->method( 'is_available' )->willReturn( true );
		$provider->method( 'supports_tools' )->willReturn( true );
		$provider->method( 'supports_streaming' )->willReturn( $streams );
		$provider->method( 'complete' )->willReturnCallback(
			static function () use ( &$script ) {
				return array_shift( $script )[1];
			}
		);
		$provider->method( 'stream' )->willReturnCallback(
			static function ( CompletionRequest $req, callable $on_event, ?StreamControl $control ) use ( &$script ) {
				[ $events, $response ] = array_shift( $script );
				foreach ( $events as $event ) {
					$on_event( $event );
					$control?->tick();
					if ( null !== $control && $control->should_stop() ) {
						return $response->with_partial();
					}
				}
				if ( $response instanceof \Throwable ) {
					throw $response;
				}
				return $response;
			}
		);
		return $provider;
	}

	private function send( ChatRestController $controller, string $accept = '' ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST' );
		$request->set_url_params( [ 'id' => '10' ] );
		$request->set_body_params( [ 'content' => 'Hi', 'provider' => 'claude', 'model' => '' ] );
		if ( '' !== $accept ) {
			$request->set_header( 'Accept', $accept );
		}
		return $controller->send_message( $request );
	}

	// ── Negotiation ───────────────────────────────────────────────────────────

	private function request( string $accept = '', string $surface = 'admin_chat' ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'POST' );
		$request->set_body_params( [ 'surface' => $surface ] );
		if ( '' !== $accept ) {
			$request->set_header( 'Accept', $accept );
		}
		return $request;
	}

	public function test_only_an_explicit_event_stream_accept_streams(): void {
		$this->assertFalse( ChatRestController::wants_event_stream( $this->request() ) );
		$this->assertFalse( ChatRestController::wants_event_stream( $this->request( 'application/json, */*;q=0.1' ) ) );
		$this->assertTrue( ChatRestController::wants_event_stream( $this->request( 'text/event-stream' ) ) );
	}

	public function test_ask_plume_stays_on_the_json_path(): void {
		$this->assertFalse( ChatRestController::wants_event_stream( $this->request( 'text/event-stream', 'editor_block' ) ) );
	}

	public function test_the_filter_kill_switch_ignores_the_accept_header(): void {
		Filters\expectApplied( 'plume_streaming_enabled' )->andReturn( false );
		$this->assertFalse( ChatRestController::wants_event_stream( $this->request( 'text/event-stream' ) ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_constant_kill_switch_ignores_the_accept_header(): void {
		define( 'PLUME_DISABLE_STREAMING', true );
		$this->assertFalse( ChatRestController::wants_event_stream( $this->request( 'text/event-stream' ) ) );
	}

	public function test_the_observer_is_chosen_by_the_accept_header(): void {
		Functions\when( 'wp_generate_uuid4' )->justReturn( '0b7e3c1a-1111-4222-8333-944455556666' );
		$controller = new ChatRestController( $this->tool_registry, $this->tool_executor );
		$method     = new \ReflectionMethod( $controller, 'make_turn_observer' );

		$this->assertInstanceOf( NullTurnObserver::class, $method->invoke( $controller, $this->request() ) );
		$sse = $method->invoke( $controller, $this->request( 'text/event-stream' ) );
		$this->assertInstanceOf( SseTurnObserver::class, $sse );
		$this->assertSame( '0b7e3c1a-1111-4222-8333-944455556666', $sse->run_id() );
	}

	public function test_rejections_before_the_run_stay_json_with_the_accept_header(): void {
		$denied = $this->createMock( ConversationStore::class );
		$denied->method( 'get_conversation' )->willReturn( [ 'user_id' => 999 ] );
		$this->assertSame( 403, $this->send( $this->controller( $this->streaming_provider( [] ), $denied ), 'text/event-stream' )->get_status() );

		$offline = $this->createMock( ProviderInterface::class );
		$offline->method( 'is_available' )->willReturn( false );
		$request = new \WP_REST_Request( 'POST' );
		$request->set_url_params( [ 'id' => '10' ] );
		$request->set_body_params( [ 'content' => 'Hi', 'provider' => 'ollama', 'model' => '' ] );
		$request->set_header( 'Accept', 'text/event-stream' );
		$this->assertSame( 422, $this->controller( $offline )->send_message( $request )->get_status() );

		$this->assertSame( [], $this->observer->events, 'run.open never fires for a rejected request.' );
	}

	// ── Parity and live events ────────────────────────────────────────────────

	public function test_a_streamed_turn_returns_the_same_body_as_the_json_path(): void {
		$script = fn() => [
			[ $this->tool_events( 'get_post_content', [ 'post_id' => 4 ] ), $this->response( 'get_post_content', [ 'post_id' => 4 ], 2 ) ],
			[ $this->text_events( 'Here you go.' ), $this->response( '', [], 3, 'Here you go.' ) ],
		];

		$streamed = $this->send( $this->controller( $this->streaming_provider( $script() ) ) )->data;

		$this->observer = new RecordingTurnObserver();
		$this->executed = [];
		$this->saved    = [];
		$json           = $this->send( $this->controller( $this->streaming_provider( $script(), false ) ) )->data;

		$this->assertSame( $json, $streamed );
		$this->assertSame( 'Here you go.', $streamed['content'] );
		$this->assertSame( 5, $streamed['credits'] );
	}

	public function test_live_events_reach_the_observer(): void {
		$this->send(
			$this->controller(
				$this->streaming_provider(
					[
						[ $this->tool_events( 'get_post_content', [ 'post_id' => 4 ] ), $this->response( 'get_post_content', [ 'post_id' => 4 ] ) ],
						[ $this->text_events( 'Café 😀 ok' ), $this->response( '', [], 2, 'Café 😀 ok' ) ],
					]
				)
			)
		);

		$names = $this->observer->names();
		$this->assertSame( [ 'on_tool_announced', 1, 'get_post_content' ], $this->observer->events[1] );
		$this->assertContains( 'on_tick', $names );
		$this->assertCount( 1, array_keys( $names, 'on_tool_announced', true ), 'The reply is not a tool call.' );
		$deltas = array_column( array_filter( $this->observer->events, static fn( $e ) => 'on_text_delta' === $e[0] ), 1 );
		$this->assertSame( 'Café 😀 ok', implode( '', $deltas ) );
		$this->assertSame( 'on_done', end( $names ) );
	}

	public function test_every_live_step_of_a_new_page_ends(): void {
		$first  = [ 'title' => 'Contact us' ];
		$second = $first + [ 'sections' => [ [ 'type' => 'text' ] ] ];
		$this->send(
			$this->controller(
				$this->streaming_provider(
					[
						[ $this->tool_events( 'plan_page', $first ), $this->response( 'plan_page', $first ) ],
						[ $this->tool_events( 'plan_page', $second ), $this->response( 'plan_page', $second ) ],
					]
				)
			)
		);

		$of = fn( string $event ) => array_values( array_map( static fn( $e ) => [ $e[1], $e[2] ], array_filter( $this->observer->events, static fn( $e ) => $event === $e[0] ) ) );
		$this->assertSame( [ [ 1, 'plan_page' ], [ 2, 'plan_page' ] ], $of( 'on_tool_announced' ) );
		$this->assertSame( [ [ 1, 'plan_page' ], [ 2, 'plan_page' ] ], $of( 'on_step_end' ) );
	}

	public function test_a_tool_whose_name_has_not_arrived_is_announced_only_when_it_runs(): void {
		$events = $this->tool_events( 'get_post_content', [ 'post_id' => 4 ] );
		// Some providers send the name later than the start of the call.
		$events[0] = StreamEvent::tool_start( 0, 'tc_get_post_content', '' );
		$this->send(
			$this->controller(
				$this->streaming_provider(
					[
						[ $events, $this->response( 'get_post_content', [ 'post_id' => 4 ] ) ],
						[ [], $this->response( '', [], 2, 'Done' ) ],
					]
				)
			)
		);

		$this->assertNotContains( 'on_tool_announced', $this->observer->names() );
		$this->assertContains( [ 'on_step_start', 1, 'get_post_content' ], $this->observer->events );
	}

	public function test_a_plan_update_body_is_never_shown_as_reply_text(): void {
		$this->send(
			$this->controller(
				$this->streaming_provider(
					[
						[ $this->tool_events( 'plan_update', [ 'analysis' => 'Tighter.', 'post_id' => 4, 'changes' => 'x', 'content' => 'one two three four' ] ), $this->response( 'plan_update', [ 'analysis' => 'Tighter.', 'post_id' => 4, 'changes' => 'x', 'content' => 'one two three four' ] ) ],
					]
				)
			)
		);
		$deltas = implode( '', array_column( array_filter( $this->observer->events, static fn( $e ) => 'on_text_delta' === $e[0] ), 1 ) );
		$this->assertSame( 'Tighter.', $deltas, 'Only the analysis streams as the reply, never the post body.' );
		$this->assertNotContains( 'on_step_progress', $this->observer->names() );
	}

	/** A streamed turn that fails after a saved change ends as a normal reply, so no Retry is offered. */
	public function test_a_failure_after_a_saved_change_clears_the_live_text_and_finishes(): void {
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'get_post' )->justReturn( null );
		Functions\when( 'get_the_title' )->justReturn( 'Launch' );
		Functions\when( 'wp_strip_all_tags' )->returnArg();
		Functions\when( 'wp_get_list_item_separator' )->justReturn( ', ' );

		$response = $this->send(
			$this->controller(
				$this->streaming_provider(
					[
						[ $this->tool_events( 'generate_seo_meta', [ 'post_id' => 7 ] ), $this->response( 'generate_seo_meta', [ 'post_id' => 7 ] ) ],
						[ $this->text_events( 'Half a reply' ), new ProviderException( 'Stream broke', 'claude', 502 ) ],
					]
				)
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$names = $this->observer->names();
		$this->assertNotContains( 'on_error', $names );
		$this->assertSame( 'on_done', end( $names ) );
		$last_delta = max( array_keys( $names, 'on_text_delta', true ) );
		$this->assertContains( 'on_text_reset', array_slice( $names, $last_delta ), 'The live text is cleared before done.' );
		$this->assertStringContainsString( 'the AI service stopped', $response->data['content'] );
		$this->assertStringNotContainsString( 'Half', $response->data['content'] );
	}

	// ── Words around tool calls ───────────────────────────────────────────────

	/** Words streamed beside a non-display tool are reset when the loop moves to the next call. */
	public function test_words_beside_a_read_tool_are_reset_and_the_loop_continues(): void {
		$events = array_merge( $this->text_events( 'Let me look.' ), $this->tool_events( 'get_post_content', [ 'post_id' => 4 ] ) );

		$response = $this->send(
			$this->controller(
				$this->streaming_provider(
					[
						[ $events, $this->response( 'get_post_content', [ 'post_id' => 4 ], 2, 'Let me look.' ) ],
						[ $this->text_events( 'It is fine.' ), $this->response( '', [], 2, 'It is fine.' ) ],
					]
				)
			)
		);

		$this->assertSame( 'It is fine.', $response->data['content'] );
		$this->assertSame( [ 'get_post_content' ], $this->executed );
		$this->assertCount( 1, array_keys( $this->observer->names(), 'on_text_reset', true ) );
	}

	/** Words streamed before a plan tool call are reset so only the analysis text is emitted. */
	public function test_words_before_a_plan_are_reset_before_its_analysis(): void {
		$args   = [ 'analysis' => 'A new post about tea.', 'title' => 'Tea', 'content' => 'Body.' ];
		$events = array_merge( $this->text_events( 'Sure, one moment.' ), $this->tool_events( 'plan_post', $args ) );
		Functions\when( 'get_userdata' )->justReturn( false );

		$response = $this->send( $this->controller( $this->streaming_provider( [ [ $events, $this->response( 'plan_post', $args, 2, 'Sure, one moment.' ) ] ] ) ) );

		$names  = $this->observer->names();
		$resets = array_keys( $names, 'on_text_reset', true );
		$this->assertCount( 1, $resets );

		$after = array_slice( $this->observer->events, $resets[0] + 1 );
		$shown = implode( '', array_column( array_filter( $after, static fn( $e ) => 'on_text_delta' === $e[0] ), 1 ) );
		$this->assertSame( 'A new post about tea.', $shown, 'Every analysis delta comes after the reset.' );
		$this->assertSame( 'A new post about tea.', $response->data['content'] );
		$this->assertSame( 'A new post about tea.', $this->saved[1][2] );
	}

	/** Stopping mid-analysis preserves only the partial analysis text with no preceding words. */
	public function test_stop_during_an_analysis_keeps_the_partial_analysis_alone(): void {
		$args   = [ 'analysis' => 'A new post about tea and its many kinds.', 'title' => 'Tea', 'content' => 'Body.' ];
		$before = $this->text_events( 'Sure.' );
		$events = array_merge( $before, $this->tool_events( 'plan_post', $args ) );
		// One poll per event: stop part way through the analysis.
		$stop           = new StopAfterPolls( count( $before ) + 8 );
		$this->observer = $stop;

		$response = $this->send( $this->controller( $this->streaming_provider( [ [ $events, $this->response( 'plan_post', $args, 1, 'Sure.' ) ] ] ) ) );

		$this->assertNotSame( '', $response->data['content'] );
		$this->assertStringStartsWith( $response->data['content'], $args['analysis'] );
		$this->assertNotSame( $args['analysis'], $response->data['content'], 'The stream was cut off.' );
		$this->assertSame( [], $this->executed );
		$this->assertSame( 'stopped', end( $stop->events )[2] );
	}

	// ── Stop (spec §6) ────────────────────────────────────────────────────────

	public function test_stop_during_reply_text_keeps_the_text_sent_so_far(): void {
		$events = $this->text_events( 'Hello world, this is long' );
		$stop   = new StopAfterPolls( 6 );
		$this->observer = $stop;

		$response = $this->send(
			$this->controller(
				$this->streaming_provider( [ [ $events, $this->response( '', [], 1, 'Hello world, this is long' ) ] ] )
			)
		);

		$sent = implode( '', array_column( array_filter( $stop->events, static fn( $e ) => 'on_text_delta' === $e[0] ), 1 ) );
		$this->assertNotSame( '', $sent );
		$this->assertStringStartsWith( $sent, 'Hello world, this is long' );
		$this->assertNotSame( 'Hello world, this is long', $sent, 'The stream was cut off.' );
		$this->assertSame( $sent, $response->data['content'] );
		$this->assertSame( 'stopped', end( $stop->events )[2] );
		$this->assertSame( 1, $response->data['credits'], 'The partial call\'s credits are reported.' );
		$this->assertSame( 'user', $this->saved[0][1], 'The user message is kept.' );
		$this->assertSame( $sent, $this->saved[1][2] );
	}

	public function test_stop_during_a_tool_step_stores_the_stopped_message(): void {
		$this->observer = new StopAfterPolls( 1, false );
		$provider       = $this->streaming_provider(
			[
				[ [], $this->response( 'get_post_content', [ 'post_id' => 4 ], 2 ) ],
				[ [], $this->response( '', [], 9, 'never' ) ],
			]
		);

		$response = $this->send( $this->controller( $provider ) );

		$this->assertSame( 'Stopped before replying.', $response->data['content'] );
		$this->assertSame( [ 'get_post_content' ], $this->executed );
		$this->assertSame( 2, $response->data['credits'], 'The second call never ran.' );
		$this->assertSame( 'stopped', end( $this->observer->events )[2] );
	}

	public function test_a_plan_update_with_its_body_ends_the_turn_with_its_analysis(): void {
		$provider = $this->streaming_provider(
			[
				[ [], $this->response( 'plan_update', [ 'post_id' => 4, 'analysis' => 'Tighten the intro.', 'changes' => 'Shorter intro.', 'content' => 'New body.' ] ) ],
				[ [], $this->response( '', [], 2, 'never' ) ],
			]
		);

		$response = $this->send( $this->controller( $provider ) );

		$this->assertSame( 'Tighten the intro.', $response->data['content'] );
		$this->assertSame( 'plan-1', $response->data['pending_plan']['id'] );
		$this->assertSame( [ 'plan_update' ], $this->executed );
	}

	public function test_a_plan_from_a_finished_iteration_ends_the_turn_before_any_stop_poll(): void {
		// Stop is already requested, but a plan ends the loop in its own iteration,
		// so no later iteration (and no poll) can discard it.
		$this->observer = new StopAfterPolls( 1, false );
		Functions\when( 'get_userdata' )->justReturn( false );
		$provider = $this->streaming_provider(
			[
				[ [], $this->response( 'plan_post', [ 'analysis' => 'A new post.', 'title' => 'T', 'content' => 'C' ] ) ],
				[ [], $this->response( '', [], 2, 'never' ) ],
			]
		);

		$response = $this->send( $this->controller( $provider ) );

		$this->assertSame( 'plan-1', $response->data['pending_plan']['id'] );
		$this->assertSame( 'A new post.', $response->data['content'] );
		$this->assertSame( 'complete', end( $this->observer->events )[2] );
	}

	public function test_a_partial_tool_call_is_never_executed(): void {
		$this->observer = new StopAfterPolls( 1 );
		$provider = $this->streaming_provider(
			[ [ $this->tool_events( 'get_post_content', [ 'post_id' => 4 ] ), $this->response( 'get_post_content', [ 'post_id' => 4 ] ) ] ]
		);

		$response = $this->send( $this->controller( $provider ) );

		$this->assertSame( [], $this->executed );
		$this->assertSame( 'Stopped before replying.', $response->data['content'] );
	}

	// ── Headers already sent ──────────────────────────────────────────────────

	public function test_a_response_that_cannot_stream_is_answered_in_json(): void {
		$writes   = 0;
		$finished = 0;
		$emitter  = new SseEmitter(
			write: static function () use ( &$writes ): void {
				++$writes;
			},
			flush: static function (): void {},
			send_header: static function (): void {},
			finish: static function () use ( &$finished ): void {
				++$finished;
			},
			clock: static fn(): float => 0.0,
			clear_buffers: static function (): void {},
			headers_sent: static fn(): bool => true,
		);
		$this->observer = new SseTurnObserver( $emitter, '0b7e3c1a-1111-4222-8333-944455556666' );

		$provider = $this->streaming_provider(
			[
				[ $this->text_events( 'Still here.' ), $this->response( '', [], 3, 'Still here.' ) ],
			]
		);

		$response = $this->send( $this->controller( $provider ) );

		$this->assertSame( 'Still here.', $response->data['content'] );
		$this->assertSame( 3, $response->data['credits'] );
		$this->assertSame( 0, $writes, 'No event frame is written.' );
		$this->assertSame( 0, $finished, 'The response is not ended early, so the JSON reply goes out.' );
		$this->assertSame( 'assistant', $this->saved[1][1], 'The reply is stored.' );
	}

	// ── Dropped connection (Q2) ───────────────────────────────────────────────

	public function test_a_dropped_connection_runs_to_completion_and_is_charged_in_full(): void {
		$writes  = 0;
		$emitter = new SseEmitter(
			write: static function () use ( &$writes ): void {
				if ( ++$writes > 1 ) {
					throw new \RuntimeException( 'Broken pipe' );
				}
			},
			flush: static function (): void {},
			send_header: static function (): void {},
			finish: static function (): void {},
			clock: static fn(): float => 0.0,
			clear_buffers: static function (): void {},
			headers_sent: static fn(): bool => false,
		);
		$stop_checks    = 0;
		$this->observer = new SseTurnObserver(
			$emitter,
			'0b7e3c1a-1111-4222-8333-944455556666',
			null,
			static function () use ( &$stop_checks ): bool {
				++$stop_checks;
				return false; // The stop route is never called.
			}
		);

		$response = $this->send(
			$this->controller(
				$this->streaming_provider(
					[
						[ $this->tool_events( 'get_post_content', [ 'post_id' => 4 ] ), $this->response( 'get_post_content', [ 'post_id' => 4 ], 2 ) ],
						[ $this->text_events( 'All done.' ), $this->response( '', [], 3, 'All done.' ) ],
					]
				)
			)
		);

		$this->assertGreaterThan( 1, $writes, 'Writes kept failing after the drop.' );
		$this->assertSame( 1, ignore_user_abort() );
		$this->assertSame( 'All done.', $response->data['content'] );
		$this->assertSame( 'assistant', $this->saved[1][1], 'The reply is stored.' );
		$this->assertSame( 5, $response->data['credits'], 'The full credits are reported.' );
		$this->assertGreaterThan( 0, $stop_checks );
		$this->assertFalse( $this->observer->should_stop() );
	}
}

/**
 * A streaming recording observer whose Stop flag turns on at the given should_stop() poll.
 */
final class StopAfterPolls implements TurnObserver {

	/** @var array<int, array<int, mixed>> */
	public array $events = [];
	private int $polls   = 0;
	private RecordingTurnObserver $inner;

	public function __construct( private int $stop_at, private bool $stream = true ) {
		$this->inner         = new RecordingTurnObserver();
		$this->inner->stream = $stream;
		$this->inner->events = &$this->events;
	}

	public function should_stop(): bool {
		return ++$this->polls >= $this->stop_at;
	}

	public function wants_stream(): bool {
		return $this->stream;
	}

	public function on_run_open( \Plume\Modules\Chat\TurnContext $context ): void {
		$this->inner->on_run_open( $context );
	}

	public function on_tool_announced( int $step, string $tool ): void {
		$this->inner->on_tool_announced( $step, $tool );
	}

	public function on_step_start( int $step, string $tool ): void {
		$this->inner->on_step_start( $step, $tool );
	}

	public function on_step_progress( int $step, string $tool, int $words ): void {
		$this->inner->on_step_progress( $step, $tool, $words );
	}

	public function on_step_end( int $step, string $tool, bool $ok, string $label ): void {
		$this->inner->on_step_end( $step, $tool, $ok, $label );
	}

	public function on_text_delta( string $delta ): void {
		$this->inner->on_text_delta( $delta );
	}

	public function on_text_reset(): void {
		$this->inner->on_text_reset();
	}

	public function on_tick(): void {
		$this->inner->on_tick();
	}

	public function on_done( array $payload, string $turn_status ): void {
		$this->inner->on_done( $payload, $turn_status );
	}

	public function on_error( string $code, string $message, int $http_status, ?int $retry_after ): void {
		$this->inner->on_error( $code, $message, $http_status, $retry_after );
	}
}
