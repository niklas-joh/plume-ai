<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Core;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Core\ModuleRegistry;
use PHPUnit\Framework\TestCase;

class ModuleRegistryTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
    }

    protected function tearDown(): void {
        Monkey\tearDown();
        parent::tearDown();
    }

    public function test_module_is_enabled_by_default_for_free_modules(): void {
        Functions\when( 'get_option' )->justReturn( [] );
        $registry = new ModuleRegistry();
        $this->assertTrue( $registry->is_enabled( 'chat' ) );
        $this->assertTrue( $registry->is_enabled( 'usage' ) );
    }

    public function test_module_can_be_disabled(): void {
        Functions\when( 'get_option' )->justReturn( [ 'chat' => false ] );
        $registry = new ModuleRegistry();
        $this->assertFalse( $registry->is_enabled( 'chat' ) );
    }

    public function test_unknown_module_returns_false(): void {
        Functions\when( 'get_option' )->justReturn( [] );
        $registry = new ModuleRegistry();
        $this->assertFalse( $registry->is_enabled( 'nonexistent_module' ) );
    }

    public function test_get_all_modules_returns_expected_keys(): void {
        Functions\when( 'get_option' )->justReturn( [] );
        $registry = new ModuleRegistry();
        $modules  = $registry->get_all();
        $expected = [ 'chat', 'seo', 'images', 'usage' ];
        foreach ( $expected as $key ) {
            $this->assertArrayHasKey( $key, $modules );
        }
    }

    /**
     * A site that saved Settings before a switch was removed still holds the stale
     * value in the option store, but the removed module must not appear in the registry.
     */
    public function test_saved_switch_for_a_removed_module_is_not_reported(): void {
        Functions\when( 'get_option' )->justReturn( [ 'text_rewrite' => true, 'chat' => false ] );
        $registry = new ModuleRegistry();
        $this->assertArrayNotHasKey( 'text_rewrite', $registry->get_all() );
        $this->assertFalse( $registry->is_enabled( 'chat' ) );
    }

    /**
     * The frontend widget feature ([plume_chat] shortcode) was removed entirely
     * along with the trial tier — this must not silently resurface as a key.
     */
    public function test_get_all_modules_does_not_include_frontend_widget(): void {
        Functions\when( 'get_option' )->justReturn( [] );
        $registry = new ModuleRegistry();
        $modules  = $registry->get_all();
        $this->assertArrayNotHasKey( 'frontend_widget', $modules );
    }

    /**
     * SEO and Images are on by default, like every other module (#1106).
     *
     * @since NEXT_VERSION
     */
    public function test_seo_and_images_are_enabled_by_default(): void {
        Functions\when( 'get_option' )->justReturn( [] );
        $registry = new ModuleRegistry();
        $this->assertTrue( $registry->is_enabled( 'seo' ) );
        $this->assertTrue( $registry->is_enabled( 'images' ) );
    }

    public function test_seo_and_images_can_be_disabled(): void {
        Functions\when( 'get_option' )->justReturn( [ 'seo' => false, 'images' => false ] );
        $registry = new ModuleRegistry();
        $this->assertFalse( $registry->is_enabled( 'seo' ) );
        $this->assertFalse( $registry->is_enabled( 'images' ) );
    }

    // ── maybe_migrate_defaults() ──────────────────────────────────────────────

    /**
     * Stub get_option with the given option values and record update_option calls.
     *
     * @param array<string, mixed> $options Option name => stored value.
     * @return \ArrayObject<string, mixed> Option name => value written.
     */
    private function stub_options( array $options ): \ArrayObject {
        $written = new \ArrayObject();
        Functions\when( 'get_option' )->alias(
            static fn( string $key, $default = false ) => array_key_exists( $key, $options ) ? $options[ $key ] : $default
        );
        Functions\when( 'update_option' )->alias(
            static function ( string $key, $value ) use ( $written ): bool {
                $written[ $key ] = $value;
                return true;
            }
        );
        return $written;
    }

    /**
     * Saving Settings used to store seo/images as false explicitly, because they
     * were off by default. Both false is that old default, so the keys are removed
     * and the new default (on) applies.
     *
     * @since NEXT_VERSION
     */
    public function test_migration_clears_seo_and_images_when_both_are_false(): void {
        $written = $this->stub_options(
            [ 'plume_modules' => [ 'chat' => false, 'seo' => false, 'images' => false, 'usage' => true ] ]
        );

        ModuleRegistry::maybe_migrate_defaults();

        $this->assertSame( [ 'chat' => false, 'usage' => true ], $written['plume_modules'] );
        $this->assertTrue( $written[ ModuleRegistry::DEFAULTS_MARKER ] );
    }

    /**
     * One of the two switched on means the admin chose these values: keep them.
     *
     * @since NEXT_VERSION
     */
    public function test_migration_leaves_the_option_alone_when_one_is_true(): void {
        $written = $this->stub_options(
            [ 'plume_modules' => [ 'seo' => true, 'images' => false ] ]
        );

        ModuleRegistry::maybe_migrate_defaults();

        $this->assertArrayNotHasKey( 'plume_modules', $written->getArrayCopy() );
        $this->assertTrue( $written[ ModuleRegistry::DEFAULTS_MARKER ] );
    }

    /**
     * Fresh installs have nothing to migrate but still set the marker.
     *
     * @since NEXT_VERSION
     */
    public function test_migration_sets_marker_without_option(): void {
        $written = $this->stub_options( [] );
        Functions\expect( 'add_option' )->once()->with( 'plume_modules', [], '', true );

        ModuleRegistry::maybe_migrate_defaults();

        $this->assertSame( [ ModuleRegistry::DEFAULTS_MARKER => true ], $written->getArrayCopy() );
    }

    /**
     * Once the marker is set, an admin who later turns both off keeps that choice.
     *
     * @since NEXT_VERSION
     */
    public function test_migration_does_not_run_again_once_the_marker_is_set(): void {
        Functions\when( 'get_option' )->alias(
            static fn( string $key, $default = false ) => match ( $key ) {
                ModuleRegistry::DEFAULTS_MARKER => true,
                'plume_modules'                 => [ 'seo' => false, 'images' => false ],
                default                         => $default,
            }
        );
        Functions\expect( 'update_option' )->never();

        ModuleRegistry::maybe_migrate_defaults();

        $this->addToAssertionCount( 1 );
    }

    /**
     * A site that migrated long ago may never have saved module settings. Reading an option that
     * does not exist costs a query on every request, so an empty autoloaded one is stored.
     *
     * @since NEXT_VERSION
     */
    public function test_a_site_with_no_module_option_gets_an_empty_autoloaded_one(): void {
        $this->stub_options( [ ModuleRegistry::DEFAULTS_MARKER => true ] );
        Functions\expect( 'add_option' )->once()->with( 'plume_modules', [], '', true );

        ModuleRegistry::maybe_migrate_defaults();

        $this->addToAssertionCount( 1 );
    }

    /**
     * Saved module settings are left exactly as they are.
     *
     * @since NEXT_VERSION
     */
    public function test_saved_module_settings_are_never_replaced(): void {
        $written = $this->stub_options(
            [
                'plume_modules'                 => [],
                ModuleRegistry::DEFAULTS_MARKER => true,
            ]
        );
        Functions\expect( 'add_option' )->never();

        ModuleRegistry::maybe_migrate_defaults();

        $this->assertSame( [], $written->getArrayCopy() );
    }
}
