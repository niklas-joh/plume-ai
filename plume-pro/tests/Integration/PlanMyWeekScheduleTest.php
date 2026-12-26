<?php
/**
 * Integration tests: Plan my week's schedule and registration in a real WordPress.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration;

use Plume\Pro\Core\Plugin;
use Plume\Pro\Skills\PlanMyWeek;
use Plume\Pro\Skills\PlanMyWeekSchedule;
use Plume\Pro\Skills\PlanMyWeekSettings;
use Plume\Pro\Skills\Skills;

/**
 * Covers the real Action Scheduler action, the real options and the uninstall sweep.
 *
 * @since NEXT_VERSION
 */
class PlanMyWeekScheduleTest extends \WP_UnitTestCase {

	public function tear_down(): void {
		unset( $GLOBALS['current_screen'] );
		PlanMyWeekSchedule::disarm();
		delete_option( PlanMyWeekSettings::ENABLED );
		delete_option( PlanMyWeekSettings::PER_WEEK );
		delete_option( PlanMyWeekSettings::USER );
		delete_option( PlanMyWeekSettings::PAUSED );
		delete_option( PlanMyWeekSettings::SKIPPED );
		delete_option( PlanMyWeekSettings::HELD );
		parent::tear_down();
	}

	public function test_a_skipped_week_stays_skipped_through_the_repair(): void {
		set_current_screen( 'dashboard' );
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		PlanMyWeekSettings::set_enabled( true, $admin );
		PlanMyWeekSchedule::arm();
		$first = PlanMyWeekSchedule::pending();

		PlanMyWeekSettings::set_skipped( (int) $first );
		PlanMyWeekSchedule::arm();
		$after = PlanMyWeekSchedule::pending();
		PlanMyWeekSchedule::disarm();
		PlanMyWeekSchedule::heal();

		$this->assertGreaterThan( $first, $after );
		$this->assertSame( $after, PlanMyWeekSchedule::pending() );
	}

	public function test_the_skip_button_answers_with_the_plan_as_it_now_stands(): void {
		if ( ! Skills::plan_my_week_available() ) {
			$this->markTestSkipped( 'This copy of Plume AI predates the background capabilities.' );
		}
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $admin );
		PlanMyWeekSettings::set_enabled( true, $admin );
		PlanMyWeekSchedule::arm();
		$first = PlanMyWeekSchedule::pending();

		$request = new \WP_REST_Request( 'POST', '/plume-pro/v1/activity/schedule' );
		$request->set_param( 'action', 'skip' );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['schedule']['skipped'] );
		$this->assertSame( gmdate( 'Y-m-d\TH:i:s\Z', (int) PlanMyWeekSchedule::pending() ), $response->get_data()['schedule']['nextRunAt'] );
		$this->assertGreaterThan( $first, PlanMyWeekSchedule::pending() );
	}

	public function test_the_skill_is_offered_to_the_run_engine_when_plume_supports_it(): void {
		if ( ! Skills::plan_my_week_available() ) {
			$this->markTestSkipped( 'This copy of Plume AI predates the background capabilities.' );
		}
		\Plume\Pro\Skills\PlanMyWeek::register();

		$this->assertTrue( \Plume\Pro\Runs\RunEngine::has_handlers() );
	}

	public function test_arming_schedules_one_event_on_sunday_at_six_on_the_site_clock(): void {
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		PlanMyWeekSettings::set_enabled( true, $admin );

		PlanMyWeekSchedule::arm();
		PlanMyWeekSchedule::arm();

		$when = as_next_scheduled_action( PlanMyWeekSchedule::HOOK );
		$this->assertIsInt( $when );
		$this->assertGreaterThan( time(), $when );
		$local = ( new \DateTimeImmutable( '@' . $when ) )->setTimezone( wp_timezone() );
		$this->assertSame( '0', $local->format( 'w' ) );
		$this->assertSame( '18:00', $local->format( 'H:i' ) );
		$this->assertCount( 1, as_get_scheduled_actions( [ 'hook' => PlanMyWeekSchedule::HOOK, 'status' => \ActionScheduler_Store::STATUS_PENDING ], 'ids' ), 'Arming twice leaves one action.' );
	}

	public function test_arming_follows_the_chosen_day_and_hour(): void {
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		PlanMyWeekSettings::set_enabled( true, $admin );
		PlanMyWeekSettings::set_day( 3 );
		PlanMyWeekSettings::set_hour( 7 );

		PlanMyWeekSchedule::arm();

		$when  = as_next_scheduled_action( PlanMyWeekSchedule::HOOK );
		$local = ( new \DateTimeImmutable( '@' . $when ) )->setTimezone( wp_timezone() );
		$this->assertSame( '3', $local->format( 'w' ) );
		$this->assertSame( '07:00', $local->format( 'H:i' ) );
	}

	public function test_heal_puts_a_missing_event_back_and_disarm_removes_it(): void {
		set_current_screen( 'dashboard' );
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		PlanMyWeekSettings::set_enabled( true, $admin );
		$this->assertFalse( as_has_scheduled_action( PlanMyWeekSchedule::HOOK ) );

		PlanMyWeekSchedule::heal();
		$this->assertTrue( as_has_scheduled_action( PlanMyWeekSchedule::HOOK ) );

		PlanMyWeekSettings::set_enabled( false, 0 );
		PlanMyWeekSchedule::heal();
		$this->assertFalse( as_has_scheduled_action( PlanMyWeekSchedule::HOOK ) );
	}

	public function test_deactivating_plume_pro_removes_the_event(): void {
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		PlanMyWeekSettings::set_enabled( true, $admin );
		PlanMyWeekSchedule::arm();
		$this->assertTrue( as_has_scheduled_action( PlanMyWeekSchedule::HOOK ) );

		do_action( 'deactivate_' . PLUME_PRO_BASENAME );

		$this->assertFalse( as_has_scheduled_action( PlanMyWeekSchedule::HOOK ) );
	}

	public function test_uninstalling_removes_the_options_and_the_event(): void {
		PlanMyWeekSettings::set_enabled( true, 1 );
		PlanMyWeekSettings::set_per_week( 2 );
		PlanMyWeekSettings::set_day( 3 );
		PlanMyWeekSettings::set_hour( 7 );
		PlanMyWeekSettings::set_paused( 'Paused.' );
		PlanMyWeekSettings::set_charged( true );
		PlanMyWeekSchedule::arm();

		Plugin::uninstall();

		foreach ( [ PlanMyWeekSettings::ENABLED, PlanMyWeekSettings::PER_WEEK, PlanMyWeekSettings::DAY, PlanMyWeekSettings::HOUR, PlanMyWeekSettings::USER, PlanMyWeekSettings::PAUSED, PlanMyWeekSettings::CHARGED ] as $name ) {
			$this->assertFalse( get_option( $name, false ), "{$name} should be gone." );
		}
		$this->assertFalse( as_has_scheduled_action( PlanMyWeekSchedule::HOOK ) );
	}
}
