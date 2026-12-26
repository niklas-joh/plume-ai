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
 * Runs when an administrator changes the licence, and when an administrator opens a Plume
 * screen: at most once a day after a check that applied the allowance, otherwise at most
 * once an hour (never on the front end or from a cron event), as the privacy text says.
 * The service checks the licence with Freemius itself, so nothing here decides who gets
 * the allowance; this class only passes on the install and licence numbers, through the
 * free plugin, which is the only code that holds the site token.
 *
 * @since 2.5.0
 */
final class ManagedLink {

	/**
	 * Freemius ids are positive whole numbers.
	 */
	private const ID_PATTERN = '/^[1-9]\d{0,19}$/';

	/**
	 * Transient that holds back the screen-load check for a day after one that reached the service.
	 *
	 * @since 2.5.0
	 */
	public const TRANSIENT = 'plume_pro_link_done';

	/**
	 * Transient that holds back the screen-load check for an hour after a failure.
	 *
	 * @since 2.5.0
	 */
	public const FAILURE_TRANSIENT = 'plume_pro_link_failed';

	/**
	 * Option holding the last answer, for the Account page and support: a reason code, or 'linked'.
	 *
	 * @since 2.5.0
	 */
	public const OPTION_STATUS = 'plume_pro_link_status';

	/**
	 * Whether a check has already run in this request (up to four SDK hooks can fire together).
	 *
	 * @var bool
	 */
	private static bool $ran = false;

	/**
	 * Hook the checks.
	 *
	 * @since 2.5.0
	 * @since 2.6.0 Also checks again once Plume AI has been connected.
	 * @return void
	 */
	public static function register(): void {
		add_action( 'current_screen', [ self::class, 'on_current_screen' ] );
		// Without this a buyer who installs both plugins and then connects would keep the free
		// allowance until the hold ran out. A literal name, so an older Plume AI is harmless.
		add_action( 'plume_connection_chosen', [ self::class, 'on_licence_change' ], 10, 0 );
		$fs = Freemius::instance();
		if ( null !== $fs ) {
			foreach ( [ 'after_license_change', 'after_license_activation', 'after_license_deactivation', 'after_account_connection' ] as $action ) {
				$fs->add_action( $action, [ self::class, 'on_licence_change' ], 10, 0 );
			}
		}
	}

	/**
	 * Check again straight away when the licence changed.
	 *
	 * Only an administrator in the dashboard triggers the request. On the front end, in a cron
	 * event or for any other user it just clears the holds, so the next administrator's visit
	 * to a Plume screen checks.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function on_licence_change(): void {
		delete_transient( self::TRANSIENT );
		delete_transient( self::FAILURE_TRANSIENT );
		if ( ! self::may_run() ) {
			return;
		}
		self::run();
	}

	/**
	 * Check when an administrator loads a Plume admin screen and no hold is set.
	 *
	 * @since 2.5.0
	 * @param object|null $screen The screen being loaded (a WP_Screen).
	 * @return void
	 */
	public static function on_current_screen( $screen ): void {
		if ( ! is_object( $screen ) || ! isset( $screen->id ) || ! self::is_plume_screen( (string) $screen->id ) ) {
			return;
		}
		if ( ! self::may_run() ) {
			return;
		}
		if ( false !== get_transient( self::TRANSIENT ) || false !== get_transient( self::FAILURE_TRANSIENT ) ) {
			return;
		}
		// Linking can register the site and waits on the service, so it is left until the end of
		// the request. Late, because it closes the response: anything printed afterwards is lost.
		add_action( 'shutdown', [ self::class, 'check_after_screen' ], 100 );
	}

	/**
	 * The screen load check, run at shutdown.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function check_after_screen(): void {
		// Without this the browser can wait for the check before it has the whole page. Servers
		// that offer neither call keep the connection open until the check ends.
		foreach ( [ 'fastcgi_finish_request', 'litespeed_finish_request' ] as $finish ) {
			if ( function_exists( $finish ) ) {
				$finish();
				break;
			}
		}
		self::run();
	}

	/**
	 * Whether this request may talk to the service: an administrator in the dashboard.
	 *
	 * @since 2.5.0
	 * @return bool
	 */
	private static function may_run(): bool {
		return is_admin() && ! wp_doing_cron() && current_user_can( 'manage_options' );
	}

