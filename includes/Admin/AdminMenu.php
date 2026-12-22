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
 * Five entries at most: Chat, SEO, Images, Settings and Plan and usage. Other
 * screens keep their address but are not listed.
 */
class AdminMenu {

	/**
	 * Old addresses that now redirect to another screen.
	 */
	private const REDIRECTS = [ 'plume-chat', 'plume-generator', 'plume-upgrade' ];

	/**
	 * Screens that keep their address and are not listed in the menu.
	 */
	private const HIDDEN = [ 'plume-calendar', 'plume-activity' ];

	/**
	 * Register all admin menu and sub-menu pages via WordPress hooks.
	 *
	 * @since 1.0.0
	 * @since 2.3.0 Upgrade needs `manage_options`; SEO and Images are listed only while enabled.
	 * @since NEXT_VERSION Chat is the top-level screen; Dashboard is gone; Usage and Upgrade are one page.
	 * @return void
	 */
	public static function register(): void {
		$modules = new ModuleRegistry();
		$waiting = 0;
		$listed  = \Plume\Runs\Inbox::listed();
		if ( $listed ) {
			$uid     = get_current_user_id();
			$waiting = user_can( $uid, 'edit_posts' ) ? \Plume\Runs\Inbox::waiting_count( $uid ) : 0;
		}

		add_menu_page(
			__( 'Plume AI — Write and Design', 'plume' ),
			__( 'Plume AI', 'plume' ),
			'edit_posts',
			'plume',
			[ ChatPage::class, 'render' ],
			self::get_menu_icon(),
			30
		);

		// First submenu entry must share parent slug — WordPress uses it to rename
		// the parent item in the submenu list. Label it "Chat".
		add_submenu_page( 'plume', __( 'Chat', 'plume' ), $waiting > 0 ? self::chat_menu_title( $waiting ) : __( 'Chat', 'plume' ), 'edit_posts', 'plume', [ ChatPage::class, 'render' ] );

		// A disabled module loads no assets or REST routes, so its screen is not listed.
		if ( $modules->is_enabled( 'seo' ) ) {
			add_submenu_page( 'plume', __( 'SEO', 'plume' ), __( 'SEO', 'plume' ), 'edit_posts', 'plume-seo', [ SeoPage::class, 'render' ] );
		}
		if ( $modules->is_enabled( 'images' ) ) {
			add_submenu_page( 'plume', __( 'Images', 'plume' ), __( 'Images', 'plume' ), 'edit_posts', 'plume-images', [ ImagesPage::class, 'render' ] );
		}
		add_submenu_page( 'plume', __( 'Settings', 'plume' ), __( 'Settings', 'plume' ), 'manage_options', 'plume-settings', [ SettingsPage::class, 'render' ] );

		// Plan, credits and licence. Always listed for administrators, also while the Usage
		// module is off, because it is where the site is connected and a licence is linked.
		add_submenu_page( 'plume', __( 'Plan and usage', 'plume' ), __( 'Plan and usage', 'plume' ), 'manage_options', 'plume-usage', [ UsagePage::class, 'render' ] );

		// Hidden from the menu, still reachable from the home and the command palette.
		add_submenu_page( 'plume', __( 'Calendar', 'plume' ), __( 'Calendar', 'plume' ), 'edit_posts', 'plume-calendar', [ CalendarPage::class, 'render' ] );
		// Where background runs are seen and proposals wait for a decision. Registered once something can produce them.
		if ( $listed ) {
			add_submenu_page( 'plume', __( 'Activity', 'plume' ), __( 'Activity', 'plume' ), 'edit_posts', 'plume-activity', [ ActivityPage::class, 'render' ] );
		}

		// Old addresses. Their `load-` hook redirects before anything is printed; the
		// hook name is the one WordPress returns, because it holds the translated menu title.
		$chat = add_submenu_page( 'plume', __( 'Chat', 'plume' ), __( 'Chat', 'plume' ), 'edit_posts', 'plume-chat', [ ChatPage::class, 'render' ] );
		add_action( 'load-' . $chat, [ self::class, 'redirect_chat' ] );
		$write = add_submenu_page( 'plume', __( 'Chat', 'plume' ), __( 'Chat', 'plume' ), 'edit_posts', 'plume-generator', [ ChatPage::class, 'render' ] );
		add_action( 'load-' . $write, [ self::class, 'redirect_write_post' ] );
		$upgrade = add_submenu_page( 'plume', __( 'Plan and usage', 'plume' ), __( 'Plan and usage', 'plume' ), 'manage_options', 'plume-upgrade', [ UsagePage::class, 'render' ] );
		add_action( 'load-' . $upgrade, [ self::class, 'redirect_upgrade' ] );

		add_action( 'admin_enqueue_scripts', [ self::class, 'hide_redirects' ], 1 );
		add_filter( 'submenu_file', [ self::class, 'hide_entries' ] );
	}

