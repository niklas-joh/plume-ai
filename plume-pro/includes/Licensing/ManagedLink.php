<?php
/**
 * Links this site's Freemius licence to the Plume managed service.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Licensing;

use Plume\Extension\Api;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tells the managed service which Freemius install this site is, so a valid Plume Pro
 * licence gives the site the Pro allowance.
 *
 * Runs when the licence changes, and at most once a day when an administrator opens a
 * Plume screen (never on the front end or from a cron event), as the privacy text says.
 * The service checks the licence with Freemius itself, so nothing here decides who gets
 * the allowance; this class only passes on the install and licence numbers, through the
 * free plugin, which is the only code that holds the site token.
 *
 * @since NEXT_VERSION
 */
final class ManagedLink {

	/**
	 * Transient that holds back the screen-load check for a day after one that reached the service.
	 *
	 * @since NEXT_VERSION
	 */
	public const TRANSIENT = 'plume_pro_link_done';

	/**
	 * Transient that holds back the screen-load check for an hour after a failure.
	 *
	 * @since NEXT_VERSION
	 */
	public const FAILURE_TRANSIENT = 'plume_pro_link_failed';

	/**
	 * Option holding the last answer, for the Account page and support: a reason code, or 'linked'.
	 *
	 * @since NEXT_VERSION
	 */
	public const OPTION_STATUS = 'plume_pro_link_status';

	/**
	 * Hook the checks.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register(): void {
		add_action( 'current_screen', [ self::class, 'on_current_screen' ] );
		$fs = Freemius::instance();
		if ( null !== $fs ) {
			foreach ( [ 'after_license_change', 'after_license_activation', 'after_license_deactivation', 'after_account_connection' ] as $action ) {
				$fs->add_action( $action, [ self::class, 'on_licence_change' ], 10, 2 );
			}
		}
	}

	/**
	 * Check again straight away when the licence changed.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function on_licence_change(): void {
		delete_transient( self::TRANSIENT );
		delete_transient( self::FAILURE_TRANSIENT );
		self::run();
	}

	/**
	 * Check once a day when a Plume admin screen loads.
	 *
	 * @since NEXT_VERSION
	 * @param object|null $screen The screen being loaded (a WP_Screen).
	 * @return void
	 */
	public static function on_current_screen( $screen ): void {
		if ( ! is_object( $screen ) || ! isset( $screen->id ) || ! self::is_plume_screen( (string) $screen->id ) ) {
			return;
		}
		if ( false !== get_transient( self::TRANSIENT ) || false !== get_transient( self::FAILURE_TRANSIENT ) ) {
			return;
		}
		self::run();
	}

	/**
	 * Whether a screen id belongs to one of Plume AI's own admin pages.
	 *
	 * The same rule as the free plugin uses for its own daily sync: the top-level page, or a
	 * sub-page whose id ends in `_page_plume-{slug}`.
	 *
	 * @since NEXT_VERSION
	 * @param string $screen_id Screen id from WP_Screen::$id.
	 * @return bool
	 */
	public static function is_plume_screen( string $screen_id ): bool {
		return 'toplevel_page_plume' === $screen_id
			|| 1 === preg_match( '/_page_plume-[a-z0-9-]+$/', $screen_id );
	}

	/**
	 * The install and licence numbers from the SDK's site object.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $site The SDK's FS_Site, or null before the site is activated.
	 * @return array{0: string, 1: string}|null Install id and licence id ('' when none), or null
	 *         when the site has no usable install id.
	 */
	public static function ids( $site ): ?array {
		if ( ! is_object( $site ) || ! isset( $site->id ) || ! is_scalar( $site->id ) ) {
			return null;
		}
		$install = (string) $site->id;
		if ( 1 !== preg_match( '/^[1-9]\d{0,19}$/', $install ) ) {
			return null;
		}
		$licence = isset( $site->license_id ) && is_scalar( $site->license_id ) ? (string) $site->license_id : '';
		return [ $install, 1 === preg_match( '/^[1-9]\d{0,19}$/', $licence ) ? $licence : '' ];
	}

	/**
	 * Link the licence now, then adopt the plan the service holds.
	 *
	 * Does nothing when the SDK is not started or has no install yet, or when this Plume AI
	 * cannot link licences (Plume Pro's compatibility notice already says to update it).
	 *
	 * @since NEXT_VERSION
	 * @return array{linked: bool, tier: string, reason: string}|WP_Error|null Null when there was nothing to do.
	 */
	public static function run(): array|WP_Error|null {
		if ( ! Api::supports( 'licence.link' ) ) {
			return null;
		}
		$fs  = Freemius::instance();
		$ids = self::ids( null === $fs ? null : $fs->get_site() );
		if ( null === $ids ) {
			return null;
		}

		$registered = Api::ensure_registered();
		$result     = null === $registered ? Api::link_licence( $ids[0], $ids[1] ) : $registered;

		if ( is_wp_error( $result ) ) {
			update_option( self::OPTION_STATUS, $result->get_error_code(), false );
			set_transient( self::FAILURE_TRANSIENT, 1, HOUR_IN_SECONDS );
			return $result;
		}

		// The service raised or lowered the site: take the plan it now holds.
		Api::sync_tier();
		update_option( self::OPTION_STATUS, $result['linked'] ? 'linked' : $result['reason'], false );
		set_transient( self::TRANSIENT, 1, DAY_IN_SECONDS );
		return $result;
	}
}
