<?php
/**
 * Bootstrap for Plume Pro integration tests in the wp-env tests-wordpress container.
 *
 * Expects Plume AI at plugins/plume and Plume Pro at plugins/plume-pro (the wp-env
 * mappings in CONTRIBUTING.md). Loads them in WordPress's own order: Pro first.
 *
 * @package Plume\Pro\Tests
 */

declare( strict_types=1 );

$_tests_dir = getenv( 'WP_TESTS_DIR' ) ?: '/tmp/wordpress-tests-lib';
if ( ! file_exists( $_tests_dir . '/includes/functions.php' ) ) {
	fprintf( STDERR, "ERROR: WordPress test library not found at %s\n", $_tests_dir );
	exit( 1 );
}
require_once $_tests_dir . '/includes/functions.php';

// Plume AI's dev dependencies (PHPUnit polyfills) live in the free plugin's vendor/.
$plume_free_dir = getenv( 'PLUME_FREE_DIR' ) ?: dirname( __DIR__, 2 );

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $plume_free_dir ): void {
		require_once WP_PLUGIN_DIR . '/plume-pro/plume-pro.php';
		require_once $plume_free_dir . '/plume.php';
	}
);

require_once $_tests_dir . '/includes/bootstrap.php';
