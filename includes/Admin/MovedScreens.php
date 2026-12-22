<?php
/**
 * Screens that moved to Plume's add-on.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Admin;

use Plume\Admin\Concerns\DetectsPlumeAdminPage;
use Plume\Extension\Hooks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Looks after people coming from a version that had the Calendar and Activity screens: their old addresses lead
 * somewhere useful, and a site whose add-on is too old to bring the screens back is told to update it.
 *
 * @since NEXT_VERSION
 */
final class MovedScreens {

	use DetectsPlumeAdminPage;

	/**
	 * Hook the redirects and the notices.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register(): void {
		// Core refuses a page nobody registered before any later hook runs, so the redirect hangs off the refusal.
		// WordPress 7.2 has its own action for a page that does not exist; earlier versions call it denied.
		add_action( 'wp_admin_page_not_found', [ self::class, 'redirect' ] );
		add_action( 'admin_page_access_denied', [ self::class, 'redirect' ] );
		add_action( 'admin_notices', [ self::class, 'render_notices' ] );
	}

	/**
	 * Send an old Calendar or Activity address on, when no plugin has registered the screen.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function redirect(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page detection, no state change.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$to   = [
			'plume-calendar' => 'edit.php?post_type=post&post_status=future&plume_calendar=moved',
			'plume-activity' => 'admin.php?page=plume',
		];
		if ( ! isset( $to[ $page ] ) || self::registered( $page ) || ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		wp_safe_redirect( admin_url( $to[ $page ] ) );
		exit;
	}

	/**
	 * The one line on the posts list after the redirect, and the note that the add-on needs updating.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function render_notices(): void {
		// An add-on that brings the screens back puts its links on the chat home; an older one does not.
		$outdated = defined( 'PLUME_PRO_VERSION' ) && ! has_filter( Hooks::HOME_LINKS ) && current_user_can( 'update_plugins' );

		if ( self::arrived_from_the_calendar() ) {
			printf(
				'<div class="notice notice-info is-dismissible"><p>%s</p></div>',
				esc_html__( 'The Calendar is now part of Plume Pro. Your scheduled posts are listed here and keep their dates.', 'plume' )
			);
		}

		if ( $outdated && ( self::arrived_from_the_calendar() || self::is_plume_admin_page() ) ) {
			printf(
				'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
				esc_html__( 'Update Plume Pro. The Calendar and Plan my week are paused until you do.', 'plume' ),
				esc_url( admin_url( 'plugins.php' ) ),
				esc_html__( 'Go to Plugins', 'plume' )
			);
		}
	}

	/**
	 * Whether any plugin registered an admin page under this slug, for anybody.
	 *
	 * @since NEXT_VERSION
	 * @param string $slug Page slug.
	 * @return bool
	 */
	private static function registered( string $slug ): bool {
		foreach ( array_keys( $GLOBALS['_registered_pages'] ?? [] ) as $hook ) {
			if ( str_ends_with( (string) $hook, '_page_' . $slug ) ) {
				return true;
			}
		}
		// Core leaves a submenu out of the list above when the person lacks its capability.
		foreach ( (array) ( $GLOBALS['_wp_submenu_nopriv'] ?? [] ) as $pages ) {
			if ( isset( $pages[ $slug ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether this is the posts list the old Calendar address leads to.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	private static function arrived_from_the_calendar(): bool {
		global $pagenow;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, chooses whether to show a line.
		return 'edit.php' === $pagenow && isset( $_GET['plume_calendar'] ) && 'moved' === sanitize_key( wp_unslash( $_GET['plume_calendar'] ) );
	}
}
