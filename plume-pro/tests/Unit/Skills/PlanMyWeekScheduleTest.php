<?php
/**
 * Unit tests for the weekly schedule of Plan my week.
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
use Plume\Pro\Skills\PlanMyWeek;
use Plume\Pro\Skills\PlanMyWeekSchedule;
use Plume\Pro\Skills\PlanMyWeekSettings;

require_once dirname( __DIR__, 2 ) . '/Helpers/action-scheduler-stub.php';

/**
 * Covers when the run fires, how the event is kept in place, and who a run may start as.
 *
 * @since NEXT_VERSION
 */
class PlanMyWeekScheduleTest extends TestCase {

	private FakeSite $site;

	/**
	 * Scheduled actions by hook, as [ timestamp ].
	 *
	 * @var array<string,int[]>
	 */
	private array $cron = [];

	/**
	 * Runs started, as [ skill, user, budget, delay ].
	 *
	 * @var array<int,array{0:string,1:int,2:int,3:int}>
	 */
	private array $started = [];

	/**
	 * Whether the Extension API says the skill is supported.
	 *
	 * @var bool
	 */
	private bool $supported = true;

	/**
	 * Whether the request is an admin one.
	 *
	 * @var bool
	 */
	private bool $admin_request = true;

	/**
	 * Whether the request is WP-Cron.
	 *
	 * @var bool
	 */
	private bool $cron_request = false;

	/**
	 * Users who may publish.
	 *
	 * @var int[]
	 */
	private array $publishers = [ 7 ];

	/**
	 * Users who may manage the site.
	 *
	 * @var int[]
	 */
	private array $admins = [ 7 ];

	protected function setUp(): void {
		parent::setUp();
		FakeSite::skip_unless_contract();
		Monkey\setUp();
		defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );
		Functions\stubTranslationFunctions();
		$this->site = new FakeSite();
		$self       = $this;

		Functions\when( 'is_admin' )->alias( static fn() => $self->admin_request );
		Functions\when( 'wp_doing_cron' )->alias( static fn() => $self->cron_request );
		Functions\when( 'wp_timezone' )->alias( static fn() => new \DateTimeZone( 'Europe/Luxembourg' ) );
		\ActionScheduler::$ready = true;
		Functions\when( 'as_schedule_single_action' )->alias(
			static function ( int $when, string $hook ) use ( $self ) {
				$self->cron[ $hook ][] = $when;
				return 1;
			}
		);
		Functions\when( 'as_unschedule_all_actions' )->alias(
			static function ( string $hook ) use ( $self ) {
				unset( $self->cron[ $hook ] );
			}
		);
		Functions\when( 'as_has_scheduled_action' )->alias( static fn( string $hook ) => isset( $self->cron[ $hook ] ) );
		Functions\when( 'as_next_scheduled_action' )->alias( static fn( string $hook ) => $self->cron[ $hook ][0] ?? false );
		Functions\when( 'user_can' )->alias(
			static fn( int $user, string $cap ) => ( 'publish_posts' === $cap && in_array( $user, $self->publishers, true ) ) || ( 'manage_options' === $cap && in_array( $user, $self->admins, true ) )
		);

