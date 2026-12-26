<?php
/**
 * The controls of the weekly plan on the Activity screen.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Skills;

use Plume\Extension\Api;
use Plume\Extension\BackgroundText;
use Plume\Pro\Admin\PlanMyWeekPage;
use Plume\Pro\Runs\RunStore;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Says what the Activity screen shows for the weekly plan, and carries out its buttons.
 *
 * The same settings and schedule as the Plan my week tab, so the two always agree. The person a
 * run acts as is the one passed in, which a caller takes from the logged in user, never from a request.
 *
 * @since NEXT_VERSION
 */
final class PlanMyWeekControls {

	/**
	 * The buttons: plan now, plan overnight, skip the next week, undo that, pause and resume.
	 *
	 * @since NEXT_VERSION
	 */
	public const ACTIONS = [ 'plan_now', 'plan_overnight', 'skip', 'unskip', 'pause', 'resume' ];

	/**
	 * A charge warning has to be read on the Plan my week tab first.
	 *
	 * @since NEXT_VERSION
	 */
	public const CODE_CHARGED = 'plan_week_charged';

	/**
	 * There is no active licence.
	 *
	 * @since NEXT_VERSION
	 */
	public const CODE_UNLICENSED = 'plan_week_unlicensed';

	/**
	 * The person may not publish posts.
	 *
	 * @since NEXT_VERSION
	 */
	public const CODE_FORBIDDEN = 'plan_week_forbidden';

	/**
	 * Whether a plan would use the allowance that comes with Plume, or null when this Plume AI cannot say.
	 *
	 * @since NEXT_VERSION
	 * @return bool|null
	 */
	public static function uses_allowance(): ?bool {
		return Api::supports( 'background.allowance' ) ? BackgroundText::uses_allowance() : null;
	}

	/**
	 * Why this person may not start a plan or switch the weekly plan on, or null when they may.
	 *
	 * @since NEXT_VERSION
	 * @param int  $user_id     The person.
	 * @param bool $seen_charge Whether they pressed the button on a screen that showed the charge warning.
	 * @return WP_Error|null With a `status` for REST.
	 */
	public static function refusal( int $user_id, bool $seen_charge = false ): ?WP_Error {
		if ( PlanMyWeekSettings::charged() && ! $seen_charge ) {
			return new WP_Error( self::CODE_CHARGED, PlanMyWeek::charge_notice(), [ 'status' => 409 ] );
		}
		if ( ! PlanMyWeek::has_licence() ) {
			return new WP_Error( self::CODE_UNLICENSED, __( 'Planning needs an active Plume Pro licence.', 'plume-pro' ), [ 'status' => 403 ] );
		}
		if ( ! user_can( $user_id, 'publish_posts' ) ) {
			return new WP_Error( self::CODE_FORBIDDEN, __( 'Only someone who can publish posts can plan a week.', 'plume-pro' ), [ 'status' => 403 ] );
		}

		return null;
	}

	/**
	 * The weekly plan as the Activity screen shows it, or null when there is nothing to show.
	 *
	 * There is something to show while the plan is on, after it was paused here, and while a charge
	 * warning waits.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id The person looking.
	 * @return array<string,mixed>|null
	 */
	public static function overview( int $user_id ): ?array {
		if ( ! user_can( $user_id, 'manage_options' ) || ! Skills::plan_my_week_available() ) {
			return null;
		}
		$enabled = PlanMyWeekSettings::enabled();
		$charged = PlanMyWeekSettings::charged();
		if ( ! $enabled && ! $charged && ! PlanMyWeekSettings::held() ) {
			return null;
		}

		$reason  = $enabled ? PlanMyWeekSettings::paused() : '';
		$on      = $enabled && '' === $reason;
		$next    = $on ? PlanMyWeekSchedule::pending() : null;
		$refusal = self::refusal( $user_id );
		$choices = [];
		if ( null === $refusal && ! PlanMyWeek::is_under_way() ) {
			$choices = false === self::uses_allowance() ? [ 'now' ] : [ 'overnight', 'now' ];
		}

		// A charge or a missing licence is worth saying. A person who may not publish just gets no button.
		$notice = $reason;
		if ( $charged || ( '' === $notice && self::CODE_UNLICENSED === $refusal?->get_error_code() ) ) {
			$notice = $refusal->get_error_message();
		}

		return [
			'label'       => __( 'Plan my week', 'plume-pro' ),
			'state'       => $on ? 'on' : 'paused',
			'nextRunAt'   => null === $next ? '' : gmdate( 'Y-m-d\TH:i:s\Z', $next ),
			'skipped'     => $on && PlanMyWeekSettings::skipped() > time(),
			'running'     => ( new RunStore() )->has_live_run( PlanMyWeek::SLUG ),
			'notice'      => $notice,
			'planChoices' => $choices,
			'canResume'   => ! $on && null === $refusal,
			'editUrl'     => \esc_url_raw( \admin_url( 'admin.php?page=' . PlanMyWeekPage::SLUG ) ),
		];
	}

