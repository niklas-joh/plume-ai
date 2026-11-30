<?php
/**
 * Bootstrap for Plume Pro unit and contract tests.
 *
 * Uses the free plugin's dev dependencies (PHPUnit, Brain Monkey) from the repository
 * root. The Freemius SDK is deliberately not loaded: unit tests never start it.
 *
 * Set PLUME_FREE_DIR to test against another copy of the free plugin, for example the
 * latest release (CI job "Pro against released free").
 *
 * @package Plume\Pro\Tests
 */

declare( strict_types=1 );

$plume_pro_dir  = dirname( __DIR__ );
$plume_repo_dir = dirname( $plume_pro_dir );
$plume_free_dir = rtrim( (string) ( getenv( 'PLUME_FREE_DIR' ) ?: $plume_repo_dir ), '/' );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', $plume_repo_dir . '/' );
}
defined( 'PLUME_PRO_VERSION' ) || define( 'PLUME_PRO_VERSION', '0.0.0-test' );
defined( 'PLUME_PRO_FILE' ) || define( 'PLUME_PRO_FILE', $plume_pro_dir . '/plume-pro.php' );
defined( 'PLUME_PRO_DIR' ) || define( 'PLUME_PRO_DIR', $plume_pro_dir . '/' );
defined( 'PLUME_PRO_BASENAME' ) || define( 'PLUME_PRO_BASENAME', 'plume-pro/plume-pro.php' );
defined( 'PLUME_PRO_REQUIRED_API_MAJOR' ) || define( 'PLUME_PRO_REQUIRED_API_MAJOR', 1 );
defined( 'PLUME_PRO_TESTS_FREE_DIR' ) || define( 'PLUME_PRO_TESTS_FREE_DIR', $plume_free_dir );

$plume_loader = require $plume_repo_dir . '/vendor/autoload.php';
require_once $plume_repo_dir . '/vendor/antecedent/patchwork/Patchwork.php';

// Point Plume\ at the free copy under test (replacing the working tree mapping, so a
// class missing from a released copy stays missing) and add Plume Pro's namespaces.
// Composer tries the longest matching prefix first, so Plume\Pro\ wins over Plume\.
$plume_loader->setPsr4( 'Plume\\', [ $plume_free_dir . '/includes/' ] );
$plume_loader->addPsr4( 'Plume\\Pro\\', [ $plume_pro_dir . '/includes/' ] );
$plume_loader->addPsr4( 'Plume\\Pro\\Tests\\', [ $plume_pro_dir . '/tests/' ] );

if ( ! class_exists( 'WP_Error' ) ) {
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	class WP_Error {
		public function __construct( public string $code = '', public string $message = '', public mixed $data = null ) {}
		public function get_error_code(): string {
			return $this->code;
		}
		public function get_error_message(): string {
			return $this->message;
		}
	}
}
