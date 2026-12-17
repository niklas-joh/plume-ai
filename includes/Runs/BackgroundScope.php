<?php
/**
 * Marks the code that runs inside a background run.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Runs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A stack of the background runs that are taking a step right now.
 *
 * The run engine enters a run before it hands a step to a skill and leaves it afterwards, so every
 * managed request made inside a step goes to the Worker's background lane. A skill cannot forget
 * the flag, and an unattended run can never spend the credits a person spends by hand.
 *
 * It is a stack so a nested enter and its leave cannot end the outer scope.
 *
 * @since NEXT_VERSION
 */
final class BackgroundScope {

	/**
	 * Run ids, innermost last.
	 *
	 * @since NEXT_VERSION
	 * @var int[]
	 */
	private static array $stack = [];

	/**
	 * Start a scope for a run.
	 *
	 * @since NEXT_VERSION
	 * @param int $run_id The run taking a step.
	 * @return void
	 */
	public static function enter( int $run_id ): void {
		self::$stack[] = $run_id;
	}

	/**
	 * End the innermost scope. Does nothing when there is none.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function leave(): void {
		array_pop( self::$stack );
	}

	/**
	 * Whether code is running inside a background run.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function active(): bool {
		return [] !== self::$stack;
	}

	/**
	 * The innermost run id, or 0 when no run is taking a step.
	 *
	 * @since NEXT_VERSION
	 * @return int
	 */
	public static function run_id(): int {
		return [] === self::$stack ? 0 : (int) end( self::$stack );
	}
}
