<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Runs;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Runs\Inbox;
use Plume\Runs\RunContext;
use Plume\Runs\StepHandler;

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

	/**
	 * A stand-in skill handler for the listing tests.
	 *
	 * @return StepHandler
	 */
	private function handler(): StepHandler {
		return new class() implements StepHandler {
			public function capability(): string {
				return 'edit_posts';
			}

			public function step( RunContext $context ): \Plume\Runs\StepResult {
				return \Plume\Runs\StepResult::done( '' );
			}
		};
	}

	public function test_the_inbox_is_not_listed_when_switched_off(): void {
		Filters\expectApplied( 'plume_review_inbox_enabled' )->once()->andReturn( false );
		$this->assertFalse( Inbox::listed() );
	}

	public function test_the_inbox_is_listed_once_it_has_been_used(): void {
		Functions\when( 'get_option' )->justReturn( '1' );
		$this->assertTrue( Inbox::listed() );
	}

	public function test_an_administrator_sees_the_inbox_when_a_skill_is_registered_and_an_editor_does_not(): void {
		Functions\when( 'get_option' )->justReturn( '0' );
		Filters\expectApplied( 'plume_background_run_handlers' )->andReturn( [ 'x' => $this->handler() ] );

		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => 'manage_options' === $cap );
		$this->assertTrue( Inbox::listed() );

		Functions\when( 'current_user_can' )->justReturn( false );
		$this->assertFalse( Inbox::listed() );
	}

	public function test_an_administrator_sees_nothing_while_no_skill_is_registered(): void {
		Functions\when( 'get_option' )->justReturn( '0' );
		Filters\expectApplied( 'plume_background_run_handlers' )->andReturn( [] );
		Functions\when( 'current_user_can' )->justReturn( true );

		$this->assertFalse( Inbox::listed() );
	}
}
