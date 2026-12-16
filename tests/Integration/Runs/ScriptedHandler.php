<?php
/**
 * A skill handler whose steps a test writes as closures.
 *
 * @package Plume\Tests\Integration\Runs
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Runs;

use Plume\Runs\RunContext;
use Plume\Runs\StepHandler;
use Plume\Runs\StepResult;

/**
 * Runs the closure it was given as the step.
 *
 * @since NEXT_VERSION
 */
final class ScriptedHandler implements StepHandler {

	/**
	 * Build the handler.
	 *
	 * @since NEXT_VERSION
	 * @param \Closure $step       Receives the RunContext and returns a StepResult.
	 * @param string   $capability Capability the run's user needs.
	 */
	public function __construct( private \Closure $step, private string $capability = 'edit_posts' ) {}

	/**
	 * Capability the run's user needs.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public function capability(): string {
		return $this->capability;
	}

	/**
	 * Run the closure.
	 *
	 * @since NEXT_VERSION
	 * @param RunContext $context The run.
	 * @return StepResult
	 */
	public function step( RunContext $context ): StepResult {
		return ( $this->step )( $context );
	}
}
