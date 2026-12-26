<?php
/**
 * Unit tests for the weekly plan's controls on the Activity screen.
 *
 * @package Plume\Pro\Tests\Unit\Skills
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Skills;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Extension\Api;
use Plume\Pro\Runs\RunEngine;
use Plume\Pro\Runs\RunStore;
use Plume\Pro\Skills\PlanMyWeek;
use Plume\Pro\Skills\PlanMyWeekControls;
use Plume\Pro\Skills\PlanMyWeekSettings;

require_once dirname( __DIR__, 2 ) . '/Helpers/action-scheduler-stub.php';

/**
 * Covers what the row shows and what each button is allowed to do.
 *
 * @since NEXT_VERSION
 */
class PlanMyWeekControlsTest extends TestCase {

	private FakeSite $site;

	/**
	 * The waiting weekly event, or null.
	 *
	 * @var int|null
	 */
	private ?int $event = null;

	/**
	 * Runs started, as [ user, note ].
	 *
	 * @var array<int,array{0:int,1:string}>
	 */
	private array $started = [];

	private bool $licensed = true;

	private bool $under_way = false;

	private ?bool $uses_allowance = true;

	protected function setUp(): void {
		parent::setUp();
		FakeSite::skip_unless_contract();
		Monkey\setUp();
		defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );
		Functions\stubTranslationFunctions();
		$this->site              = new FakeSite();
		$this->event             = null;
		\ActionScheduler::$ready = true;
		$self                    = $this;

