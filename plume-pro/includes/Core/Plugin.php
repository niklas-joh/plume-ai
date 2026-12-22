<?php
/**
 * Plume Pro bootstrap.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Core;

use Plume\Pro\Licensing\Freemius;
use Plume\Pro\Licensing\ManagedLink;
use Plume\Pro\Licensing\PrivacyPolicy;
use Plume\Pro\Skills\PlanMyWeekSchedule;
use Plume\Pro\Skills\Skills;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wires Plume Pro into WordPress and into Plume AI.
 *
 * @since 2.4.0
 */
final class Plugin {

	/**
	 * Whether on_plume_loaded() has run in this request.
	 *
	 * @var bool
	 */
	private static bool $loaded = false;

	/**
	 * Register the hooks Plume Pro needs before Plume AI loads.
	 *
	 * Plume Pro's file loads before Plume AI's (`plume-pro/` sorts before `plume/`), so
	 * it listens for Plume AI's loaded action. If Plume AI somehow loaded first, the
	 * action has already fired and Pro starts straight away.
	 *
	 * @since 2.4.0
	 * @return void
	 */
	public static function boot(): void {
		add_action( 'init', [ self::class, 'load_textdomain' ] );
		add_action( Compat::LOADED_HOOK, [ self::class, 'on_plume_loaded' ] );
		if ( did_action( Compat::LOADED_HOOK ) ) {
			self::on_plume_loaded();
		}
		add_action( 'plugins_loaded', [ Compat::class, 'maybe_notice' ], 20 );
		// Added before the compatibility check, like the Freemius licence pages themselves: a
		// customer must be able to reach their licence even when Pro's features do not start.
		add_filter( Compat::LICENCE_ACCOUNT_URL_HOOK, [ Freemius::class, 'licence_page_url' ] );
		// The same hook register_deactivation_hook() adds, written out so it needs no function that a
		// unit test would have to stub. Removes the weekly planning event when Plume Pro is switched off.
		add_action( 'deactivate_' . PLUME_PRO_BASENAME, [ PlanMyWeekSchedule::class, 'disarm' ] );
	}

	/**
	 * Load Plume Pro's translations.
	 *
	 * @since 2.4.0
	 * @return void
	 */
	public static function load_textdomain(): void {
		load_plugin_textdomain( 'plume-pro', false, dirname( PLUME_PRO_BASENAME ) . '/languages' );
	}

	/**
	 * Start Plume Pro's features once Plume AI has loaded.
	 *
	 * The Freemius licence pages are not affected by a failed check, so a customer can
	 * always reach their account and update Plume Pro.
	 *
	 * @since 2.4.0
	 * @return void
	 */
	public static function on_plume_loaded(): void {
		if ( self::$loaded ) {
			return;
		}
		self::$loaded = true;

		if ( ! Compat::check() ) {
			add_action( 'admin_notices', [ Compat::class, 'render_update_notice' ] );
			return;
		}

		PrivacyPolicy::register();
		ManagedLink::register();
		Skills::register();
	}

	/**
	 * Whether Plume Pro's features started in this request.
	 *
	 * @since 2.4.0
	 * @return bool
	 */
	public static function is_loaded(): bool {
		return self::$loaded && Compat::check();
	}

	/**
	 * Remove Plume Pro's own data. Runs from Freemius's `after_uninstall` action.
	 *
	 * Touches only `plume_pro_*` data, never Plume AI's. On a multisite network it cleans every
	 * site, because deleting a plugin removes its files for the whole install.
	 *
	 * @since 2.4.0
	 * @since NEXT_VERSION Cleans every site on a multisite network.
	 * @return void
	 */
	public static function uninstall(): void {
		if ( ! is_multisite() ) {
			self::uninstall_site();
			return;
		}
		$site_ids = get_sites(
			[
				'fields' => 'ids',
				'number' => 0,
			]
		);
		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			self::uninstall_site();
			restore_current_blog();
		}
	}

	/**
	 * Remove Plume Pro's data from the current site.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	private static function uninstall_site(): void {
		global $wpdb;

		$job_ids = get_posts(
			[
				'post_type'        => 'plume_pro_bulk_job',
				'post_status'      => 'any',
				'numberposts'      => -1,
				'fields'           => 'ids',
				'suppress_filters' => true,
			]
		);
		foreach ( $job_ids as $job_id ) {
			wp_delete_post( (int) $job_id, true );
		}

		foreach ( (array) _get_cron_array() as $events ) {
			foreach ( array_keys( (array) $events ) as $hook ) {
				if ( str_starts_with( (string) $hook, 'plume_pro_' ) ) {
					wp_unschedule_hook( (string) $hook );
				}
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off uninstall sweep; no API lists options by prefix.
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( 'plume_pro_' ) . '%',
				$wpdb->esc_like( '_transient_plume_pro_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_plume_pro_' ) . '%'
			)
		);
		foreach ( (array) $names as $name ) {
			delete_option( (string) $name );
		}
	}

	/**
	 * Reset per-request state. For tests only.
	 *
	 * @internal
	 * @since 2.4.0
	 * @return void
	 */
	public static function reset(): void {
		self::$loaded = false;
	}
}
