<?php
/**
 * Unit tests for holding back a Plume Pro update that needs a newer WordPress.
 *
 * @package Plume\Pro\Tests\Unit\Licensing
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Licensing;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Pro\Licensing\UpdateGuard;

/**
 * Covers UpdateGuard.
 *
 * @since NEXT_VERSION
 */
class UpdateGuardTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		// This site runs WordPress 6.9.
		Functions\when( 'is_wp_version_compatible' )->alias(
			static fn( $required ): bool => '' === (string) $required || version_compare( '6.9', (string) $required, '>=' )
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * The update list as the Freemius SDK leaves it, with one other plugin in it.
	 *
	 * @param string $requires WordPress version the Plume Pro release needs.
	 * @return object
	 */
	private static function updates( string $requires ): object {
		return (object) [
			'response' => [
				'plume-pro/plume-pro.php' => (object) [ 'requires' => $requires ],
				'other/other.php'         => (object) [ 'requires' => '9.9' ],
			],
		];
	}

	/**
	 * Update list where the Plume Pro entry carries requires_platform_version instead of requires.
	 *
	 * @param string $requires WordPress version the Plume Pro release needs.
	 * @return object
	 */
	private static function updates_via_platform_version( string $requires ): object {
		return (object) [
			'response' => [
				'plume-pro/plume-pro.php' => (object) [ 'requires_platform_version' => $requires ],
				'other/other.php'         => (object) [ 'requires' => '9.9' ],
			],
		];
	}

	public function test_an_update_blocked_by_requires_platform_version_is_not_offered(): void {
		$updates = self::updates_via_platform_version( '7.0' );

		$filtered = UpdateGuard::remove_unusable_update( $updates );

		$this->assertSame( [ 'other/other.php' ], array_keys( $filtered->response ) );
	}

	public function test_an_update_this_wordpress_cannot_run_is_not_offered(): void {
		$updates = self::updates( '7.0' );

		$filtered = UpdateGuard::remove_unusable_update( $updates );

		$this->assertSame( [ 'other/other.php' ], array_keys( $filtered->response ) );
		$this->assertArrayHasKey( 'plume-pro/plume-pro.php', $updates->response, 'The stored list is left as it was.' );
	}

	public function test_an_update_this_wordpress_can_run_is_offered(): void {
		$updates = self::updates( '6.9' );

		$this->assertSame( $updates, UpdateGuard::remove_unusable_update( $updates ) );
	}

	public function test_an_empty_update_list_is_passed_through(): void {
		$this->assertFalse( UpdateGuard::remove_unusable_update( false ) );
	}

	public function test_the_licence_page_says_why_a_newer_release_is_not_offered(): void {
		$page = UpdateGuard::explain( '<div>page</div>', (object) [ 'requires_platform_version' => '7.0' ] );

		$this->assertStringContainsString( 'A newer Plume Pro needs WordPress 7.0. Update WordPress to get it.', $page );
		$this->assertStringEndsWith( '<div>page</div>', $page );
	}

	public function test_the_licence_page_is_unchanged_when_no_release_is_held_back(): void {
		$this->assertSame( 'page', UpdateGuard::explain( 'page', false ) );
		$this->assertSame( 'page', UpdateGuard::explain( 'page', (object) [ 'requires_platform_version' => '6.9' ] ) );
	}
}
