<?php
declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Runs;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Pro\Runs\InboxRestController;

class InboxRestControllerTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'rest_authorization_required_code' )->justReturn( 401 );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_a_person_who_can_edit_posts_may_use_the_routes(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->assertTrue( InboxRestController::check_permission() );
	}

	public function test_a_person_who_cannot_edit_posts_is_refused(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		$result = InboxRestController::check_permission();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'rest_forbidden', $result->get_error_code() );
	}

	public function test_the_kill_switch_answers_404_before_anything_else(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => 'plume_review_inbox_enabled' === $hook ? false : $value );
		$result = InboxRestController::check_permission();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'plume_inbox_off', $result->get_error_code() );
		$this->assertSame( 404, $result->get_error_data()['status'] );
	}
}