	/**
	 * Take the redirect-only addresses out of the menu.
	 *
	 * Here, at priority 1, because core builds its command palette from the menu at
	 * priority 10 of the same hook. Earlier (`admin_init`) makes the old addresses
	 * fail, and later (`submenu_file`) leaves them in the palette.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function hide_redirects(): void {
		foreach ( self::REDIRECTS as $slug ) {
			remove_submenu_page( 'plume', $slug );
		}
	}

	/**
	 * Take the unlisted screens out of the menu and highlight Chat on them.
	 *
	 * Removed this late, during the menu's own output, so their titles, screen ids and
	 * access checks are worked out as for any listed page. They stay in the command
	 * palette on purpose: it is one way to find them.
	 *
	 * @since NEXT_VERSION
	 * @param string|null $submenu_file The submenu file core would highlight.
	 * @return string|null
	 */
	public static function hide_entries( $submenu_file ) {
		global $plugin_page;

		foreach ( self::HIDDEN as $slug ) {
			remove_submenu_page( 'plume', $slug );
		}

		return in_array( $plugin_page, self::HIDDEN, true ) ? 'plume' : $submenu_file;
	}

	/**
	 * Send the old Chat address to the home, keeping a prompt that was in the link.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function redirect_chat(): void {
		$url = admin_url( 'admin.php?page=plume' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only: the text is passed on to the box and never sent.
		if ( isset( $_GET['plume_prompt'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- as above.
			$url .= '&plume_prompt=' . rawurlencode( sanitize_textarea_field( wp_unslash( $_GET['plume_prompt'] ) ) );
		}
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Send the address of the former post form to the "Write a post" starter in chat,
	 * or to the home where drafting is not offered. A date in the link is kept.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function redirect_write_post(): void {
		$url = ChatPage::write_url();
		if ( '' === $url ) {
			$url = admin_url( 'admin.php?page=plume' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only: it fills a date field and saves nothing.
		} elseif ( isset( $_GET['schedule_at'] ) && is_string( $_GET['schedule_at'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- used only when it is exactly a date and time.
			$when = wp_unslash( $_GET['schedule_at'] );
			if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D', $when ) ) {
				$url .= '&schedule_at=' . rawurlencode( $when );
			}
		}
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Send the old Upgrade address to the plan section of Plan and usage.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function redirect_upgrade(): void {
		wp_safe_redirect( admin_url( 'admin.php?page=plume-usage#plume-plan' ) );
		exit;
	}

	/**
	 * The Chat entry's label in the menu when changes are waiting for the person, with their count.
	 *
	 * WordPress prints a menu title without escaping it, so every piece is escaped here. The count uses
	 * the `update-plugins` classes core already styles. The page title, which is the browser tab, stays plain.
	 *
	 * @since 2.5.0
	 * @param int $waiting Changes waiting for the current person to decide.
	 * @return string HTML for the menu.
	 */
	private static function chat_menu_title( int $waiting ): string {
		$shown = number_format_i18n( $waiting );
		return esc_html__( 'Chat', 'plume' ) . sprintf(
			' <span class="update-plugins count-%1$d"><span class="plugin-count" aria-hidden="true">%2$s</span><span class="screen-reader-text">%3$s</span></span>',
			$waiting,
			esc_html( $shown ),
			esc_html(
				sprintf(
					/* translators: %s: number of changes waiting, already formatted for the locale. */
					_n( '%s change waiting for your review', '%s changes waiting for your review', $waiting, 'plume' ),
					$shown
				)
			)
		);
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
	 * Admin URLs of the screens the chat home links to, and how many changes wait.
	 *
	 * Uses esc_url_raw() for the same reason as flow_urls(). A screen the current
	 * user cannot open, or whose module is off, maps to an empty string.
	 *
	 * @since NEXT_VERSION
	 * @return array{calendar: string, activity: string, usage: string, waiting: int}
	 */
	public static function home_links(): array {
		$can_edit = current_user_can( 'edit_posts' );
		$activity = $can_edit && \Plume\Runs\Inbox::listed();
		$url      = static fn( bool $open, string $slug ): string => $open ? esc_url_raw( admin_url( 'admin.php?page=' . $slug ) ) : '';

		return [
			'calendar' => $url( $can_edit, 'plume-calendar' ),
			'activity' => $url( $activity, 'plume-activity' ),
			'usage'    => $url( current_user_can( 'manage_options' ), 'plume-usage' ),
			'waiting'  => $activity ? \Plume\Runs\Inbox::waiting_count( get_current_user_id() ) : 0,
		];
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