		Functions\when( 'wp_timezone' )->alias( static fn() => new \DateTimeZone( 'UTC' ) );
		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'as_schedule_single_action' )->alias(
			static function ( int $when ) use ( $self ) {
				$self->event = $when;
				return 1;
			}
		);
		Functions\when( 'as_unschedule_all_actions' )->alias(
			static function () use ( $self ) {
				$self->event = null;
			}
		);
		Functions\when( 'as_next_scheduled_action' )->alias( static fn() => $self->event ?? false );
		// User 7 manages the site and publishes, user 8 only manages it, anyone else neither.
		Functions\when( 'user_can' )->alias(
			static fn( int $user, string $cap ) => 7 === $user || ( 8 === $user && 'manage_options' === $cap )
		);

		$licensed  = &$this->licensed;
		$under_way = &$this->under_way;
		$uses      = &$this->uses_allowance;
		$started   = &$this->started;
		\Patchwork\redefine( Api::class . '::supports', static fn() => true );
		\Patchwork\redefine( PlanMyWeek::class . '::has_licence', static function () use ( &$licensed ) { return $licensed; } );
		\Patchwork\redefine( PlanMyWeek::class . '::is_under_way', static function () use ( &$under_way ) { return $under_way; } );
		\Patchwork\redefine( RunStore::class . '::has_live_run', fn() => false );
		\Patchwork\redefine( PlanMyWeekControls::class . '::uses_allowance', static function () use ( &$uses ) { return $uses; } );
		\Patchwork\redefine(
			RunEngine::class . '::start',
			function ( string $skill, int $user, int $budget, string $trigger = 'now', string $ref = '' ) use ( &$started ) {
				$started[] = [ $user, $ref ];
				return 9;
			}
		);
	}

	protected function tearDown(): void {
		\ActionScheduler::$ready = false;
		Monkey\tearDown();
		parent::tearDown();
	}

	private function switch_on(): void {
		PlanMyWeekSettings::set_enabled( true, 7 );
		\Plume\Pro\Skills\PlanMyWeekSchedule::arm();
	}

	public function test_there_is_no_row_until_the_weekly_plan_was_switched_on(): void {
		$this->assertNull( PlanMyWeekControls::overview( 7 ) );
	}

	public function test_only_a_site_manager_sees_the_row(): void {
		$this->switch_on();

		$this->assertNull( PlanMyWeekControls::overview( 2 ) );
		$this->assertNotNull( PlanMyWeekControls::overview( 7 ) );
	}

	public function test_the_row_of_a_plan_that_is_on_says_when_and_offers_both_ways_to_plan(): void {
		$this->switch_on();

		$row = PlanMyWeekControls::overview( 7 );

		$this->assertSame( 'on', $row['state'] );
		$this->assertSame( gmdate( 'Y-m-d\TH:i:s\Z', (int) $this->event ), $row['nextRunAt'] );
		$this->assertFalse( $row['skipped'] );
		$this->assertSame( [ 'overnight', 'now' ], $row['planChoices'] );
		$this->assertSame( '', $row['notice'] );
		$this->assertFalse( $row['canResume'] );
		$this->assertSame( 'https://example.test/wp-admin/admin.php?page=plume-plan-week', $row['editUrl'] );
	}

	public function test_a_site_on_its_own_ai_account_has_one_way_to_plan_and_it_waits_for_no_batch(): void {
		$this->uses_allowance = false;
		$this->switch_on();

		$this->assertSame( [ 'now' ], PlanMyWeekControls::overview( 7 )['planChoices'] );
		$this->assertNull( PlanMyWeekControls::perform( 'plan_now', 7 ) );
		$this->assertSame( [ [ 7, PlanMyWeek::STARTED_BY_HAND ] ], $this->started );
	}

	public function test_plan_now_and_plan_overnight_start_one_run_each_as_the_person(): void {
		$this->assertNull( PlanMyWeekControls::perform( 'plan_now', 7 ) );
		$this->assertNull( PlanMyWeekControls::perform( 'plan_overnight', 7 ) );

		$this->assertSame( [ [ 7, PlanMyWeek::STARTED_NOW ], [ 7, PlanMyWeek::STARTED_BY_HAND ] ], $this->started );
	}

	public function test_nothing_starts_beside_a_plan_that_is_under_way(): void {
		$this->switch_on();
		$this->under_way = true;

		$this->assertSame( [], PlanMyWeekControls::overview( 7 )['planChoices'] );
		$this->assertSame( 409, PlanMyWeekControls::perform( 'plan_now', 7 )->get_error_data()['status'] );
		$this->assertSame( [], $this->started );
	}

	public function test_planning_and_resuming_need_a_licence_the_right_to_publish_and_no_unread_charge_warning(): void {
		$this->switch_on();
		PlanMyWeekControls::perform( 'pause', 7 );

		$this->assertSame( PlanMyWeekControls::CODE_FORBIDDEN, PlanMyWeekControls::perform( 'resume', 8 )->get_error_code() );
		$this->licensed = false;
		$this->assertSame( PlanMyWeekControls::CODE_UNLICENSED, PlanMyWeekControls::perform( 'plan_now', 7 )->get_error_code() );
		$this->assertSame( PlanMyWeekControls::CODE_UNLICENSED, PlanMyWeekControls::perform( 'resume', 7 )->get_error_code() );
		$this->licensed = true;
		PlanMyWeekSettings::set_charged( true );
		$this->assertSame( PlanMyWeekControls::CODE_CHARGED, PlanMyWeekControls::perform( 'plan_overnight', 7 )->get_error_code() );
		$this->assertSame( PlanMyWeekControls::CODE_CHARGED, PlanMyWeekControls::perform( 'resume', 7 )->get_error_code() );

		$this->assertSame( [], $this->started );
		$this->assertFalse( PlanMyWeekSettings::enabled() );
	}

	public function test_a_plan_switched_off_by_a_charge_still_shows_its_warning_and_no_button_to_spend(): void {
		PlanMyWeekSettings::set_charged( true );

		$row = PlanMyWeekControls::overview( 7 );

		$this->assertSame( 'paused', $row['state'] );
		$this->assertSame( PlanMyWeek::charge_notice(), $row['notice'] );
		$this->assertSame( [], $row['planChoices'] );
		$this->assertFalse( $row['canResume'] );
	}

	public function test_a_plan_the_system_paused_shows_why_and_can_be_resumed(): void {
		$this->switch_on();
		PlanMyWeekSettings::set_paused( 'Planning is paused. Something happened.' );

		$row = PlanMyWeekControls::overview( 7 );

		$this->assertSame( 'paused', $row['state'] );
		$this->assertSame( '', $row['nextRunAt'] );
		$this->assertSame( 'Planning is paused. Something happened.', $row['notice'] );
		$this->assertTrue( $row['canResume'] );
		$this->assertNull( PlanMyWeekControls::perform( 'resume', 7 ) );
		$this->assertSame( 'on', PlanMyWeekControls::overview( 7 )['state'] );
	}

	public function test_skip_moves_on_one_week_only_however_often_it_is_pressed(): void {
		$this->switch_on();
		$first = (int) $this->event;

		$this->assertNull( PlanMyWeekControls::perform( 'skip', 7 ) );
		$this->assertNull( PlanMyWeekControls::perform( 'skip', 7 ) );

		$this->assertSame( $first + 7 * 86400, $this->event );
		$this->assertTrue( PlanMyWeekControls::overview( 7 )['skipped'] );

		// The repair and the form both arm again, and the skipped week stays skipped.
		\Plume\Pro\Skills\PlanMyWeekSchedule::arm();
		$this->assertSame( $first + 7 * 86400, $this->event );

		$this->assertNull( PlanMyWeekControls::perform( 'unskip', 7 ) );
		$this->assertSame( $first, $this->event );
	}

	public function test_an_old_skip_does_not_stop_a_new_one(): void {
		PlanMyWeekSettings::set_enabled( true, 7 );
		PlanMyWeekSettings::set_skipped( time() - 86400 );
		\Plume\Pro\Skills\PlanMyWeekSchedule::arm();
		$first = (int) $this->event;

		PlanMyWeekControls::perform( 'skip', 7 );

		$this->assertSame( $first + 7 * 86400, $this->event );
	}

	public function test_skipping_an_overdue_plan_does_not_skip_the_week_after_it_too(): void {
		PlanMyWeekSettings::set_enabled( true, 7 );
		$this->event = time() - 60;

		PlanMyWeekControls::perform( 'skip', 7 );

		$this->assertSame( \Plume\Pro\Skills\PlanMyWeekSchedule::next_time(), $this->event );
	}

	public function test_pause_removes_the_event_and_keeps_the_row_without_a_licence(): void {
		$this->switch_on();
		$this->licensed = false;

		$this->assertNull( PlanMyWeekControls::perform( 'pause', 7 ) );

		$this->assertNull( $this->event );
		$this->assertFalse( PlanMyWeekSettings::enabled() );
		$this->assertSame( 'paused', PlanMyWeekControls::overview( 7 )['state'] );
	}

	public function test_resume_switches_it_back_on_as_the_person(): void {
		$this->switch_on();
		PlanMyWeekControls::perform( 'pause', 7 );

		$this->assertNull( PlanMyWeekControls::perform( 'resume', 7 ) );

		$this->assertTrue( PlanMyWeekSettings::enabled() );
		$this->assertFalse( PlanMyWeekSettings::held() );
		$this->assertSame( 7, PlanMyWeekSettings::user_id() );
		$this->assertNotNull( $this->event );
	}

	public function test_a_button_that_no_longer_fits_changes_nothing(): void {
		foreach ( [ 'skip', 'unskip', 'pause', 'resume' ] as $action ) {
			$this->assertSame( 409, PlanMyWeekControls::perform( $action, 7 )->get_error_data()['status'], $action );
		}
		$this->switch_on();
		$this->assertSame( 409, PlanMyWeekControls::perform( 'resume', 7 )->get_error_data()['status'], 'Resume never takes over a plan that is on.' );
		$this->assertSame( 7, PlanMyWeekSettings::user_id() );
	}

	public function test_switching_on_or_off_and_a_new_day_or_hour_forget_a_skip_and_a_pause(): void {
		PlanMyWeekSettings::set_skipped( time() + 100 );
		PlanMyWeekSettings::set_day( PlanMyWeekSettings::day() );
		PlanMyWeekSettings::set_hour( PlanMyWeekSettings::hour() );
		$this->assertGreaterThan( 0, PlanMyWeekSettings::skipped(), 'Saving the same day and hour keeps it.' );

		PlanMyWeekSettings::set_day( 3 );
		$this->assertSame( 0, PlanMyWeekSettings::skipped() );

		PlanMyWeekSettings::set_skipped( time() + 100 );
		PlanMyWeekSettings::set_hour( 7 );
		$this->assertSame( 0, PlanMyWeekSettings::skipped() );

		PlanMyWeekSettings::set_skipped( time() + 100 );
		PlanMyWeekSettings::set_held( true );
		PlanMyWeekSettings::set_enabled( true, 7 );
		$this->assertSame( 0, PlanMyWeekSettings::skipped() );
		$this->assertFalse( PlanMyWeekSettings::held() );
	}
}
