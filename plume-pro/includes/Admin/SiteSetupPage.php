<?php
/**
 * The screen that sets up a new site.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Admin;

use Plume\Extension\Pages;
use Plume\Pro\SiteSetup\SetupStore;
use Plume\Pro\SiteSetup\SiteSetup;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The guided set-up of a new site: a page without a menu entry, reached from the card on the chat
 * home and from Plume Pro's row on the Plugins screen. What it shows comes from the set-up's routes.
 *
 * @since NEXT_VERSION
 */
final class SiteSetupPage {

	/**
	 * Page slug, under the Plume menu.
	 *
	 * @since NEXT_VERSION
	 */
	public const SLUG = 'plume-site-setup';

	/**
	 * The page's hook suffix, once it is added.
	 *
	 * @var string
	 */
	private static string $hook = '';

	/**
	 * Hook the page, its assets and the link on the Plugins screen.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register(): void {
		\add_action( 'admin_menu', [ self::class, 'add_menu' ], 20 );
		\add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue' ] );
		\add_filter( 'plugin_action_links', [ self::class, 'action_links' ], 10, 2 );
	}

	/**
	 * Address of the screen.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public static function url(): string {
		return \admin_url( 'admin.php?page=' . self::SLUG );
	}

	/**
	 * Add the page. Menu::hide_unlisted() takes its entry out of the visible menu.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function add_menu(): void {
		$title      = \__( 'Set up my site', 'plume-pro' );
		self::$hook = (string) \add_submenu_page( 'plume', $title, $title, 'edit_pages', self::SLUG, [ self::class, 'render' ] );
	}

	/**
	 * Load the script and style of the screen, and the design window with them.
	 *
	 * @since NEXT_VERSION
	 * @param string $hook Hook suffix of the screen being loaded.
	 * @return void
	 */
	public static function enqueue( $hook ): void {
		if ( '' === self::$hook || $hook !== self::$hook || ! SiteSetup::may_use() ) {
			return;
		}

		$asset_file = PLUME_PRO_DIR . 'assets/build/site-setup/index.asset.php';
		$asset      = file_exists( $asset_file )
			? require $asset_file
			: [
				'dependencies' => [],
				'version'      => PLUME_PRO_VERSION,
			];

		\wp_enqueue_script( self::SLUG, \plugins_url( 'assets/build/site-setup/index.js', PLUME_PRO_FILE ), $asset['dependencies'], $asset['version'], true );
		\wp_set_script_translations( self::SLUG, 'plume-pro', PLUME_PRO_DIR . 'languages' );
		\wp_localize_script( self::SLUG, 'plumeData', [ 'setup' => self::data() ] );
		\wp_enqueue_style( self::SLUG, \plugins_url( 'assets/build/site-setup/index.css', PLUME_PRO_FILE ), [ 'wp-components' ], $asset['version'] );
		\wp_style_add_data( self::SLUG, 'rtl', 'replace' );

		$designer = Pages::designer();
		if ( '' !== $designer ) {
			\wp_enqueue_script( $designer );
			\wp_enqueue_style( $designer );
		}
	}

	/**
	 * The addresses the screen links to.
	 *
	 * @since NEXT_VERSION
	 * @return array{chatUrl: string, footerUrl: string}
	 */
	public static function data(): array {
		return [
			'chatUrl'   => \esc_url_raw( \admin_url( 'admin.php?page=plume' ) ),
			'footerUrl' => \current_user_can( 'edit_theme_options' )
				? \esc_url_raw( \admin_url( 'site-editor.php?p=%2Fpattern&postType=wp_template_part&categoryId=footer' ) )
				: '',
		];
	}

	/**
	 * Output the mount point.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function render(): void {
		// The menu already gates the screen; publishing pages is needed too.
		if ( ! SiteSetup::may_use() ) {
			\wp_die( \esc_html__( 'You are not allowed to set up this site.', 'plume-pro' ), 403 );
		}

		// WordPress moves admin notices to just after the line.
		echo '<div class="plume-setup-screen"><hr class="wp-header-end" /><div id="plume-site-setup"></div></div>';
	}

	/**
	 * A way back to the screen from the Plugins screen, while there is something to finish or to
	 * put back. It stays when chat is switched off.
	 *
	 * @since NEXT_VERSION
	 * @param array<int|string, string> $links Links of a plugin's row.
	 * @param string                    $file  Which plugin.
	 * @return array<int|string, string>
	 */
	public static function action_links( $links, $file ): array {
		$links = (array) $links;
		if ( \plugin_basename( PLUME_PRO_FILE ) === $file && SiteSetup::may_use() && ( null !== SetupStore::read() || null !== SetupStore::read_record() ) ) {
			$links[] = sprintf( '<a href="%s">%s</a>', \esc_url( self::url() ), \esc_html__( 'Set up my site', 'plume-pro' ) );
		}

		return $links;
	}
}
