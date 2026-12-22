<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Admin\CommandPalette;

if ( ! defined( 'PLUME_DIR' ) ) {
	define( 'PLUME_DIR', dirname( __DIR__, 3 ) . '/' );
}
if ( ! defined( 'PLUME_URL' ) ) {
	define( 'PLUME_URL', 'http://example.test/wp-content/plugins/plume/' );
}
if ( ! defined( 'PLUME_VERSION' ) ) {
	define( 'PLUME_VERSION', '0.0.0-test' );
}

/**
 * @since NEXT_VERSION
 */
class CommandPaletteTest extends TestCase {

	/** @var array<string, mixed>|null Data passed to wp_localize_script(). */
	private ?array $localised = null;

	/** @var array<int, string>|null Dependencies passed to wp_enqueue_script(). */
	private ?array $deps = null;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->localised = null;
		$this->deps      = null;

		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'http://example.test/wp-admin/' . $path );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'is_network_admin' )->justReturn( false );
		Functions\when( 'wp_set_script_translations' )->justReturn( true );
		Functions\when( 'wp_enqueue_script' )->alias(
			function ( $handle, $src = '', $deps = [] ): void {
				$this->deps = $deps;
			}
		);
		Functions\when( 'wp_localize_script' )->alias(
			function ( $handle, $name, $data ): bool {
				$this->localised = [
					'handle' => $handle,
					'name'   => $name,
					'data'   => $data,
				];
				return true;
			}
		);
		$this->stub_screen( 'dashboard', false );
		\Patchwork\redefine( 'Plume\Content\PostDrafting::is_allowed', static fn(): bool => true );
		$this->stub_modules( [] );
		$this->stub_caps( [ 'edit_posts', 'manage_options' ] );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * @param array<string, bool> $saved Saved `plume_modules` option.
	 */
	private function stub_modules( array $saved ): void {
		Functions\when( 'get_option' )->alias(
			static fn( $key, $default = false ) => 'plume_modules' === $key ? $saved : $default
		);
	}

	/**
	 * @param string[] $caps Capabilities the current user has.
	 */
	private function stub_caps( array $caps ): void {
		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => in_array( $cap, $caps, true ) );
	}

	private function stub_screen( string $base, bool $block_editor ): void {
		$screen = new class( $base, $block_editor ) {
			public function __construct( public string $base, private bool $block_editor ) {}

			public function is_block_editor(): bool {
				return $this->block_editor;
			}
		};
		Functions\when( 'get_current_screen' )->justReturn( $screen );
	}

	public function test_register_hooks_admin_enqueue_scripts(): void {
		CommandPalette::register();
		self::assertSame(
			10,
			has_action( 'admin_enqueue_scripts', [ CommandPalette::class, 'enqueue_assets' ] )
		);
	}

	public function test_enqueue_skips_users_who_cannot_edit_posts(): void {
		$this->stub_caps( [] );

		CommandPalette::enqueue_assets();

		self::assertNull( $this->deps );
		self::assertNull( $this->localised );
	}

	public function test_enqueue_skips_the_network_admin(): void {
		Functions\when( 'is_network_admin' )->justReturn( true );

		CommandPalette::enqueue_assets();

		self::assertNull( $this->deps );
	}

	public function test_enqueue_on_an_admin_screen_depends_on_wp_commands_and_localises_plume_commands(): void {
		CommandPalette::enqueue_assets();

		self::assertContains( 'wp-commands', $this->deps );
		self::assertSame( CommandPalette::HANDLE, $this->localised['handle'] );
		self::assertSame( 'plumeCommands', $this->localised['name'] );
		self::assertFalse( $this->localised['data']['editorSidebar'] );
		self::assertSame( 'http://example.test/wp-admin/admin.php?page=plume', $this->localised['data']['urls']['chat'] );
	}

	public function test_editor_sidebar_is_true_in_the_block_post_editor_with_chat_on(): void {
		$this->stub_screen( 'post', true );

		CommandPalette::enqueue_assets();

		self::assertTrue( $this->localised['data']['editorSidebar'] );
	}

	public function test_editor_sidebar_is_false_in_the_site_editor_even_with_chat_on(): void {
		$this->stub_screen( 'site-editor', true );

		CommandPalette::enqueue_assets();

		self::assertFalse( $this->localised['data']['editorSidebar'] );
	}

	public function test_editor_sidebar_is_false_in_the_classic_editor(): void {
		$this->stub_screen( 'post', false );

		CommandPalette::enqueue_assets();

		self::assertFalse( $this->localised['data']['editorSidebar'] );
	}

	public function test_data_offers_every_url_to_an_administrator(): void {
		$urls = CommandPalette::data()['urls'];

		self::assertSame( 'http://example.test/wp-admin/admin.php?page=plume', $urls['chat'] );
		self::assertSame( 'http://example.test/wp-admin/admin.php?page=plume&plume_starter=write_post', $urls['write'] );
		self::assertSame( 'http://example.test/wp-admin/admin.php?page=plume-calendar', $urls['calendar'] );
		self::assertSame( 'http://example.test/wp-admin/admin.php?page=plume-settings', $urls['settings'] );
		self::assertSame( 'http://example.test/wp-admin/admin.php?page=plume-seo', $urls['seo'] );
		self::assertSame( 'http://example.test/wp-admin/admin.php?page=plume-seo&filter=missing', $urls['seoMissing'] );
		self::assertArrayNotHasKey( 'images', $urls );
	}

	public function test_data_empties_chat_and_write_a_post_when_the_chat_module_is_off(): void {
		$this->stub_modules( [ 'chat' => false ] );

		$data = CommandPalette::data( true );

		self::assertSame( '', $data['urls']['chat'] );
		self::assertSame( '', $data['urls']['write'] );
		self::assertFalse( $data['editorSidebar'] );
		self::assertNotSame( '', $data['urls']['seoMissing'] );
	}

	public function test_data_offers_the_calendar_without_any_module(): void {
		$this->stub_modules( [ 'chat' => false ] );

		self::assertNotSame( '', CommandPalette::data()['urls']['calendar'] );
	}

	public function test_data_empties_the_calendar_without_edit_posts(): void {
		$this->stub_caps( [] );

		self::assertSame( '', CommandPalette::data()['urls']['calendar'] );
	}

	public function test_data_empties_settings_without_manage_options(): void {
		$this->stub_caps( [ 'edit_posts' ] );

		$urls = CommandPalette::data()['urls'];

		self::assertSame( '', $urls['settings'] );
		self::assertNotSame( '', $urls['chat'] );
		self::assertNotSame( '', $urls['seoMissing'] );
	}

	public function test_data_empties_every_url_without_edit_posts(): void {
		$this->stub_caps( [] );

		$data = CommandPalette::data( true );

		foreach ( $data['urls'] as $key => $url ) {
			self::assertSame( '', $url, $key );
		}
		self::assertFalse( $data['editorSidebar'] );
	}
}
