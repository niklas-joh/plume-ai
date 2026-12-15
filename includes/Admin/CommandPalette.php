<?php
/**
 * Adds Plume's commands to the WordPress command palette.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Core\ModuleRegistry;

/**
 * Enqueues the bundle that registers Plume's command palette entries.
 *
 * Since WordPress 6.9 the palette is on every admin screen, so one
 * `admin_enqueue_scripts` callback covers the dashboard, the Plume screens
 * and the editors. Each command's URL is computed here, emptied when the
 * user cannot open that screen or its module is off, so the palette offers
 * what the menu offers.
 *
 * @since 2.3.0
 */
final class CommandPalette {

	/**
	 * Script handle of the commands bundle.
	 *
	 * @since 2.3.0
	 * @var string
	 */
	public const HANDLE = 'plume-commands';

	/**
	 * Register WordPress hooks.
	 *
	 * @since 2.3.0
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue_assets' ] );
	}

	/**
	 * Enqueue the commands bundle and its data for users who can edit posts.
	 *
	 * @since 2.3.0
	 * @return void
	 */
	public static function enqueue_assets(): void {
		// Plume's screens are per site; the network admin has none of them.
		if ( is_network_admin() || ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$asset_file = PLUME_DIR . 'assets/commands/index.asset.php';
		$asset      = file_exists( $asset_file )
			? require $asset_file
			: [
				'dependencies' => [],
				'version'      => PLUME_VERSION,
			];

		wp_enqueue_script(
			self::HANDLE,
			PLUME_URL . 'assets/commands/index.js',
			array_values( array_unique( array_merge( $asset['dependencies'], [ 'wp-commands', 'wp-data', 'wp-element', 'wp-i18n' ] ) ) ),
			$asset['version'],
			true
		);

		wp_set_script_translations( self::HANDLE, 'plume', PLUME_DIR . 'languages' );

		$screen      = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post_editor = $screen && 'post' === $screen->base && $screen->is_block_editor();

		// A separate global: Plume screens already localise `plumeData`, and a
		// second localisation under that name would overwrite theirs.
		wp_localize_script( self::HANDLE, 'plumeCommands', self::data( $post_editor ) );
	}

	/**
	 * Data the commands bundle needs, for the current user.
	 *
	 * The URLs are nested, and wp_localize_script() only decodes top-level
	 * scalars, so they use esc_url_raw() (see AdminMenu::flow_urls()).
	 *
	 * @since 2.3.0
	 * @param bool $post_editor Whether the current screen is the block-based post editor.
	 * @return array{urls: array{chat: string, generator: string, calendar: string, settings: string, seo: string, seoMissing: string}, editorSidebar: bool}
	 *         Screen URLs ('' when unavailable) and whether "Ask Plume" can open the editor sidebar.
	 */
	public static function data( bool $post_editor = false ): array {
		$modules  = new ModuleRegistry();
		$can_edit = current_user_can( 'edit_posts' );
		$chat     = $can_edit && $modules->is_enabled( 'chat' );
		$seo      = AdminMenu::flow_urls()['seo'];

		return [
			'urls'          => [
				'chat'       => $chat ? esc_url_raw( admin_url( 'admin.php?page=plume-chat' ) ) : '',
				'generator'  => $can_edit && $modules->is_enabled( 'generator' )
					? esc_url_raw( admin_url( 'admin.php?page=plume-generator' ) )
					: '',
				'calendar'   => $can_edit ? esc_url_raw( admin_url( 'admin.php?page=plume-calendar' ) ) : '',
				'settings'   => AdminMenu::settings_url(),
				'seo'        => $seo,
				// `filter` matches SEO_FILTER_PARAM in src/seo/SeoApp.jsx.
				'seoMissing' => '' !== $seo ? esc_url_raw( admin_url( 'admin.php?page=plume-seo&filter=missing' ) ) : '',
			],
			// The editor sidebar is registered by EditorModule, which only loads with chat.
			'editorSidebar' => $chat && $post_editor,
		];
	}
}
