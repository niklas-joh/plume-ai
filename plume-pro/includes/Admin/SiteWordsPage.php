<?php
/**
 * The screen that checks and changes an address, phone number or email address across the site.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Admin;

use Plume\Pro\SiteWords\SiteWords;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A page without a menu entry, reached from the card in chat and on the chat home. What it shows
 * comes from the routes under `plume-pro/v1/site-words`.
 *
 * @since NEXT_VERSION
 */
final class SiteWordsPage {

	/**
	 * Page slug, under the Plume menu.
	 *
	 * @since NEXT_VERSION
	 */
	public const SLUG = 'plume-site-words';

	/**
	 * The page's hook suffix, once it is added.
	 *
	 * @var string
	 */
	private static string $hook = '';

	/**
	 * Hook the page and its assets.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register(): void {
		\add_action( 'admin_menu', [ self::class, 'add_menu' ], 20 );
		\add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue' ] );
	}

	/**
	 * Add the page. Menu::hide_unlisted() takes its entry out of the visible menu.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function add_menu(): void {
		$title      = \__( 'Change across the site', 'plume-pro' );
		self::$hook = (string) \add_submenu_page( 'plume', $title, $title, 'edit_others_posts', self::SLUG, [ self::class, 'render' ] );
	}

	/**
	 * Load the script and style of the screen.
	 *
	 * @since NEXT_VERSION
	 * @param string $hook Hook suffix of the screen being loaded.
	 * @return void
	 */
	public static function enqueue( $hook ): void {
		if ( '' === self::$hook || $hook !== self::$hook || ! SiteWords::may_use() ) {
			return;
		}

		$asset_file = PLUME_PRO_DIR . 'assets/build/site-words/index.asset.php';
		$asset      = file_exists( $asset_file )
			? require $asset_file
			: [
				'dependencies' => [],
				'version'      => PLUME_PRO_VERSION,
			];

		\wp_enqueue_script( self::SLUG, \plugins_url( 'assets/build/site-words/index.js', PLUME_PRO_FILE ), $asset['dependencies'], $asset['version'], true );
		\wp_set_script_translations( self::SLUG, 'plume-pro', PLUME_PRO_DIR . 'languages' );
		\wp_enqueue_style( self::SLUG, \plugins_url( 'assets/build/site-words/index.css', PLUME_PRO_FILE ), [ 'wp-components' ], $asset['version'] );
		\wp_style_add_data( self::SLUG, 'rtl', 'replace' );
	}

	/**
	 * Output the mount point.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function render(): void {
		if ( ! SiteWords::may_use() ) {
			\wp_die( \esc_html__( 'You are not allowed to change words across this site.', 'plume-pro' ), 403 );
		}

		// WordPress moves admin notices to just after the line.
		echo '<div class="plume-words-screen"><hr class="wp-header-end" /><div id="plume-site-words"></div></div>';
	}
}
