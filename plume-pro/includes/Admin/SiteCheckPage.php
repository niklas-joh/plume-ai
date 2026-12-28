<?php
/**
 * The Site check screen.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Admin;

use Plume\Pro\SiteCheck\SiteCheck;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A screen reached from the chat home, with no menu item of its own.
 *
 * @since NEXT_VERSION
 */
final class SiteCheckPage {

	public const SLUG = 'plume-site-check';

	/**
	 * The hook suffix WordPress gave the page.
	 *
	 * @var string
	 */
	private static string $hook = '';

	/**
	 * Hook the page and its assets.
	 *
	 * @since NEXT_VERSION
	 */
	public static function register(): void {
		\add_action( 'admin_menu', [ self::class, 'add_menu' ], 20 );
		\add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue' ] );
	}

	/**
	 * Add the page. Menu takes it out of the list again.
	 *
	 * @since NEXT_VERSION
	 */
	public static function add_menu(): void {
		$title      = \__( 'Site check', 'plume-pro' );
		self::$hook = (string) \add_submenu_page( 'plume', $title, $title, 'edit_others_pages', self::SLUG, [ self::class, 'render' ] );
	}

	/**
	 * Load the screen's script and style.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param mixed $hook The screen being loaded.
	 */
	public static function enqueue( $hook ): void {
		if ( '' === self::$hook || $hook !== self::$hook || ! SiteCheck::may_use() ) {
			return;
		}

		$asset_file = PLUME_PRO_DIR . 'assets/build/site-check/index.asset.php';
		$asset      = file_exists( $asset_file )
			? require $asset_file
			: [
				'dependencies' => [],
				'version'      => PLUME_PRO_VERSION,
			];

		\wp_enqueue_script( self::SLUG, \plugins_url( 'assets/build/site-check/index.js', PLUME_PRO_FILE ), $asset['dependencies'], $asset['version'], true );
		\wp_set_script_translations( self::SLUG, 'plume-pro', PLUME_PRO_DIR . 'languages' );
		\wp_enqueue_style( self::SLUG, \plugins_url( 'assets/build/site-check/index.css', PLUME_PRO_FILE ), [ 'wp-components' ], $asset['version'] );
		\wp_style_add_data( self::SLUG, 'rtl', 'replace' );
	}

	/**
	 * Print the screen's root.
	 *
	 * @since NEXT_VERSION
	 */
	public static function render(): void {
		if ( ! SiteCheck::may_use() ) {
			\wp_die( \esc_html__( 'You are not allowed to check this site.', 'plume-pro' ), 403 );
		}

		// WordPress moves admin notices to just after the line.
		echo '<div class="plume-check-screen"><hr class="wp-header-end" /><div id="plume-site-check"></div></div>';
	}
}
