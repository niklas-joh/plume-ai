<?php
/**
 * The weekly schedule of Plan my week.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Skills;

use Plume\Pro\Runs\RunEngine;
use Plume\Pro\Runs\RunPresenter;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Starts a Plan my week run once a week, on the day and at the hour the site owner chose, and on request.
 *
 * Action Scheduler runs a single action per week, and each run arms the next one before it starts, so a
 * run that fails can never stop the schedule. Its queue moves when someone visits the site, so the chosen
 * time is a preference and not a promise. The event is checked on every admin or cron request and put
 * back when it is missing, and removed when Plan my week is switched off or Plume Pro is deactivated.
 *
 * Starting a run is only ever done for a person the site owner chose, never for one a request supplied.
 *
 * @since 2.5.0
 */
final class PlanMyWeekSchedule {

	/**
	 * The action that starts a weekly run.
	 *
	 * @since 2.5.0
	 */
	public const HOOK = 'plume_pro_plan_week';

	/**
	 * Seconds a scheduled run waits before its one retry, when another background task held the service.
	 *
	 * @since 2.5.0
	 */
	public const RETRY_DELAY = 1800;

	/**
	 * Hook the event and the repair.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function register(): void {
		add_action( self::HOOK, [ self::class, 'fire' ] );
		add_action( 'init', [ self::class, 'heal' ] );
	}

	/**
	 * The next moment on the site's clock, on the chosen day and at the chosen hour, that is after the given moment.
	 *
	 * The days are added before the hour is set, so on the night the clocks go forward an hour that does not
	 * exist is moved on by an hour for that one night, and an hour that happens twice still runs once.
	 * Defaults to Sunday 18:00.
	 *
	 * @since 2.5.0
	 * @param int|null $now Unix time to count from. Now when omitted.
	 * @return int Unix time.
	 */
	public static function next_time( ?int $now = null ): int {
		$now  = $now ?? time();
		$zone = wp_timezone();
		$from = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( $zone );
		$days = ( PlanMyWeekSettings::day() - (int) $from->format( 'w' ) + 7 ) % 7;
		$when = $from->modify( '+' . $days . ' days' )->setTime( PlanMyWeekSettings::hour(), 0 );
		if ( $when->getTimestamp() <= $now ) {
			$when = $when->modify( '+7 days' );
		}

		return $when->getTimestamp();
	}

	/**
	 * Put exactly one future event in place, when Plan my week is on. Otherwise remove it.
	 *
	 * A skipped week is passed over: the event goes in the first slot after it.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function arm(): void {
		self::disarm();
		if ( ! PlanMyWeekSettings::enabled() ) {
			return;
		}
		if ( ! RunPresenter::queue_available() ) {
			return;
		}
		as_schedule_single_action( self::next_time( max( time(), PlanMyWeekSettings::skipped() ) ), self::HOOK, [], RunEngine::GROUP );
	}

	/**
	 * When the waiting weekly event is due, or null when none waits for a later time.
	 *
	 * @since NEXT_VERSION
	 * @return int|null Unix time.
	 */
	public static function pending(): ?int {
		if ( ! PlanMyWeekSettings::enabled() || ! RunPresenter::queue_available() ) {
			return null;
		}
		$next = as_next_scheduled_action( self::HOOK, null, RunEngine::GROUP );

		return is_int( $next ) ? $next : null;
	}

