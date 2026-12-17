<?php
/**
 * The weekly briefing's switch and its Monday run.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Skills;

use Plume\Providers\ProviderFactory;
use Plume\Runs\RunEngine;
use Plume\Runs\RunPresenter;
use Plume\Runs\RunStore;
use Plume\Settings\ProviderSettings;
use Plume\Tiers\TierManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps one weekly briefing run queued while the switch is on.
 *
 * There is no repeating job. Each run queues next Monday's run when it starts, so the chain
 * shows under Upcoming in Activity with its real date, and a person can stop it there. A daily
 * check (the existing housekeeping job) puts the chain back if it was broken, unless a person
 * stopped it on purpose.
 *
 * @since NEXT_VERSION
 */
final class WeeklyBriefingSchedule {

	/**
	 * Option that holds the switch: `enabled`, `user_id` (who the runs act as) and `reason` (why it switched itself off).
	 *
	 * @since NEXT_VERSION
	 */
	public const OPTION = 'plume_weekly_briefing';

	/**
	 * Local hour of the Monday run.
	 *
	 * @since NEXT_VERSION
	 */
	public const RUN_HOUR = 7;

	/**
	 * Option that holds the time of the last "Run it now" start, so rapid repeats are refused.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	public const LOCK_OPTION = 'plume_weekly_briefing_lock';

	/**
	 * Seconds after a "Run it now" start during which another is refused.
	 *
	 * @since NEXT_VERSION
	 * @var int
	 */
	public const LOCK_SECONDS = 120;

	/**
	 * Seconds a queued row may have no job behind it before it counts as lost. A start saves the row, then queues the job.
	 *
	 * @since NEXT_VERSION
	 */
	private const LOST_AFTER_QUEUED = 600;

	/**
	 * Seconds a running row may go without a job before it counts as dead.
	 *
	 * @since NEXT_VERSION
	 */
	private const LOST_AFTER_RUNNING = 3600;

	/**
	 * Inject the store and the engine.
	 *
	 * @since NEXT_VERSION
	 * @param RunStore  $store  Where runs are kept.
	 * @param RunEngine $engine Starts and cancels runs.
	 */
	public function __construct(
		private RunStore $store = new RunStore(),
		private RunEngine $engine = new RunEngine(),
	) {}

	/**
	 * Hook the daily check onto the housekeeping job.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register(): void {
		\add_action( \Plume\Runs\RunRetention::CRON_HOOK, [ self::class, 'heal' ] );
	}

	/**
	 * Put the queued run back when the chain was broken. Runs from the daily housekeeping job.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function heal(): void {
		$schedule = new self();
		if ( $schedule->enabled() ) {
			$schedule->arm( true );
		}
	}

	/**
	 * The stored switch.
	 *
	 * @since NEXT_VERSION
	 * @return array{enabled: bool, user_id: int, reason: string}
	 */
	public static function settings(): array {
		$stored = \get_option( self::OPTION, [] );
		$stored = is_array( $stored ) ? $stored : [];

		return [
			'enabled' => true === ( $stored['enabled'] ?? false ),
			'user_id' => (int) ( $stored['user_id'] ?? 0 ),
			'reason'  => is_string( $stored['reason'] ?? null ) ? $stored['reason'] : '',
		];
	}

	/**
	 * Whether the switch is on.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function enabled(): bool {
		return self::settings()['enabled'];
	}

	/**
	 * Switch it on for a person and queue the first run.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id The person the runs act as.
	 * @return true|\WP_Error An error from the queue, in which case the switch stays off.
	 */
	public function enable( int $user_id ) {
		$this->save( true, $user_id, '' );
		$armed = $this->arm();
		if ( $armed instanceof \WP_Error ) {
			$this->save( false, $user_id, '' );
			return $armed;
		}

		return true;
	}

