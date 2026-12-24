<?php

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Chat;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Content\PostDrafting;
use Plume\DB\ConversationStore;
use Plume\Modules\Chat\ChatRestController;
use Plume\Modules\Chat\TurnObserver;
use Plume\Providers\ClaudeProvider;
use Plume\Providers\CompletionRequest;
use Plume\Providers\CompletionResponse;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderFactory;
use Plume\Providers\ProviderInterface;
use Plume\Providers\StreamEvent;
use Plume\Telemetry\Telemetry;
use Plume\Tests\Helpers\RecordingTurnObserver;
use Plume\Tests\Helpers\WorkerAnswers;
use Plume\Tests\Helpers\WpdbStubFactory;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolRegistry;
use Plume\Voice\VoiceInjector;
use PHPUnit\Framework\TestCase;

/**
 * The "Write a post" starter: one paid call, a plan that waits, and nothing when refused.
 */
class ChatRestControllerStarterTest extends TestCase {

	private const ANSWER = "# Frost in the garden\n\nCover the beds before the first cold night.";

	private RecordingTurnObserver $observer;
	/** @var array<int, array> add_message() calls. */
	private array $saved = [];
	/** @var int[] delete_message() message ids. */
	private array $deleted = [];
	/** @var CompletionRequest[] */
	private array $requests = [];
	/** @var array<string, mixed> Transients set. */
	private array $transients = [];
	private string $brief     = 'Write a post about frost';
	/** @var ProviderInterface|null What the factory names as the provider connected in WordPress. */
	private ?ProviderInterface $connected = null;
	/** @var int Times the factory was asked for it. */
	private int $asked_connected = 0;
	private int $owner           = 1;
	private string $starter      = 'write_post';
	/** @var string Claude model saved for chat, on a site whose Claude is connected in WordPress. */
	private string $claude_model = '';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( '_n' )->alias( static fn( $one, $many, $n ) => 1 === $n ? $one : $many );
		foreach ( [ 'sanitize_text_field', 'sanitize_textarea_field', 'sanitize_key', 'wp_kses_post' ] as $name ) {
			Functions\when( $name )->returnArg();
		}
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		// The permission list says "always" for everything: a starter draft must still wait.
		Functions\when( 'get_option' )->alias(
			static function ( $key, $fallback = false ) {
				if ( 'plume_site_token' === $key ) {
					return 'site-token';
				}
				if ( 'plume_tool_permissions' === $key ) {
					return [ 'create_post' => 'allow', 'publish' => 'allow' ];
				}
				return 'plume_default_provider' === $key ? 'claude' : $fallback;
			}
		);
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'get_bloginfo' )->justReturn( 'Test Site' );
		Functions\when( 'get_locale' )->justReturn( 'en_GB' );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'update_option' )->justReturn( true );
		Functions\when( 'set_transient' )->alias(
			function ( $key, $value ) {
				$this->transients[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'get_post_type_object' )->justReturn( (object) [ 'cap' => (object) [ 'create_posts' => 'edit_posts', 'publish_posts' => 'publish_posts' ] ] );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'wp_generate_uuid4' )->justReturn( 'abcdef12-0000-4000-8000-000000000000' );
		Functions\when( 'wp_json_encode' )->alias( static fn( $data ) => json_encode( $data ) );
		Functions\when( 'is_wp_error' )->alias( static fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'wp_remote_get' )->justReturn( new \WP_Error( 'http_request_failed', 'unreachable' ) );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\expect( 'wp_insert_post' )->never();
		$this->observer = new RecordingTurnObserver();
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb = WpdbStubFactory::create(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		Telemetry::reset();
		ignore_user_abort( false );
		Monkey\tearDown();
		parent::tearDown();
	}

	private function registry( bool $available = true, array $types = [ 'post', 'page' ] ): ToolRegistry {
		$registry = $this->createMock( ToolRegistry::class );
		$registry->method( 'is_available' )->willReturn( $available );
		$registry->method( 'allowed_post_types' )->willReturn( $types );
		return $registry;
	}

	private function store(): ConversationStore {
		$store = $this->createMock( ConversationStore::class );
		$store->method( 'get_conversation' )->willReturn( [ 'user_id' => $this->owner ] );
		$store->method( 'get_messages' )->willReturnCallback(
			fn() => [
				[ 'role' => 'user', 'content' => 'An earlier question' ],
				[ 'role' => 'assistant', 'content' => 'An earlier answer' ],
				[ 'role' => 'user', 'content' => $this->brief ],
			]
		);
		$store->method( 'add_message' )->willReturnCallback(
			function ( ...$args ) {
				$this->saved[] = $args;
				return count( $this->saved );
			}
		);
		$store->method( 'delete_message' )->willReturnCallback(
			function ( $conv_id, $message_id ) {
				$this->deleted[] = $message_id;
				return true;
			}
		);
		return $store;
	}

	/**
	 * @param CompletionResponse|\Throwable $answer What the one call gives.
	 */
	private function provider( $answer, bool $streams = false ): ProviderInterface {
		$provider = $this->createMock( ProviderInterface::class );
		$provider->method( 'is_available' )->willReturn( true );
		$provider->method( 'supports_tools' )->willReturn( true );
		$provider->method( 'supports_streaming' )->willReturn( $streams );
		$provider->method( 'get_default_model' )->willReturn( 'default-model' );
		$provider->method( 'get_slug' )->willReturn( ProviderFactory::AI_CLIENT_SLUG );
		$run = function ( CompletionRequest $request ) use ( $answer ) {
			$this->requests[] = $request;
			if ( $answer instanceof \Throwable ) {
				throw $answer;
			}
			return $answer;
		};
		$provider->method( 'complete' )->willReturnCallback( $run );
		$provider->method( 'stream' )->willReturnCallback(
			static function ( CompletionRequest $request, callable $on_event ) use ( $run ) {
				$response = $run( $request );
				foreach ( str_split( $response->content, 7 ) as $piece ) {
					$on_event( StreamEvent::text_delta( $piece ) );
				}
				return $response;
			}
		);
		return $provider;
	}

	private function response( string $text = self::ANSWER, int $credits = 0, bool $partial = false, array $raw = [] ): CompletionResponse {
		return new CompletionResponse( $text, 'answer-model', 10, 20, $raw, null, 0, 0, $credits, $partial );
	}

	private function send( ProviderInterface $provider, ?ToolRegistry $registry = null ): \WP_REST_Response {
		$registry ??= $this->registry();
		$factory    = $this->createMock( ProviderFactory::class );
		$factory->method( 'connected_text_provider' )->willReturnCallback(
			function () {
				++$this->asked_connected;
				return $this->connected;
			}
		);
		$factory->method( 'resolve_text_slug' )->willReturnArgument( 0 );
		if ( '' !== $this->claude_model ) {
			$factory->method( 'uses_connected_provider' )->willReturn( true );
			$factory->method( 'make_connected_provider' )->willReturn( $provider );
		}
		// With a connected provider, chat's own provider must play no part.
		$factory->expects( null === $this->connected || 'write_post' !== $this->starter ? $this->any() : $this->never() )->method( 'make' )->willReturn( $provider );
		$factory->expects( $this->never() )->method( 'make_default' );
		$voice = $this->createMock( VoiceInjector::class );
		$voice->method( 'build_system_prompt' )->willReturn( '' );

		$controller = new class( $registry, new ToolExecutor( $registry ), $this->store(), $factory, $voice, $this->observer ) extends ChatRestController {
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

		$request = new \WP_REST_Request( 'POST' );
		$request->set_url_params( [ 'id' => '10' ] );
		$request->set_body_params( [ 'content' => $this->brief, 'provider' => 'claude', 'model' => '' === $this->claude_model ? 'picked-model' : $this->claude_model, 'surface' => 'admin_chat', 'starter' => $this->starter ] );
		return $controller->send_message( $request );
	}

	public function test_a_draft_on_a_connected_account_is_written_by_the_chosen_model(): void {
		$this->claude_model = 'claude-haiku-5-5';

		$this->send( $this->provider( $this->response() ) );

		$this->assertSame( 'claude-haiku-5-5', $this->requests[0]->model );
	}

	public function test_a_draft_cut_off_at_the_output_limit_says_it_stops_early(): void {
		$response = $this->send( $this->provider( $this->response( self::ANSWER, 0, false, [ 'stop_reason' => 'max_tokens' ] ) ) );

		$this->assertSame( 'create', $response->data['pending_plan']['plan_type'], 'The paid draft is still offered for review.' );
		$this->assertStringContainsString( 'stops early', $response->data['content'] );
	}

	public function test_a_cut_off_answer_that_cannot_become_a_draft_is_still_shown(): void {
		$registry = $this->createMock( ToolRegistry::class );
		$registry->method( 'allowed_post_types' )->willReturn( [ 'post', 'page' ] );
		// Drafting is switched off between the call and the staging.
		$registry->method( 'is_available' )->willReturnCallback( fn() => [] === $this->requests );

		$response = $this->send( $this->provider( $this->response( self::ANSWER, 0, false, [ 'stop_reason' => 'max_tokens' ] ) ), $registry );

		$this->assertEmpty( $response->data['pending_plan'] ?? null );
		$this->assertStringContainsString( 'This reply reached the length limit', $response->data['content'] );
		$this->assertStringNotContainsString( 'create the post', $response->data['content'] );
	}

	public function test_one_call_on_the_chats_provider_stages_a_draft_that_waits(): void {
		$response = $this->send( $this->provider( $this->response() ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 1, $this->requests );
		$request = $this->requests[0];
		$this->assertSame( 'generator', $request->metadata['feature'] );
		$this->assertSame( 'admin_chat', $request->metadata['surface'] );
		$this->assertSame( 'default-model', $request->model );
		$this->assertSame( [], $request->tools );
		$this->assertSame( PostDrafting::MAX_OUTPUT_TOKENS, $request->max_tokens );
		$this->assertSame( [ [ 'role' => 'user', 'content' => PostDrafting::starter_prompt( $this->brief )['prompt'] ] ], $request->messages );

		$plan = $response->data['pending_plan'];
		$this->assertSame( 'create', $plan['plan_type'] );
		$this->assertSame( 'post', $plan['post_type'] );
		$this->assertSame( 'draft', $plan['post_status'] );
		$this->assertSame( 'pending_approval', $plan['status'] );
		$this->assertSame( 'Frost in the garden', $plan['title'] );
		$this->assertStringContainsString( 'Cover the beds', $plan['content'] );
		$this->assertSame( 'I have drafted “Frost in the garden”. Review it, then choose Create post to save it.', $response->data['content'] );
		$this->assertSame( [ 'plan_post' ], $response->data['tools_called'] );
		$this->assertSame( 'plan_post', $response->data['steps'][0]['tool'] );
		$this->assertContains( 'abcdef12', $this->transients, 'A reload finds the waiting plan.' );
		$this->assertSame( [ 'on_run_open', 'on_step_start', 'on_step_end', 'on_done' ], $this->observer->names() );
		$this->assertSame( [ 'on_step_start', 1, 'plan_post' ], $this->observer->events[1] );
	}

	public function test_a_streamed_draft_reports_words_shows_no_text_and_gives_the_same_body(): void {
		$plain = $this->send( $this->provider( $this->response() ) )->data;

		$this->observer         = new RecordingTurnObserver();
		$this->observer->stream = true;
		$this->saved            = [];
		$streamed               = $this->send( $this->provider( $this->response(), true ) )->data;

		$this->assertSame( $plain, $streamed );
		$this->assertNotContains( 'on_text_delta', $this->observer->names() );
		$progress = array_values( array_filter( $this->observer->events, static fn( array $e ) => 'on_step_progress' === $e[0] ) );
		$this->assertSame( count( preg_split( '/\s+/', self::ANSWER ) ), end( $progress )[3] );
	}

	public static function refusals(): array {
		return [
			'tool switched off' => [ false, [ 'post' ], true ],
			'posts not ticked'  => [ true, [ 'page' ], true ],
			'no create right'   => [ true, [ 'post' ], false ],
		];
	}

	/**
	 * @dataProvider refusals
	 */
	public function test_a_refused_draft_stores_and_spends_nothing( bool $available, array $types, bool $may_create ): void {
		Functions\when( 'current_user_can' )->justReturn( $may_create );

		$response = $this->send( $this->provider( $this->response() ), $this->registry( $available, $types ) );

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'post_type_not_allowed', $response->data['code'] );
		$this->assertNotSame( '', $response->data['message'] );
		$this->assertSame( [], $this->saved );
		$this->assertSame( [], $this->requests );
		$this->assertSame( [], $this->observer->events );
		$this->assertSame( 0, $this->asked_connected );
	}

	public function test_a_connected_provider_writes_the_draft_from_the_brief_alone(): void {
		Functions\expect( 'wp_remote_post' )->never();
		$this->connected = $this->provider( $this->response() );

		$response = $this->send( $this->provider( new ProviderException( 'Not this one.', 'claude', 500, [] ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( [ [ 'role' => 'user', 'content' => PostDrafting::starter_prompt( $this->brief )['prompt'] ] ], $this->requests[0]->messages );
		$this->assertSame( 0, $response->data['credits'] );
		$this->assertSame( 'pending_approval', $response->data['pending_plan']['status'] );
	}

	public function test_an_ordinary_message_never_goes_to_the_connected_provider(): void {
		$this->starter   = '';
		$this->connected = $this->provider( new ProviderException( 'Not this one.', 'wp_ai', 500, [] ) );

		$response = $this->send( $this->provider( $this->response( 'An answer' ) ) );

		$this->assertSame( 'An answer', $response->data['content'] );
		$this->assertSame( 0, $this->asked_connected );
	}

	public function test_another_persons_chat_is_refused_before_any_provider(): void {
		$this->owner     = 2;
		$this->connected = $this->provider( $this->response() );

		$response = $this->send( $this->provider( $this->response() ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 0, $this->asked_connected );
		$this->assertSame( [], $this->requests );
	}

	public static function connected_failures(): array {
		return [
			'connection lost'   => [ 0, 'http_request_failed', true ],
			'key refused'       => [ 401, 'prompt_client_error', true ],
			'provider gone'     => [ 422, 'ai_client_unavailable', true ],
			'its own limit'     => [ 429, 'prompt_client_error', false ],
			'any other failure' => [ 500, 'prompt_upstream_server_error', false ],
		];
	}

	/**
	 * @dataProvider connected_failures
	 */
	public function test_a_failed_connected_draft_says_what_trying_again_costs_only_when_it_may_use_credits( int $status, string $code, bool $names_price ): void {
		Functions\expect( 'wp_remote_post' )->never();
		$this->connected = $this->provider( new ProviderException( 'It failed.', 'wp_ai', $status, [], null, $code ) );

		$response = $this->send( $this->provider( $this->response() ) );

		$this->assertSame(
			$names_price ? 'It failed. If WordPress still has no working provider, trying again uses 10 Plume credits.' : 'It failed.',
			$response->data['message']
		);
		$this->assertSame( $code, $response->data['code'] );
		$this->assertArrayNotHasKey( 'Retry-After', $response->get_headers() );
		$this->assertCount( 1, $this->saved );
		$this->assertSame( [ 1 ], $this->deleted );
		$this->assertSame( [ 'on_error', $code, $response->data['message'] ], array_slice( $this->observer->events[ count( $this->observer->events ) - 1 ], 0, 3 ) );
	}

	public static function empty_answers(): array {
		return [
			'own key'      => [ 0, 'The AI model returned no text, so no draft was made. Please try again.' ],
			'with credits' => [ 4, 'The AI model returned no text, so no draft was made. 4 credits were used for this attempt. Please try again.' ],
		];
	}

	/**
	 * @dataProvider empty_answers
	 */
	public function test_an_empty_answer_says_so_and_makes_no_draft( int $credits, string $message ): void {
		$response = $this->send( $this->provider( $this->response( " \n", $credits ) ) );

		$this->assertSame( 502, $response->get_status() );
		$this->assertSame( 'empty_answer', $response->data['code'] );
		$this->assertSame( $message, $response->data['message'] );
		$this->assertSame( [ 1 ], $this->deleted );
		$this->assertSame( [], $this->transients );
	}

	public function test_a_failed_call_reports_the_error_and_drops_the_question(): void {
		$response = $this->send( $this->provider( new ProviderException( 'Monthly usage limit reached.', 'claude', 429, [], null, 'rate_limit_exceeded' ) ) );

		$this->assertSame( 429, $response->get_status() );
		$this->assertSame( 'rate_limit_exceeded', $response->data['code'] );
		$this->assertSame( [ 1 ], $this->deleted );
		$this->assertSame( [], $this->transients );
	}

	public function test_text_that_cannot_become_a_draft_is_the_reply(): void {
		$response = $this->send( $this->provider( $this->response( '# Only a title' ) ) );

		$this->assertSame( '# Only a title', $response->data['content'] );
		$this->assertNull( $response->data['pending_plan'] );
	}

	public function test_long_notes_are_cut_and_the_reply_says_so(): void {
		$this->brief = str_repeat( 'frost ', 7000 );

		$response = $this->send( $this->provider( $this->response() ) );

		$this->assertSame( WorkerAnswers::contract()['limits']['generator']['user_bytes'], strlen( $this->requests[0]->messages[0]['content'] ) );
		$this->assertStringEndsWith( 'Your notes were long, so I used the first part.', $response->data['content'] );
	}

	public function test_stop_during_a_stream_makes_no_draft_and_reports_the_estimate(): void {
		$this->observer->stream = true;

		$response = $this->send( $this->provider( $this->response( 'Half a post', 3, true ), true ) );

		$this->assertSame( 'Stopped before the draft was ready.', $response->data['content'] );
		$this->assertNull( $response->data['pending_plan'] );
		$this->assertSame( 'stopped', $this->observer->events[ count( $this->observer->events ) - 1 ][2] );
		$this->assertSame( 3, $response->data['credits'] );
		$this->assertSame( [], $this->transients );
	}

	public function test_stop_after_a_call_that_could_not_be_streamed_makes_no_draft(): void {
		$this->observer->stop = true;

		$response = $this->send( $this->provider( $this->response() ) );

		$this->assertSame( 'Stopped before the draft was ready.', $response->data['content'] );
		$this->assertNull( $response->data['pending_plan'] );
	}

	/**
	 * The managed route as it really is, through the proxy client.
	 *
	 * @param array<string, mixed> $body What the service answers.
	 */
	private function managed( int $status, array $body ): ProviderInterface {
		Functions\expect( 'wp_remote_post' )->once()->andReturn( [ 'body' => json_encode( $body ) ] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( $status );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $r ) => $r['body'] );
		return new ClaudeProvider( '' );
	}

	public static function paid_outcomes(): array {
		return [
			'a normal draft'            => [ self::ANSWER, false, 10 ],
			'the last few credits'      => [ self::ANSWER, false, 4 ],
			'Stop after a plain call'   => [ self::ANSWER, true, 10 ],
			'text that cannot be a plan' => [ '# Only a title', false, 10 ],
		];
	}

	/**
	 * @dataProvider paid_outcomes
	 */
	public function test_the_reply_reports_what_the_service_charged( string $text, bool $stop, int $credits ): void {
		$this->observer->stop = $stop;

		$response = $this->send( $this->managed( 200, [ 'content' => $text, 'model' => 'm', 'credits_charged' => $credits ] ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $credits, $response->data['credits'] );
	}

	public function test_out_of_credits_on_the_service_stores_nothing(): void {
		Functions\when( 'has_action' )->justReturn( false );

		$response = $this->send( $this->managed( 429, [] ) );

		$this->assertSame( 'rate_limit_exceeded', $response->data['code'] );
		$this->assertSame( [ 1 ], $this->deleted );
	}
}