	/**
	 * Remove every pending event.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function disarm(): void {
		if ( RunPresenter::queue_available() ) {
			as_unschedule_all_actions( self::HOOK );
		}
	}

	/**
	 * Repair the schedule: an event missing while Plan my week is on is put back, and one left behind
	 * after it was switched off is removed.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function heal(): void {
		if ( ( ! is_admin() && ! wp_doing_cron() ) || ! RunPresenter::queue_available() ) {
			return;
		}
		// Pending or in progress.
		$scheduled = as_has_scheduled_action( self::HOOK );
		if ( PlanMyWeekSettings::enabled() && ! $scheduled ) {
			self::arm();
		} elseif ( ! PlanMyWeekSettings::enabled() && $scheduled ) {
			self::disarm();
		}
	}

	/**
	 * The weekly event: arm the next one first, then start this week's run.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function fire(): void {
		self::arm();
		self::start_run( false );
	}

	/**
	 * Start a run now.
	 *
	 * Checks, in order: this Plume AI offers everything the skill uses, and the person it acts as may manage the site
	 * and publish posts. A scheduled run also stands down while the weekly plan is off or paused. The licence is
	 * checked by the run's first step, so a lapsed site sees why in Activity.
	 *
	 * @since 2.5.0
	 * @param bool     $manual  True when a person pressed the button. They have seen why planning was paused, so it ends the pause.
	 * @param int|null $user_id The person the run acts as. The person who switched Plan my week on when omitted.
	 *                          The caller chooses it and never takes it from a request.
	 * @param bool     $sync    True when the person chose Plan now: every request is made straight away, at full
	 *                          credits, and never as a batch job. Only a manual run can ask for it.
	 * @return int|WP_Error The run id, or why no run was started.
	 */
	public static function start_run( bool $manual, ?int $user_id = null, bool $sync = false ) {
		if ( ! $manual && ! PlanMyWeekSettings::enabled() ) {
			return new WP_Error( 'plan_week_off', __( 'Plan my week is switched off.', 'plume-pro' ) );
		}
		if ( ! $manual && '' !== PlanMyWeekSettings::paused() ) {
			return new WP_Error( 'plan_week_paused', PlanMyWeekSettings::paused() );
		}
		if ( ! Skills::plan_my_week_available() ) {
			return new WP_Error( 'plan_week_unsupported', __( 'This version of Plume AI cannot run Plan my week. Update Plume AI.', 'plume-pro' ) );
		}

		$user_id = $user_id ?? PlanMyWeekSettings::user_id();
		if ( ! self::may_run( $user_id ) ) {
			if ( ! $manual ) {
				PlanMyWeekSettings::set_paused( __( 'Planning is paused because the person who switched it on can no longer manage the site and publish posts. Switch Plan my week off and on again to carry on.', 'plume-pro' ) );
			}
			return new WP_Error( 'plan_week_forbidden', __( 'Only someone who can manage the site and publish posts can plan the week.', 'plume-pro' ) );
		}

		$started = '';
		if ( $manual ) {
			$started = $sync ? PlanMyWeek::STARTED_NOW : PlanMyWeek::STARTED_BY_HAND;
		}
		$run = ( new RunEngine() )->start( PlanMyWeek::SLUG, $user_id, PlanMyWeek::RUN_BUDGET, 'now', $started );
		if ( $manual && ! is_wp_error( $run ) ) {
			PlanMyWeekSettings::set_paused( '' );
		}

		return $run;
	}

	/**
	 * Ask for one more run, half an hour from now, after a scheduled run found the service busy.
	 *
	 * @since 2.5.0
	 * @return bool Whether a retry was queued.
	 */
	public static function queue_retry(): bool {
		$user_id = PlanMyWeekSettings::user_id();
		if ( ! PlanMyWeekSettings::enabled() || ! self::may_run( $user_id ) ) {
			return false;
		}

		$run = ( new RunEngine() )->start( PlanMyWeek::SLUG, $user_id, PlanMyWeek::RUN_BUDGET, 'now', PlanMyWeek::STARTED_AS_RETRY, self::RETRY_DELAY );

		return ! is_wp_error( $run );
	}

	/**
	 * Whether this person may have Plan my week act for them: the same rights it takes to switch it on
	 * (manage the site) plus the right to publish the posts it proposes. Checked again on every scheduled
	 * start, so someone who has since lost either right does not keep it going.
	 *
	 * @since 2.5.0
	 * @param int $user_id The person.
	 * @return bool
	 */
	private static function may_run( int $user_id ): bool {
		return $user_id > 0 && user_can( $user_id, 'manage_options' ) && user_can( $user_id, 'publish_posts' );
	}
}
