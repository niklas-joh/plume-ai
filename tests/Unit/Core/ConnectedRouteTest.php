<?php
/**
 * Unit tests for the route that runs on a provider connected in WordPress.
 *
 * @package Plume\Tests\Unit\Core
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Core;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Tests\Helpers\WorkerAnswers;
use Plume\Core\Connection;
use Plume\DB\ConversationStore;
use Plume\Modules\Chat\ChatRestController;
use Plume\Modules\Chat\NullTurnObserver;
use Plume\Modules\Chat\StarterRunner;
use Plume\Modules\Chat\TurnContext;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderFactory;
use Plume\Providers\WordPressAi\Connectors;
use Plume\Providers\WordPressAi\ModelChoice;
use Plume\Providers\WordPressAiProvider;
use Plume\Proxy\SiteRegistration;
use Plume\Settings\ProviderSettings;
use Plume\Tiers\CreditStatus;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolRegistry;
use Plume\Voice\VoiceInjector;

/**
 * What the plan promises for the `connected` route.
 */
class ConnectedRouteTest extends TestCase {

	/**
	 * Option store behind the option stubs.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = [];

	/**
	 * Environment keys put back after each test.
	 *
	 * @var array<string, string|false>
	 */
	private array $env = [];

	/**
	 * Every provider the factory double was asked about.
	 *
	 * @var string[]
	 */
	public array $probed = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		foreach ( [ 'CLAUDE_API_KEY', 'OPENAI_API_KEY', 'GEMINI_API_KEY', 'PLUME_TEST_API_KEY' ] as $name ) {
			$this->env[ $name ] = getenv( $name );
			putenv( $name );
		}
		$this->options = [
			Connection::OPTION             => Connection::CONNECTED,
			SiteRegistration::OPTION_TOKEN => 'stored-token',
		];
		Functions\when( '__' )->returnArg();
		// No draft waits for review.
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'get_option' )->alias( fn( $key, $fallback = false ) => $this->options[ $key ] ?? $fallback );
		Functions\when( 'update_option' )->alias(
			function ( $key, $value ) {
				$this->options[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( $key ) {
				unset( $this->options[ $key ] );
				return true;
			}
		);
		Functions\expect( 'wp_remote_get' )->never();
		Functions\expect( 'wp_remote_post' )->never();
	}

	protected function tearDown(): void {
		foreach ( $this->env as $name => $value ) {
			putenv( false === $value ? $name : $name . '=' . $value );
		}
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A factory whose AI Client answers without core.
	 *
	 * @param bool          $available Whether the AI Client can write text.
	 * @param string[]|null $connected Providers that can write text, or null to answer $available for any.
	 */
	private function factory( bool $available = true, ?array $connected = null ): ProviderFactory {
		$probed = function ( string $provider ): void {
			$this->probed[] = $provider;
		};
		return new class( new ProviderSettings(), $available, $connected, $probed ) extends ProviderFactory {
			public function __construct( ProviderSettings $settings, private bool $available, private ?array $connected, private \Closure $probed ) {
				parent::__construct( $settings );
			}
			public function ai_client_present(): bool {
				return true;
			}
			protected function probe_ai_client_text( string $provider = '' ): bool {
				( $this->probed )( $provider );
				if ( null === $this->connected ) {
					return $this->available;
				}
				return '' === $provider ? [] !== $this->connected : in_array( $provider, $this->connected, true );
			}
		};
	}

	public function test_with_only_openai_connected_the_route_cannot_be_chosen_and_text_on_credits_still_runs(): void {
		$this->assertFalse( $this->factory( true, [ 'openai' ] )->check_connected_provider() );
		$this->assertSame( [ 'anthropic' ], $this->probed );
		$this->assertArrayNotHasKey( ProviderFactory::AI_CLIENT_TEXT_OPTION, $this->options, 'a no for Claude is not kept' );

		$this->options[ Connection::OPTION ]   = Connection::MANAGED;
		$this->options['plume_worker_config'] = WorkerAnswers::remembered( 'free', [], [ 'enabled_providers' => [ 'claude' ] ] );
		$this->probed                          = [];

		$this->assertNotInstanceOf( WordPressAiProvider::class, $this->factory( true, [ 'openai' ] )->make_default() );
		$this->assertSame( [], $this->probed, 'a provider nobody chose is never asked' );
	}

	public function test_the_connected_route_asks_about_claude_only(): void {
		$this->factory( true, [ 'anthropic', 'openai' ] )->make_connected_provider();

		$this->assertSame( [ 'anthropic' ], $this->probed );
	}

	public function test_the_site_reads_as_not_registered_and_keeps_its_token(): void {
		$this->assertSame( '', SiteRegistration::get_site_token() );
		$this->assertFalse( SiteRegistration::is_registered() );
		$this->assertSame( 'stored-token', $this->options[ SiteRegistration::OPTION_TOKEN ] );

		$this->options[ Connection::OPTION ] = Connection::MANAGED;
		$this->assertSame( 'stored-token', SiteRegistration::get_site_token() );
	}

	public function test_only_these_files_read_the_token_option(): void {
		$root    = dirname( __DIR__, 3 );
		$readers = [];
		$files   = [ $root . '/plume.php', $root . '/uninstall.php' ];
		foreach ( [ 'includes', 'plume-pro/includes' ] as $dir ) {
			foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/' . $dir, \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
				$files[] = $file->getPathname();
			}
		}
		foreach ( $files as $path ) {
			if ( preg_match( '/get_option\(\s*(?:(?:SiteRegistration|self)::OPTION_TOKEN|[\'"]plume_site_token)/', (string) file_get_contents( $path ) ) ) {
				$readers[] = substr( $path, strlen( $root ) + 1 );
			}
		}
		sort( $readers );

		// Connection only asks whether an unset route belongs to a site that had registered.
		$this->assertSame( [ 'includes/Core/Connection.php', 'includes/Proxy/SiteRegistration.php' ], $readers );
	}

	public function test_nothing_registers(): void {
		SiteRegistration::maybe_register();

		$this->assertSame( 'connection_not_chosen', SiteRegistration::register()->get_error_code() );
		$this->assertSame( 'Switch to Plume credits to use the larger allowance.', SiteRegistration::ensure_registered()->get_error_message() );
	}

	public function test_the_provider_is_used_until_the_default_provider_has_its_own_key(): void {
		$this->assertTrue( $this->factory()->uses_connected_provider() );

		putenv( 'CLAUDE_API_KEY=sk-test' );
		$this->assertFalse( $this->factory()->uses_connected_provider() );
		$this->assertFalse( $this->factory()->uses_connected_provider() );
		// Another provider without a key is told so: there is no service to serve it.
		$this->assertTrue( $this->factory()->missing_key_for( 'openai', 'free' ) );

		putenv( 'CLAUDE_API_KEY' );
		$this->options['plume_default_provider'] = 'ollama';
		$this->assertFalse( $this->factory()->uses_connected_provider() );
	}

	public function test_chat_and_text_get_the_ai_client_provider(): void {
		$this->assertInstanceOf( WordPressAiProvider::class, $this->factory()->make_connected_provider() );
		$this->assertInstanceOf( WordPressAiProvider::class, $this->factory()->make_default() );
		$this->assertSame( 'connected', $this->factory()->text_route( 'claude', 'free' ) );
	}

	public function test_a_provider_that_has_gone_is_refused_and_never_replaced_by_the_service(): void {
		foreach ( [ 'chat' => fn( $f ) => $f->make_connected_provider(), 'text' => fn( $f ) => $f->make_default() ] as $name => $call ) {
			try {
				$call( $this->factory( false ) );
				$this->fail( "No refusal for $name" );
			} catch ( ProviderException $e ) {
				$this->assertSame( 'ai_client_unavailable', $e->get_error_code(), $name );
				$this->assertSame( 422, $e->get_http_status(), $name );
			}
		}
	}

	public function test_a_kept_no_is_asked_again_for_chat(): void {
		$this->options[ ProviderFactory::AI_CLIENT_TEXT_OPTION ] = [
			'at' => time(),
			'ok' => false,
		];

		$this->assertInstanceOf( WordPressAiProvider::class, $this->factory()->make_connected_provider() );
	}

	public function test_no_credits_are_metered(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->justReturn( '99' );
		Functions\when( 'get_transient' )->justReturn( 100 );

		$this->assertFalse( CreditStatus::for_user()['is_low'] );
	}

	public function test_the_dashboard_widget_shows_no_credits(): void {
		Functions\when( 'esc_html__' )->returnArg();

		ob_start();
		\Plume\Admin\UsageWidget::render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Using Claude through your WordPress connection', $html );
		$this->assertStringNotContainsString( 'remaining', $html );
	}

	public function test_the_default_provider_models_come_first_and_old_ones_close_their_list(): void {
		$this->assertSame(
			[ 'gpt-6.2-sol', 'gpt-6-sol', 'gpt-5.4-mini', 'claude-sonnet-5-6', 'claude-sonnet-5-5', 'gemini-4-hydrogen', 'gemini-3.6-flash', 'gemini-3-flash-preview' ],
			ModelChoice::preferences( 'openai' )
		);
		$this->assertSame( 'claude-sonnet-5-6', ModelChoice::preferences( 'ollama' )[0] );
	}

	/**
	 * @dataProvider connectors
	 *
	 * @param array<string, mixed>  $authentication Connector authentication.
	 * @param array<string, mixed>  $extra          Stored options.
	 * @param bool                  $registered     Whether the AI Client has the provider.
	 * @param string                $type           Connector type.
	 * @param bool                  $expected       Readiness.
	 */
	public function test_readiness_needs_a_registered_ai_provider_with_a_key_or_none_needed( array $authentication, array $extra, bool $registered, string $type, bool $expected ): void {
		$this->options += $extra;
		putenv( 'PLUME_TEST_API_KEY=' . ( $extra['env'] ?? '' ) );

		$connectors = $this->connectors_double( [ 'acme' => [ 'type' => $type, 'authentication' => $authentication ] ], $registered );

		$this->assertSame( $expected, $connectors->has_ready_provider( 'acme' ) );
		$this->assertFalse( $connectors->has_ready_provider( Connectors::ROUTE_PROVIDER ) );
	}

	/**
	 * @return array<string, array<int, mixed>>
	 */
	public static function connectors(): array {
		$key = [
			'method'       => 'api_key',
			'setting_name' => 'connectors_ai_acme_api_key',
			'env_var_name' => 'PLUME_TEST_API_KEY',
		];
		return [
			'no method needed'       => [ [ 'method' => 'none' ], [], true, 'ai_provider', true ],
			'saved key'              => [ $key, [ 'connectors_ai_acme_api_key' => 'sk' ], true, 'ai_provider', true ],
			'environment key'        => [ $key, [ 'env' => 'sk' ], true, 'ai_provider', true ],
			'no key'                 => [ $key, [], true, 'ai_provider', false ],
			'plugin not registered'  => [ [ 'method' => 'none' ], [], false, 'ai_provider', false ],
			'not an AI provider'     => [ [ 'method' => 'none' ], [], true, 'spam_filtering', false ],
		];
	}

	/**
	 * Connectors with core answered by hand.
	 *
	 * @param array<string, mixed> $list       What wp_get_connectors() returns.
	 * @param bool                 $registered Registry answer.
	 */
	private function connectors_double( array $list, bool $registered ): Connectors {
		return new class( $this->factory(), $list, $registered ) extends Connectors {
			public function __construct( ProviderFactory $factory, private array $list, private bool $is_registered ) {
				parent::__construct( $factory );
			}
			protected function connectors(): array {
				return $this->list;
			}
			protected function registered( string $connector_id ): bool {
				return $this->is_registered;
			}
		};
	}

	// ── The chat turn ───────────────────────────────────────────────────────────

	/**
	 * A controller whose turn can be prepared without a provider call.
	 *
	 * @param ConversationStore $store   Store.
	 * @param ProviderFactory   $factory Factory.
	 */
	private function controller( ConversationStore $store, ProviderFactory $factory ): ChatRestController {
		$registry = $this->createMock( ToolRegistry::class );
		$registry->method( 'is_available' )->willReturn( true );
		$registry->method( 'allowed_post_types' )->willReturn( [ 'post' ] );
		$voice    = $this->createMock( VoiceInjector::class );
		$voice->method( 'build_system_prompt' )->willReturn( '' );

		return new class( $registry, $this->createMock( ToolExecutor::class ), $store, $factory, $voice ) extends ChatRestController {
			public function __construct( ToolRegistry $tr, ToolExecutor $te, private ConversationStore $store_override, private ProviderFactory $factory_override, private VoiceInjector $voice_override ) {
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
			protected function site_brief( bool $tools_offered ): string {
				return '';
			}
		};
	}

	/**
	 * Run prepare_turn() for a message.
	 *
	 * @param ChatRestController   $controller Controller.
	 * @param array<string, mixed> $extra      More request parameters.
	 * @return TurnContext|\WP_REST_Response
	 */
	private function prepare( ChatRestController $controller, array $extra = [] ): TurnContext|\WP_REST_Response {
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'absint' )->alias( 'intval' );
		$request = new \WP_REST_Request( 'POST' );
		foreach ( $extra + [ 'id' => 10, 'content' => 'Hi', 'provider' => 'claude', 'model' => 'claude-haiku-5-5' ] as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$method = new \ReflectionMethod( ChatRestController::class, 'prepare_turn' );
		$method->setAccessible( true );
		return $method->invoke( $controller, $request );
	}

	public function test_a_turn_runs_on_the_connected_provider_with_at_most_twenty_messages(): void {
		$store = $this->createMock( ConversationStore::class );
		$store->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
		$store->method( 'get_messages' )->willReturn(
			array_map(
				static fn( int $i ): array => [
					'role'    => $i % 2 ? 'assistant' : 'user',
					'content' => "m$i",
				],
				range( 0, 29 )
			)
		);

		$context = $this->prepare( $this->controller( $store, $this->factory() ) );

		$this->assertInstanceOf( TurnContext::class, $context );
		$this->assertSame( 'wp_ai', $context->provider_slug );
		$this->assertSame( 'claude-haiku-5-5', $context->model );
		$this->assertInstanceOf( WordPressAiProvider::class, $context->provider );
		// Thirty stored: the twelve oldest go, two steps of six.
		$this->assertCount( 18, $context->messages );
		$this->assertSame( 'm29', $context->messages[17]['content'] );
	}

	/**
	 * A store with one conversation and the given messages.
	 *
	 * @param array<int, array<string, mixed>> $messages Stored messages.
	 */
	private function store_with( array $messages ): ConversationStore {
		$store = $this->createMock( ConversationStore::class );
		$store->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
		$store->method( 'get_messages' )->willReturn( $messages );
		return $store;
	}

	public function test_a_new_chat_uses_the_saved_model_only_when_it_is_offered(): void {
		$controller = $this->controller( $this->store_with( [ [ 'role' => 'user', 'content' => 'Hi' ] ] ), $this->factory() );

		$this->options['plume_chat_model'] = 'claude-haiku-5-5';
		$this->assertSame( 'claude-haiku-5-5', $this->prepare( $controller, [ 'model' => '' ] )->model );

		// Saved for another route: it stays saved and is not sent.
		$this->options['plume_chat_model'] = 'claude-haiku-4-5-20251001';
		$this->assertSame( '', $this->prepare( $controller, [ 'model' => '' ] )->model );
		$this->assertSame( 'claude-haiku-4-5-20251001', $this->options['plume_chat_model'] );
	}

	public function test_a_started_chat_stays_on_the_model_that_answered_it(): void {
		$this->options['plume_chat_model'] = 'claude-haiku-5-5';
		$history                           = [
			[ 'role' => 'user', 'content' => 'Hi' ],
			[ 'role' => 'assistant', 'content' => 'Hello', 'model' => 'claude-sonnet-5-6-20261101' ],
			[ 'role' => 'user', 'content' => 'More' ],
		];

		$context = $this->prepare( $this->controller( $this->store_with( $history ), $this->factory() ) );

		$this->assertSame( 'claude-sonnet-5-6', $context->model );
	}

	public function test_a_starter_asks_claude_only_like_the_rest_of_chat(): void {
		Functions\when( 'get_post_type_object' )->justReturn( (object) [ 'cap' => (object) [ 'create_posts' => 'edit_posts' ] ] );
		Functions\when( 'current_user_can' )->justReturn( true );
		$store = $this->createMock( ConversationStore::class );
		$store->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
		$store->method( 'get_messages' )->willReturn( [ [ 'role' => 'user', 'content' => 'Tea' ] ] );
		$starter = [ 'starter' => StarterRunner::WRITE_POST ];

		$context = $this->prepare( $this->controller( $store, $this->factory( true, [ 'anthropic', 'openai' ] ) ), $starter );
		$this->assertInstanceOf( WordPressAiProvider::class, $context->provider );
		$this->assertSame( [ 'anthropic' ], $this->probed );

		unset( $this->options[ ProviderFactory::AI_CLIENT_TEXT_OPTION ] );
		$response = $this->prepare( $this->controller( $store, $this->factory( true, [ 'openai' ] ) ), $starter );
		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 'ai_client_unavailable', $response->get_data()['code'] );
	}

	/**
	 * On this route trying again never goes to the managed service, so no price is named.
	 */
	public function test_a_failed_turn_never_mentions_plume_credits(): void {
		Functions\when( '_n' )->returnArg( 2 );
		$store = $this->createMock( ConversationStore::class );
		$store->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
		$store->method( 'get_messages' )->willReturn( [ [ 'role' => 'user', 'content' => 'Hi' ] ] );
		$controller = $this->controller( $store, $this->factory() );
		$context    = $this->prepare( $controller );
		$method     = new \ReflectionMethod( ChatRestController::class, 'fail_turn' );
		$method->setAccessible( true );

		foreach ( [ [ 401, 'prompt_client_error' ], [ 0, 'http_request_failed' ] ] as [ $status, $code ] ) {
			$response = $method->invoke( $controller, $context, new ProviderException( 'It failed.', 'wp_ai', $status, [], null, $code ), new NullTurnObserver() );
			$this->assertSame( 'It failed.', $response->get_data()['message'], $code );
		}
	}

	public function test_a_turn_without_a_provider_is_refused_before_the_message_is_stored(): void {
		$store = $this->createMock( ConversationStore::class );
		$store->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
		$store->expects( $this->never() )->method( 'add_message' );

		$response = $this->prepare( $this->controller( $store, $this->factory( false ) ) );

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'ai_client_unavailable', $response->get_data()['code'] );
	}
}
