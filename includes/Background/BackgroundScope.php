<?php
/**
 * Marks the code that runs inside a background run.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Background;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A stack of the background runs that are taking a step right now.
 *
 * Extension\BackgroundText enters a run before each request and leaves it afterwards, so every managed
 * request made for a run goes to the Worker's background lane. An add-on cannot forget the flag, and an
 * unattended run can never spend the credits a person spends by hand.
 *
 * It is a stack so a nested enter and its leave cannot end the outer scope.
 *
 * @since 2.5.0
 */
final class BackgroundScope {

	/**
	 * Run ids, innermost last.
	 *
	 * @since 2.5.0
	 * @var int[]
	 */
	private static array $stack = [];

	/**
	 * Start a scope for a run.
	 *
	 * @since 2.5.0
	 * @param int $run_id The run taking a step.
	 * @return void
	 */
	public static function enter( int $run_id ): void {
		self::$stack[] = $run_id;
	}

	/**
	 * End the innermost scope. Does nothing when there is none.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function leave(): void {
		array_pop( self::$stack );
	}

	/**
	 * Whether code is running inside a background run.
	 *
	 * @since 2.5.0
	 * @return bool
	 */
	public static function active(): bool {
		return [] !== self::$stack;
	}

	/**
	 * The innermost run id, or 0 when no run is taking a step.
	 *
	 * @since 2.5.0
	 * @return int
	 */
	public static function run_id(): int {
		return [] === self::$stack ? 0 : (int) end( self::$stack );
	}
}
