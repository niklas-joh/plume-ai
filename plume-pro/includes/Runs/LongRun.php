<?php
/**
 * A skill that looks through a whole site.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Runs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A step handler that needs more steps than one that writes, and whose summary says all there is to say:
 * it proposes nothing, and a delayed step is not a wait for results.
 *
 * @since NEXT_VERSION
 */
interface LongRun extends StepHandler {

	/**
	 * Most steps one run may take. The engine never allows more than 200.
	 *
	 * @since NEXT_VERSION
	 */
	public function max_steps(): int;
}