	/**
	 * Whether a screen id belongs to one of Plume AI's own admin pages.
	 *
	 * The same rule as the free plugin uses for its own daily sync: the top-level page, or a
	 * sub-page whose id ends in `_page_plume-{slug}`.
	 *
	 * The copy is deliberate: Plume Pro may use only the free plugin's Extension API, and
	 * a five line rule is not worth a capability and a version floor. Change this and
	 * `TierSync::is_plume_screen()` in the free plugin (includes/Tiers/TierSync.php)
	 * together. `PlumeScreenIdsTest` fails in both test suites when the registered menu
	 * slugs stop matching.
	 *
	 * @since 2.5.0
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
	 * @since 2.5.0
	 * @param mixed $site The SDK's FS_Site, or null before the site is activated.
	 * @return array{0: string, 1: string}|null Install id and licence id ('' when none), or null
	 *         when the site has no usable install id.
	 */
	public static function ids( $site ): ?array {
		if ( ! is_object( $site ) || ! isset( $site->id ) || ! is_scalar( $site->id ) ) {
			return null;
		}
		$install = (string) $site->id;
		if ( 1 !== preg_match( self::ID_PATTERN, $install ) ) {
			return null;
		}
		$licence = '';
		if ( isset( $site->license_id ) && is_scalar( $site->license_id ) ) {
			$candidate = (string) $site->license_id;
			if ( 1 === preg_match( self::ID_PATTERN, $candidate ) ) {
				$licence = $candidate;
			}
		}
		return [ $install, $licence ];
	}

	/**
	 * Link the licence now, then adopt the plan the service holds.
	 *
	 * Does nothing when the SDK is not started or has no install yet, when this Plume AI
	 * cannot link licences (Plume Pro's compatibility notice already says to update it), or
	 * when a check already ran in this request.
	 *
	 * @since 2.5.0
	 * @return array{linked: bool, tier: string, reason: string}|WP_Error|null Null when there was nothing to do.
	 */
	public static function run(): array|WP_Error|null {
		if ( self::$ran || ! Api::supports( 'licence.link' ) ) {
			return null;
		}
		$fs  = Freemius::instance();
		$ids = self::ids( null === $fs ? null : $fs->get_site() );
		if ( null === $ids ) {
			return null;
		}
		self::$ran = true;
		return self::link( $ids );
	}

	/**
	 * Send the install and licence ids, record the answer and set how long to wait before asking again.
	 *
	 * Holds: a day after an answer, an hour after a failure or an answer that did not grant the
	 * allowance (so a buyer whose licence Freemius has not shown yet is not stuck for a day), and a
	 * day when the service is switched off, which only the owner can fix.
	 *
	 * @since 2.5.0
	 * @param array{0: string, 1: string} $ids Install id and licence id.
	 * @return array{linked: bool, tier: string, reason: string}|WP_Error
	 */
	public static function link( array $ids ): array|WP_Error {
		$registered = Api::ensure_registered();
		$result     = null === $registered ? Api::link_licence( $ids[0], $ids[1] ) : $registered;

		if ( is_wp_error( $result ) ) {
			$code = self::clean_code( $result->get_error_code() );
			if ( 'too_soon' !== $code ) {
				update_option( self::OPTION_STATUS, $code, false );
			}
			$hold = 'not_enabled' === $code ? DAY_IN_SECONDS : HOUR_IN_SECONDS;
			set_transient( self::FAILURE_TRANSIENT, 1, $hold );
			return $result;
		}

		// The service raised or lowered the site: take the plan it now holds.
		$synced = Api::sync_tier();
		if ( is_wp_error( $synced ) ) {
			update_option( self::OPTION_STATUS, 'sync_failed', false );
			set_transient( self::FAILURE_TRANSIENT, 1, HOUR_IN_SECONDS );
			return $result;
		}

		$linked = $result['linked'];
		update_option( self::OPTION_STATUS, $linked ? 'linked' : self::clean_code( $result['reason'] ), false );
		set_transient( $linked ? self::TRANSIENT : self::FAILURE_TRANSIENT, 1, $linked ? DAY_IN_SECONDS : HOUR_IN_SECONDS );
		return $result;
	}

	/**
	 * Make a code from the service or an error safe to store: lower-case key characters, 64 at most.
	 *
	 * @since 2.5.0
	 * @param mixed $code Raw code.
	 * @return string The code, or 'unknown' when nothing usable is left.
	 */
	private static function clean_code( $code ): string {
		$code = is_scalar( $code ) ? substr( sanitize_key( (string) $code ), 0, 64 ) : '';
		return '' === $code ? 'unknown' : $code;
	}
}
