<?php
/**
 * The one helper of Elementor's that a copy of a part calls, for tests run without Elementor.
 *
 * @package Plume\Tests
 */

declare( strict_types=1 );

namespace Elementor;

if ( ! class_exists( Utils::class ) ) {
	/**
	 * Gives IDs of Elementor's shape.
	 */
	class Utils {

		public static function generate_random_string(): string {
			return dechex( random_int( 0x1000000, 0xfffffff ) );
		}
	}
}
