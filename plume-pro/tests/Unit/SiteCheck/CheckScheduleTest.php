<?php
/**
 * Unit tests for when the month's run is due.
 *
 * @package Plume\Pro\Tests\Unit\SiteCheck
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\SiteCheck;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Pro\SiteCheck\CheckSchedule;

/**
 * Covers the day of the month, the hour of the night and the gap between two runs.
 */
class CheckScheduleTest extends TestCase {

	private const ZONE = 'Europe/Luxembourg';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( self::ZONE ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private static function at( string $local ): int {
		return (int) ( new \DateTimeImmutable( $local, new \DateTimeZone( self::ZONE ) ) )->getTimestamp();
	}

	/**
	 * @dataProvider times
	 *
	 * @param int    $day    The chosen day of the month.
	 * @param int    $minute Minutes after 1 in the night.
	 * @param string $now    Local time now.
	 * @param string $last   When the last run started, or ''.
	 * @param string $next   Local time of the next run.
	 */
	public function test_the_next_run_is_in_the_night_on_the_chosen_day( int $day, int $minute, string $now, string $last, string $next ): void {
		$when = CheckSchedule::next_time( $day, $minute, '' === $last ? 0 : self::at( $last ), self::at( $now ) );

		$this->assertSame( $next, ( new \DateTimeImmutable( '@' . $when ) )->setTimezone( new \DateTimeZone( self::ZONE ) )->format( 'Y-m-d H:i' ) );
	}

	/**
	 * @return array<string,array{0:int,1:int,2:string,3:string,4:string}>
	 */
	public static function times(): array {
		return [
			'the next month after switching on' => [ 10, 0, '2027-03-10 14:00', '', '2027-04-10 01:00' ],
			'never within a day'                => [ 10, 0, '2027-03-10 00:30', '', '2027-04-10 01:00' ],
			'a short month uses its last day'   => [ 31, 90, '2027-01-31 12:00', '', '2027-02-28 02:30' ],
			'February in a leap year'           => [ 31, 0, '2028-01-31 12:00', '', '2028-02-29 01:00' ],
			'no month is stepped over'          => [ 31, 0, '2027-03-31 12:00', '', '2027-04-30 01:00' ],
			'the hour the clocks jump over'     => [ 28, 90, '2027-03-01 12:00', '', '2027-03-28 03:30' ],
			'the hour the clocks repeat'        => [ 31, 90, '2027-10-01 12:00', '', '2027-10-31 02:30' ],
			'not soon after the last run'       => [ 10, 0, '2027-04-01 12:00', '2027-04-01 12:00', '2027-05-10 01:00' ],
			'on time the month after a run'     => [ 10, 0, '2027-04-10 01:05', '2027-04-10 01:00', '2027-05-10 01:00' ],
			'the latest hour drawn'             => [ 5, 239, '2027-06-20 12:00', '', '2027-07-05 04:59' ],
		];
	}
}
