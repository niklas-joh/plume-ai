<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Editor;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Modules\Editor\EditorModule;
use PHPUnit\Framework\TestCase;

class EditorModuleTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
    }

    protected function tearDown(): void {
        Monkey\tearDown();
        parent::tearDown();
    }

    public function test_register_hooks_enqueue_block_editor_assets(): void {
        EditorModule::register();
        self::assertSame(
            10,
            has_action( 'enqueue_block_editor_assets', [ EditorModule::class, 'enqueue_assets' ] )
        );
    }

    /**
     * Runs enqueue_assets() with WordPress stubbed and returns the plumeData array.
     *
     * @return array<string, mixed>
     */
    private function localised_data(): array {
        $captured = [];

        // Not defined by the unit bootstrap; the missing build file makes the module fall back to no dependencies.
        if ( ! defined( 'PLUME_DIR' ) ) {
            define( 'PLUME_DIR', sys_get_temp_dir() . '/plume-editor-module-test/' );
        }
        if ( ! defined( 'PLUME_URL' ) ) {
            define( 'PLUME_URL', 'https://example.test/wp-content/plugins/plume/' );
        }

        Functions\stubs(
            [
                'wp_enqueue_script'          => null,
                'wp_enqueue_style'           => null,
                'wp_set_script_translations' => true,
                'wp_create_nonce'            => 'nonce',
                'rest_url'                   => 'http://example.test/wp-json/plume/v1',
                'esc_url_raw'                => null,
                'get_bloginfo'               => 'Test site',
                'current_user_can'           => true,
                'get_current_user_id'        => 1,
                'get_user_meta'              => '10',
                'get_transient'              => false,
                'set_transient'              => true,
            ]
        );
        Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
        Functions\when( 'admin_url' )->alias( static fn( string $path = '' ): string => 'http://example.test/wp-admin/' . $path );
        Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) => $default );
        Functions\when( 'wp_localize_script' )->alias(
            static function ( $handle, $name, $data ) use ( &$captured ): bool {
                $captured = $data;
                return true;
            }
        );

        $GLOBALS['post'] = (object) [ 'ID' => 12 ];

        try {
            EditorModule::enqueue_assets();
        } finally {
            unset( $GLOBALS['post'] );
        }

        return $captured;
    }

    public function test_inline_rewrite_is_on_by_default(): void {
        $data = $this->localised_data();

        self::assertTrue( $data['inlineRewrite'] );
    }

    public function test_inline_rewrite_can_be_turned_off_with_the_filter(): void {
        Monkey\Filters\expectApplied( 'plume_inline_rewrite' )->once()->with( true )->andReturn( false );

        $data = $this->localised_data();

        self::assertFalse( $data['inlineRewrite'] );
    }
}
