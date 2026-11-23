<?php
/**
 * Default no-op stand-ins for WordPress functions that many unrelated tests reach
 * indirectly, so each test class does not have to stub them.
 *
 * Kept out of bootstrap.php on purpose: bootstrap.php loads Patchwork and then
 * requires this file, so Patchwork instruments it and Brain Monkey can still
 * redefine these functions in a test that asserts on them (Functions\expect()).
 * No return types: a Brain Monkey stub without andReturn() returns null.
 *
 * @package Plume\Tests
 */

declare( strict_types=1 );

if ( ! function_exists( 'wp_cache_delete' ) ) {
	/**
	 * No-op object-cache delete. UsageTracker::log_usage() calls it after its direct
	 * SQL increment, which every proxied request reaches.
	 *
	 * @param int|string $key   Cache key.
	 * @param string     $group Cache group.
	 * @return bool Always true.
	 */
	function wp_cache_delete( $key, $group = '' ) {
		return true;
	}
}
