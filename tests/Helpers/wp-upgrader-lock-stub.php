<?php
/**
 * The two lock methods of core's WP_Upgrader, for unit tests.
 *
 * @package Plume\Tests
 */

declare( strict_types=1 );

if ( ! class_exists( 'WP_Upgrader' ) ) {
	/**
	 * A lock that is held in memory. Set `$held` to act as another request holding it.
	 */
	class WP_Upgrader {
		/** @var array<string, bool> */
		public static array $held = [];

		public static function create_lock( string $lock_name, ?int $release_timeout = null ): bool {
			if ( ! empty( self::$held[ $lock_name ] ) ) {
				return false;
			}
			self::$held[ $lock_name ] = true;
			return true;
		}

		public static function release_lock( string $lock_name ): bool {
			unset( self::$held[ $lock_name ] );
			return true;
		}
	}
}
