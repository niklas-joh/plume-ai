<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Core;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Core\Plugin;
use Plume\Proxy\SiteRegistration;
use Plume\Telemetry\Telemetry;
use PHPUnit\Framework\TestCase;
use Plume\Modules\Images\ImageDrafts;

class PluginTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        // Booting runs ModuleRegistry::maybe_migrate_defaults(), which writes its marker.
        Functions\when( 'update_option' )->justReturn( true );
    }

    protected function tearDown(): void {
        Plugin::reset_instance(); // prevent static state leaking between tests
        Telemetry::reset();
        Monkey\tearDown();
        parent::tearDown();
    }

    public function test_instance_returns_same_object(): void {
        Functions\when( 'get_option' )->justReturn( [] );
        Functions\when( 'add_action' )->justReturn( true );
        Functions\when( 'add_filter' )->justReturn( true );

        $a = Plugin::instance();
        $b = Plugin::instance();
        $this->assertSame( $a, $b );
    }

    public function test_activate_seeds_write_tools_via_add_option(): void {
        // activate() must use add_option() — not update_option() — so that an admin
        // who has explicitly disabled write tools will not have their preference reset
        // on subsequent plugin reactivations (add_option is a WP no-op when the key exists).
        Functions\expect( 'add_option' )
            ->once()
            ->with( 'plume_enable_write_tools', true );
        // First-activation timestamp for usage statistics: add_option() never overwrites
        // it, and it is not autoloaded.
        Functions\expect( 'add_option' )
            ->once()
            ->with( Telemetry::OPTION_ACTIVATED_AT, \Mockery::type( 'int' ), '', false );
        $this->addToAssertionCount( 1 );

        Functions\when( 'get_option' )->justReturn( false );
        Functions\when( 'update_option' )->justReturn( true );
        Functions\when( 'flush_rewrite_rules' )->justReturn( null );
        Functions\when( 'get_users' )->justReturn( [] );

        Plugin::activate();
    }

    /**
     * The trial tier no longer exists — activate() must not schedule the
     * plume_trial_check cron event (there is no successor cron event either;
     * zero production users means no upgrade routine is needed).
     */
    public function test_activate_does_not_schedule_trial_check_cron(): void {
        Functions\expect( 'wp_next_scheduled' )->never();
        Functions\expect( 'wp_schedule_event' )->never();

        Functions\when( 'get_option' )->justReturn( false );
        Functions\when( 'add_option' )->justReturn( true );
        Functions\when( 'update_option' )->justReturn( true );
        Functions\when( 'flush_rewrite_rules' )->justReturn( null );
        Functions\when( 'get_users' )->justReturn( [] );

        Plugin::activate();
        $this->addToAssertionCount( 1 );
    }

    /**
     * activate() no longer schedules plume_trial_check, but deactivate() must
     * still defensively clear it so installs upgraded from a version that did
     * schedule it shed the now-callback-less orphaned event.
     */
    public function test_deactivate_clears_orphaned_trial_check_cron_and_does_not_fatal(): void {
        Functions\expect( 'wp_clear_scheduled_hook' )->once()->with( 'plume_trial_check' );
        Functions\expect( 'wp_clear_scheduled_hook' )->once()->with( Telemetry::CRON_HOOK );
        Functions\expect( 'wp_clear_scheduled_hook' )->once()->with( ImageDrafts::CRON_HOOK );
        Functions\expect( 'wp_clear_scheduled_hook' )->once()->with( \Plume\Runs\RunRetention::CRON_HOOK );
        Functions\expect( 'delete_option' )->once()->with( Telemetry::OPTION_STATE );
        Functions\expect( 'flush_rewrite_rules' )->once();
        // Telemetry is inactive (no consent), so deactivation sends nothing.
        Functions\expect( 'wp_remote_post' )->never();

        Plugin::deactivate();
        $this->addToAssertionCount( 1 );
    }

    /**
     * Booting the plugin wires the opt-in usage events, the upgrade redirect, the
     * privacy text and the client event route.
     */
    public function test_init_hooks_registers_telemetry(): void {
        $registered = [];
        Functions\when( 'add_action' )->alias(
            static function ( $hook, $callback = null ) use ( &$registered ) {
                $registered[] = [ $hook, $callback ];
                return true;
            }
        );
        Functions\when( 'get_option' )->justReturn( [] );
        Functions\when( 'add_filter' )->justReturn( true );

        Plugin::instance();

        $this->assertContains( [ 'shutdown', [ Telemetry::class, 'persist' ] ], $registered );
        $this->assertContains( [ Telemetry::CRON_HOOK, [ Telemetry::class, 'send' ] ], $registered );
        $this->assertContains( [ 'admin_post_plume_upgrade', [ \Plume\Telemetry\UpgradeRedirect::class, 'handle' ] ], $registered );
        $this->assertContains( [ 'plume_register_rest_routes', [ \Plume\Telemetry\EventsRestController::class, 'register_routes' ] ], $registered );
        $this->assertFalse( Telemetry::is_active() );
    }

    /**
     * Settings must stay reachable while Chat is off, or it could not be turned on again.
     *
     * @since NEXT_VERSION
     */
    public function test_init_hooks_registers_the_settings_routes_with_chat_off(): void {
        $registered = [];
        Functions\when( 'add_action' )->alias(
            static function ( $hook, $callback = null ) use ( &$registered ) {
                $registered[] = [ $hook, $callback ];
                return true;
            }
        );
        Functions\when( 'get_option' )->alias(
            static fn( $key, $default = false ) => 'plume_modules' === $key ? [ 'chat' => false ] : $default
        );
        Functions\when( 'add_filter' )->justReturn( true );

        Plugin::instance();

        $settings = array_filter(
            $registered,
            static fn( array $entry ): bool => 'plume_register_rest_routes' === $entry[0]
                && is_array( $entry[1] )
                && $entry[1][0] instanceof \Plume\Modules\Chat\SettingsRestController
        );
        $this->assertCount( 1, $settings );
    }

    /**
     * The schema upgrade runs for admin/cron (init) and REST (rest_api_init) requests;
     * Schema::maybe_upgrade() itself skips the front end.
     *
     * @since NEXT_VERSION
     */
    public function test_init_hooks_registers_the_schema_upgrade(): void {
        $registered = [];
        Functions\when( 'add_action' )->alias(
            static function ( $hook, $callback = null ) use ( &$registered ) {
                $registered[] = [ $hook, $callback ];
                return true;
            }
        );
        Functions\when( 'get_option' )->justReturn( [] );
        Functions\when( 'add_filter' )->justReturn( true );

        Plugin::instance();

        $this->assertContains( [ 'init', [ \Plume\DB\Schema::class, 'maybe_upgrade' ] ], $registered );
        $this->assertContains( [ 'rest_api_init', [ \Plume\DB\Schema::class, 'maybe_upgrade' ] ], $registered );
    }

    /**
     * Compliance guard (WP.org Guideline 7 — no phoning home without consent):
     * booting the plugin must NOT hook SiteRegistration::maybe_register on
     * admin_init. Registering there would transmit the site URL to the proxy
     * before the admin takes any AI action. Registration is scheduled lazily on
     * shutdown of the first user-initiated proxy request instead, so silently
     * re-adding the eager hook in a future refactor must fail this test.
     */
    public function test_init_hooks_does_not_register_site_registration_on_admin_init(): void {
        $registered = [];
        Functions\when( 'add_action' )->alias(
            static function ( $hook, $callback = null ) use ( &$registered ) {
                $registered[] = [ $hook, $callback ];
                return true;
            }
        );
        Functions\when( 'get_option' )->justReturn( [] );
        Functions\when( 'add_filter' )->justReturn( true );

        Plugin::instance();

        $this->assertNotContains(
            [ 'admin_init', [ SiteRegistration::class, 'maybe_register' ] ],
            $registered,
            'SiteRegistration::maybe_register must not be hooked on admin_init (WP.org Guideline 7).'
        );
    }

    /**
     * Collect the callbacks hooked while booting with the given plume_modules value.
     *
     * @param array<string, bool> $modules Stored module state.
     * @return array<int, array{0: string, 1: mixed}>
     */
    private function boot_with_modules( array $modules ): array {
        $registered = [];
        Functions\when( 'add_action' )->alias(
            static function ( $hook, $callback = null ) use ( &$registered ) {
                $registered[] = [ $hook, $callback ];
                return true;
            }
        );
        Functions\when( 'add_filter' )->justReturn( true );
        Functions\when( 'get_option' )->alias(
            static fn( $key, $default = false ) => match ( $key ) {
                'plume_modules'                                => $modules,
                \Plume\Core\ModuleRegistry::DEFAULTS_MARKER => true,
                default                                        => $default,
            }
        );

        Plugin::instance();

        return $registered;
    }

    /**
     * SEO and Images register their routes, assets and the REST field by default.
     *
     * @since NEXT_VERSION
     */
    public function test_seo_and_images_modules_register_when_enabled(): void {
        $registered = $this->boot_with_modules( [] );

        $this->assertContains( [ 'rest_api_init', [ \Plume\Modules\Seo\SeoModule::class, 'register_routes' ] ], $registered );
        $this->assertContains( [ 'rest_api_init', [ \Plume\Modules\Seo\SeoModule::class, 'register_seo_status_field' ] ], $registered );
        $this->assertContains( [ 'rest_api_init', [ \Plume\Modules\Images\ImagesModule::class, 'register_routes' ] ], $registered );
    }

    /**
     * A disabled module registers nothing, so its routes 404 and its assets and
     * the plume_seo_status field are absent (#1106).
     *
     * @since NEXT_VERSION
     */
    public function test_seo_and_images_modules_do_not_register_when_disabled(): void {
        $registered = $this->boot_with_modules( [ 'seo' => false, 'images' => false ] );

        $callbacks = array_column( $registered, 1 );
        foreach ( $callbacks as $callback ) {
            if ( is_array( $callback ) ) {
                $this->assertNotContains(
                    $callback[0],
                    [ \Plume\Modules\Seo\SeoModule::class, \Plume\Modules\Images\ImagesModule::class ]
                );
            }
        }
    }

    /**
     * The defaults migration runs before the registry is read, so an upgraded
     * site sees SEO and Images on in the same request.
     *
     * @since NEXT_VERSION
     */
    public function test_boot_migrates_old_module_defaults_before_reading_them(): void {
        $stored = [ 'seo' => false, 'images' => false ];
        $marker = false;
        Functions\when( 'add_action' )->justReturn( true );
        Functions\when( 'add_filter' )->justReturn( true );
        Functions\when( 'get_option' )->alias(
            static function ( $key, $default = false ) use ( &$stored, &$marker ) {
                if ( 'plume_modules' === $key ) {
                    return $stored;
                }
                if ( \Plume\Core\ModuleRegistry::DEFAULTS_MARKER === $key ) {
                    return $marker;
                }
                return $default;
            }
        );
        Functions\when( 'update_option' )->alias(
            static function ( $key, $value ) use ( &$stored, &$marker ) {
                if ( 'plume_modules' === $key ) {
                    $stored = $value;
                }
                if ( \Plume\Core\ModuleRegistry::DEFAULTS_MARKER === $key ) {
                    $marker = $value;
                }
                return true;
            }
        );

        $plugin = Plugin::instance();

        $this->assertTrue( $plugin->modules()->is_enabled( 'seo' ) );
        $this->assertTrue( $plugin->modules()->is_enabled( 'images' ) );
        $this->assertTrue( $marker );
    }
}
