<?php
/**
 * Unit tests for the start-up check in plume.php.
 *
 * @package Plume\Tests\Unit\Core
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Core;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;

/**
 * Covers what Plume does on a WordPress it cannot run on.
 *
 * @since NEXT_VERSION
 */
class StartupCheckTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * In its own process, because plume.php defines constants.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_an_old_wordpress_gets_a_notice_and_nothing_else_starts(): void {
		$notice = null;
		Functions\when( 'is_wp_version_compatible' )->justReturn( false );
		Functions\expect( 'register_activation_hook' )->never();
		Actions\expectAdded( 'plugins_loaded' )->never();
		Actions\expectAdded( 'admin_notices' )->once()->whenHappen(
			static function ( callable $callback ) use ( &$notice ): void {
				$notice = $callback;
			}
		);

		require dirname( __DIR__, 3 ) . '/plume.php';

		Functions\when( 'current_user_can' )->justReturn( true );
		ob_start();
		$notice();
		$this->assertStringContainsString( 'Plume needs WordPress ' . PLUME_MIN_WP_VERSION . '. Update WordPress to go on.', (string) ob_get_clean() );

		Functions\when( 'current_user_can' )->justReturn( false );
		ob_start();
		$notice();
		$this->assertSame( '', ob_get_clean(), 'Only people who can update WordPress are told.' );
	}
}