	/**
	 * Carry out one button.
	 *
	 * Skip, undo skip and pause need no licence, so nobody is left with a schedule they cannot stop.
	 *
	 * @since NEXT_VERSION
	 * @param string $action  One of ACTIONS.
	 * @param int    $user_id The logged in person, who has already been checked for `manage_options`.
	 * @return WP_Error|null Why nothing was done, or null when it was.
	 */
	public static function perform( string $action, int $user_id ): ?WP_Error {
		if ( ! Skills::plan_my_week_available() ) {
			return new WP_Error( 'plan_week_unsupported', __( 'This version of Plume AI cannot run Plan my week. Update Plume AI.', 'plume-pro' ), [ 'status' => 409 ] );
		}

		$enabled = PlanMyWeekSettings::enabled();
		$on      = $enabled && '' === PlanMyWeekSettings::paused();

		switch ( $action ) {
			case 'plan_now':
			case 'plan_overnight':
				return self::plan( 'plan_now' === $action && false !== self::uses_allowance(), $user_id );

			case 'skip':
				if ( ! $on ) {
					return self::changed();
				}
				// A second press for the same week does not skip a second one.
				if ( PlanMyWeekSettings::skipped() > time() ) {
					return null;
				}
				$next = PlanMyWeekSchedule::pending();
				if ( null === $next ) {
					return self::changed();
				}
				PlanMyWeekSettings::set_skipped( $next );
				PlanMyWeekSchedule::arm();
				return null;

			case 'unskip':
				if ( ! $on ) {
					return self::changed();
				}
				PlanMyWeekSettings::set_skipped( 0 );
				PlanMyWeekSchedule::arm();
				return null;

			case 'pause':
				if ( ! $on ) {
					return self::changed();
				}
				PlanMyWeekSettings::set_enabled( false, 0 );
				PlanMyWeekSettings::set_held( true );
				PlanMyWeekSchedule::disarm();
				return null;

			case 'resume':
				$paused = $enabled ? ! $on : PlanMyWeekSettings::held();
				if ( ! $paused ) {
					return self::changed();
				}
				$refusal = self::refusal( $user_id );
				if ( null !== $refusal ) {
					return $refusal;
				}
				PlanMyWeekSettings::set_enabled( true, $user_id );
				PlanMyWeekSchedule::arm();
				return null;
		}

		return self::changed();
	}

	/**
	 * Start one plan, on the same route and budget as the buttons of the Plan my week tab.
	 *
	 * @param bool $sync    Whether every request is made straight away.
	 * @param int  $user_id The person the run acts as.
	 * @return WP_Error|null
	 */
	private static function plan( bool $sync, int $user_id ): ?WP_Error {
		$refusal = self::refusal( $user_id );
		if ( null !== $refusal ) {
			return $refusal;
		}
		if ( PlanMyWeek::is_under_way() ) {
			return new WP_Error( 'plan_week_busy', __( 'A plan may already be under way.', 'plume-pro' ), [ 'status' => 409 ] );
		}
		$run = PlanMyWeekSchedule::start_run( true, $user_id, $sync );
		if ( is_wp_error( $run ) ) {
			return new WP_Error( $run->get_error_code(), $run->get_error_message(), [ 'status' => 409 ] );
		}

		return null;
	}

	/**
	 * The answer to a button that no longer fits the plan's state, for example from a second open tab.
	 *
	 * @return WP_Error
	 */
	private static function changed(): WP_Error {
		return new WP_Error( 'plan_week_changed', __( 'The weekly plan has changed. Try again.', 'plume-pro' ), [ 'status' => 409 ] );
	}
}
