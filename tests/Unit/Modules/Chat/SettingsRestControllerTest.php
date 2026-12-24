<?php
// tests/Unit/Modules/Chat/SettingsRestControllerTest.php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Chat;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Modules\Chat\SettingsRestController;
use Plume\Telemetry\Telemetry;
use Plume\Tests\Helpers\TelemetryHarness;
use Brain\Monkey\Filters;
use PHPUnit\Framework\TestCase;

class SettingsRestControllerTest extends TestCase {

    protected function setUp(): void    {
        parent::setUp();
        Monkey\setUp();
        Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => $default );
        // get_settings() reads the managed catalogue; a miss on an unregistered site uses the fallback.
        Functions\when( 'get_transient' )->justReturn( false );
        // get_settings() reports Telemetry::is_available(), which reads the environment type.
        Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
        // get_settings() also reports `image_route`, which asks whether the person can open
        // the Connectors screen. Only reached on a site with the AI Client.
        Functions\when( 'current_user_can' )->justReturn( false );
        Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://example.test/wp-admin/' . $path );
        // get_settings() lists the permission rows, whose labels are translated.
        Functions\when( '__' )->returnArg();
    }
    protected function tearDown(): void { Telemetry::reset(); Monkey\tearDown(); parent::tearDown(); }

    // ── Route registration ────────────────────────────────────────────────────

    public function test_register_routes_adds_settings_route(): void {
        $registered = [];
        Functions\when( 'register_rest_route' )->alias(
            function( $ns, $route ) use ( &$registered ) {
                $registered[] = $ns . $route;
            }
        );
        Functions\when( 'get_option' )->justReturn( [] );

        $controller = new SettingsRestController();
        $controller->register_routes();

        $this->assertContains( 'plume/v1/settings', $registered );
    }

    /**
     * T38: the POST entry restricts image_provider to the values it can actually route.
     *
     * The enum is asserted against ProviderFactory::image_provider_choices() rather
     * than a literal list, so that method stays the single source of truth. This is the
     * widening the previous slice recorded as permitted: it asserted
     * NATIVE_PROVIDERS while 'auto' was unroutable, and admits 'auto' now that both
     * resolvers handle it.
     *
     * The absence of a `default` key is asserted too. save_settings() guards on
     * null !== $image_provider, so a default would make the parameter always present
     * and overwrite plume_image_provider on every unrelated save.
     *
     * @since NEXT_VERSION
     * @return void
     */
    public function test_settings_post_route_restricts_image_provider_to_routable_values(): void {
        $args = null;
        Functions\when( 'register_rest_route' )->alias(
            function( $ns, $route, $options ) use ( &$args ) {
                if ( '/settings' === $route ) {
                    foreach ( $options as $endpoint ) {
                        if ( \WP_REST_Server::CREATABLE === $endpoint['methods'] ) {
                            $args = $endpoint['args'] ?? [];
                        }
                    }
                }
            }
        );
        Functions\when( 'get_option' )->justReturn( [] );

        ( new SettingsRestController() )->register_routes();

        $this->assertIsArray( $args, 'The POST /settings entry must declare args.' );
        $this->assertSame( 'string', $args['image_provider']['type'] ?? null );
        $this->assertSame(
            \Plume\Providers\ProviderFactory::image_provider_choices(),
            $args['image_provider']['enum'] ?? null
        );
        $this->assertContains(
            'auto',
            $args['image_provider']['enum'] ?? [],
            "Automatic must be selectable, or resolve_image_slug()'s 'auto' row is unreachable."
        );
        $this->assertArrayNotHasKey(
            'default',
            $args['image_provider'],
            'A default would overwrite plume_image_provider on every unrelated save.'
        );
        $this->assertArrayNotHasKey(
            'sanitize_callback',
            $args['image_provider'],
            'A sanitize_callback would silently disable the enum: core injects rest_parse_request_arg only when one is absent.'
        );
    }

    // ── GET /settings — masked keys ───────────────────────────────────────────

    public function test_get_settings_returns_masked_keys_when_set(): void {
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_post_types' )->justReturn( [] );
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'get_user_meta' )->alias( fn( $uid, $key, $single ) => $key === 'plume_tier' ? 'free' : null );
        Functions\when( 'get_option' )->alias( function( $key, $default = '' ) {
            $map = [
                'plume_default_provider' => 'claude',
                'plume_image_provider'   => 'gemini',
                'plume_site_voice'        => 'friendly',
                'plume_modules'          => [ 'chat' => true, 'seo' => false, 'images' => false, 'usage' => false ],
                'plume_ollama_url'        => 'http://localhost:11434',
            ];
            return $map[ $key ] ?? $default;
        } );

        // has_key() calls get_api_key() which calls get_option(OPTION_KEY) — already handled above.
        // We mock ProviderSettings directly by controlling get_option for the keys option.
        // The encrypted store is not present, so has_key returns false — we test the "set" path
        // by using a partial approach: instantiate real class but inject a fake ProviderSettings
        // via a subclass.

        // Simpler: test mask() logic indirectly through get_settings with a stubbed ProviderSettings.
        // We'll use a test-double subclass.
        $controller = new class extends SettingsRestController {
            protected function make_provider_settings(): \Plume\Settings\ProviderSettings {
                $stub = new class extends \Plume\Settings\ProviderSettings {
                    public function __construct() {} // Skip get_option in constructor.
                    // Claude's key is saved but set aside, so it can still be replaced or removed.
                    public function has_key( string $provider ): bool {
                        return 'gemini' === $provider;
                    }
                    public function key_source( string $provider ): string {
                        return in_array( $provider, [ 'claude', 'gemini' ], true ) ? 'stored' : '';
                    }
                    public function get_api_key( string $provider ): string { return ''; }
                };
                return $stub;
            }
        };

        $request  = new \WP_REST_Request();
        $response = $controller->get_settings( $request );

        $this->assertInstanceOf( \WP_REST_Response::class, $response );
        $data = $response->data;

        // Providers that "have a key" should be masked.
        $this->assertSame( '••••••', $data['api_keys']['claude'] );
        $this->assertSame( '••••••', $data['api_keys']['gemini'] );
        // Providers without a key should be empty string.
        $this->assertSame( '', $data['api_keys']['openai'] );
    }

    public function test_get_settings_returns_empty_string_when_key_not_set(): void {
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_post_types' )->justReturn( [] );
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'get_user_meta' )->alias( fn( $uid, $key, $single ) => $key === 'plume_tier' ? 'free' : null );
        Functions\when( 'get_option' )->justReturn( '' );

        $controller = new class extends SettingsRestController {
            protected function make_provider_settings(): \Plume\Settings\ProviderSettings {
                $stub = new class extends \Plume\Settings\ProviderSettings {
                    public function __construct() {}
                    public function has_key( string $provider ): bool { return false; }
                    public function key_source( string $provider ): string { return ''; }
                    public function get_api_key( string $provider ): string { return ''; }
                };
                return $stub;
            }
        };

        $request  = new \WP_REST_Request();
        $response = $controller->get_settings( $request );
        $data     = $response->data;

        $this->assertSame( '', $data['api_keys']['claude'] );
        $this->assertSame( '', $data['api_keys']['openai'] );
        $this->assertSame( '', $data['api_keys']['gemini'] );

        // An unset image provider means Gemini (ProviderFactory::make_image_provider());
        // the Settings select must show that, not fall back to its first entry.
        $this->assertSame( 'gemini', $response->data['image_provider'] );
    }

    // ── GET /settings — enabled_modules ───────────────────────────────────────

    /**
     * Call get_settings() with the given plume_modules value.
     *
     * @param mixed $modules Stored option value; null when the option is unset.
     * @return string[] enabled_modules from the response.
     */
    private function enabled_modules_for( $modules ): array {
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_post_types' )->justReturn( [] );
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'get_user_meta' )->justReturn( '' );
        Functions\when( 'get_option' )->alias(
            fn( $key, $default = false ) => ( 'plume_modules' === $key && null !== $modules ) ? $modules : $default
        );

        $controller = new class extends SettingsRestController {
            protected function make_provider_settings(): \Plume\Settings\ProviderSettings {
                return new class extends \Plume\Settings\ProviderSettings {
                    public function __construct() {}
                    public function has_key( string $provider ): bool { return false; }
                    public function key_source( string $provider ): string { return ''; }
                    public function get_api_key( string $provider ): string { return ''; }
                };
            }
        };

        return $controller->get_settings( new \WP_REST_Request() )->data['enabled_modules'];
    }

    /**
     * With nothing saved, the Features tab must show the modules that are
     * really on, i.e. the registry defaults, not an empty list (#1106).
     *
     * @since NEXT_VERSION
     */
    public function test_get_settings_reports_default_modules_when_option_unset(): void {
        $enabled = $this->enabled_modules_for( null );

        $this->assertEqualsCanonicalizing(
            [ 'chat', 'seo', 'images', 'usage' ],
            $enabled
        );
    }

    /**
     * Saved values override the defaults; unsaved keys keep their default.
     *
     * @since NEXT_VERSION
     */
    public function test_get_settings_merges_saved_modules_with_defaults(): void {
        $enabled = $this->enabled_modules_for( [ 'seo' => false, 'chat' => false ] );

        $this->assertNotContains( 'seo', $enabled );
        $this->assertNotContains( 'chat', $enabled );
        $this->assertContains( 'images', $enabled );
    }

    // ── GET /settings — image_route field ─────────────────────────────────────

    /**
     * The Settings screen decides on Automatic and the Connectors link from `image_route`.
     * Without the AI Client nothing is on offer, and the stored choice is not asked about.
     *
     * @since NEXT_VERSION
     */
    public function test_get_settings_reports_image_route(): void {
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_post_types' )->justReturn( [] );
        Functions\when( 'get_current_user_id' )->justReturn( 1 );

        $controller = $this->make_controller_with_tier( 'free' );

        $route = $controller->get_settings( new \WP_REST_Request() )->data['image_route'];

        $this->assertSame( [ 'automatic', 'show', 'url' ], array_keys( $route ) );
        $this->assertFalse( $route['automatic'] ); // wp_ai_client_prompt is not defined in the Brain Monkey test environment
        $this->assertFalse( $route['show'] );
        $this->assertSame( '', $route['url'] );
    }

    // ── GET /settings/connectors ──────────────────────────────────────────────

    /**
     * The route exists, takes no arguments and is for administrators only.
     *
     * @since NEXT_VERSION
     */
    public function test_connectors_route_is_registered_for_administrators_without_args(): void {
        $routes = [];
        Functions\when( 'register_rest_route' )->alias(
            function( $ns, $route, $options ) use ( &$routes ) {
                $routes[ $route ] = $options;
            }
        );
        Functions\when( 'get_option' )->justReturn( [] );

        $controller = new SettingsRestController();
        $controller->register_routes();

        $this->assertArrayHasKey( '/settings/connectors', $routes );
        $route = $routes['/settings/connectors'];
        $this->assertSame( \WP_REST_Server::READABLE, $route['methods'] );
        Functions\when( '__' )->returnArg();
        Functions\when( 'current_user_can' )->alias( static fn( $cap ) => 'manage_options' === $cap );
        $this->assertTrue( $route['permission_callback']() );
        Functions\when( 'current_user_can' )->alias( static fn( $cap ) => 'manage_options' !== $cap );
        $this->assertSame( 403, $route['permission_callback']()->get_error_data()['status'] );
        $this->assertArrayNotHasKey( 'args', $route );
    }

    /**
     * The route hands back whatever the Connectors class reports, and nothing from the
     * ordinary settings payload.
     *
     * @since NEXT_VERSION
     */
    public function test_connectors_route_returns_the_connectors_data(): void {
        $payload = [
            'present'   => true,
            'url'       => 'https://example.test/wp-admin/options-connectors.php',
            'providers' => [
                'openai' => [
                    'connected' => true,
                    'source'    => 'env',
                ],
            ],
        ];

        $controller = new class( $payload ) extends SettingsRestController {
            /** @param array<string,mixed> $payload What the double reports. */
            public function __construct( private array $payload ) {}

            protected function make_connectors(): \Plume\Providers\WordPressAi\Connectors {
                $payload = $this->payload;
                return new class( new \Plume\Providers\ProviderFactory( new \Plume\Settings\ProviderSettings() ), $payload ) extends \Plume\Providers\WordPressAi\Connectors {
                    /** @param array<string,mixed> $payload What data() reports. */
                    public function __construct( \Plume\Providers\ProviderFactory $factory, private array $payload ) {
                        parent::__construct( $factory );
                    }

                    public function data(): array {
                        return $this->payload;
                    }
                };
            }
        };

        $this->assertSame( $payload, $controller->get_connectors( new \WP_REST_Request() )->data );
    }

    /**
     * Loading the Settings screen never waits on a provider: `GET /settings` carries no
     * Connectors state, so the route above is the only place that can ask.
     *
     * @since NEXT_VERSION
     */
    public function test_settings_payload_carries_no_connectors_state(): void {
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_post_types' )->justReturn( [] );
        Functions\when( 'get_current_user_id' )->justReturn( 1 );

        $data = $this->make_controller_with_tier( 'free' )->get_settings( new \WP_REST_Request() )->data;

        $this->assertArrayNotHasKey( 'connectors', $data );
    }

    // ── GET /settings — is_paid field ─────────────────────────────────────────

    private function make_controller_with_tier( string $tier ): SettingsRestController {
        $controller = new class extends SettingsRestController {
            protected function make_provider_settings(): \Plume\Settings\ProviderSettings {
                $stub = new class extends \Plume\Settings\ProviderSettings {
                    public function __construct() {}
                    public function has_key( string $provider ): bool { return false; }
                    public function key_source( string $provider ): string { return ''; }
                    public function get_api_key( string $provider ): string { return ''; }
                };
                return $stub;
            }
        };

        Functions\when( 'get_option' )->alias(
            fn( $key, $default = false ) =>
                'plume_site_tier' === $key ? $tier : $default
        );

        return $controller;
    }

    public function test_get_settings_is_paid_field_is_present(): void {
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_post_types' )->justReturn( [] );
        Functions\when( 'get_current_user_id' )->justReturn( 1 );

        $controller = $this->make_controller_with_tier( 'free' );

        $response = $controller->get_settings( new \WP_REST_Request() );
        $this->assertArrayHasKey( 'is_paid', $response->data );
    }

    public function test_get_settings_is_paid_is_always_boolean(): void {
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_post_types' )->justReturn( [] );
        Functions\when( 'get_current_user_id' )->justReturn( 1 );

        foreach ( [ 'free', 'pro_managed', 'pro_byok' ] as $tier ) {
            $controller = $this->make_controller_with_tier( $tier );
            $response   = $controller->get_settings( new \WP_REST_Request() );
            $this->assertIsBool( $response->data['is_paid'], 'is_paid must be a bool, got ' . gettype( $response->data['is_paid'] ) );
        }
    }

    public function test_get_settings_is_paid_reflects_tier(): void {
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_post_types' )->justReturn( [] );
        Functions\when( 'get_current_user_id' )->justReturn( 1 );

        $controller     = $this->make_controller_with_tier( 'free' );
        $response_free  = $controller->get_settings( new \WP_REST_Request() );
        $this->assertFalse( $response_free->data['is_paid'], 'free tier should report is_paid: false' );

        $controller     = $this->make_controller_with_tier( 'pro_managed' );
        $response_pro   = $controller->get_settings( new \WP_REST_Request() );
        $this->assertTrue( $response_pro->data['is_paid'], 'pro_managed tier should report is_paid: true' );

        $controller     = $this->make_controller_with_tier( 'pro_byok' );
        $response_byok  = $controller->get_settings( new \WP_REST_Request() );
        $this->assertTrue( $response_byok->data['is_paid'], 'pro_byok tier should report is_paid: true' );
    }

    // ── POST /settings — saves options ────────────────────────────────────────

    public function test_save_settings_updates_options(): void {
        $stored = [];
        Functions\when( 'update_option' )->alias( function( $k, $v ) use ( &$stored ) {
            $stored[ $k ] = $v;
            return true;
        } );
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'esc_url_raw' )->alias( fn( $v ) => $v );
        // ModuleRegistry::__construct() calls get_option to load saved state.
        // pro_byok is now a site-level entitlement, so the SITE_OPTION returns it
        // while ModuleRegistry's other reads fall back to []/false.
        Functions\when( 'get_option' )->alias( function( $key, $default = false ) {
            if ( 'plume_site_tier' === $key ) {
                return 'pro_byok';
            }
            if ( is_array( $default ) ) {
                return [];
            }
            return $default;
        } );
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'get_user_meta' )->alias( fn( $uid, $key, $single ) => $key === 'plume_tier' ? 'pro_byok' : null );
        Functions\when( '__' )->returnArg();

        $api_key_calls = [];
        $controller = new class( $api_key_calls ) extends SettingsRestController {
            private array $calls;
            public function __construct( array &$calls ) { $this->calls = &$calls; }
            protected function make_provider_settings(): \Plume\Settings\ProviderSettings {
                $calls = &$this->calls;
                $stub  = new class( $calls ) extends \Plume\Settings\ProviderSettings {
                    private array $calls;
                    public function __construct( array &$calls ) {
                        $this->calls = &$calls;
                    }
                    public function set_api_key( string $provider, string $key ): void {
                        $this->calls[] = [ $provider, $key ];
                    }
                };
                return $stub;
            }
        };

        $request = new \WP_REST_Request();
        $request->set_body_params( [
            'default_provider' => 'claude',
            'image_provider'   => 'gemini',
            'site_voice'       => 'professional',
            'enabled_modules'  => [ 'chat', 'images' ],
            'api_keys'         => [
                'claude'     => 'sk-new-key',
                'openai'     => '••••••',   // masked — must be skipped
                'gemini'     => 'new-gem-key',
                'ollama_url' => 'http://localhost:11434',
            ],
        ] );

        $response = $controller->save_settings( $request );

        $this->assertInstanceOf( \WP_REST_Response::class, $response );
        $this->assertTrue( $response->data['saved'] );

        // Options updated.
        $this->assertSame( 'claude',                     $stored['plume_default_provider'] );
        $this->assertSame( 'gemini',                     $stored['plume_image_provider'] );
        $this->assertSame( [ 'extra' => 'professional' ], $stored['plume_site_voice'] );
        $this->assertArrayHasKey( 'plume_modules', $stored );
        $modules_map = $stored['plume_modules'];
        $this->assertTrue( $modules_map['chat'] );
        $this->assertTrue( $modules_map['images'] );
        $this->assertFalse( $modules_map['seo'] );
        $this->assertArrayNotHasKey( 'frontend_widget', $modules_map );
        $this->assertFalse( $modules_map['usage'] );
        $this->assertSame( 'http://localhost:11434',      $stored['plume_ollama_url'] );

        // set_api_key called for non-masked keys only.
        $providers_saved = array_column( $api_key_calls, 0 );
        $this->assertContains( 'claude', $providers_saved );
        $this->assertContains( 'gemini', $providers_saved );
        $this->assertNotContains( 'openai', $providers_saved );   // masked — skipped.
    }

    // ── GET /settings — post type fields ──────────────────────────────────────

    public function test_get_settings_returns_allowed_post_types(): void {
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'get_user_meta' )->alias( fn( $uid, $key, $single ) => $key === 'plume_tier' ? 'free' : null );
        Functions\when( 'get_option' )->alias( function( $key, $default = '' ) {
            if ( 'plume_allowed_post_types' === $key ) {
                return [ 'post' ];
            }
            return is_array( $default ) ? $default : '';
        } );
        Functions\when( 'get_post_types' )->justReturn( [] );
        

        $controller = new class extends SettingsRestController {
            protected function make_provider_settings(): \Plume\Settings\ProviderSettings {
                $stub = new class extends \Plume\Settings\ProviderSettings {
                    public function __construct() {}
                    public function has_key( string $provider ): bool { return false; }
                    public function key_source( string $provider ): string { return ''; }
                    public function get_api_key( string $provider ): string { return ''; }
                };
                return $stub;
            }
        };

        $request  = new \WP_REST_Request();
        $response = $controller->get_settings( $request );
        $data     = $response->data;

        $this->assertArrayHasKey( 'allowed_post_types', $data );
        $this->assertSame( [ 'post' ], $data['allowed_post_types'] );
    }

    public function test_get_settings_returns_available_post_types(): void {
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'get_user_meta' )->alias( fn( $uid, $key, $single ) => $key === 'plume_tier' ? 'free' : null );
        Functions\when( 'get_option' )->alias( function( $key, $default = '' ) {
            return is_array( $default ) ? $default : '';
        } );
        

        // Build fake WP post type objects.
        $fake_post  = new \stdClass();
        $fake_post->labels = new \stdClass();
        $fake_post->labels->singular_name = 'Post';

        $fake_page  = new \stdClass();
        $fake_page->labels = new \stdClass();
        $fake_page->labels->singular_name = 'Page';

        Functions\when( 'get_post_types' )->justReturn( [
            'post' => $fake_post,
            'page' => $fake_page,
        ] );

        $controller = new class extends SettingsRestController {
            protected function make_provider_settings(): \Plume\Settings\ProviderSettings {
                $stub = new class extends \Plume\Settings\ProviderSettings {
                    public function __construct() {}
                    public function has_key( string $provider ): bool { return false; }
                    public function key_source( string $provider ): string { return ''; }
                    public function get_api_key( string $provider ): string { return ''; }
                };
                return $stub;
            }
        };

        $request  = new \WP_REST_Request();
        $response = $controller->get_settings( $request );
        $data     = $response->data;

        $this->assertArrayHasKey( 'available_post_types', $data );
        $slugs = array_column( $data['available_post_types'], 'slug' );
        $this->assertContains( 'post', $slugs );
        $this->assertContains( 'page', $slugs );
    }

    // ── POST /settings — post type fields ─────────────────────────────────────

    public function test_post_settings_saves_allowed_post_types(): void {
        $stored = [];
        Functions\when( 'update_option' )->alias( function( $k, $v ) use ( &$stored ) {
            $stored[ $k ] = $v;
            return true;
        } );
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'sanitize_key' )->alias( fn( $v ) => $v );
        Functions\when( 'get_post_types' )->justReturn( [ 'post' => true, 'page' => true ] );

        $controller = new class extends SettingsRestController {
            protected function make_provider_settings(): \Plume\Settings\ProviderSettings {
                $stub = new class extends \Plume\Settings\ProviderSettings {
                    public function __construct() {}
                    public function set_api_key( string $provider, string $key ): void {}
                };
                return $stub;
            }
        };

        $request = new \WP_REST_Request();
        $request->set_body_params( [ 'allowed_post_types' => [ 'post', 'page' ] ] );

        $controller->save_settings( $request );

        $this->assertArrayHasKey( 'plume_allowed_post_types', $stored );
        $this->assertSame( [ 'post', 'page' ], $stored['plume_allowed_post_types'] );
    }

    /**
     * String booleans from form-encoded or hand-written REST calls must not
     * enable write tools (#1077).
     */
    public static function enable_write_tools_provider(): array {
        return [
            'bool true'    => [ true, true ],
            'bool false'   => [ false, false ],
            'string false' => [ 'false', false ],
            'string 0'     => [ '0', false ],
            'string true'  => [ 'true', true ],
        ];
    }

    /**
     * @dataProvider enable_write_tools_provider
     */
    public function test_post_settings_saves_enable_write_tools( $input, bool $expected ): void {
        $stored = [];
        Functions\when( 'update_option' )->alias( function( $k, $v ) use ( &$stored ) {
            $stored[ $k ] = $v;
            return true;
        } );
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_post_types' )->justReturn( [] );

        $controller = new class extends SettingsRestController {
            protected function make_provider_settings(): \Plume\Settings\ProviderSettings {
                $stub = new class extends \Plume\Settings\ProviderSettings {
                    public function __construct() {}
                    public function set_api_key( string $provider, string $key ): void {}
                };
                return $stub;
            }
        };

        $request = new \WP_REST_Request();
        $this->stub_rest_sanitize_boolean();
        $request->set_body_params( [ 'enable_write_tools' => $input ] );

        $controller->save_settings( $request );

        $this->assertArrayHasKey( 'plume_enable_write_tools', $stored );
        $this->assertSame( $expected, $stored['plume_enable_write_tools'] );
    }

    // ── GET /settings — is_paid field ─────────────────────────────────────────

    public function test_get_settings_includes_is_paid_field(): void {
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_post_types' )->justReturn( [] );
        Functions\when( 'get_option' )->alias(
            fn( $key, $default = false ) =>
                'plume_site_tier' === $key ? 'pro_managed' : ( is_array( $default ) ? $default : ( $default ?: '' ) )
        );
        Functions\when( 'get_current_user_id' )->justReturn( 2 );

        $controller = new class extends SettingsRestController {
            protected function make_provider_settings(): \Plume\Settings\ProviderSettings {
                $stub = new class extends \Plume\Settings\ProviderSettings {
                    public function __construct() {}
                    public function has_key( string $provider ): bool { return false; }
                    public function key_source( string $provider ): string { return ''; }
                    public function get_api_key( string $provider ): string { return ''; }
                };
                return $stub;
            }
        };

        $request  = new \WP_REST_Request();
        $response = $controller->get_settings( $request );
        $data     = $response->data;

        $this->assertArrayHasKey( 'is_paid', $data );
        $this->assertIsBool( $data['is_paid'] );
        $this->assertTrue( $data['is_paid'] );
    }

    public function test_get_settings_is_paid_false_for_free_user(): void {
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_post_types' )->justReturn( [] );
        Functions\when( 'get_option' )->justReturn( '' );
        Functions\when( 'get_current_user_id' )->justReturn( 1 );

        $controller = new class extends SettingsRestController {
            protected function make_provider_settings(): \Plume\Settings\ProviderSettings {
                $stub = new class extends \Plume\Settings\ProviderSettings {
                    public function __construct() {}
                    public function has_key( string $provider ): bool { return false; }
                    public function key_source( string $provider ): string { return ''; }
                    public function get_api_key( string $provider ): string { return ''; }
                };
                return $stub;
            }
        };

        $request  = new \WP_REST_Request();
        $response = $controller->get_settings( $request );
        $data     = $response->data;

        $this->assertArrayHasKey( 'is_paid', $data );
        $this->assertIsBool( $data['is_paid'] );
        $this->assertFalse( $data['is_paid'] );
    }

    public function test_save_settings_skips_masked_api_keys(): void {
        Functions\when( 'update_option' )->justReturn( true );
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( '__' )->returnArg();

        $api_key_calls = [];
        $controller = new class( $api_key_calls ) extends SettingsRestController {
            private array $calls;
            public function __construct( array &$calls ) { $this->calls = &$calls; }
            protected function make_provider_settings(): \Plume\Settings\ProviderSettings {
                $calls = &$this->calls;
                $stub  = new class( $calls ) extends \Plume\Settings\ProviderSettings {
                    private array $calls;
                    public function __construct( array &$calls ) { $this->calls = &$calls; }
                    public function set_api_key( string $provider, string $key ): void {
                        $this->calls[] = [ $provider, $key ];
                    }
                };
                return $stub;
            }
        };

        $request = new \WP_REST_Request();
        $request->set_body_params( [
            'api_keys' => [
                'claude' => '••••••',
                'openai' => '••••••',
                'gemini' => '••••••',
            ],
        ] );

        $controller->save_settings( $request );

        // No provider keys should be saved when all values are masked.
        $this->assertEmpty( $api_key_calls );
    }

    public function test_save_settings_accepts_api_keys_on_free_tier(): void {
        // Bringing your own key is never plan-gated (WP.org Guideline 5), so a
        // free-tier site must be able to store a key like any other tier.
        Functions\when( 'update_option' )->justReturn( true );
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( '__' )->alias( fn( $s ) => $s );
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'get_option' )->alias(
            fn( $key, $default = false ) =>
                'plume_site_tier' === $key ? 'free' : $default
        );

        $api_key_calls = [];
        $controller = new class( $api_key_calls ) extends SettingsRestController {
            private array $calls;
            public function __construct( array &$calls ) { $this->calls = &$calls; }
            protected function make_provider_settings(): \Plume\Settings\ProviderSettings {
                $calls = &$this->calls;
                $stub  = new class( $calls ) extends \Plume\Settings\ProviderSettings {
                    private array $calls;
                    public function __construct( array &$calls ) { $this->calls = &$calls; }
                    public function set_api_key( string $provider, string $key ): void {
                        $this->calls[] = [ $provider, $key ];
                    }
                };
                return $stub;
            }
        };

        $request = new \WP_REST_Request();
        $request->set_body_params( [
            'api_keys' => [
                'claude' => 'sk-free-attempt',
            ],
        ] );

        $response = $controller->save_settings( $request );

        $this->assertNotInstanceOf( \WP_Error::class, $response );
        $this->assertSame( [ [ 'claude', 'sk-free-attempt' ] ], $api_key_calls );
    }

    // ── Removing a key / key sources (#1151) ──────────────────────────────────

    public function test_save_settings_empty_api_key_deletes_and_mask_is_skipped(): void {
        Functions\when( 'update_option' )->justReturn( true );
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( '__' )->returnArg();

        $calls      = [];
        $controller = new class( $calls ) extends SettingsRestController {
            private array $calls;
            public function __construct( array &$calls ) { $this->calls = &$calls; }
            protected function make_provider_settings(): \Plume\Settings\ProviderSettings {
                $calls = &$this->calls;
                return new class( $calls ) extends \Plume\Settings\ProviderSettings {
                    private array $calls;
                    public function __construct( array &$calls ) { $this->calls = &$calls; }
                    public function set_api_key( string $provider, string $key ): void {
                        $this->calls[] = [ 'set', $provider, $key ];
                    }
                    public function delete_api_key( string $provider ): void {
                        $this->calls[] = [ 'delete', $provider ];
                    }
                };
            }
        };

        $request = new \WP_REST_Request();
        $request->set_body_params( [
            'api_keys' => [
                'claude' => '',
                'openai' => '••••••',
                'gemini' => 'g-new',
            ],
        ] );

        $controller->save_settings( $request );

        $this->assertSame(
            [
                [ 'delete', 'claude' ],
                [ 'set', 'gemini', 'g-new' ],
            ],
            $calls
        );
    }

    public function test_get_settings_reports_api_key_sources(): void {
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_post_types' )->justReturn( [] );
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'get_user_meta' )->justReturn( '' );

        $controller = new class extends SettingsRestController {
            protected function make_provider_settings(): \Plume\Settings\ProviderSettings {
                return new class extends \Plume\Settings\ProviderSettings {
                    public function __construct() {}
                    public function has_key( string $provider ): bool { return 'gemini' !== $provider; }
                    public function get_api_key( string $provider ): string { return ''; }
                    public function key_source( string $provider ): string {
                        return [ 'claude' => 'stored', 'openai' => 'env' ][ $provider ] ?? '';
                    }
                };
            }
        };

        $data = $controller->get_settings( new \WP_REST_Request() )->data;

        $this->assertSame(
            [ 'claude' => 'stored', 'openai' => 'env', 'gemini' => '' ],
            $data['api_key_sources']
        );
    }

    // ── managed_providers (#1020) ─────────────────────────────────────────────

    private function get_settings_for_tier( string $tier ): array {
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_post_types' )->justReturn( [] );
        Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => 'plume_site_tier' === $key ? $tier : $default );
        Functions\when( 'get_transient' )->justReturn( false );
        $controller = new class extends SettingsRestController {
            protected function make_provider_settings(): \Plume\Settings\ProviderSettings {
                return new class extends \Plume\Settings\ProviderSettings {
                    public function __construct() {}
                    public function has_key( string $provider ): bool { return false; }
                    public function key_source( string $provider ): string { return ''; }
                    public function get_api_key( string $provider ): string { return ''; }
                };
            }
        };
        return $controller->get_settings( new \WP_REST_Request() )->data;
    }

    public function test_get_settings_reports_managed_providers_for_a_free_site(): void {
        $this->assertSame( [ 'claude' ], $this->get_settings_for_tier( 'free' )['managed_providers'] );
    }

    public function test_get_settings_managed_providers_is_null_for_pro_byok(): void {
        $this->assertNull( $this->get_settings_for_tier( 'pro_byok' )['managed_providers'] );
    }

    // ── site_voice: stored shapes and round trip ──────────────────────────────

    private function make_voice_controller(): SettingsRestController {
        return new class extends SettingsRestController {
            protected function make_provider_settings(): \Plume\Settings\ProviderSettings {
                return new class extends \Plume\Settings\ProviderSettings {
                    public function __construct() {}
                    public function has_key( string $provider ): bool { return false; }
                    public function key_source( string $provider ): string { return ''; }
                    public function get_api_key( string $provider ): string { return ''; }
                    public function set_api_key( string $provider, string $key ): void {}
                };
            }
        };
    }

    /** Stateful option store; returns it by reference for assertions. */
    private function stub_voice_options( array &$stored ): void {
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'esc_url_raw' )->alias( fn( $v ) => $v );
        Functions\when( 'get_post_types' )->justReturn( [] );
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'get_user_meta' )->justReturn( 'free' );
        Functions\when( '__' )->returnArg();
        Functions\when( 'get_option' )->alias( function ( $key, $fallback = false ) use ( &$stored ) {
            return array_key_exists( $key, $stored ) ? $stored[ $key ] : $fallback;
        } );
        Functions\when( 'update_option' )->alias( function ( $key, $value ) use ( &$stored ) {
            $stored[ $key ] = $value;
            return true;
        } );
        Functions\when( 'delete_option' )->alias( function ( $key ) use ( &$stored ) {
            unset( $stored[ $key ] );
            return true;
        } );
    }

    /**
     * @dataProvider stored_voice_shapes
     * @param mixed $value    Stored option value.
     * @param string $expected Expected site_voice in the response.
     */
    public function test_get_settings_site_voice_for_each_stored_shape( $value, string $expected ): void {
        $stored = [ 'plume_site_voice' => $value ];
        $this->stub_voice_options( $stored );

        $data = $this->make_voice_controller()->get_settings( new \WP_REST_Request() )->data;

        $this->assertSame( $expected, $data['site_voice'] );
    }

    /** @return array<string,array{0:mixed,1:string}> */
    public static function stored_voice_shapes(): array {
        return [
            'legacy string'        => [ 'friendly', 'friendly' ],
            'array with extra'     => [ [ 'extra' => 'Warm and direct' ], 'Warm and direct' ],
            'array without extra'  => [ [ 'tone' => 'Formal', 'language' => 'British English' ], '' ],
            'array nested junk'    => [ [ 'extra' => [ 'x' ] ], '' ],
            'empty array'          => [ [], '' ],
            'false'                => [ false, '' ],
        ];
    }

    private function post_voice( SettingsRestController $controller, array $params ): void {
        $request = new \WP_REST_Request();
        $request->set_body_params( $params );
        $controller->save_settings( $request );
    }

    public function test_save_then_get_round_trips_site_voice(): void {
        $stored = [];
        $this->stub_voice_options( $stored );
        $controller = $this->make_voice_controller();

        $this->post_voice( $controller, [ 'site_voice' => 'professional' ] );

        $this->assertSame( 'professional', $controller->get_settings( new \WP_REST_Request() )->data['site_voice'] );
    }

    public function test_save_site_voice_preserves_other_array_keys(): void {
        $stored = [ 'plume_site_voice' => [ 'tone' => 'Formal', 'language' => 'British English', 'extra' => 'old' ] ];
        $this->stub_voice_options( $stored );

        $this->post_voice( $this->make_voice_controller(), [ 'site_voice' => 'new text' ] );

        $this->assertSame( 'Formal', $stored['plume_site_voice']['tone'] );
        $this->assertSame( 'British English', $stored['plume_site_voice']['language'] );
        $this->assertSame( 'new text', $stored['plume_site_voice']['extra'] );
    }

    public function test_save_without_site_voice_leaves_option_untouched(): void {
        $stored = [ 'plume_site_voice' => [ 'extra' => 'keep' ] ];
        $this->stub_voice_options( $stored );

        $this->post_voice( $this->make_voice_controller(), [ 'default_provider' => 'claude' ] );

        $this->assertSame( [ 'extra' => 'keep' ], $stored['plume_site_voice'] );
    }

    public function test_save_ignores_non_scalar_site_voice(): void {
        $stored = [ 'plume_site_voice' => [ 'extra' => 'keep' ] ];
        $this->stub_voice_options( $stored );

        $this->post_voice( $this->make_voice_controller(), [ 'site_voice' => [ 'extra' => 'hijack' ] ] );

        $this->assertSame( [ 'extra' => 'keep' ], $stored['plume_site_voice'] );
    }

    public function test_save_site_voice_keeps_line_breaks(): void {
        $stored = [];
        $this->stub_voice_options( $stored );

        $this->post_voice( $this->make_voice_controller(), [ 'site_voice' => "One\nTwo" ] );

        $this->assertSame( "One\nTwo", $stored['plume_site_voice']['extra'] );
    }

    // ── Usage sharing (telemetry_consent) ─────────────────────────────────────

    private function stub_provider_settings_controller(): SettingsRestController {
        return new class extends SettingsRestController {
            protected function make_provider_settings(): \Plume\Settings\ProviderSettings {
                return new class extends \Plume\Settings\ProviderSettings {
                    public function __construct() {}
                    public function has_key( string $provider ): bool { return false; }
                    public function key_source( string $provider ): string { return ''; }
                    public function get_api_key( string $provider ): string { return ''; }
                };
            }
        };
    }

    private function save_consent( array $params ): void {
        Functions\when( 'get_post_types' )->justReturn( [] );
        $request = new \WP_REST_Request();
        $request->set_body_params( $params );
        $this->stub_provider_settings_controller()->save_settings( $request );
    }

    public function test_get_settings_includes_telemetry_keys(): void {
        $data = $this->get_settings_for_tier( 'free' );
        $this->assertSame( 'unset', $data['telemetry_consent'] );
        $this->assertTrue( $data['telemetry_available'] );
    }

    public function test_get_settings_reports_unavailable_on_a_local_site_using_the_production_worker(): void {
        Functions\when( 'wp_get_environment_type' )->justReturn( 'local' );
        $this->assertFalse( $this->get_settings_for_tier( 'free' )['telemetry_available'] );
    }

    public function test_yes_from_onboarding_passes_its_source(): void {
        $h = TelemetryHarness::install();
        $this->save_consent( [ 'telemetry_consent' => 'yes', 'telemetry_source' => 'onboarding' ] );

        $this->assertSame( 'yes', $h->options[ Telemetry::OPTION_CONSENT ] );
        $queue = $h->flush();
        $this->assertSame( 'consent_given', $queue[0]['name'] );
        $this->assertSame( 'onboarding', $queue[0]['source'] );
    }

    public function test_yes_from_dashboard_passes_its_source(): void {
        $h = TelemetryHarness::install();
        $this->save_consent( [ 'telemetry_consent' => 'yes', 'telemetry_source' => 'dashboard' ] );

        $this->assertSame( 'yes', $h->options[ Telemetry::OPTION_CONSENT ] );
        $queue = $h->flush();
        $this->assertSame( 'consent_given', $queue[0]['name'] );
        $this->assertSame( 'dashboard', $queue[0]['source'] );
    }

    public function test_yes_with_an_unknown_source_falls_back_to_settings(): void {
        $h = TelemetryHarness::install();
        $this->save_consent( [ 'telemetry_consent' => 'yes', 'telemetry_source' => 'email' ] );
        $this->assertSame( 'settings', $h->flush()[0]['source'] );
    }

    public function test_no_withdraws_and_deletes_the_install_id(): void {
        $h = TelemetryHarness::install();
        $h->consent_yes();
        $this->save_consent( [ 'telemetry_consent' => 'no' ] );
        $this->assertSame( 'no', $h->options[ Telemetry::OPTION_CONSENT ] );
        $this->assertArrayNotHasKey( Telemetry::OPTION_INSTALL_ID, $h->options );
    }

    public function test_no_is_accepted_while_unavailable(): void {
        $h = TelemetryHarness::install(
            [
                Telemetry::OPTION_CONSENT    => 'yes',
                Telemetry::OPTION_INSTALL_ID => TelemetryHarness::INSTALL_ID,
            ]
        );
        Filters\expectApplied( 'plume_telemetry_enabled' )->andReturn( false );
        $this->save_consent( [ 'telemetry_consent' => 'no' ] );
        $this->assertSame( 'no', $h->options[ Telemetry::OPTION_CONSENT ] );
        $this->assertArrayNotHasKey( Telemetry::OPTION_INSTALL_ID, $h->options );
    }

    public function test_yes_is_ignored_while_unavailable(): void {
        $h = TelemetryHarness::install( [], 'development' );
        $this->save_consent( [ 'telemetry_consent' => 'yes' ] );
        $this->assertArrayNotHasKey( Telemetry::OPTION_CONSENT, $h->options );
        $this->assertArrayNotHasKey( Telemetry::OPTION_INSTALL_ID, $h->options );
    }

    public function test_invalid_consent_values_are_ignored(): void {
        $h = TelemetryHarness::install();
        $this->save_consent( [ 'telemetry_consent' => 'unset' ] );
        $this->save_consent( [ 'telemetry_consent' => true ] );
        $this->save_consent( [ 'telemetry_consent' => [ 'yes' ] ] );
        $this->assertArrayNotHasKey( Telemetry::OPTION_CONSENT, $h->options );
    }

    // ── share_usage_stats: managed-service statistics opt-out (#1015) ─────────

    private function stub_rest_sanitize_boolean(): void {
        // Mirrors core: the strings 'false' and '0' are false, everything else is cast.
        Functions\when( 'rest_sanitize_boolean' )->alias(
            fn( $v ) => is_string( $v ) && in_array( strtolower( $v ), [ 'false', '0', '' ], true ) ? false : (bool) $v
        );
    }

    public function test_get_settings_share_usage_stats_defaults_to_true(): void {
        $stored = [];
        $this->stub_voice_options( $stored );

        $data = $this->make_voice_controller()->get_settings( new \WP_REST_Request() )->data;

        $this->assertTrue( $data['share_usage_stats'] );
    }

    /**
     * @dataProvider share_usage_stats_inputs
     * @param mixed $input    Posted value.
     * @param bool  $expected Value stored and read back.
     */
    public function test_save_then_get_round_trips_share_usage_stats( $input, bool $expected ): void {
        $stored = [];
        $this->stub_voice_options( $stored );
        $this->stub_rest_sanitize_boolean();
        $controller = $this->make_voice_controller();

        $this->post_voice( $controller, [ 'share_usage_stats' => $input ] );

        $this->assertSame( $expected ? 1 : 0, $stored['plume_share_usage_stats'] );
        $this->assertSame( $expected, $controller->get_settings( new \WP_REST_Request() )->data['share_usage_stats'] );
    }

    /** @return array<string,array{0:mixed,1:bool}> */
    public static function share_usage_stats_inputs(): array {
        return [
            'bool false'   => [ false, false ],
            'string false' => [ 'false', false ],
            'string 0'     => [ '0', false ],
            'bool true'    => [ true, true ],
            'string true'  => [ 'true', true ],
        ];
    }

    /**
     * Regression: core's update_option() returns early when the new value is
     * identical to get_option(), which is false for a never-saved option. The
     * opt-out must still be written on such sites (every existing install).
     */
    public function test_opt_out_is_written_when_option_was_never_saved(): void {
        $stored = [];
        $this->stub_voice_options( $stored );
        $this->stub_rest_sanitize_boolean();
        Functions\when( 'update_option' )->alias( function( $k, $v ) use ( &$stored ) {
            $old = array_key_exists( $k, $stored ) ? $stored[ $k ] : false;
            if ( $v === $old ) {
                return false;
            }
            $stored[ $k ] = $v;
            return true;
        } );
        $controller = $this->make_voice_controller();

        $this->post_voice( $controller, [ 'share_usage_stats' => false ] );

        $this->assertArrayHasKey( 'plume_share_usage_stats', $stored );
        $this->assertFalse( $controller->get_settings( new \WP_REST_Request() )->data['share_usage_stats'] );
    }

    public function test_save_without_share_usage_stats_leaves_option_untouched(): void {
        $stored = [ 'plume_share_usage_stats' => 0 ];
        $this->stub_voice_options( $stored );

        $this->post_voice( $this->make_voice_controller(), [ 'default_provider' => 'claude' ] );

        $this->assertSame( 0, $stored['plume_share_usage_stats'] );
    }

    /**
     * Save a request against stored options and return what was written.
     *
     * @param array<string,mixed> $params  Request body.
     * @param array<string,mixed> $options Stored options.
     * @return array<string,mixed> Option name => value written.
     */
    private function saved_by( array $params, array $options ): array {
        $written = [];
        Functions\when( 'get_option' )->alias(
            static function ( $key, $default = false ) use ( $options, &$written ) {
                return $written[ $key ] ?? $options[ $key ] ?? $default;
            }
        );
        Functions\when( 'update_option' )->alias(
            static function ( $key, $value ) use ( &$written ) {
                $written[ $key ] = $value;
                return true;
            }
        );
        Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => $v );

        $request = new \WP_REST_Request( 'POST', '/plume/v1/settings' );
        $request->set_body_params( $params );
        ( new SettingsRestController() )->save_settings( $request );

        return $written;
    }

    /**
     * @since NEXT_VERSION
     */
    public function test_save_settings_stores_the_chat_model(): void {
        $written = $this->saved_by( [ 'chat_model' => 'claude-opus-5-5' ], [] );

        $this->assertSame( 'claude-opus-5-5', $written['plume_chat_model'] );
    }

    /**
     * A model belongs to one provider, so another provider starts from its own default.
     *
     * @since NEXT_VERSION
     */
    public function test_changing_the_default_provider_clears_the_chat_model(): void {
        $options = [
            'plume_default_provider' => 'claude',
            'plume_chat_model'       => 'claude-opus-5-5',
        ];

        $this->assertSame( '', $this->saved_by( [ 'default_provider' => 'openai' ], $options )['plume_chat_model'] );
        $this->assertArrayNotHasKey( 'plume_chat_model', $this->saved_by( [ 'default_provider' => 'claude' ], $options ) );
        $this->assertSame(
            'gpt-6-sol',
            $this->saved_by(
                [
                    'default_provider' => 'openai',
                    'chat_model'       => 'gpt-6-sol',
                ],
                $options
            )['plume_chat_model']
        );
    }

    /**
     * Claude answers there whatever the default provider is.
     *
     * @since NEXT_VERSION
     */
    public function test_a_connected_claude_account_keeps_the_chat_model(): void {
        $options = [
            'plume_connection'       => 'connected',
            'plume_default_provider' => 'claude',
            'plume_chat_model'       => 'claude-haiku-5-5',
        ];

        $this->assertArrayNotHasKey( 'plume_chat_model', $this->saved_by( [ 'default_provider' => 'openai' ], $options ) );
    }

    /**
     * @since NEXT_VERSION
     */
    public function test_get_settings_returns_the_chat_model(): void {
        Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => $v );
        Functions\when( 'sanitize_textarea_field' )->alias( static fn( $v ) => $v );
        Functions\when( 'get_post_types' )->justReturn( [] );
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        $controller = $this->make_controller_with_tier( 'free' );
        Functions\when( 'get_option' )->alias(
            static fn( $key, $default = false ) => 'plume_chat_model' === $key ? 'claude-opus-5-5' : $default
        );

        $this->assertSame( 'claude-opus-5-5', $controller->get_settings( new \WP_REST_Request() )->data['chat_model'] );
    }
}