	/**
	 * Switch it off and stop every run of the skill that is waiting or in progress.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function disable(): void {
		$this->save( false, self::settings()['user_id'], '' );
		foreach ( $this->store->skill_runs( WeeklyBriefing::SLUG, [ RunStore::QUEUED, RunStore::RUNNING, RunStore::PAUSED ] ) as $run ) {
			$this->engine->cancel( $run['id'] );
		}
	}

	/**
	 * Make sure exactly one run is queued for next Monday.
	 *
	 * Safe to call from anywhere and as often as you like. It does nothing when the switch is off or a run
	 * is already queued, and when two racing calls both queue one, the later one is cancelled.
	 *
	 * @since NEXT_VERSION
	 * @param bool $respect_stop True when a person's Stop of the queued run must be left alone (the daily check).
	 * @return int|\WP_Error|null The new run id, null when nothing was needed, or the error from the queue.
	 *                            A user who can no longer publish switches the briefing off.
	 */
	public function arm( bool $respect_stop = false ) {
		$settings = self::settings();
		if ( ! $settings['enabled'] ) {
			return null;
		}

		$this->clear_lost_runs();
		if ( $this->upcoming() ) {
			$this->keep_one_upcoming();
			return null;
		}

		if ( $respect_stop ) {
			$latest = $this->store->latest_run( WeeklyBriefing::SLUG, 'schedule' );
			if ( null !== $latest && RunStore::CANCELLED === $latest['status'] ) {
				return null;
			}
		}

		$run_id = $this->engine->start( WeeklyBriefing::SLUG, $settings['user_id'], WeeklyBriefing::RUN_BUDGET, 'schedule', 'weekly', max( 0, $this->next_monday() - time() ) );
		if ( $run_id instanceof \WP_Error ) {
			// Only a person who can no longer publish ends the briefing. A hiccup in the queue leaves the switch alone.
			if ( 'forbidden' === $run_id->get_error_code() ) {
				$this->save( false, $settings['user_id'], 'user_cannot_publish' );
			}
			return $run_id;
		}

		$this->keep_one_upcoming();
		return $run_id;
	}

	/**
	 * Start one run now, for the person who pressed the button.
	 *
	 * It never queues next Monday: the switch and each Monday run do that.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id The person.
	 * @return int|\WP_Error The run id, or an error with the code weekly_briefing_off or weekly_briefing_busy.
	 */
	public function run_now( int $user_id ) {
		if ( ! $this->enabled() ) {
			return new \WP_Error( 'weekly_briefing_off', \__( 'Switch the weekly briefing on first.', 'plume' ) );
		}

		$this->clear_lost_runs();
		if ( $this->active() ) {
			return new \WP_Error( 'weekly_briefing_busy', \__( 'A briefing is already being prepared. Please wait for it to finish.', 'plume' ) );
		}

		// A rate limit, not a strict lock: it stops a quick second press, including after a failed run, from spending on
		// the person's own key again. The check at the start of a run's first step is the backstop for two racing presses.
		if ( ! $this->take_lock() ) {
			return new \WP_Error( 'weekly_briefing_busy', \__( 'A briefing was only just started. Please wait a couple of minutes before starting another.', 'plume' ) );
		}

		return $this->engine->start( WeeklyBriefing::SLUG, $user_id, WeeklyBriefing::RUN_BUDGET, 'now', 'manual' );
	}

	/**
	 * Switch the briefing off because the provider reported a charge, and stop what is queued.
	 *
	 * The run that saw the charge is left alone, so the post it has already paid for can still be reviewed.
	 *
	 * @since NEXT_VERSION
	 * @param int $keep_run_id The run that is reporting the charge.
	 * @return void
	 */
	public function stop_after_charge( int $keep_run_id ): void {
		$this->save( false, self::settings()['user_id'], 'unexpected_charge' );
		foreach ( $this->store->skill_runs( WeeklyBriefing::SLUG, [ RunStore::QUEUED, RunStore::PAUSED ] ) as $run ) {
			if ( $run['id'] !== $keep_run_id ) {
				$this->engine->cancel( $run['id'] );
			}
		}
	}

