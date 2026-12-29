<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Editor;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Modules\Editor\EditorModule;
use PHPUnit\Framework\TestCase;

class EditorModuleTest extends TestCase {

    /**
     * Dependencies passed to wp_enqueue_script() for the plume-editor handle.
     *
     * @since NEXT_VERSION
     * @var string[]
     */
    private array $editor_script_deps = [];

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        $this->editor_script_deps = [];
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
    private function localised_data( string $screen = 'post' ): array {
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
                'wp_enqueue_style'           => null,
                'wp_style_add_data'          => null,
                'wp_set_script_translations' => true,
                'wp_create_nonce'            => 'nonce',
                'rest_url'                   => 'http://example.test/wp-json/plume/v1',
                'esc_url_raw'                => null,
                'get_bloginfo'               => 'Test site',
                'wp_get_word_count_type'     => 'characters_excluding_spaces',
                'wp_get_abilities'           => [],
                'get_current_user_id'        => 1,
                'get_user_meta'              => '10',
                'get_transient'              => false,
                'set_transient'              => true,
            ]
        );
        // A user who may publish posts but not pages.
        Functions\when( 'current_user_can' )->alias( static fn( string $cap ): bool => 'publish_pages' !== $cap );
        // No such page, so no change box is offered.
        Functions\when( 'get_post' )->justReturn( null );
        Functions\when( 'get_current_screen' )->justReturn( (object) [ 'base' => $screen ] );
        Functions\when( 'get_post_type_object' )->alias(
            static fn( string $type ): object => (object) [
                'cap' => (object) [
                    'create_posts'  => "edit_{$type}s",
                    'publish_posts' => "publish_{$type}s",
                ],
            ]
        );
        Functions\when( 'wp_enqueue_script' )->alias(
            function ( string $handle, string $src = '', array $deps = [] ): void {
                if ( 'plume-editor' === $handle ) {
                    $this->editor_script_deps = $deps;
                }
            }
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

    public function test_the_chat_column_is_offered_on_both_editors(): void {
        self::assertTrue( $this->localised_data( 'post' )['chatColumn'] );
        self::assertTrue( $this->localised_data( 'site-editor' )['chatColumn'] );
    }

    public function test_the_site_editor_offers_the_picked_part_though_no_page_is_known_yet(): void {
        self::assertTrue( $this->localised_data( 'site-editor' )['changesPost'] );
    }

    public function test_the_chat_column_is_not_offered_on_the_widgets_screen(): void {
        self::assertFalse( $this->localised_data( 'widgets' )['chatColumn'] );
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

    /**
     * The review in the sidebar offers "Published" only to someone who may publish.
     *
     * @since NEXT_VERSION
     */
    public function test_localises_which_post_types_the_user_may_publish(): void {
        $data = $this->localised_data();

        self::assertSame(
            [
                'post' => true,
                'page' => false,
            ],
            $data['publishCaps']
        );
    }

    /**
     * The review in the sidebar counts a rewrite in the unit of the site language.
     *
     * @since NEXT_VERSION
     */
    public function test_localises_the_word_count_type(): void {
        $data = $this->localised_data();

        self::assertSame( 'characters_excluding_spaces', $data['wordCountType'] );
    }

    /**
     * Asserts the editor script depends on wp-editor and not wp-edit-post.
     *
     * @since NEXT_VERSION
     */
    public function test_editor_script_depends_on_wp_editor_not_wp_edit_post(): void {
        $this->localised_data();

        self::assertContains( 'wp-editor', $this->editor_script_deps );
        self::assertNotContains( 'wp-edit-post', $this->editor_script_deps );
    }
}
