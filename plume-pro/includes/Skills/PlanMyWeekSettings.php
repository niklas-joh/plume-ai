<?php
/**
 * The saved settings of Plan my week.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Skills;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and writes the options Plan my week keeps. Every option starts with `plume_pro_`, so
 * uninstalling Plume Pro removes them with the rest of its data.
 *
 * @since 2.5.0
 */
final class PlanMyWeekSettings {

	/**
	 * Option: '1' when Plan my week is switched on.
	 *
	 * @since 2.5.0
	 */
	public const ENABLED = 'plume_pro_plan_week_enabled';

	/**
	 * Option: how many posts a plan drafts, 1 to 4.
	 *
	 * @since 2.5.0
	 */
	public const PER_WEEK = 'plume_pro_plan_week_per_week';

	/**
	 * Option: the person the runs act as, who switched it on.
	 *
	 * @since 2.5.0
	 */
	public const USER = 'plume_pro_plan_week_user';

	/**
	 * Option: a sentence saying why planning is paused, or ''.
	 *
	 * @since 2.5.0
	 */
	public const PAUSED = 'plume_pro_plan_week_paused';

	/**
	 * Option: '1' after a route that should cost Plume nothing reported a charge, until a person who saw the
	 * warning plans again.
	 *
	 * @since NEXT_VERSION
	 */
	public const CHARGED = 'plume_pro_plan_week_charged';

	/**
	 * Option: the day of the week the run starts on, 0 (Sunday) to 6 (Saturday), on the site's clock.
	 *
	 * @since 2.6.0
	 */
	public const DAY = 'plume_pro_plan_week_day';

	/**
	 * Option: the hour of the day the run starts at, 0 to 23, on the site's clock.
	 *
	 * @since 2.6.0
	 */
	public const HOUR = 'plume_pro_plan_week_hour';

	/**
	 * Option: the Unix time of the weekly plan the owner chose to skip, or 0.
	 *
	 * @since NEXT_VERSION
	 */
	public const SKIPPED = 'plume_pro_plan_week_skipped';

	/**
	 * Option: '1' while the weekly plan is off because the owner paused it in Activity.
	 *
	 * @since NEXT_VERSION
	 */
	public const HELD = 'plume_pro_plan_week_held';

	/**
	 * Day of the week when nothing is saved: Sunday, as PHP counts it.
	 *
	 * @since 2.6.0
	 */
	public const DEFAULT_DAY = 0;

	/**
	 * Hour of the day when nothing is saved: 18:00, the evening before the planned week starts.
	 *
	 * @since 2.6.0
	 */
	public const DEFAULT_HOUR = 18;

	/**
	 * Most posts a week. The Worker's Pro background pool is sized for this: 4 posts are 43 credits a week.
	 * Change the two together.
	 *
	 * @since 2.5.0
	 */
	public const MAX_PER_WEEK = 4;

	/**
	 * Posts a week when nothing is saved.
	 *
	 * @since 2.5.0
	 */
	public const DEFAULT_PER_WEEK = 3;

	/**
	 * Whether Plan my week is switched on.
	 *
	 * @since 2.5.0
	 * @return bool
	 */
	public static function enabled(): bool {
		return '1' === (string) get_option( self::ENABLED, '0' );
	}

	/**
	 * Posts a week, always 1 to MAX_PER_WEEK.
	 *
	 * @since 2.5.0
	 * @return int
	 */
	public static function per_week(): int {
		return self::clamp( (int) get_option( self::PER_WEEK, self::DEFAULT_PER_WEEK ) );
	}

	/**
	 * The day of the week the run starts on, 0 (Sunday) to 6 (Saturday). A value that is not a whole
	 * number reads as Sunday, and one out of range is brought into it.
	 *
	 * @since 2.6.0
	 * @return int
	 */
	public static function day(): int {
		return self::whole( get_option( self::DAY, self::DEFAULT_DAY ), self::DEFAULT_DAY, 6 );
	}

	/**
	 * The hour of the day the run starts at, 0 to 23. A value that is not a whole number reads as 18,
	 * and one out of range is brought into it.
	 *
	 * @since 2.6.0
	 * @return int
	 */
	public static function hour(): int {
		return self::whole( get_option( self::HOUR, self::DEFAULT_HOUR ), self::DEFAULT_HOUR, 23 );
	}

	/**
	 * The person the runs act as, or 0.
	 *
	 * @since 2.5.0
	 * @return int
	 */
	public static function user_id(): int {
		return max( 0, (int) get_option( self::USER, 0 ) );
	}

	/**
	 * Why planning is paused, or ''.
	 *
	 * @since 2.5.0
	 * @return string
	 */
	public static function paused(): string {
		return (string) get_option( self::PAUSED, '' );
	}