	/**
	 * Take the "Run it now" lock, unless it was taken within the last LOCK_SECONDS.
	 *
	 * @since NEXT_VERSION
	 * @return bool True when this call holds it.
	 */
	private function take_lock(): bool {
		$held = (int) \get_option( self::LOCK_OPTION, 0 );
		if ( $held > time() - self::LOCK_SECONDS ) {
			return false;
		}
		if ( $held > 0 ) {
			\delete_option( self::LOCK_OPTION );
		}

		return \add_option( self::LOCK_OPTION, time(), '', false );
	}

	/**
	 * Local time of the next Monday run, as a Unix time.
	 *
	 * Always after now, so a run that starts on Monday queues the Monday after.
	 *
	 * @since NEXT_VERSION
	 * @param int|null $now Unix time to count from. Default: now.
	 * @return int
	 */
	public function next_monday( ?int $now = null ): int {
		$from = ( new \DateTimeImmutable( '@' . ( $now ?? time() ) ) )->setTimezone( \wp_timezone() );

		return $from->modify( 'next monday' )->setTime( self::RUN_HOUR, 0 )->getTimestamp();
	}

	/**
	 * What the Activity panel shows.
	 *
	 * `route` is a display read that never asks core, so it can lag by a day. It only decides what the panel
	 * says. Whether the briefing can really run is decided when it is switched on and by every step.
	 *
	 * @since NEXT_VERSION
	 * @return array{enabled: bool, running: bool, stopped: bool, nextRunAt: string, route: string, offReason: string}
	 */
	public function state(): array {
		$settings = self::settings();
		$upcoming = $this->upcoming();
		$next     = '';
		if ( $upcoming ) {
			$at   = RunPresenter::scheduled_time( $upcoming[0]['id'] );
			$next = is_int( $at ) ? gmdate( 'Y-m-d\TH:i:s\Z', $at ) : '';
		}
		$latest = $this->store->latest_run( WeeklyBriefing::SLUG, 'schedule' );

		return [
			'enabled'   => $settings['enabled'],
			'running'   => $settings['enabled'] && [] !== $this->active( array_column( $upcoming, 'id' ) ),
			'stopped'   => $settings['enabled'] && ! $upcoming && null !== $latest && RunStore::CANCELLED === $latest['status'],
			'nextRunAt' => $next,
			'route'     => ( new ProviderFactory( new ProviderSettings() ) )->default_text_route( TierManager::get_user_tier() ),
			'offReason' => $this->off_reason( $settings['reason'] ),
		];
	}

	/**
	 * The sentence that says why the briefing switched itself off.
	 *
	 * @since NEXT_VERSION
	 * @param string $reason The stored reason code, or ''.
	 * @return string
	 */
	private function off_reason( string $reason ): string {
		if ( 'user_cannot_publish' === $reason ) {
			return \__( 'Switched off because the person it ran for can no longer publish posts.', 'plume' );
		}
		if ( 'unexpected_charge' === $reason ) {
			return \__( 'Switched off because your AI provider reported a charge Plume did not expect. Check your provider settings, then switch it on again.', 'plume' );
		}

		return '';
	}

	/**
	 * Save the switch. Not autoloaded: it is read on the Activity screen and in a run only.
	 *
	 * @since NEXT_VERSION
	 * @param bool   $enabled Whether it is on.
	 * @param int    $user_id The person the runs act as.
	 * @param string $reason  Why it switched itself off, or ''.
	 * @return void
	 */
	private function save( bool $enabled, int $user_id, string $reason ): void {
		\update_option(
			self::OPTION,
			[
				'enabled' => $enabled,
				'user_id' => $user_id,
				'reason'  => $reason,
			],
			false
		);
	}