		\Patchwork\redefine( Api::class . '::supports', static fn( string $capability ) => $self->supported );
		// By reference: the replacement is bound to the engine, so it cannot read this test's private list.
		$started = &$this->started;
		\Patchwork\redefine(
			RunEngine::class . '::start',
			function ( string $skill, int $user, int $budget, string $trigger = 'now', string $ref = '', int $delay = 0 ) use ( &$started ) {
				$started[] = [ $skill, $user, $budget, $ref, $delay ];
				return 100 + count( $started );
			}
		);
	}

	protected function tearDown(): void {
		\ActionScheduler::$ready = false;
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Unix time of a wall clock moment in Luxembourg.
	 *
	 * @param string $local For example '2026-12-20 18:00'.
	 * @return int
	 */
	private static function lux( string $local ): int {
		return ( new \DateTimeImmutable( $local, new \DateTimeZone( 'Europe/Luxembourg' ) ) )->getTimestamp();
	}

	public function test_the_next_time_is_the_coming_sunday_at_six_in_the_evening_on_the_site_clock(): void {
		$this->assertSame( self::lux( '2026-12-20 18:00' ), PlanMyWeekSchedule::next_time( self::lux( '2026-12-16 12:00' ) ) );
		$this->assertSame( self::lux( '2026-12-20 18:00' ), PlanMyWeekSchedule::next_time( self::lux( '2026-12-14 00:00' ) ), 'Monday morning.' );
		$this->assertSame( self::lux( '2026-12-20 18:00' ), PlanMyWeekSchedule::next_time( self::lux( '2026-12-20 17:59' ) ), 'Sunday, just before.' );
	}

	public function test_at_or_after_the_hour_on_sunday_the_next_time_is_a_week_later(): void {
		$this->assertSame( self::lux( '2026-12-27 18:00' ), PlanMyWeekSchedule::next_time( self::lux( '2026-12-20 18:00' ) ) );
		$this->assertSame( self::lux( '2026-12-27 18:00' ), PlanMyWeekSchedule::next_time( self::lux( '2026-12-20 22:30' ) ) );
	}

	public function test_the_hour_holds_across_the_clocks_going_forward(): void {
		// Saturday 27 March 2027, then the clocks go forward that night: Sunday 18:00 is still 18:00 on the wall.
		$expected = self::lux( '2027-03-28 18:00' );

		$this->assertSame( $expected, PlanMyWeekSchedule::next_time( self::lux( '2027-03-27 09:00' ) ) );
		$this->assertSame( '18:00', ( new \DateTimeImmutable( '@' . $expected ) )->setTimezone( new \DateTimeZone( 'Europe/Luxembourg' ) )->format( 'H:i' ) );
	}

	public function test_the_next_time_follows_a_chosen_day_and_hour(): void {
		PlanMyWeekSettings::set_day( 3 );
		PlanMyWeekSettings::set_hour( 7 );

		// Wednesday 23 December 2026 is the next Wednesday after Friday 18 December.
		$this->assertSame( self::lux( '2026-12-23 07:00' ), PlanMyWeekSchedule::next_time( self::lux( '2026-12-18 12:00' ) ) );
		$this->assertSame( self::lux( '2026-12-23 07:00' ), PlanMyWeekSchedule::next_time( self::lux( '2026-12-23 06:59' ) ), 'Wednesday, just before.' );
		$this->assertSame( self::lux( '2026-12-30 07:00' ), PlanMyWeekSchedule::next_time( self::lux( '2026-12-23 07:00' ) ), 'At the moment itself it is a week later.' );
		$this->assertSame( self::lux( '2026-12-30 07:00' ), PlanMyWeekSchedule::next_time( self::lux( '2026-12-23 20:00' ) ), 'Wednesday, after the hour.' );
	}

	public function test_a_saturday_midnight_choice_is_the_last_moment_of_the_week(): void {
		PlanMyWeekSettings::set_day( 6 );
		PlanMyWeekSettings::set_hour( 0 );

		$this->assertSame( self::lux( '2026-12-19 00:00' ), PlanMyWeekSchedule::next_time( self::lux( '2026-12-18 23:59' ) ) );
		$this->assertSame( self::lux( '2026-12-26 00:00' ), PlanMyWeekSchedule::next_time( self::lux( '2026-12-19 00:00' ) ) );
	}

	public function test_an_hour_that_does_not_exist_is_moved_on_for_that_one_night_only(): void {
		// The clocks go forward at 02:00 on Sunday 28 March 2027 in Luxembourg, so 02:00 that night does not exist.
		PlanMyWeekSettings::set_hour( 2 );
		$local = static fn( int $t ): string => ( new \DateTimeImmutable( '@' . $t ) )->setTimezone( new \DateTimeZone( 'Europe/Luxembourg' ) )->format( 'D H:i' );

		$this->assertSame( 'Sun 03:00', $local( PlanMyWeekSchedule::next_time( self::lux( '2027-03-27 09:00' ) ) ) );

		// A Wednesday in the same week is not touched by the change, whatever day it is counted from.
		PlanMyWeekSettings::set_day( 3 );
		$this->assertSame( 'Wed 02:00', $local( PlanMyWeekSchedule::next_time( self::lux( '2027-03-28 12:00' ) ) ) );
		$this->assertSame( self::lux( '2027-03-31 02:00' ), PlanMyWeekSchedule::next_time( self::lux( '2027-03-28 12:00' ) ) );
	}

	public function test_an_hour_that_happens_twice_runs_once(): void {
		// The clocks go back at 03:00 on Sunday 25 October 2026, so 02:00 to 02:59 happens twice that night.
		PlanMyWeekSettings::set_hour( 2 );

		$run = PlanMyWeekSchedule::next_time( self::lux( '2026-10-24 09:00' ) );

		$this->assertSame( self::lux( '2026-10-25 02:00' ), $run );
		$this->assertSame( self::lux( '2026-11-01 02:00' ), PlanMyWeekSchedule::next_time( $run ), 'The next one is a week later, never the repeat an hour on.' );
	}

	public function test_the_time_follows_the_sites_own_timezone(): void {
		Functions\when( 'wp_timezone' )->alias( static fn() => new \DateTimeZone( 'America/New_York' ) );
		$ny = ( new \DateTimeImmutable( '2026-12-20 18:00', new \DateTimeZone( 'America/New_York' ) ) )->getTimestamp();

		$this->assertSame( $ny, PlanMyWeekSchedule::next_time( $ny - 86400 * 3 ) );
	}

	public function test_arm_puts_one_event_in_place_when_on_and_replaces_an_old_one(): void {
		PlanMyWeekSettings::set_enabled( true, 7 );
		$this->cron[ PlanMyWeekSchedule::HOOK ] = [ 1 ];

		PlanMyWeekSchedule::arm();

		$this->assertCount( 1, $this->cron[ PlanMyWeekSchedule::HOOK ] );
		$this->assertGreaterThan( time(), $this->cron[ PlanMyWeekSchedule::HOOK ][0] );
	}

	public function test_arm_when_off_leaves_nothing_scheduled(): void {
		$this->cron[ PlanMyWeekSchedule::HOOK ] = [ 1 ];

		PlanMyWeekSchedule::arm();

		$this->assertArrayNotHasKey( PlanMyWeekSchedule::HOOK, $this->cron );
	}

	public function test_disarm_removes_the_event(): void {
		$this->cron[ PlanMyWeekSchedule::HOOK ] = [ 1 ];

		PlanMyWeekSchedule::disarm();

		$this->assertArrayNotHasKey( PlanMyWeekSchedule::HOOK, $this->cron );
	}

	public function test_heal_restores_a_missing_event_and_removes_a_stray_one(): void {
		PlanMyWeekSettings::set_enabled( true, 7 );
		PlanMyWeekSchedule::heal();
		$this->assertCount( 1, $this->cron[ PlanMyWeekSchedule::HOOK ] );

		$before = $this->cron[ PlanMyWeekSchedule::HOOK ];
		PlanMyWeekSchedule::heal();
		$this->assertSame( $before, $this->cron[ PlanMyWeekSchedule::HOOK ], 'An event already in place is left alone.' );

		PlanMyWeekSettings::set_enabled( false, 0 );
		PlanMyWeekSchedule::heal();
		$this->assertArrayNotHasKey( PlanMyWeekSchedule::HOOK, $this->cron );
	}

	public function test_heal_does_nothing_on_a_front_end_request(): void {
		PlanMyWeekSettings::set_enabled( true, 7 );
		$this->admin_request = false;

		PlanMyWeekSchedule::heal();
		$this->assertArrayNotHasKey( PlanMyWeekSchedule::HOOK, $this->cron, 'No database work for a visitor.' );

		$this->cron_request = true;
		PlanMyWeekSchedule::heal();
		$this->assertCount( 1, $this->cron[ PlanMyWeekSchedule::HOOK ], 'A cron request repairs it.' );
	}

	public function test_register_hooks_the_event_and_the_repair(): void {
		PlanMyWeekSchedule::register();

		$this->assertNotFalse( has_action( PlanMyWeekSchedule::HOOK, [ PlanMyWeekSchedule::class, 'fire' ] ) );
		$this->assertNotFalse( has_action( 'init', [ PlanMyWeekSchedule::class, 'heal' ] ) );
	}

	public function test_firing_arms_next_week_first_and_then_starts_the_run(): void {
		PlanMyWeekSettings::set_enabled( true, 7 );

		PlanMyWeekSchedule::fire();

		$this->assertCount( 1, $this->cron[ PlanMyWeekSchedule::HOOK ] );
		$this->assertSame( [ [ 'plan-my-week', 7, PlanMyWeek::RUN_BUDGET, '', 0 ] ], $this->started, 'A scheduled run is nobody\'s button press.' );
	}

	public function test_a_run_that_cannot_start_never_stops_the_schedule(): void {
		PlanMyWeekSettings::set_enabled( true, 7 );
		$this->supported = false;

		PlanMyWeekSchedule::fire();

		$this->assertSame( [], $this->started );
		$this->assertCount( 1, $this->cron[ PlanMyWeekSchedule::HOOK ] );
	}

	public function test_switched_off_holds_back_the_schedule_but_not_a_person(): void {
		$this->assertInstanceOf( \WP_Error::class, PlanMyWeekSchedule::start_run( false, 7 ) );
		$this->assertSame( [], $this->started );

		$this->assertSame( 101, PlanMyWeekSchedule::start_run( true, 7 ) );
		$this->assertSame( PlanMyWeek::STARTED_BY_HAND, $this->started[0][3] );
		$this->assertSame( 102, PlanMyWeekSchedule::start_run( true, 7, true ) );
		$this->assertSame( PlanMyWeek::STARTED_NOW, $this->started[1][3] );
	}

	public function test_a_scheduled_run_stands_down_while_paused_but_the_button_goes_ahead(): void {
		PlanMyWeekSettings::set_enabled( true, 7 );
		PlanMyWeekSettings::set_paused( 'Paused.' );

		$scheduled = PlanMyWeekSchedule::start_run( false );
		$this->assertSame( 'plan_week_paused', $scheduled->code );
		$this->assertSame( [], $this->started );

		$manual = PlanMyWeekSchedule::start_run( true, 7 );
		$this->assertSame( 101, $manual );
		$this->assertSame( '', PlanMyWeekSettings::paused(), 'They have seen why it was paused.' );
	}

	public function test_an_older_plume_without_the_capabilities_starts_nothing(): void {
		PlanMyWeekSettings::set_enabled( true, 7 );
		$this->supported = false;

		$result = PlanMyWeekSchedule::start_run( true, 7 );

		$this->assertSame( 'plan_week_unsupported', $result->code );
		$this->assertSame( [], $this->started );
	}

	public function test_the_run_acts_as_the_person_who_switched_it_on_when_none_is_given(): void {
		PlanMyWeekSettings::set_enabled( true, 7 );

		PlanMyWeekSchedule::start_run( false );

		$this->assertSame( 7, $this->started[0][1] );
	}

	public function test_someone_who_cannot_publish_never_starts_a_run_and_a_scheduled_one_pauses(): void {
		PlanMyWeekSettings::set_enabled( true, 8 );

		$scheduled = PlanMyWeekSchedule::start_run( false );

		$this->assertSame( 'plan_week_forbidden', $scheduled->code );
		$this->assertSame( [], $this->started );
		$this->assertStringContainsString( 'can no longer manage the site and publish posts', PlanMyWeekSettings::paused() );

		PlanMyWeekSettings::set_paused( '' );
		$manual = PlanMyWeekSchedule::start_run( true, 9 );
		$this->assertSame( 'plan_week_forbidden', $manual->code );
		$this->assertSame( '', PlanMyWeekSettings::paused(), 'A refused button press does not pause the schedule.' );
	}

	public function test_an_administrator_who_lost_the_right_to_manage_the_site_no_longer_runs_it(): void {
		PlanMyWeekSettings::set_enabled( true, 7 );
		$this->admins = [];

		$result = PlanMyWeekSchedule::start_run( false );

		$this->assertSame( 'plan_week_forbidden', $result->code );
		$this->assertSame( [], $this->started );
		$this->assertStringContainsString( 'can no longer manage the site', PlanMyWeekSettings::paused() );
		$this->assertFalse( PlanMyWeekSchedule::queue_retry() );
	}

	public function test_a_refused_start_keeps_the_pause(): void {
		PlanMyWeekSettings::set_enabled( true, 7 );
		PlanMyWeekSettings::set_paused( 'Paused.' );
		\Patchwork\redefine( RunEngine::class . '::start', fn() => new \WP_Error( 'queue_unavailable' ) );

		$result = PlanMyWeekSchedule::start_run( true, 7 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'Paused.', PlanMyWeekSettings::paused() );
	}

	public function test_the_retry_starts_half_an_hour_later_and_marks_itself(): void {
		PlanMyWeekSettings::set_enabled( true, 7 );

		$this->assertTrue( PlanMyWeekSchedule::queue_retry() );

		$this->assertSame( [ [ 'plan-my-week', 7, PlanMyWeek::RUN_BUDGET, PlanMyWeek::STARTED_AS_RETRY, 1800 ] ], $this->started );
	}

	public function test_no_retry_when_switched_off_meanwhile(): void {
		$this->assertFalse( PlanMyWeekSchedule::queue_retry() );
		$this->assertSame( [], $this->started );
	}
}
