<?php
/**
 * The two switches, Every month and Email me, and the run they arm.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteCheck;

use Plume\Pro\Core\OptionLock;
use Plume\Pro\Runs\RunEngine;
use Plume\Pro\Runs\RunPresenter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One Action Scheduler action waits for the next month. Each run arms the one after it before it
 * starts, so a run that fails never stops the schedule. It acts as the administrator who switched it
 * on, checked again every time, and nobody takes it over without switching it on themselves.
 *
 * @since NEXT_VERSION
 */
final class CheckSchedule {

	public const HOOK = 'plume_pro_site_check_month';

	public const OPTION = 'plume_pro_site_check_switches';

	private const LOCK = 'plume_pro_site_check_switches_lock';

	/**
	 * Days that at least pass between two monthly runs.
	 */
	public const APART = 20;

	/**
	 * Hook the month's action, the second look and the repair.
	 *
	 * @since NEXT_VERSION
	 */
	public static function register(): void {
		\add_action( self::HOOK, [ self::class, 'fire' ] );
		\add_action( CheckNews::HOOK, [ CheckNews::class, 'confirm' ] );
		\add_action( 'init', [ self::class, 'heal' ] );
	}

	/**
	 * The switches as they stand. All off on a site where nobody has been shown a result yet.
	 *
	 * @since NEXT_VERSION
	 *
	 * @return array{monthly: bool, email: bool, user: int, day: int, minute: int, last: int, mailed: int}
	 */
	public static function switches(): array {
		OptionLock::forget( self::OPTION );
		$stored = (array) \get_option( self::OPTION, [] );

		return [
			'monthly' => (bool) ( $stored['monthly'] ?? false ),
			'email'   => (bool) ( $stored['email'] ?? false ),
			'user'    => (int) ( $stored['user'] ?? 0 ),
			'day'     => (int) ( $stored['day'] ?? 1 ),
			'minute'  => (int) ( $stored['minute'] ?? 0 ),
			'last'    => (int) ( $stored['last'] ?? 0 ),
			'mailed'  => (int) ( $stored['mailed'] ?? 0 ),
		];
	}

	/**
	 * Change the switches, one change at a time.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param callable $change Takes the switches and returns them changed.
	 * @return array<string,mixed>|\WP_Error The switches as saved.
	 */
	public static function change( callable $change ) {
		return OptionLock::run(
			self::LOCK,
			static function () use ( $change ) {
				$switches = $change( self::switches() );
				\update_option( self::OPTION, $switches, false );

				return $switches;
			},
			true,
			CheckStore::busy()
		);
	}

	/**
	 * The first moment on the chosen day of a month, between 1 and 5 in the night by the site's clock,
	 * that is more than a day away and long enough after the last run. A month without that day uses its
	 * last one.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param int      $day    Day of the month, 1 to 31.
	 * @param int      $minute Minutes after 1 in the night, under 240.
	 * @param int      $last   When the last run started, or 0.
	 * @param int|null $now    Unix time to count from. Now when omitted.
	 * @return int Unix time.
	 */
	public static function next_time( int $day, int $minute, int $last = 0, ?int $now = null ): int {
		$after = max( ( $now ?? time() ) + DAY_IN_SECONDS, $last ? $last + self::APART * DAY_IN_SECONDS : 0 );
		$month = ( new \DateTimeImmutable( '@' . $after ) )->setTimezone( \wp_timezone() )->modify( 'first day of this month' );
		while ( true ) {
			$when = $month
				->setDate( (int) $month->format( 'Y' ), (int) $month->format( 'n' ), min( max( 1, $day ), (int) $month->format( 't' ) ) )
				->setTime( 1 + intdiv( $minute, 60 ), $minute % 60 );
			if ( $when->getTimestamp() > $after ) {
				return $when->getTimestamp();
			}
			// From the first of a month, so no month is stepped over.
			$month = $month->modify( 'first day of next month' );
		}
	}

	/**
	 * Put exactly one action in place for the next run, while the switch is on.
	 *
	 * @since NEXT_VERSION
	 */
	public static function arm(): void {
		self::disarm();
		$switches = self::switches();
		if ( $switches['monthly'] && SiteCheck::enabled() && RunPresenter::queue_available() ) {
			\as_schedule_single_action( self::next_time( $switches['day'], $switches['minute'], $switches['last'] ), self::HOOK, [], RunEngine::GROUP );
		}
	}

	/**
	 * Remove the waiting run.
	 *
	 * @since NEXT_VERSION
	 */
	public static function disarm(): void {
		if ( RunPresenter::queue_available() ) {
			\as_unschedule_all_actions( self::HOOK );
		}
	}

