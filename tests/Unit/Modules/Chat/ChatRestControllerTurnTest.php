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
		Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
		Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_option' )->justReturn( 'claude' );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'get_transient' )->alias(
			static fn( $key ) => str_starts_with( (string) $key, 'plume_credit_limit_' ) ? 100 : false
		);
		Functions\when( 'set_transient' )->justReturn( true );
		$this->tool_registry = $this->createMock( ToolRegistry::class );
		$this->tool_registry->method( 'get_for_provider' )->willReturn( [] );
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

	public function test_a_direct_reply_opens_then_finishes_with_the_response_body(): void {
		$tool_call = $this->tool_call( 'chat_response', [ 'message' => 'Hi there' ] );
		$response  = $this->send( $this->controller( $this->store(), $this->provider( [ $tool_call ] ) ) );

		$this->assertSame( 200, $response->get_status() );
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
				$this->tool_call( 'chat_response', [ 'message' => 'Done' ] ),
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
				$this->tool_call( 'chat_response', [ 'message' => 'Sorry' ] ),
			]
		);

		$this->send( $this->controller( $this->store(), $provider ) );

		$this->assertSame( [ 'on_step_end', 1, 'get_post_content', false ], $this->observer->events[2] );
	}

	public function test_chat_response_is_never_a_step(): void {
		$this->send( $this->controller( $this->store(), $this->provider( [ $this->tool_call( 'chat_response', [ 'message' => 'Hi' ] ) ] ) ) );

		$this->assertNotContains( 'on_step_start', $this->observer->names() );
		$this->assertNotContains( 'on_step_end', $this->observer->names() );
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
			[ 'post_actions' => [ [ 'action' => 'seo_applied', 'post_id' => 7 ] ] ],
			$saved[1][5]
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
		$this->tool_registry->method( 'get_for_provider' )->willReturn( $tools );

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
		$voice = $this->createMock( VoiceInjector::class );
		$voice->method( 'build_system_prompt' )->willReturnCallback(
			static function ( string $instruction ) use ( &$instructions ): string {
				$instructions[] = $instruction;
				return $instruction;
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

		$out = $this->send_recorded(
			'editor_block',
			[ $this->text( '[plume-rewrite]Shorter.[/plume-rewrite]' ) ],
			[ [ 'name' => 'plan_update' ] ]
		);

		$this->assertCount( 1, $out['requests'], 'One provider call, no tool loop.' );
		$req = $out['requests'][0];
		$this->assertSame( [], $req->tools );
		$this->assertFalse( $req->force_tool_use );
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
	public function test_every_other_surface_keeps_its_tools_and_tool_rule( string $surface ): void {
		Functions\when( 'get_post' )->justReturn( false );

		$out = $this->send_recorded(
			$surface,
			[ $this->tool_call( 'chat_response', [ 'message' => 'Hi' ] ) ],
			[ [ 'name' => 'chat_response' ] ]
		);

		$req = $out['requests'][0];
		$this->assertNotSame( [], $req->tools );
		$this->assertTrue( $req->force_tool_use );
		$this->assertStringContainsString( 'Tool rule:', $req->system );
		$this->assertStringContainsString( 'plan_update', $req->system );
		$this->assertStringNotContainsString( 'text editor', $req->system );
	}
}
