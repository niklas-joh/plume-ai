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
 * The answer a skill's step gives the engine: go on, wait, finish, or fail.
 *
 * Extension API contract class (capability 'background.skills'): the constants and the constructors are
 * listed in `includes/Extension/manifest.json` and may not change within an API major. `wait()` and WAIT
 * belong to the capability 'background.batch': check `Api::supports( 'background.batch' )` before using
 * them, because an older Plume AI does not have them.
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
	 * Ask again later.
	 *
	 * @since NEXT_VERSION
	 */
	public const WAIT = 'wait';

	/**
	 * Use next(), wait(), done() or fail().
	 *
	 * @since 2.5.0
	 * @since NEXT_VERSION Added $delay.
	 * @param string              $kind  NEXT, WAIT, DONE or FAIL.
	 * @param array<string,mixed> $state What to keep for the next step.
	 * @param string              $text  The summary when done, the error code when failed.
	 * @param int                 $delay Seconds the skill asked to wait. Only wait() sets it.
	 */
	private function __construct(
		public readonly string $kind,
		public readonly array $state,
		public readonly string $text,
		public readonly int $delay = 0,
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
	 * Ask again later.
	 *
	 * Keep this state, and run this skill's next step after about `$seconds` seconds. Use it while a job
	 * from `RunContext::submit_ideas()` or `submit_draft()` is pending, with the `retry_after` that came
	 * back. Plume keeps the request between 3 minutes and an hour, and may wait longer as the wait grows,
	 * so a check is never more often than the work can finish. A run may wait for at most 26 hours in a
	 * row; after that it fails with the code `results_timeout`. A wait on a job that is still pending
	 * does not count as a step. Capability 'background.batch'.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $state   Plain data, stored as JSON. Keep the job id here.
	 * @param int                 $seconds Seconds to wait, as the job's `retry_after` said.
	 * @return self
	 */
	public static function wait( array $state, int $seconds = 180 ): self {
		return new self( self::WAIT, $state, '', $seconds );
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
