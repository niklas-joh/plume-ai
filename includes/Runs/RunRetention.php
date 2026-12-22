<?php
/**
 * Keeps background run data for a limited time and removes it with a deleted user.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Runs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Housekeeping for `plume_runs` and `plume_proposals`.
 *
 * Runs and proposals hold draft text and can hold text written by other people, so they are not
 * kept for ever:
 *  - a proposal nobody decided expires after 30 days (filter `plume_proposal_expiry_days`);
 *  - a decided proposal, and a run that has ended with nothing left to decide, is deleted after
 *    90 days (filter `plume_background_run_retention_days`);
 *  - a change that was taken to be applied and never finished is marked failed after 10 minutes,
 *    never offered again, because it may already have been made;
 *  - everything of a deleted user goes with them, and their live runs are cancelled first.
 *
 * Both periods are at least one day, whatever a filter returns.
 *
 * @since 2.5.0
 */
final class RunRetention {

	/**
	 * Daily job that settles and prunes. Cleared on deactivation and uninstall (literal name there).
	 *
	 * @since 2.5.0
	 * @var string
	 */
	public const CRON_HOOK = 'plume_runs_housekeeping';

	/**
	 * Days a proposal may wait for a decision.
	 *
	 * @since 2.5.0
	 * @var int
	 */
	public const DEFAULT_EXPIRY_DAYS = 30;

	/**
	 * Days decided proposals and ended runs are kept.
	 *
	 * @since 2.5.0
	 * @var int
	 */
	public const DEFAULT_RETENTION_DAYS = 90;

	/**
	 * Seconds a claimed proposal may take before it counts as interrupted.
	 *
	 * @since 2.5.0
	 * @var int
	 */
	public const INTERRUPTED_AFTER = 600;

	/**
	 * Rows of each kind one batch deletes.
	 *
	 * @since 2.5.0
	 * @var int
	 */
	private const BATCH = 200;

	/**
	 * Hook the job and the clean-up. Called while the plugin boots. It stays on whatever the inbox switch says.
	 *
	 * The schedule check runs on admin_init, not init: until a run has been stored it reads an option that
	 * does not exist, which costs a query, and the front end must not pay for it. RunEngine::start()
	 * schedules the job too.
	 *
	 * @since 2.5.0
	 * @since NEXT_VERSION Checks the schedule on admin_init instead of init.
	 * @return void
	 */
	public static function register(): void {
		\add_action( 'admin_init', [ self::class, 'maybe_schedule' ] );
		\add_action( self::CRON_HOOK, [ self::class, 'run' ] );
		\add_action( 'delete_user', [ self::class, 'on_delete_user' ] );
	}

	/**
	 * Schedule the daily job once the engine has been used, and again after a reactivation or another tool cleared it.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function maybe_schedule(): void {
		if ( ! ( new RunStore() )->in_use() || \wp_next_scheduled( self::CRON_HOOK ) ) {
			return;
		}
		\wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
	}

	/**
	 * Expire proposals nobody decided and fail claims that never finished. Cheap, and also run when the inbox is read.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function settle(): void {
		( new RunStore() )->settle_proposals(
			self::cutoff( self::days( 'plume_proposal_expiry_days', self::DEFAULT_EXPIRY_DAYS ) * DAY_IN_SECONDS ),
			self::cutoff( self::INTERRUPTED_AFTER )
		);
	}

	/**
	 * The daily job.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function run(): void {
		self::settle();

		$store  = new RunStore();
		$before = self::cutoff( self::retention_days() * DAY_IN_SECONDS );
		// A few batches a day is plenty; the rest waits for tomorrow, so one run never holds a request for long.
		for ( $batch = 0; $batch < 10; $batch++ ) {
			if ( 0 === $store->prune( $before, self::BATCH ) ) {
				break;
			}
		}
	}

	/**
	 * Days ended runs and decided proposals are kept, after the filter and never below one.
	 *
	 * A run with something still waiting is kept longer, so the figure is "about" for a person reading it.
	 *
	 * @since 2.5.0
	 * @return int
	 */
	public static function retention_days(): int {
		return self::days( 'plume_background_run_retention_days', self::DEFAULT_RETENTION_DAYS );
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
	 * How long a proposal may wait before it expires, in seconds, after the filter.
	 *
	 * @since 2.5.0
	 * @return int
	 */
	public static function proposal_expiry_seconds(): int {
		return self::days( 'plume_proposal_expiry_days', self::DEFAULT_EXPIRY_DAYS ) * DAY_IN_SECONDS;
	}

	/**
	 * A period in days after the filter, never below one.
	 *
	 * @since 2.5.0
	 * @param string $filter  Filter name.
	 * @param int    $fallback Days when the filter does not change it.
	 * @return int
	 */
	private static function days( string $filter, int $fallback ): int {
		/**
		 * How many days Plume keeps this kind of background run data. Treated as a whole number of at least 1.
		 *
		 * Used for `plume_proposal_expiry_days` (days a proposal may wait) and
		 * `plume_background_run_retention_days` (days decided proposals and ended runs are kept).
		 *
		 * @since 2.5.0
		 * @param int $days The default.
		 */
		/**
		 * What the filter returned, which may be anything.
		 *
		 * @var mixed $days
		 */
		$days = \apply_filters( $filter, $fallback ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Only the two plume_ filters above call this.
		return \is_numeric( $days ) ? max( 1, (int) $days ) : $fallback;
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
