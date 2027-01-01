<?php
/**
 * Plume Pro bootstrap.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Core;

use Plume\Extension\Api;
use Plume\Pro\Admin\DetailsScreenshots;
use Plume\Pro\Licensing\Freemius;
use Plume\Pro\Licensing\ManagedLink;
use Plume\Pro\Licensing\PrivacyPolicy;
use Plume\Pro\Licensing\UpdateGuard;
use Plume\Pro\Pages\PageLayouts;
use Plume\Pro\Runs\PlannedPosts;
use Plume\Pro\Runs\RunEngine;
use Plume\Pro\Runs\RunPrivacy;
use Plume\Pro\Runs\RunRetention;
use Plume\Pro\Runs\RunPresenter;
use Plume\Pro\Runs\Schema;
use Plume\Pro\Runs\Setup;
use Plume\Pro\SiteCheck\CheckPrivacy;
use Plume\Pro\SiteCheck\CheckNews;
use Plume\Pro\SiteCheck\CheckSchedule;
use Plume\Pro\SiteCheck\SiteCheck;
use Plume\Pro\SiteSetup\PageWriter;
use Plume\Pro\SiteSetup\SetupPrivacy;
use Plume\Pro\SiteSetup\SiteSetup;
use Plume\Pro\SiteWords\SiteWords;
use Plume\Pro\SiteWords\WordsPrivacy;
use Plume\Pro\SiteWords\WordsStore;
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
		// Also before the compatibility check: a site whose WordPress is too old is where it matters.
		// Filtered on read, not on save, so the answer follows this request's WordPress version
		// and covers every place that writes the list, the Freemius SDK included.
		add_filter( 'site_transient_update_plugins', [ UpdateGuard::class, 'remove_unusable_update' ] );
		// Also before the compatibility check: the details window is where a site reads about an update.
		DetailsScreenshots::register();
		// Priority 30: after the Freemius SDK and the screenshots, so every tab of the window says it.
		add_filter( 'plugins_api', [ UpdateGuard::class, 'explain_in_details' ], 30, 3 );
		// The same hook register_deactivation_hook() adds, written out so it needs no function that a
		// unit test would have to stub. Removes Plume Pro's scheduled work when it is switched off.
		add_action( 'deactivate_' . PLUME_PRO_BASENAME, [ self::class, 'deactivate' ] );
		// Also before the compatibility check: stored runs hold personal data whatever Plume AI is doing.
		RunPrivacy::register();
		SetupPrivacy::register();
		WordsPrivacy::register();
		CheckPrivacy::register();
		add_action( WordsStore::PRUNE_HOOK, [ WordsStore::class, 'prune' ] );
		add_action( 'delete_user', [ self::class, 'on_delete_user' ] );
		// Planned drafts outlive the run engine, so publishing one is dated correctly whatever Plume AI is doing.
		PlannedPosts::register();
	}

	/**
	 * Remove Plume Pro's scheduled actions, and let the engine start again on reactivation.
	 *
	 * @since 2.6.0
	 * @return void
	 */
	public static function deactivate(): void {
		PlanMyWeekSchedule::disarm();
		wp_unschedule_hook( WordsStore::PRUNE_HOOK );
		self::unschedule_engine_actions();
		delete_option( Setup::STARTED_OPTION );
	}

	/**
	 * Delete a user's runs with them.
	 *
	 * @since 2.6.0
	 * @param int|string $user_id The user being deleted.
	 * @return void
	 */
	public static function on_delete_user( $user_id ): void {
		if ( Schema::exists() ) {
			RunRetention::on_delete_user( $user_id );
		}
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
		// Needs none of the run engine below.
		PageLayouts::register();
		if ( Api::supports( 'pages.make' ) ) {
			SiteSetup::register();
		}
		if ( Api::supports( 'content.words' ) ) {
			SiteWords::register();
		}
		if ( Setup::available() ) {
			Setup::register();
			Skills::register();
			if ( ! Skills::plan_my_week_available() ) {
				add_action( 'admin_notices', [ Compat::class, 'render_plan_notice' ] );
			}
			// Runs in the background, so it needs the run engine.
			if ( Api::supports( 'content.words' ) && Api::supports( 'content.descriptions' ) ) {
				SiteCheck::register();
			}
		} else {
			add_action( 'admin_notices', [ Compat::class, 'render_engine_notice' ] );
		}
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
	 * Removes `plume_pro_*` data, the runs and their options. The run table is dropped only when
	 * Plume AI is no longer installed, so that it is not removed under it. On a
	 * multisite network it cleans every site, because deleting a plugin removes its files for the
	 * whole install.
	 *
	 * @since 2.4.0
	 * @since 2.6.0 Cleans every site on a multisite network.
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
	 * @since 2.6.0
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

		self::unschedule_engine_actions();
		self::delete_run_data();
		// The planned drafts are the site's own posts and stay.
		delete_post_meta_by_key( PlannedPosts::META );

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
	 * Unschedule the engine's actions, when Action Scheduler is ready.
	 *
	 * @return void
	 */
	private static function unschedule_engine_actions(): void {
		if ( ! RunPresenter::queue_available() ) {
			return;
		}
		foreach ( [ RunEngine::STEP_HOOK, RunRetention::HOOK, PlanMyWeekSchedule::HOOK, PageWriter::HOOK, CheckSchedule::HOOK, CheckNews::HOOK ] as $hook ) {
			as_unschedule_all_actions( $hook );
		}
	}

	/**
	 * Empty the run table, and drop it when Plume AI's own data is gone too.
	 *
	 * @return void
	 */
	private static function delete_run_data(): void {
		global $wpdb;

		// Left behind when Plume Pro is deleted before the upgrade that drops it has run.
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}plume_proposals" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( Schema::exists() ) {
			$table = Schema::table( 'runs' );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- One-off uninstall; the name comes from Schema::table().
			$wpdb->query( "DELETE FROM {$table}" );
			// Plume AI records its database version while it is installed, and removes it when it is deleted.
			if ( false === get_option( 'plume_db_version' ) ) {
				$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
			}
			// phpcs:enable
		}
		foreach ( [ 'plume_inbox_used', 'plume_inbox_waiting' ] as $option ) {
			delete_option( $option );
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
