<?php
/**
 * Switches the background run engine on.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Runs;

use Plume\Extension\Api;
use Plume\Pro\Admin\Menu;
use Plume\Pro\Admin\OpenJobNotice;
use Plume\Pro\Skills\PlanMyWeekSchedule;
use Plume\Pro\Skills\Skills;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hooks the run engine, the review routes, and the Calendar and Activity screens.
 *
 * @since 2.6.0
 */
final class Setup {

	/**
	 * What Plume AI must offer before any of this can run.
	 *
	 * Checked here and not in `Compat::REQUIRED_CAPABILITIES`, so a site on an older Plume AI keeps
	 * its licence features.
	 *
	 * @since 2.6.0
	 * @var string[]
	 */
	public const REQUIRED_CAPABILITIES = [ 'background.text', 'posts.schedule' ];

	/**
	 * Option that says the one-off start has run. Removed when Plume Pro is deactivated.
	 *
	 * @since 2.6.0
	 */
	public const STARTED_OPTION = 'plume_pro_engine_started';

	/**
	 * Whether the installed Plume AI offers what the engine uses.
	 *
	 * @since 2.6.0
	 * @return bool
	 */
	public static function available(): bool {
		foreach ( self::REQUIRED_CAPABILITIES as $capability ) {
			if ( ! Api::supports( $capability ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Hook everything. Call once Plume AI has loaded and available() is true.
	 *
	 * @since 2.6.0
	 * @return void
	 */
	public static function register(): void {
		RunEngine::register();
		RunRetention::register();
		Menu::register();
		// By name: an older Plume AI has no constant for it, and never fires it.
		add_action( 'plume_connection_choice', [ OpenJobNotice::class, 'render' ] );
		add_action( 'init', [ Schema::class, 'maybe_upgrade' ], 5 );
		add_action( 'rest_api_init', [ Schema::class, 'maybe_upgrade' ], 5 );
		add_action( 'rest_api_init', [ InboxRestController::class, 'register_routes' ] );
		add_action( 'rest_api_init', [ ActivityRestController::class, 'register_routes' ] );
		add_action( 'init', [ self::class, 'first_start' ], 20 );
	}

	/**
	 * Once after Plume Pro starts running the engine: replace the WP-Cron events with Action Scheduler
	 * actions and give every unfinished run its next step again.
	 *
	 * Priority 20 on `init` is after Action Scheduler is ready.
	 *
	 * @since 2.6.0
	 * @return void
	 */
	public static function first_start(): void {
		if ( ( ! is_admin() && ! wp_doing_cron() ) || get_option( self::STARTED_OPTION ) ) {
			return;
		}
		if ( ! RunPresenter::queue_available() || ! Schema::exists() ) {
			return;
		}
		wp_clear_scheduled_hook( 'plume_runs_housekeeping' );
		wp_clear_scheduled_hook( PlanMyWeekSchedule::HOOK );
		if ( Skills::plan_my_week_available() ) {
			PlanMyWeekSchedule::arm();
		}
		RunRetention::maybe_schedule();
		( new RunEngine() )->reconcile();
		update_option( self::STARTED_OPTION, '1', true );
	}
}
