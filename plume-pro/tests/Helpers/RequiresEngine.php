<?php
/**
 * Skips tests of the engine against a Plume AI that predates it.
 *
 * @package Plume\Pro\Tests
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Helpers;

use Plume\Pro\Runs\Setup;

/**
 * The run engine only starts when Plume AI offers what it uses, so its tests need the same.
 */
trait RequiresEngine {

	/**
	 * Skip the test when the copy of Plume AI under test cannot run the engine.
	 *
	 * @return void
	 */
	private function require_engine(): void {
		if ( ! class_exists( \Plume\Extension\Api::class ) || ! Setup::available() ) {
			$this->markTestSkipped( 'This copy of Plume AI cannot run the background engine.' );
		}
	}
}
