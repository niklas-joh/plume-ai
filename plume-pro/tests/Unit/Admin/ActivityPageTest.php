<?php
declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Pro\Admin\ActivityPage;

class ActivityPageTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'admin_url' )->alias( static fn( string $path = '' ): string => 'http://example.test/wp-admin/' . $path );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce123' );
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_data_carries_the_nonce_and_the_bulk_limit(): void {
		$data = ActivityPage::data();

		$this->assertSame( 'nonce123', $data['nonce'] );
		$this->assertSame( [ 'bulkLimit' => \Plume\Pro\Runs\InboxRestController::BULK_LIMIT ], $data['inbox'] );
	}

	public function test_data_nests_the_retention_days_as_an_int(): void {
		$data = ActivityPage::data();

		$this->assertSame( [ 'retentionDays' => 90 ], $data['activity'] );
		$this->assertSame( [ 'nonce', 'inbox', 'activity' ], array_keys( $data ) );
	}

	public function test_the_retention_days_follow_the_filter(): void {
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => 'plume_background_run_retention_days' === $hook ? '30' : $value );

		$this->assertSame( [ 'retentionDays' => 30 ], ActivityPage::data()['activity'] );
	}

	public function test_render_refuses_someone_who_cannot_edit_posts(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\expect( 'wp_die' )->once()->with( 'You do not have permission to view this screen.', 403 )->andThrow( new \RuntimeException( 'died' ) );

		$this->expectException( \RuntimeException::class );
		ActivityPage::render();
	}

	public function test_render_refuses_everyone_while_the_inbox_is_switched_off(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => 'plume_review_inbox_enabled' === $hook ? false : $value );
		Functions\expect( 'wp_die' )->once()->andThrow( new \RuntimeException( 'died' ) );

		$this->expectException( \RuntimeException::class );
		ActivityPage::render();
	}
}
