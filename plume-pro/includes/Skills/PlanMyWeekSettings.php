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
 * Reads and writes the four options Plan my week keeps. Every option starts with `plume_pro_`, so
 * uninstalling Plume Pro removes them with the rest of its data.
 *
 * @since NEXT_VERSION
 */
final class PlanMyWeekSettings {

	/**
	 * Option: '1' when Plan my week is switched on.
	 *
	 * @since NEXT_VERSION
	 */
	public const ENABLED = 'plume_pro_plan_week_enabled';

	/**
	 * Option: how many posts a week to plan, 1 to 4.
	 *
	 * @since NEXT_VERSION
	 */
	public const PER_WEEK = 'plume_pro_plan_week_per_week';

	/**
	 * Option: the person the runs act as, who switched it on.
	 *
	 * @since NEXT_VERSION
	 */
	public const USER = 'plume_pro_plan_week_user';

	/**
	 * Option: a sentence saying why planning is paused, or ''.
	 *
	 * @since NEXT_VERSION
	 */
	public const PAUSED = 'plume_pro_plan_week_paused';

	/**
	 * Most posts a week. The Worker's Pro background pool is sized for this: 4 posts are 43 credits a week.
	 * Change the two together.
	 *
	 * @since NEXT_VERSION
	 */
	public const MAX_PER_WEEK = 4;

	/**
	 * Posts a week when nothing is saved.
	 *
	 * @since NEXT_VERSION
	 */
	public const DEFAULT_PER_WEEK = 3;

	/**
	 * Whether Plan my week is switched on.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function enabled(): bool {
		return '1' === (string) get_option( self::ENABLED, '0' );
	}

	/**
	 * Posts a week, always 1 to MAX_PER_WEEK.
	 *
	 * @since NEXT_VERSION
	 * @return int
	 */
	public static function per_week(): int {
		return self::clamp( (int) get_option( self::PER_WEEK, self::DEFAULT_PER_WEEK ) );
	}

	/**
	 * The person the runs act as, or 0.
	 *
	 * @since NEXT_VERSION
	 * @return int
	 */
	public static function user_id(): int {
		return max( 0, (int) get_option( self::USER, 0 ) );
	}

	/**
	 * Why planning is paused, or ''.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public static function paused(): string {
		return (string) get_option( self::PAUSED, '' );
	}

	/**
	 * Switch it on or off. Switching on or off clears any pause, so a fresh choice starts clean.
	 *
	 * @since NEXT_VERSION
	 * @param bool $on      Whether it is on.
	 * @param int  $user_id The person the runs act as. Never read from a request by the caller.
	 * @return void
	 */
	public static function set_enabled( bool $on, int $user_id ): void {
		update_option( self::ENABLED, $on ? '1' : '0', false );
		update_option( self::USER, $on ? max( 0, $user_id ) : 0, false );
		self::set_paused( '' );
	}

	/**
	 * Save the posts a week, clamped to 1 to MAX_PER_WEEK.
	 *
	 * @since NEXT_VERSION
	 * @param int $per_week Requested number.
	 * @return void
	 */
	public static function set_per_week( int $per_week ): void {
		update_option( self::PER_WEEK, self::clamp( $per_week ), false );
	}

	/**
	 * Record why planning is paused, or clear it with ''.
	 *
	 * @since NEXT_VERSION
	 * @param string $reason A plain sentence.
	 * @return void
	 */
	public static function set_paused( string $reason ): void {
		update_option( self::PAUSED, $reason, false );
	}

	/**
	 * Clamp a number of posts to what is allowed.
	 *
	 * @since NEXT_VERSION
	 * @param int $value Requested number.
	 * @return int
	 */
	public static function clamp( int $value ): int {
		return max( 1, min( self::MAX_PER_WEEK, $value ) );
	}
}
