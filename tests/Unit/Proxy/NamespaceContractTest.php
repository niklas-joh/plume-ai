<?php
/**
 * Structural contract test: the PHP REST controllers must use the plume/v1 REST
 * namespace. The Worker's side is checked by plume-proxy/test/namespace-contract.test.ts.
 *
 * Runs in the standard phpunit (unit) job — no wp-env, no secrets, ~0 ms.
 * If this fails it means the Worker callback URL and the WordPress REST route
 * have diverged — the same class of bug that caused PR #596.
 *
 * @package Plume\Tests\Unit\Proxy
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Proxy;

use PHPUnit\Framework\TestCase;

/**
 * @since 1.8.0
 */
class NamespaceContractTest extends TestCase {

	/**
	 * Core PHP REST controllers must declare the plume/v1 namespace, not the legacy one.
	 *
	 * Uses RecursiveDirectoryIterator discovery so newly added controllers anywhere
	 * under includes/ are covered automatically without maintaining path patterns.
	 * All current *Controller.php files under includes/ register routes under plume/v1;
	 * add an explicit exclusion if a non-REST controller file is ever added here.
	 *
	 * @since 1.8.0
	 * @since 1.9.0 Switched from a hardcoded list to recursive file discovery.
	 */
	public function test_php_rest_controllers_use_plume_v1_namespace(): void {
		$iterator        = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( __DIR__ . '/../../../includes' )
		);
		$all_controllers = [];
		foreach ( $iterator as $file ) {
			if ( $file->isFile() && str_ends_with( $file->getFilename(), 'Controller.php' ) ) {
				$all_controllers[] = $file->getPathname();
			}
		}

		$this->assertNotEmpty( $all_controllers, 'No controller files found — includes/ directory missing or empty' );

		// The shared constant is the canonical declaration of the namespace.
		$rest_api_source = file_get_contents( __DIR__ . '/../../../includes/Core/RestApi.php' );
		$this->assertNotFalse( $rest_api_source, 'Could not read includes/Core/RestApi.php' );
		$this->assertStringContainsString(
			"'plume/v1'",
			$rest_api_source,
			"RestApi::API_NAMESPACE must be 'plume/v1'."
		);

		foreach ( $all_controllers as $file_path ) {
			$source = file_get_contents( $file_path );
			$this->assertNotFalse( $source, "Could not read: $file_path" );
			// Controllers register through RestApi::register(), which adds the namespace,
			// reference the shared RestApi::API_NAMESPACE constant, or (legacy style)
			// declare the 'plume/v1' literal locally.
			$this->assertTrue(
				str_contains( $source, 'RestApi::register(' ) || str_contains( $source, 'RestApi::API_NAMESPACE' ) || str_contains( $source, "'plume/v1'" ),
				basename( $file_path ) . " must use RestApi::register(), RestApi::API_NAMESPACE or the 'plume/v1' literal."
			);
			$this->assertStringNotContainsString(
				"'wp-ai-mind/v1'",
				$source,
				basename( $file_path ) . " must not use the legacy 'wp-ai-mind/v1' namespace."
			);
		}
	}
}
