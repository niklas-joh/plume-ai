<?php
/**
 * Plugin bootstrap singleton — wires all hooks and owns the module registry.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\DB\Schema;
use Plume\Extension\Hooks;
use Plume\PageEdit\ElementorCopy;
use Plume\Telemetry\EventsRestController;
use Plume\Telemetry\PrivacyPolicy;
use Plume\Telemetry\Telemetry;
use Plume\Telemetry\UpgradeRedirect;
use Plume\Tiers\TierConfig;
use Plume\Tiers\TierManager;
use Plume\Modules\Images\ImageDrafts;

/**
 * Plugin bootstrap singleton — wires hooks and owns the module registry.
 *
 * @since 1.0.0
 */
class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Module enabled/disabled state registry.
	 *
	 * @var ModuleRegistry
	 */
	private ModuleRegistry $modules;

	/**
	 * Initialise module registry and wire WordPress hooks.
	 *
	 * @since 1.0.0
	 * @since 2.3.0 Runs ModuleRegistry::maybe_migrate_defaults() first.
	 */
	private function __construct() {
		// Before the registry reads the option, so an upgraded site gets the new
		// defaults in this request rather than the next one.
		ModuleRegistry::maybe_migrate_defaults();
		$this->modules = new ModuleRegistry();
		$this->init_hooks();
	}

	/**
	 * Return (or create) the single Plugin instance.
	 *
	 * Fires Hooks::LOADED once, after the instance is stored, so an add-on that
	 * calls instance() from its listener gets this object instead of booting again.
	 *
	 * @since 1.0.0
	 * @since 2.4.0 Fires the `plume_loaded` action after the first boot.
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
			do_action( Hooks::LOADED, PLUME_VERSION ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Hooks::LOADED is 'plume_loaded'.
		}
		return self::$instance;
	}

	/**
	 * Prevent cloning to enforce the singleton invariant.
	 *
	 * @since 1.0.0
	 */
	private function __clone() {}

	/**
	 * Block unserialisation to enforce the singleton invariant.
	 *
	 * @since 1.0.0
	 * @throws \RuntimeException Always.
	 * @return void
	 */
	public function __wakeup(): void {
		throw new \RuntimeException( 'Cannot unserialise singleton.' );
	}

	/**
	 * Reset the singleton — for use in unit tests only so tests do not leak state.
	 *
	 * @internal
	 * @since 1.0.0
	 * @return void
	 */
	public static function reset_instance(): void {
		self::$instance = null;
	}

	/**
	 * Register all WordPress action hooks required by the plugin.
	 *
	 * @since 1.0.0
	 * @since 2.3.0 SEO and Images register only while their module is enabled.
	 * @return void
	 */
	private function init_hooks(): void {
		// Site registration is deliberately NOT hooked here. Registering on
		// admin_init would transmit the site URL to the proxy service before
		// the admin has taken any AI action (WP.org Guideline 7 — no phoning
		// home without consent). ProxyClient and ChatRestController schedule
		// SiteRegistration::maybe_register() on shutdown of the first
		// user-initiated proxy request instead.
		// Before any REST callback: a site that had already registered stays connected.
		add_action( 'init', [ Connection::class, 'adopt_existing' ], 1 );
		// After it, so that a site just taken as on Plume credits is noted as such.
		add_action( 'init', [ Connection::class, 'remember_own_route' ], 1 );
		// Before any admin screen or REST route reads the tables; skipped on the front end.
		add_action( 'init', [ Schema::class, 'maybe_upgrade' ] );
		add_action( 'rest_api_init', [ Schema::class, 'maybe_upgrade' ] );
		// Before anything asks whether someone may use Plume.
		Access::register_hooks();
		add_action( 'admin_menu', [ $this, 'register_admin_menu' ] );
		add_action( 'rest_api_init', [ $this, 'register_rest_routes' ] );
		add_action( 'plume_register_menu', [ \Plume\Admin\AdminMenu::class, 'register' ] );
		add_action( 'plume_register_rest_routes', [ \Plume\Admin\ConnectionRestController::class, 'register_routes' ] );
		// Outside the Chat module: Settings is where Chat is turned back on.
		add_action( 'plume_register_rest_routes', [ new \Plume\Modules\Chat\SettingsRestController(), 'register_routes' ] );
		add_action( 'plume_register_rest_routes', [ \Plume\Admin\TestKeyRestController::class, 'register_routes' ] );
		add_action( 'plume_register_rest_routes', [ \Plume\Admin\ActivationVerifyRestController::class, 'register_routes' ] );
		add_action( 'plume_register_rest_routes', [ EventsRestController::class, 'register_routes' ] );
		add_action( 'plume_register_rest_routes', [ \Plume\Content\ContentGapsRestController::class, 'register_routes' ] );
		\Plume\Content\ContentGaps::register();
		// Before core first reads the Abilities API registry.
		\Plume\Tools\ToolAbilities::register_hooks();
		\Plume\PageEdit\BeforeCopies::register_hooks();
		// Outside the chat module, so that kept pages still expire while chat is off.
		\Plume\PageMake\PageList::register_hooks();
		\Plume\PageMake\PageSource::register_hooks();
		\Plume\PageMake\SamplePage::register_hooks();
		\Plume\PageMake\ThemePages::register_hooks();
		add_filter( 'plugin_action_links_' . PLUME_BASENAME, [ \Plume\Admin\AdminMenu::class, 'action_links' ] );
		add_action( 'rest_api_init', [ \Plume\Payments\TierUpdateWebhookController::class, 'register' ] );
		\Plume\Admin\UsageWidget::register_hooks();
		\Plume\Admin\TierSyncBackfillNotice::register();
		\Plume\Admin\SiteUnreachableNotice::register();
		\Plume\Admin\RegionUnsupportedNotice::register();
		\Plume\Admin\OwnKeyNotice::register();
		\Plume\Admin\CommandPalette::register();
		// The Calendar and Activity moved out: their old addresses, and a note for a site whose add-on is behind.
		\Plume\Admin\MovedScreens::register();
		add_action( 'admin_init', [ self::class, 'retire_run_housekeeping' ] );
		// Reads the plan back from the Worker on Plume admin screens, at most once a day.
		\Plume\Tiers\TierSync::register();
		// Opt-in usage events: inert (no WordPress calls beyond the consent read) until
		// the site owner says yes.
		Telemetry::register();
		UpgradeRedirect::register();
		PrivacyPolicy::register();
		// Outside the chat module: chats stay personal data while chat is off.
		\Plume\DB\ChatPrivacy::register();
		if ( $this->modules->is_enabled( 'chat' ) ) {
			add_action( 'plugins_loaded', [ \Plume\Modules\Chat\ChatModule::class, 'register' ], 20 );
			\Plume\Modules\Editor\EditorModule::register();
			\Plume\Modules\Chat\DraftPage::register_hooks();
			\Plume\PageEdit\PageEditing::register_hooks();
		}
		if ( $this->modules->is_enabled( 'usage' ) ) {
			\Plume\Modules\Usage\UsageModule::register();
		}
		// SEO and Images are available on every tier; the module toggles alone decide
		// whether their routes, assets and the plume_seo_status REST field exist.
		if ( $this->modules->is_enabled( 'seo' ) ) {
			\Plume\Modules\Seo\SeoModule::register();
		}
		if ( $this->modules->is_enabled( 'images' ) ) {
			\Plume\Modules\Images\ImagesModule::register();
		}
	}

	/**
	 * Dispatch the admin menu registration action.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function register_admin_menu(): void {
		// Registered fully in Admin\AdminMenu — hooked in P3.
		do_action( 'plume_register_menu' );
	}

	/**
	 * Dispatch the REST routes registration action.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function register_rest_routes(): void {
		do_action( 'plume_register_rest_routes' );
	}

	// ── Activation / deactivation ─────────────────────────────────────────────

	/**
	 * Run on plugin activation: create DB tables, seed default options, and schedule cron events.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function activate(): void {
		Schema::create_tables();
		// add_option() is a no-op when the option already exists, so an admin who
		// has explicitly disabled write tools will not have their preference reset.
		add_option( 'plume_enable_write_tools', true );
		// First activation only (add_option never overwrites), for days_since_activation.
		add_option( Telemetry::OPTION_ACTIVATED_AT, time(), '', false );
		self::backfill_site_tier_option();
		flush_rewrite_rules();
	}

	/**
	 * One-time migration to seed the site-tier option from a paid user's meta.
	 *
	 * Pre-1.9.0 the paid tier was stored only as per-user meta, which broke
	 * logged-out callers, cron, and CLI. On upgrade we promote that meta value
	 * to the site option so resolution stays correct.
	 *
	 * A `plume_backfill_done` marker is written after the first run so that
	 * repeated activate/deactivate cycles and fresh installs never re-execute
	 * the `get_users()` query.
	 *
	 * @since 1.9.0
	 * @return void
	 */
	private static function backfill_site_tier_option(): void {
		// Already migrated — skip without touching the DB.
		if ( get_option( 'plume_backfill_done', false ) ) {
			return;
		}

		if ( false !== get_option( TierManager::SITE_OPTION, false ) ) {
			update_option( 'plume_backfill_done', true, false );
			return;
		}

		// One-time migration: 'number' => 1 caps the scan to a single row; the plume_backfill_done
		// option guard above ensures this never runs again after the first activation.
		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- One-time migration capped at a single row and guarded by plume_backfill_done.
		$users = get_users(
			[
				'meta_key'   => TierManager::META_KEY,
				'meta_value' => TierConfig::PAID_TIERS,
				'fields'     => 'ID',
				'number'     => 1,
			]
		);
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		if ( empty( $users ) ) {
			update_option( 'plume_backfill_done', true, false );
			return;
		}

		$tier = (string) get_user_meta( (int) $users[0], TierManager::META_KEY, true );
		TierManager::set_site_tier( $tier );
		update_option( 'plume_backfill_done', true, false );
	}

	/**
	 * Clear the daily background run job an earlier version scheduled. It has nothing left to do here.
	 *
	 * @since 2.6.0
	 * @return void
	 */
	public static function retire_run_housekeeping(): void {
		// Reads the autoloaded cron option only, so asking again costs next to nothing.
		if ( wp_next_scheduled( 'plume_runs_housekeeping' ) ) {
			wp_clear_scheduled_hook( 'plume_runs_housekeeping' );
		}
	}

	/**
	 * Run on plugin deactivation: shed the orphaned trial-check cron, stop usage sharing's
	 * send job and flush rewrite rules.
	 *
	 * The trial-check cron was removed along with the trial tier (the only cron the
	 * plugin now schedules is the opt-in usage send job, cleared by Telemetry). The defensive clear below stays so that
	 * installs upgraded from a version that did schedule `plume_trial_check` shed
	 * the now-callback-less event on a deactivate/reactivate cycle.
	 *
	 * @since 1.0.0
	 * @since 2.3.0 Sends the opt-in `deactivated` event and clears the usage queue and its cron.
	 * @return void
	 */
	public static function deactivate(): void {
		// Defensive: shed the orphaned trial-check event left on installs upgraded
		// from a version that scheduled it; the callback no longer exists.
		wp_clear_scheduled_hook( 'plume_trial_check' );
		wp_clear_scheduled_hook( ImageDrafts::CRON_HOOK );
		// The unpublished copies go now, since the job that would remove them goes with them.
		ElementorCopy::remove_all();
		wp_unschedule_hook( ElementorCopy::CLEANUP );
		wp_clear_scheduled_hook( 'plume_runs_housekeeping' );
		wp_unschedule_hook( \Plume\PageMake\PageList::EXPIRY_HOOK );
		Telemetry::on_deactivate();
		flush_rewrite_rules();
	}

	// ── Accessors ─────────────────────────────────────────────────────────────

	/**
	 * Return the module registry for this plugin instance.
	 *
	 * @since 1.0.0
	 * @return ModuleRegistry
	 */
	public function modules(): ModuleRegistry {
		return $this->modules;
	}
}
