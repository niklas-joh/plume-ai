<?php
/**
 * Unit tests for the weekly briefing switch and Monday chain.
 *
 * @package Plume\Tests\Unit\Skills
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Skills;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Skills\WeeklyBriefingSchedule;

class WeeklyBriefingScheduleTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'wp_timezone' )->alias( static fn(): \DateTimeZone => new \DateTimeZone( 'Europe/Luxembourg' ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A local time in the site's zone as a Unix time.
	 *
	 * @param string $local For example 2026-12-21 07:00.
	 * @return int
	 */
	private function at( string $local ): int {
		return ( new \DateTimeImmutable( $local, new \DateTimeZone( 'Europe/Luxembourg' ) ) )->getTimestamp();
	}

	public function test_the_next_run_is_the_coming_monday_at_seven_local_time(): void {
		$this->assertSame( $this->at( '2026-12-21 07:00' ), ( new WeeklyBriefingSchedule() )->next_monday( $this->at( '2026-12-16 12:00' ) ) );
	}

	public function test_a_monday_run_always_queues_the_monday_after(): void {
		$schedule = new WeeklyBriefingSchedule();

		$this->assertSame( $this->at( '2026-12-28 07:00' ), $schedule->next_monday( $this->at( '2026-12-21 06:00' ) ) );
		$this->assertSame( $this->at( '2026-12-28 07:00' ), $schedule->next_monday( $this->at( '2026-12-21 07:00:30' ) ) );
	}

	public function test_it_is_still_seven_local_time_across_a_clock_change(): void {
		$this->assertSame( $this->at( '2027-03-29 07:00' ), ( new WeeklyBriefingSchedule() )->next_monday( $this->at( '2027-03-25 09:00' ) ) );
	}

	public function test_the_stored_switch_is_off_and_names_nobody_by_default(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) => $default );

		$this->assertSame(
			[
				'enabled' => false,
				'user_id' => 0,
				'reason'  => '',
			],
			WeeklyBriefingSchedule::settings()
		);
	}

	public function test_only_a_real_true_turns_the_switch_on(): void {
		Functions\when( 'get_option' )->justReturn(
			[
				'enabled' => '1',
				'user_id' => '7',
				'reason'  => [ 'x' ],
			]
		);

		$settings = WeeklyBriefingSchedule::settings();

		$this->assertFalse( $settings['enabled'] );
		$this->assertSame( 7, $settings['user_id'] );
		$this->assertSame( '', $settings['reason'] );
	}
}