	/**
	 * Switch it on or off. Switching on or off clears any pause, so a fresh choice starts clean.
	 *
	 * @since 2.5.0
	 * @param bool $on      Whether it is on.
	 * @param int  $user_id The person the runs act as. Never read from a request by the caller.
	 * @return void
	 */
	public static function set_enabled( bool $on, int $user_id ): void {
		update_option( self::ENABLED, $on ? '1' : '0', false );
		update_option( self::USER, $on ? max( 0, $user_id ) : 0, false );
		self::set_paused( '' );
		self::set_held( false );
		self::set_skipped( 0 );
	}

	/**
	 * Save the posts a week, clamped to 1 to MAX_PER_WEEK.
	 *
	 * @since 2.5.0
	 * @param int $per_week Requested number.
	 * @return void
	 */
	public static function set_per_week( int $per_week ): void {
		update_option( self::PER_WEEK, self::clamp( $per_week ), false );
	}

	/**
	 * Save the day the run starts on, brought into 0 (Sunday) to 6 (Saturday).
	 *
	 * @since 2.6.0
	 * @param int $day Requested day.
	 * @return void
	 */
	public static function set_day( int $day ): void {
		$day = max( 0, min( 6, $day ) );
		if ( self::day() !== $day ) {
			// A skipped week belongs to the old schedule.
			self::set_skipped( 0 );
		}
		update_option( self::DAY, $day, false );
	}

	/**
	 * Save the hour the run starts at, brought into 0 to 23.
	 *
	 * @since 2.6.0
	 * @param int $hour Requested hour.
	 * @return void
	 */
	public static function set_hour( int $hour ): void {
		$hour = max( 0, min( 23, $hour ) );
		if ( self::hour() !== $hour ) {
			self::set_skipped( 0 );
		}
		update_option( self::HOUR, $hour, false );
	}

	/**
	 * Record why planning is paused, or clear it with ''.
	 *
	 * @since 2.5.0
	 * @param string $reason A plain sentence.
	 * @return void
	 */
	public static function set_paused( string $reason ): void {
		update_option( self::PAUSED, $reason, false );
	}

	/**
	 * Whether a warning about an unexpected charge is waiting for a person.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function charged(): bool {
		return '1' === (string) get_option( self::CHARGED, '0' );
	}

	/**
	 * Raise or clear the warning about an unexpected charge.
	 *
	 * @since NEXT_VERSION
	 * @param bool $charged Whether the warning waits.
	 * @return void
	 */
	public static function set_charged( bool $charged ): void {
		update_option( self::CHARGED, $charged ? '1' : '0', false );
	}

	/**
	 * The Unix time of the weekly plan being skipped, or 0. A time that has passed skips nothing.
	 *
	 * @since NEXT_VERSION
	 * @return int
	 */
	public static function skipped(): int {
		return max( 0, (int) get_option( self::SKIPPED, 0 ) );
	}

	/**
	 * Skip the weekly plan due at this time, or clear the skip with 0.
	 *
	 * @since NEXT_VERSION
	 * @param int $time Unix time.
	 * @return void
	 */
	public static function set_skipped( int $time ): void {
		update_option( self::SKIPPED, max( 0, $time ), false );
	}

	/**
	 * Whether the owner paused the weekly plan in Activity.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function held(): bool {
		return '1' === (string) get_option( self::HELD, '0' );
	}

	/**
	 * Remember, or forget, that the owner paused the weekly plan.
	 *
	 * @since NEXT_VERSION
	 * @param bool $held Whether it is paused.
	 * @return void
	 */
	public static function set_held( bool $held ): void {
		update_option( self::HELD, $held ? '1' : '0', false );
	}

	/**
	 * Clamp a number of posts to what is allowed.
	 *
	 * @since 2.5.0
	 * @param int $value Requested number.
	 * @return int
	 */
	public static function clamp( int $value ): int {
		return max( 1, min( self::MAX_PER_WEEK, $value ) );
	}

	/**
	 * Read a stored value as a whole number between 0 and a top, or use a default when it is not one.
	 *
	 * @since 2.6.0
	 * @param mixed $value    What the database holds.
	 * @param int   $fallback Used when the value is not a whole number.
	 * @param int   $top      Largest allowed value.
	 * @return int
	 */
	private static function whole( $value, int $fallback, int $top ): int {
		if ( is_int( $value ) || ( is_string( $value ) && 1 === preg_match( '/^-?\d+$/', $value ) ) ) {
			return max( 0, min( $top, (int) $value ) );
		}

		return $fallback;
	}
}
