<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Tools;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Tools\ScheduleDate;
use PHPUnit\Framework\TestCase;

class ScheduleDateTest extends TestCase {

	/** Fixed "now": 2026-12-10 12:00:00 UTC. */
	private const NOW = 1796904000;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->alias( static fn( string $text ) => $text );
		Functions\when( '_n' )->alias( static fn( string $single, string $plural, int $number ) => 1 === $number ? $single : $plural );
		// Luxembourg is UTC+1 in winter and UTC+2 in summer.
		Functions\when( 'wp_timezone' )->alias( static fn(): \DateTimeZone => new \DateTimeZone( 'Europe/Luxembourg' ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_reads_a_local_time_in_the_site_time_zone(): void {
		$result = ScheduleDate::parse( '2026-12-24T09:30', self::NOW );

		$this->assertSame( '2026-12-24 09:30:00', $result['post_date'] );
		$this->assertSame( '2026-12-24 08:30:00', $result['post_date_gmt'] );
		$this->assertSame( gmmktime( 8, 30, 0, 12, 24, 2026 ), $result['timestamp'] );
	}

	public function test_summer_time_uses_the_summer_offset(): void {
		$result = ScheduleDate::parse( '2027-07-01T09:30', self::NOW );

		$this->assertSame( '2027-07-01 07:30:00', $result['post_date_gmt'] );
	}

	public function test_accepts_seconds_and_a_space_separator(): void {
		$result = ScheduleDate::parse( '2026-12-24 09:30:15', self::NOW );

		$this->assertSame( '2026-12-24 09:30:15', $result['post_date'] );
	}

	public function test_refuses_a_time_in_the_past(): void {
		$this->assertArrayHasKey( 'error', ScheduleDate::parse( '2026-12-01T09:30', self::NOW ) );
	}

	public function test_refuses_a_time_less_than_five_minutes_ahead(): void {
		// 12:00 UTC is 13:00 in Luxembourg, so 13:04 is four minutes ahead.
		$this->assertArrayHasKey( 'error', ScheduleDate::parse( '2026-12-10T13:04', self::NOW ) );
		$this->assertArrayNotHasKey( 'error', ScheduleDate::parse( '2026-12-10T13:05', self::NOW ) );
	}

	public function test_a_shorter_lead_can_be_asked_for(): void {
		$this->assertArrayNotHasKey( 'error', ScheduleDate::parse( '2026-12-10T13:02', self::NOW, 60 ) );
	}

	public function test_refuses_a_date_that_does_not_exist(): void {
		$this->assertArrayHasKey( 'error', ScheduleDate::parse( '2027-02-31T09:30', self::NOW ) );
	}

	public function test_refuses_a_local_time_skipped_by_the_clocks_going_forward(): void {
		// 28 March 2027, 02:30 does not exist in Luxembourg.
		$this->assertArrayHasKey( 'error', ScheduleDate::parse( '2027-03-28T02:30', self::NOW ) );
	}

	/**
	 * @dataProvider malformed_values
	 * @param mixed $value Value that is not a local date and time.
	 */
	public function test_refuses_anything_else( mixed $value ): void {
		$this->assertArrayHasKey( 'error', ScheduleDate::parse( $value, self::NOW ) );
	}

	public static function malformed_values(): array {
		return [
			'null'       => [ null ],
			'empty'      => [ '' ],
			'array'      => [ [ '2026-12-24T09:30' ] ],
			'date only'  => [ '2026-12-24' ],
			'words'      => [ 'next tuesday' ],
			'with zone'  => [ '2026-12-24T09:30:00+02:00' ],
			'bad hour'   => [ '2026-12-24T25:30' ],
		];
	}

	public function test_read_accepts_a_time_in_the_past_where_parse_refuses_it(): void {
		$read = ScheduleDate::read( '2020-01-01T09:00' );

		$this->assertSame( '2020-01-01 09:00:00', $read['post_date'] );
		$this->assertArrayHasKey( 'error', ScheduleDate::parse( '2020-01-01T09:00' ) );
	}

	public function test_read_still_refuses_what_is_not_a_time_on_the_site_clock(): void {
		$this->assertArrayHasKey( 'error', ScheduleDate::read( '2027-03-28T02:30' ), 'The hour the clocks skip.' );
		$this->assertArrayHasKey( 'error', ScheduleDate::read( '2026-02-31T09:00' ) );
		$this->assertArrayHasKey( 'error', ScheduleDate::read( 'tomorrow' ) );
		$this->assertArrayHasKey( 'error', ScheduleDate::read( null ) );
	}
}
