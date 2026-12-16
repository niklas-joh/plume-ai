<?php
/**
 * Registers the Plume admin menu and sub-menu pages.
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
 * Registers the top-level Plume admin menu and all sub-menu pages.
 *
 * The 'Upgrade' sub-menu is conditionally added only for free sites and only
 * administrators see it; Pro users see a clean menu without the upsell entry.
 */
class AdminMenu {

	/**
	 * Register all admin menu and sub-menu pages via WordPress hooks.
	 *
	 * @since 1.0.0
	 * @since 2.3.0 Upgrade needs `manage_options`; SEO and Images are listed only while enabled.
	 * @return void
	 */
	public static function register(): void {
		$modules = new ModuleRegistry();

		add_menu_page(
			__( 'Plume AI — Write and Design', 'plume' ),
			__( 'Plume AI', 'plume' ),
			'edit_posts',
			'plume',
			[ DashboardPage::class, 'render' ],
			self::get_menu_icon(),
			30
		);

		// First submenu entry must share parent slug — WordPress uses it to rename
		// the parent item in the submenu list. Label it "Dashboard".
		add_submenu_page( 'plume', __( 'Dashboard', 'plume' ), __( 'Dashboard', 'plume' ), 'edit_posts', 'plume', [ DashboardPage::class, 'render' ] );
		add_submenu_page( 'plume', __( 'Chat', 'plume' ), __( 'Chat', 'plume' ), 'edit_posts', 'plume-chat', [ ChatPage::class, 'render' ] );
		add_submenu_page( 'plume', __( 'Generator', 'plume' ), __( 'Generator', 'plume' ), 'edit_posts', 'plume-generator', [ GeneratorPage::class, 'render' ] );
		add_submenu_page( 'plume', __( 'Calendar', 'plume' ), __( 'Calendar', 'plume' ), 'edit_posts', 'plume-calendar', [ CalendarPage::class, 'render' ] );
		// Where proposals from background runs wait for a decision. Listed once something can produce them.
		if ( \Plume\Runs\Inbox::listed() ) {
			add_submenu_page( 'plume', __( 'Activity', 'plume' ), __( 'Activity', 'plume' ), 'edit_posts', 'plume-activity', [ ActivityPage::class, 'render' ] );
		}
		// A disabled module loads no assets or REST routes, so its screen is not listed.
		if ( $modules->is_enabled( 'seo' ) ) {
			add_submenu_page( 'plume', __( 'SEO', 'plume' ), __( 'SEO', 'plume' ), 'edit_posts', 'plume-seo', [ SeoPage::class, 'render' ] );
		}
		if ( $modules->is_enabled( 'images' ) ) {
			add_submenu_page( 'plume', __( 'Images', 'plume' ), __( 'Images', 'plume' ), 'edit_posts', 'plume-images', [ ImagesPage::class, 'render' ] );
		}
		add_submenu_page( 'plume', __( 'Settings', 'plume' ), __( 'Settings', 'plume' ), 'manage_options', 'plume-settings', [ SettingsPage::class, 'render' ] );

		// The Usage screen's REST endpoint needs `manage_options`, so the screen
		// does too. It is only listed while the Usage module (which enqueues its
		// assets and registers the endpoint) is enabled.
		if ( $modules->is_enabled( 'usage' ) ) {
			add_submenu_page( 'plume', __( 'Usage', 'plume' ), __( 'Usage', 'plume' ), 'manage_options', 'plume-usage', [ UsagePage::class, 'render' ] );
		}

		// Changing the site's plan is an administrator task. TierStatusPage::render()
		// checks `manage_options` again in case the page is reached another way.
		$tier = \Plume\Tiers\TierManager::get_user_tier();
		if ( 'free' === $tier ) {
			add_submenu_page(
				'plume',
				__( 'Upgrade', 'plume' ),
				__( 'Upgrade ✦', 'plume' ),
				'manage_options',
				'plume-upgrade',
				[ \Plume\Admin\TierStatusPage::class, 'render' ]
			);
		}
	}

	/**
	 * URL of the Plume settings screen for the current user.
	 *
	 * The settings page needs `manage_options`, while most Plume screens need only
	 * `edit_posts`. Screens that link to Settings use this so that Authors and
	 * Editors are not sent to a "not allowed" page.
	 *
	 * @since 2.2.0
	 * @return string Settings URL, or an empty string when the user cannot open it.
	 */
	public static function settings_url(): string {
		if ( ! current_user_can( 'manage_options' ) ) {
			return '';
		}
		return esc_url_raw( admin_url( 'admin.php?page=plume-settings' ) );
	}

	/**
	 * Admin URLs of the Plume screens that a result can hand off to.
	 *
	 * Shared by every screen that offers a "next step" for a post, so page slugs
	 * live in PHP only. A screen the current user cannot open maps to an empty
	 * string, and the JS omits that link.
	 *
	 * The URLs are nested inside the localised data, and wp_localize_script()
	 * only decodes top-level scalars, so they use esc_url_raw(): esc_url() would
	 * leave `&#038;` in the URL for JS to use as-is.
	 *
	 * A disabled module's screen is not registered, so it maps to '' as well.
	 *
	 * @since 2.3.0
	 * @return array{seo: string, images: string} Screen key => admin URL, or '' when unavailable.
	 */
	public static function flow_urls(): array {
		// Both screens are registered with `edit_posts` in register(), so this one
		// capability check matches what the menu offers. Registration (and this
		// mapping) is also conditional on is_enabled('seo'|'images'), so a disabled
		// module's screen maps to '' even for a user with `edit_posts`.
		$can     = current_user_can( 'edit_posts' );
		$modules = new ModuleRegistry();

		return [
			'seo'    => ( $can && $modules->is_enabled( 'seo' ) ) ? esc_url_raw( admin_url( 'admin.php?page=plume-seo' ) ) : '',
			'images' => ( $can && $modules->is_enabled( 'images' ) ) ? esc_url_raw( admin_url( 'admin.php?page=plume-images' ) ) : '',
		];
	}

	/**
	 * Build the base64-encoded SVG data URI used as the menu icon.
	 *
	 * Inline SVG — Lucide `feather` icon, zinc-400 (#a1a1aa).
	 *
	 * @since 1.0.0
	 * @return string Data URI string suitable for the $icon_url parameter of add_menu_page().
	 */
	private static function get_menu_icon(): string {
		return 'data:image/svg+xml;base64,' . base64_encode( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encoding SVG menu icon for WordPress admin, not obfuscation.
			'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="#a1a1aa" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20.24 12.24a6 6 0 0 0-8.49-8.49L5 10.5V19h8.5z"/><path d="M16 8L2 22"/><path d="M17.5 15H9"/></svg>'
		);
	}
}
