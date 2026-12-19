<?php
/**
 * Integration tests: Plan my week's schedule and registration in a real WordPress.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration;

use Plume\Extension\Hooks;
use Plume\Pro\Core\Plugin;
use Plume\Pro\Skills\PlanMyWeek;
use Plume\Pro\Skills\PlanMyWeekSchedule;
use Plume\Pro\Skills\PlanMyWeekSettings;
use Plume\Pro\Skills\Skills;

/**
 * Covers the real cron event, the real options and the uninstall sweep.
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
		parent::tear_down();
	}

	public function test_the_skill_is_offered_to_the_run_engine_when_plume_supports_it(): void {
		if ( ! Skills::plan_my_week_available() ) {
			$this->markTestSkipped( 'This copy of Plume AI predates the background capabilities.' );
		}

		$handlers = apply_filters( Hooks::BACKGROUND_SKILLS, [] );

		$this->assertArrayHasKey( PlanMyWeek::SLUG, $handlers );
		$this->assertInstanceOf( \Plume\Runs\StepHandler::class, $handlers[ PlanMyWeek::SLUG ] );
	}

	public function test_arming_schedules_one_event_on_sunday_at_six_on_the_site_clock(): void {
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		PlanMyWeekSettings::set_enabled( true, $admin );

		PlanMyWeekSchedule::arm();
		PlanMyWeekSchedule::arm();

		$when = wp_next_scheduled( PlanMyWeekSchedule::HOOK );
		$this->assertIsInt( $when );
		$this->assertGreaterThan( time(), $when );
		$local = ( new \DateTimeImmutable( '@' . $when ) )->setTimezone( wp_timezone() );
		$this->assertSame( '0', $local->format( 'w' ) );
		$this->assertSame( '18:00', $local->format( 'H:i' ) );
		$this->assertCount( 1, array_filter( (array) _get_cron_array(), static fn( $events ) => isset( $events[ PlanMyWeekSchedule::HOOK ] ) ), 'Arming twice leaves one event.' );
	}

	public function test_arming_follows_the_chosen_day_and_hour(): void {
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		PlanMyWeekSettings::set_enabled( true, $admin );
		PlanMyWeekSettings::set_day( 3 );
		PlanMyWeekSettings::set_hour( 7 );

		PlanMyWeekSchedule::arm();

		$when  = wp_next_scheduled( PlanMyWeekSchedule::HOOK );
		$local = ( new \DateTimeImmutable( '@' . $when ) )->setTimezone( wp_timezone() );
		$this->assertSame( '3', $local->format( 'w' ) );
		$this->assertSame( '07:00', $local->format( 'H:i' ) );
	}

	public function test_heal_puts_a_missing_event_back_and_disarm_removes_it(): void {
		set_current_screen( 'dashboard' );
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		PlanMyWeekSettings::set_enabled( true, $admin );
		$this->assertFalse( wp_next_scheduled( PlanMyWeekSchedule::HOOK ) );

		PlanMyWeekSchedule::heal();
		$this->assertNotFalse( wp_next_scheduled( PlanMyWeekSchedule::HOOK ) );

		PlanMyWeekSettings::set_enabled( false, 0 );
		PlanMyWeekSchedule::heal();
		$this->assertFalse( wp_next_scheduled( PlanMyWeekSchedule::HOOK ) );
	}

	public function test_deactivating_plume_pro_removes_the_event(): void {
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		PlanMyWeekSettings::set_enabled( true, $admin );
		PlanMyWeekSchedule::arm();
		$this->assertNotFalse( wp_next_scheduled( PlanMyWeekSchedule::HOOK ) );

		do_action( 'deactivate_' . PLUME_PRO_BASENAME );

		$this->assertFalse( wp_next_scheduled( PlanMyWeekSchedule::HOOK ) );
	}

	public function test_uninstalling_removes_the_options_and_the_event(): void {
		PlanMyWeekSettings::set_enabled( true, 1 );
		PlanMyWeekSettings::set_per_week( 2 );
		PlanMyWeekSettings::set_day( 3 );
		PlanMyWeekSettings::set_hour( 7 );
		PlanMyWeekSettings::set_paused( 'Paused.' );
		PlanMyWeekSchedule::arm();

		Plugin::uninstall();

		foreach ( [ PlanMyWeekSettings::ENABLED, PlanMyWeekSettings::PER_WEEK, PlanMyWeekSettings::DAY, PlanMyWeekSettings::HOUR, PlanMyWeekSettings::USER, PlanMyWeekSettings::PAUSED ] as $name ) {
			$this->assertFalse( get_option( $name, false ), "{$name} should be gone." );
		}
		$this->assertFalse( wp_next_scheduled( PlanMyWeekSchedule::HOOK ) );
	}
}
