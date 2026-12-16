<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Runs;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Runs\Inbox;

class InboxTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_the_inbox_is_on_unless_the_filter_says_false(): void {
		Filters\expectApplied( 'plume_review_inbox_enabled' )->once()->with( true )->andReturn( true );
		$this->assertTrue( Inbox::enabled() );

		Filters\expectApplied( 'plume_review_inbox_enabled' )->once()->andReturn( false );
		$this->assertFalse( Inbox::enabled() );
	}

	public function test_a_person_sees_their_own_runs_and_a_site_manager_sees_all(): void {
		Functions\when( 'user_can' )->alias( static fn( $user, $cap ) => 'edit_posts' === $cap || ( 'manage_options' === $cap && 9 === $user ) );

		$this->assertTrue( Inbox::can_see( [ 'run_user_id' => 3 ], 3 ) );
		$this->assertFalse( Inbox::can_see( [ 'run_user_id' => 3 ], 4 ) );
		$this->assertTrue( Inbox::can_see( [ 'run_user_id' => 3 ], 9 ) );
		$this->assertSame( 3, Inbox::owner_filter( 3 ) );
		$this->assertNull( Inbox::owner_filter( 9 ) );
	}

	public function test_nobody_without_edit_posts_sees_anything(): void {
		Functions\when( 'user_can' )->justReturn( false );
		$this->assertFalse( Inbox::can_see( [ 'run_user_id' => 3 ], 3 ) );
	}

	public function test_a_person_may_see_and_stop_their_own_run_and_a_site_manager_any_run(): void {
		Functions\when( 'user_can' )->alias( static fn( $user, $cap ) => 'edit_posts' === $cap || ( 'manage_options' === $cap && 9 === $user ) );

		$this->assertTrue( Inbox::can_see_run( [ 'user_id' => 3 ], 3 ) );
		$this->assertFalse( Inbox::can_see_run( [ 'user_id' => 3 ], 4 ) );
		$this->assertTrue( Inbox::can_see_run( [ 'user_id' => 3 ], 9 ) );
	}

	public function test_an_owner_who_has_lost_edit_posts_may_not_see_their_run(): void {
		Functions\when( 'user_can' )->alias( static fn( $user, $cap ) => false );

		$this->assertFalse( Inbox::can_see_run( [ 'user_id' => 3 ], 3 ) );
	}

	public function test_an_administrator_without_edit_posts_may_not_see_a_run_either(): void {
		Functions\when( 'user_can' )->alias( static fn( $user, $cap ) => 'manage_options' === $cap );

		$this->assertFalse( Inbox::can_see_run( [ 'user_id' => 3 ], 9 ) );
	}
}
