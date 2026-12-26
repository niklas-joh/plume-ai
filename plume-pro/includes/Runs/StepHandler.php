<?php
/**
 * What a skill implements to run in the background.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Runs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One skill's code for a background run, registered with RunEngine::add_handler().
 *
 * @since 2.5.0
 */
interface StepHandler {

	/**
	 * The capability the run's user must hold, checked when the run starts and before every step.
	 *
	 * @since 2.5.0
	 * @return string
	 */
	public function capability(): string;

	/**
	 * Do one step. Keep it short: a run is many steps, so no single request runs long.
	 *
	 * Reach the site only through RunContext, which applies the safety rules.
	 *
	 * @since 2.5.0
	 * @param RunContext $context The run, its saved state and the way to call tools.
	 * @return StepResult
	 */
	public function step( RunContext $context ): StepResult;
}
