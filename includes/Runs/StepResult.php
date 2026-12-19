<?php
/**
 * What one step of a background run decided.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Runs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The answer a skill's step gives the engine: go on, finish, or fail.
 *
 * Extension API contract class (capability 'background.skills'): the constants and the three
 * constructors are listed in `includes/Extension/manifest.json` and may not change within an API major.
 *
 * @since 2.5.0
 */
final class StepResult {

	/**
	 * Queue another step.
	 *
	 * @since 2.5.0
	 */
	public const NEXT = 'next';

	/**
	 * Finish the run.
	 *
	 * @since 2.5.0
	 */
	public const DONE = 'done';

	/**
	 * End the run as failed.
	 *
	 * @since 2.5.0
	 */
	public const FAIL = 'fail';

	/**
	 * Use next(), done() or fail().
	 *
	 * @since 2.5.0
	 * @param string              $kind  NEXT, DONE or FAIL.
	 * @param array<string,mixed> $state What to keep for the next step.
	 * @param string              $text  The summary when done, the error code when failed.
	 */
	private function __construct(
		public readonly string $kind,
		public readonly array $state,
		public readonly string $text,
	) {}

	/**
	 * Queue another step, keeping this state.
	 *
	 * @since 2.5.0
	 * @param array<string,mixed> $state Plain data, stored as JSON.
	 * @return self
	 */
	public static function next( array $state ): self {
		return new self( self::NEXT, $state, '' );
	}

	/**
	 * Finish the run.
	 *
	 * @since 2.5.0
	 * @param string              $summary One plain sentence for the person who reads the result.
	 * @param array<string,mixed> $state   Final state to keep.
	 * @return self
	 */
	public static function done( string $summary, array $state = [] ): self {
		return new self( self::DONE, $state, $summary );
	}

	/**
	 * End the run as failed.
	 *
	 * @since 2.5.0
	 * @param string $code Short machine code, at most 40 characters.
	 * @return self
	 */
	public static function fail( string $code ): self {
		return new self( self::FAIL, [], $code );
	}
}
