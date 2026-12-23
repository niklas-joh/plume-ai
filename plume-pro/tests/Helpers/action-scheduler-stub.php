<?php
/**
 * Stands in for Action Scheduler's readiness check in unit tests. Not ready unless a test says so.
 *
 * @package Plume\Pro\Tests
 */

declare( strict_types=1 );

if ( ! class_exists( 'ActionScheduler' ) ) {
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	class ActionScheduler {
		/** Whether a test wants the queue to be there. */
		public static bool $ready = false;

		public static function is_initialized(): bool {
			return self::$ready;
		}
	}
}