	/**
	 * Put back an action that went missing, and remove any left behind after switching off.
	 *
	 * @since NEXT_VERSION
	 */
	public static function heal(): void {
		if ( ( ! \is_admin() && ! \wp_doing_cron() ) || false === \get_option( self::OPTION ) || ! RunPresenter::queue_available() ) {
			return;
		}
		// Pending or in progress.
		$armed = \as_has_scheduled_action( self::HOOK );
		if ( self::switches()['monthly'] && SiteCheck::enabled() ) {
			if ( ! $armed ) {
				self::arm();
			}
			// It reads the stored findings, so not on every admin screen.
			if ( \wp_doing_cron() ) {
				CheckNews::heal();
			}
			return;
		}
		if ( $armed ) {
			self::disarm();
		}
		CheckNews::cancel();
	}

	/**
	 * The month's run: stop for good if it may not go on, else arm the next one and start the check.
	 *
	 * @since NEXT_VERSION
	 */
	public static function fire(): void {
		$switches = self::switches();
		if ( ! $switches['monthly'] || ! SiteCheck::enabled() ) {
			return;
		}
		if ( ! SiteCheck::licensed() || ! self::may_run( $switches['user'] ) ) {
			self::turn_off();
			return;
		}
		self::arm();

		$previous = \get_current_user_id();
		\wp_set_current_user( $switches['user'] );
		try {
			$started = SiteCheck::begin( $switches['user'], true );
		} finally {
			\wp_set_current_user( $previous );
		}
		if ( ! \is_wp_error( $started ) ) {
			self::change( static fn( array $now ): array => [ 'last' => time() ] + $now );
			// Again, so the next one is counted from this run when it started late.
			self::arm();
		}
	}

	/**
	 * Whether the month's run may act as this person: an administrator who may use the check.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param int $user_id The person.
	 */
	public static function may_run( int $user_id ): bool {
		if ( $user_id <= 0 || ! \user_can( $user_id, 'manage_options' ) ) {
			return false;
		}
		$previous = \get_current_user_id();
		\wp_set_current_user( $user_id );
		try {
			return SiteCheck::may_use();
		} finally {
			\wp_set_current_user( $previous );
		}
	}

	/**
	 * Switch the month off, with everything waiting for it.
	 *
	 * @since NEXT_VERSION
	 */
	public static function turn_off(): void {
		self::change( static fn( array $switches ): array => [ 'monthly' => false ] + $switches );
		self::disarm();
		CheckNews::drop_unconfirmed();
	}

	/**
	 * What the current person switched. Whoever switches something on is who it then runs as and who
	 * is emailed. Switching the email on switches the month on with it.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param bool|null $monthly Every month, or null to leave it.
	 * @param bool|null $email   Email me, or null to leave it.
	 * @return array<string,mixed>|\WP_Error The switches as saved.
	 */
	public static function set( ?bool $monthly, ?bool $email ) {
		if ( false === $monthly ) {
			self::turn_off();
			return self::switches();
		}
		$user_id = \get_current_user_id();
		$saved   = self::change(
			static function ( array $switches ) use ( $monthly, $email, $user_id ): array {
				if ( true === $monthly || true === $email ) {
					if ( ! $switches['monthly'] ) {
						$switches['day']     = (int) \wp_date( 'j' );
						$switches['minute']  = \wp_rand( 0, 239 );
						$switches['monthly'] = true;
					}
					// Somebody else taking it over is emailed only when they ask to be.
					if ( $switches['user'] !== $user_id ) {
						$switches['email'] = false;
					}
					$switches['user'] = $user_id;
				}
				$switches['email'] = $email ?? $switches['email'];

				return $switches;
			}
		);
		// A run already waiting keeps its date: arming again could push it on by a month.
		if ( ! \is_wp_error( $saved ) && $saved['monthly'] && RunPresenter::queue_available() && ! \as_has_scheduled_action( self::HOOK ) ) {
			self::arm();
		}

		return $saved;
	}

	/**
	 * The first time an administrator is shown the result of a check they started, both switches go on,
	 * in view. A choice already made is never touched.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param array<string,mixed> $check As CheckStore::get() gives it.
	 */
	public static function first_shown( array $check ): void {
		// Only ever the first time: a saved choice is never touched.
		if ( false !== \get_option( self::OPTION ) ) {
			return;
		}
		$user_id = \get_current_user_id();
		if ( ! $user_id || (int) $check['user'] !== $user_id || null !== SiteCheck::blocked() || ! self::may_run( $user_id ) ) {
			return;
		}
		self::set( true, true );
	}

	/**
	 * The switches as an administrator sees them: on only while it can run, and Email me only to the
	 * person the email goes to.
	 *
	 * @since NEXT_VERSION
	 *
	 * @return array{monthly: bool, email: bool}
	 */
	public static function view(): array {
		$switches = self::switches();
		$monthly  = $switches['monthly'] && SiteCheck::licensed() && self::may_run( $switches['user'] );

		return [
			'monthly' => $monthly,
			'email'   => $monthly && $switches['email'] && \get_current_user_id() === $switches['user'],
		];
	}
}
