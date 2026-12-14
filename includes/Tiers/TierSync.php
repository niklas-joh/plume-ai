<?php
/**
 * Adopts the managed Worker's view of this site's plan.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tiers;

use Plume\Providers\ManagedCatalogue;
use Plume\Proxy\SiteRegistration;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps the local site tier in line with the tier the Worker holds.
 *
 * The Worker normally pushes tier changes to the site (TierUpdateWebhookController).
 * A push can be lost, for example while the site is offline, so the site also reads
 * its tier back from `/v1/config` now and then. That endpoint also serves the model
 * catalogue and credit limits, so this is never a licence-check-only call.
 *
 * @since 2.4.0
 */
final class TierSync {

	/**
	 * Transient that holds back the screen-load sync for a day after a successful sync.
	 *
	 * @since 2.4.0
	 */
	public const TRANSIENT = 'plume_tier_synced';

	/**
	 * Transient that holds back the screen-load sync for an hour after a failed sync,
	 * so an unreachable Worker is not asked again on every Plume screen.
	 *
	 * @since 2.4.0
	 */
	public const FAILURE_TRANSIENT = 'plume_tier_sync_failed';

	/**
	 * Hook the sync onto Plume admin screen loads.
	 *
	 * Deliberately not on `init`, the front end or a cron event: the site only talks to
	 * the Worker when an admin is actually using Plume (WordPress.org guideline 7).
	 *
	 * @since 2.4.0
	 * @return void
	 */
	public static function register(): void {
		add_action( 'current_screen', [ self::class, 'on_current_screen' ] );
	}

	/**
	 * Sync once a day when a Plume admin screen loads on a registered site.
	 *
	 * @since 2.4.0
	 * @param object|null $screen The screen being loaded (a WP_Screen).
	 * @return void
	 */
	public static function on_current_screen( $screen ): void {
		if ( ! is_object( $screen ) || ! isset( $screen->id ) || ! self::is_plume_screen( (string) $screen->id ) ) {
			return;
		}
		if ( ! SiteRegistration::is_registered()
			|| false !== get_transient( self::TRANSIENT )
			|| false !== get_transient( self::FAILURE_TRANSIENT ) ) {
			return;
		}
		if ( is_wp_error( self::sync() ) ) {
			set_transient( self::FAILURE_TRANSIENT, 1, HOUR_IN_SECONDS );
		}
	}

	/**
	 * Whether a screen id belongs to one of Plume's own admin pages.
	 *
	 * The top-level page is `toplevel_page_plume`; sub-pages end in `_page_plume-{slug}`.
	 * The part before `_page_` comes from the translated menu title, so only the end of
	 * the id is checked.
	 *
	 * Plume Pro keeps a deliberate copy of this rule in `ManagedLink::is_plume_screen()`
	 * (plume-pro/includes/Licensing/ManagedLink.php), because the plugins talk only
	 * through the Extension API. Change both together. `PlumeScreenIdsTest` fails in both
	 * test suites when the registered menu slugs stop matching.
	 *
	 * @since 2.4.0
	 * @param string $screen_id Screen id from WP_Screen::$id.
	 * @return bool True for a Plume screen.
	 */
	public static function is_plume_screen( string $screen_id ): bool {
		return 'toplevel_page_plume' === $screen_id
			|| 1 === preg_match( '/_page_plume-[a-z0-9-]+$/', $screen_id );
	}

	/**
	 * Read the Worker's tier for this site and adopt it when it differs locally.
	 *
	 * Compared with both the raw option and the resolved tier: a paid tier whose
	 * signature does not verify resolves to 'free' locally, so when the Worker confirms
	 * the stored tier its signature is written again.
	 *
	 * @since 2.4.0
	 * @return string|WP_Error The tier the site now holds, or an error when the site is
	 *                         not registered or the Worker gave no usable answer.
	 */
	public static function sync(): string|WP_Error {
		if ( ! SiteRegistration::is_registered() ) {
			return SiteRegistration::not_registered_error();
		}

		$body = WorkerConfig::fetch_current();
		$tier = is_array( $body ) && isset( $body['tier'] ) && is_string( $body['tier'] ) ? $body['tier'] : '';
		if ( '' === $tier ) {
			return new WP_Error( 'config_unavailable', __( 'The Plume managed service could not be reached. Please try again later.', 'plume' ) );
		}
		if ( ! in_array( $tier, TierConfig::get_valid_tiers(), true ) ) {
			return new WP_Error( 'invalid_tier', __( 'The Plume managed service returned a plan this version of Plume does not know.', 'plume' ) );
		}

		$stored = (string) get_option( TierManager::SITE_OPTION, 'free' );
		if ( $stored !== $tier ) {
			if ( ! TierManager::set_site_tier( $tier ) ) {
				return new WP_Error( 'tier_not_saved', __( 'The plan for this site could not be saved.', 'plume' ) );
			}
			self::flush_tier_caches();
		} elseif ( TierManager::get_user_tier() !== $tier ) {
			// Same tier, but its signature is missing or stale: the Worker just confirmed it.
			if ( ! TierManager::sign_site_tier() ) {
				return new WP_Error( 'tier_not_saved', __( 'The plan for this site could not be saved.', 'plume' ) );
			}
			self::flush_tier_caches();
		}

		set_transient( self::TRANSIENT, 1, DAY_IN_SECONDS );
		return $tier;
	}

	/**
	 * Drop the per-tier caches that were filled under the previous tier.
	 *
	 * @since 2.4.0
	 * @return void
	 */
	private static function flush_tier_caches(): void {
		foreach ( TierConfig::get_valid_tiers() as $slug ) {
			delete_transient( UsageTracker::CREDIT_LIMIT_TRANSIENT_PREFIX . $slug );
			delete_transient( ManagedCatalogue::TRANSIENT_PREFIX . $slug );
		}
		WorkerConfig::reset_memo();
	}
}
