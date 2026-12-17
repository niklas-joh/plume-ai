<?php
/**
 * What a skill implements to run in the background.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Runs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One skill's code for a background run, registered with the `plume_background_run_handlers` filter.
 *
 * Extension API contract class (capability 'background.skills'): add-ons implement it, so its
 * methods are listed in `includes/Extension/manifest.json` and may not change within an API major.
 * The rules a skill follows are on `Hooks::BACKGROUND_SKILLS`.
 *
 * @since NEXT_VERSION
 */
interface StepHandler {

	/**
	 * The capability the run's user must hold, checked when the run starts and before every step.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public function capability(): string;

	/**
	 * Do one step. Keep it short: a run is many steps, so no single request runs long.
	 *
	 * Reach the site only through RunContext::call(), which applies the safety rules.
	 *
	 * @since NEXT_VERSION
	 * @param RunContext $context The run, its saved state and the way to call tools.
	 * @return StepResult
	 */
	public function step( RunContext $context ): StepResult;
}