	/**
	 * Queued runs waiting for their Monday: queued, started by the schedule, no step taken.
	 *
	 * @since NEXT_VERSION
	 * @return array<int,array{id:int,status:string,trigger_type:string,steps:int,created_at:string,started_at:string,error_code:string}>
	 */
	private function upcoming(): array {
		return array_values(
			array_filter(
				$this->store->skill_runs( WeeklyBriefing::SLUG, [ RunStore::QUEUED ] ),
				static fn( array $run ): bool => 'schedule' === $run['trigger_type'] && 0 === $run['steps']
			)
		);
	}

	/**
	 * Runs being prepared now: running, or queued for a next step or started by a person.
	 *
	 * @since NEXT_VERSION
	 * @param int[]|null $upcoming_ids Run ids already known to be upcoming; computed when null.
	 * @return array<int,array{id:int,status:string,trigger_type:string,steps:int,created_at:string,started_at:string,error_code:string}>
	 */
	private function active( ?array $upcoming_ids = null ): array {
		$upcoming = $upcoming_ids ?? array_column( $this->upcoming(), 'id' );

		return array_values(
			array_filter(
				$this->store->skill_runs( WeeklyBriefing::SLUG, [ RunStore::QUEUED, RunStore::RUNNING ] ),
				static fn( array $run ): bool => ! in_array( $run['id'], $upcoming, true )
			)
		);
	}

	/**
	 * When two Monday runs exist, which racing calls can cause, keep the oldest and cancel the rest.
	 *
	 * The cancelled ones are marked `superseded`, so the daily check does not read them as a person's Stop.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	private function keep_one_upcoming(): void {
		$runs = $this->upcoming();
		array_shift( $runs );
		foreach ( $runs as $run ) {
			if ( $this->engine->cancel( $run['id'] ) ) {
				$this->store->update( $run['id'], [ 'error_code' => 'superseded' ], RunStore::CANCELLED );
			}
		}
	}

	/**
	 * End rows that no job stands behind, so they cannot block the chain for ever.
	 *
	 * A row counts as lost only when it has no pending or in-progress job and is old enough that a job
	 * being queued or saved right now cannot explain it. A healthy slow run is never touched. When the queue
	 * cannot be asked, nothing is called lost.
	 * A run waiting between two steps is aged from when it was created, so the instant between a step being
	 * saved and its job being queued is not covered. That is a rare miss that heals itself the next week.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	private function clear_lost_runs(): void {
		if ( ! RunPresenter::queue_available() || ! \function_exists( 'as_get_scheduled_actions' ) ) {
			return;
		}

		foreach ( $this->store->skill_runs( WeeklyBriefing::SLUG, [ RunStore::QUEUED, RunStore::RUNNING ] ) as $run ) {
			$running = RunStore::RUNNING === $run['status'];
			$since   = strtotime( ( $running && '' !== $run['started_at'] ? $run['started_at'] : $run['created_at'] ) . ' UTC' );
			$limit   = $running ? self::LOST_AFTER_RUNNING : self::LOST_AFTER_QUEUED;
			if ( false === $since || time() - $since < $limit || $this->has_job( $run['id'] ) ) {
				continue;
			}

			$this->store->update(
				$run['id'],
				[
					'status'      => RunStore::FAILED,
					'error_code'  => $running ? 'step_died' : 'queue_lost',
					'finished_at' => $this->store->now(),
				],
				$run['status']
			);
		}
	}

	/**
	 * Whether Action Scheduler holds a pending or in-progress step for a run.
	 *
	 * @since NEXT_VERSION
	 * @param int $run_id Run id.
	 * @return bool
	 */
	private function has_job( int $run_id ): bool {
		// 'pending' and 'in-progress' are Action Scheduler's own status names (ActionScheduler_Store).
		foreach ( [ 'pending', 'in-progress' ] as $status ) {
			$found = \as_get_scheduled_actions(
				[
					'hook'     => RunEngine::STEP_HOOK,
					'args'     => [ $run_id ],
					'group'    => RunEngine::GROUP,
					'status'   => $status,
					'per_page' => 1,
				],
				'ids'
			);
			if ( [] !== $found ) {
				return true;
			}
		}

		return false;
	}
}
