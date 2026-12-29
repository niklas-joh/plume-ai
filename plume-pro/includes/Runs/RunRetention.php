<?php
/**
 * Keeps background run data for a limited time and removes it with a deleted user.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Runs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Housekeeping for `plume_runs`.
 *
 * Runs can hold draft text and text written by other people, so they are not kept for ever:
 *  - a run that has ended is deleted after 90 days (filter `plume_background_run_retention_days`,
 *    never below one day);
 *  - everything of a deleted user goes with them, and their live runs are cancelled first.
 *
 * @since 2.5.0
 */
final class RunRetention {

	/**
	 * Daily Action Scheduler job that prunes and repairs the queue.
	 *
	 * @since 2.6.0
	 * @var string
	 */
	public const HOOK = 'plume_pro_runs_housekeeping';

	/**
	 * Days ended runs are kept.
	 *
	 * @since 2.5.0
	 * @var int
	 */
	public const DEFAULT_RETENTION_DAYS = 90;

	/**
	 * Runs one batch deletes.
	 *
	 * @since 2.5.0
	 * @var int
	 */
	private const BATCH = 200;

	/**
	 * Hook the daily job. It stays on whatever the Activity switch says.
	 *
	 * The schedule is checked when Action Scheduler asks plugins to restore their recurring jobs, and
	 * RunEngine::start() schedules it too, so a visitor's request never pays for the check.
	 *
	 * @since 2.5.0
	 * @since 2.6.0 Uses Action Scheduler instead of WP-Cron.
	 * @return void
	 */
	public static function register(): void {
		\add_action( 'action_scheduler_ensure_recurring_actions', [ self::class, 'maybe_schedule' ] );
		\add_action( self::HOOK, [ self::class, 'run' ] );
	}

	/**
	 * Schedule the daily job once the engine has been used, and again after a reactivation or another tool cleared it.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function maybe_schedule(): void {
		if ( ! RunPresenter::queue_available() || ! ( new RunStore() )->in_use() || \as_has_scheduled_action( self::HOOK, null, RunEngine::GROUP ) ) {
			return;
		}
		\as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::HOOK, [], RunEngine::GROUP );
	}

	/**
	 * The daily job.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function run(): void {
		$store  = new RunStore();
		$before = self::cutoff( self::retention_days() * DAY_IN_SECONDS );
		// A few batches a day is plenty; the rest waits for tomorrow, so one run never holds a request for long.
		for ( $batch = 0; $batch < 10; $batch++ ) {
			if ( 0 === $store->prune( $before, self::BATCH ) ) {
				break;
			}
		}

		( new RunEngine( $store ) )->reconcile();
	}

	/**
	 * Days ended runs are kept, after the filter and never below one.
	 *
	 * @since 2.5.0
	 * @return int
	 */
	public static function retention_days(): int {
		/**
		 * How many days Plume Pro keeps finished background runs. Treated as a whole number of at least 1.
		 *
		 * @since 2.5.0
		 * @param int $days The default.
		 */
		/**
		 * What the filter returned, which may be anything.
		 *
		 * @var mixed $days
		 */
		$days = \apply_filters( 'plume_background_run_retention_days', self::DEFAULT_RETENTION_DAYS ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- A filter Plume has had since 2.5.0.
		return \is_numeric( $days ) ? max( 1, (int) $days ) : self::DEFAULT_RETENTION_DAYS;
	}

	/**
	 * Cancel a user's live runs and delete everything of theirs, before WordPress deletes the user.
	 *
	 * Runs on the site that is deleting the user. On a network, runs on other sites pause with `user_gone`.
	 *
	 * @since 2.5.0
	 * @param int|string $user_id The user being deleted.
	 * @return void
	 */
	public static function on_delete_user( $user_id ): void {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return;
		}
		$store  = new RunStore();
		$engine = new RunEngine( $store );
		foreach ( $store->live_run_ids_for_user( $user_id ) as $run_id ) {
			// Unschedules the queued step, so Action Scheduler does not call a run that is about to go.
			$engine->cancel( $run_id );
		}
		$store->delete_for_user( $user_id );
	}

	/**
	 * The UTC time a number of seconds ago, as the tables store it.
	 *
	 * @since 2.5.0
	 * @param int $seconds Seconds back from now.
	 * @return string
	 */
	private static function cutoff( int $seconds ): string {
		return gmdate( 'Y-m-d H:i:s', time() - $seconds );
	}
}
