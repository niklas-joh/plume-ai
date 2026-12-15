<?php
/**
 * Unit tests for the Calendar admin page.
 *
 * @package Plume\Tests\Unit\Admin
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Admin\CalendarPage;

if ( ! defined( 'PLUME_DIR' ) ) {
	define( 'PLUME_DIR', dirname( __DIR__, 3 ) . '/' );
}
if ( ! defined( 'PLUME_URL' ) ) {
	define( 'PLUME_URL', 'http://example.test/wp-content/plugins/plume/' );
}
if ( ! defined( 'PLUME_VERSION' ) ) {
	define( 'PLUME_VERSION', '0.0.0-test' );
}

/**
 * Covers the mount point, the capability check and the data handed to the bundle.
 *
 * @since NEXT_VERSION
 */
class CalendarPageTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'admin_url' )->justReturn( 'http://example.test/wp-admin/' );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce123' );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_data_gives_nonce_admin_url_and_the_users_edit_rights(): void {
		Functions\when( 'current_user_can' )->alias( fn( $cap ) => 'edit_others_posts' === $cap );

		$this->assertSame(
			[
				'nonce'    => 'nonce123',
				'adminUrl' => 'http://example.test/wp-admin/',
				'calendar' => [
					'userId'        => 7,
					'canEditOthers' => true,
				],
			],
			CalendarPage::data()
		);
	}

	public function test_data_reports_a_user_who_cannot_edit_others_posts(): void {
		Functions\when( 'current_user_can' )->justReturn( false );

		$this->assertFalse( CalendarPage::data()['calendar']['canEditOthers'] );
	}

	public function test_render_prints_the_mount_point_and_enqueues_the_bundle(): void {
		$scripts = [];
		$styles  = [];
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_enqueue_script' )->alias(
			function ( $handle, $src, $deps ) use ( &$scripts ): void {
				$scripts[ $handle ] = $deps;
			}
		);
		Functions\when( 'wp_set_script_translations' )->justReturn( true );
		Functions\when( 'wp_localize_script' )->justReturn( true );
		Functions\when( 'wp_enqueue_style' )->alias(
			function ( $handle, $src, $deps ) use ( &$styles ): void {
				$styles[ $handle ] = $deps;
			}
		);

		ob_start();
		CalendarPage::render();
		$html = ob_get_clean();

		$this->assertSame( '<div id="plume-calendar" class="plume-page"></div>', $html );
		$this->assertContains( 'wp-date', $scripts['plume-calendar'] );
		$this->assertSame( [ 'wp-components' ], $styles['plume-calendar'] );
	}

	public function test_render_refuses_a_user_who_cannot_edit_posts(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'esc_html__' )->returnArg();
		Functions\expect( 'wp_die' )->once()->andReturnUsing(
			function (): void {
				throw new \RuntimeException( 'died' );
			}
		);

		$this->expectException( \RuntimeException::class );
		CalendarPage::render();
	}
}
