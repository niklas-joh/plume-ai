<?php
declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Runs;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Pro\Runs\PlannedPosts;

/**
 * Covers the date a planned draft is published with, and how long it stays marked.
 *
 * @since NEXT_VERSION
 */
class PlannedPostsTest extends TestCase {

	private const PLANNED = '2026-12-21 09:00:00';
	private const NOW     = '2026-12-29 14:00:00';
	private const NOW_GMT = '2026-12-29 13:00:00';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'current_time' )->alias( static fn( string $type, $gmt = false ) => $gmt ? self::NOW_GMT : self::NOW );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Save post 5 and say which date it gets.
	 *
	 * @param string $post_date  The date about to be saved.
	 * @param string $new_status Status about to be saved.
	 * @param string $old_status Status before.
	 * @param string $planned    The planned date on record, '' for a post that was not planned.
	 * @return array<string,string>
	 */
	private function save( string $post_date, string $new_status = 'publish', string $old_status = 'draft', string $planned = self::PLANNED ): array {
		Functions\when( 'get_post_status' )->justReturn( $old_status );
		Functions\when( 'get_post_meta' )->justReturn( $planned );

		return PlannedPosts::date_on_publish(
			[
				'post_status'   => $new_status,
				'post_date'     => $post_date,
				'post_date_gmt' => $post_date,
			],
			[ 'ID' => 5 ]
		);
	}

	public function test_publishing_after_the_planned_day_dates_the_post_now(): void {
		$data = $this->save( self::PLANNED );

		$this->assertSame( self::NOW, $data['post_date'] );
		$this->assertSame( self::NOW_GMT, $data['post_date_gmt'] );
	}

	public function test_a_date_somebody_changed_is_kept(): void {
		$this->assertSame( '2026-12-24 10:00:00', $this->save( '2026-12-24 10:00:00' )['post_date'] );
	}

	public function test_a_planned_day_still_to_come_is_kept(): void {
		$later = '2027-01-04 09:00:00';

		$this->assertSame( $later, $this->save( $later, 'publish', 'draft', $later )['post_date'] );
	}

	public function test_saving_without_publishing_keeps_the_date(): void {
		$this->assertSame( self::PLANNED, $this->save( self::PLANNED, 'draft' )['post_date'] );
	}

	public function test_saving_a_published_post_again_keeps_its_date(): void {
		$this->assertSame( self::PLANNED, $this->save( self::PLANNED, 'publish', 'publish' )['post_date'] );
	}

	public function test_a_post_that_was_not_planned_is_left_alone(): void {
		$this->assertSame( self::PLANNED, $this->save( self::PLANNED, 'publish', 'draft', '' )['post_date'] );
	}

	public function test_publishing_forgets_the_planned_date(): void {
		Functions\expect( 'delete_post_meta' )->once()->with( 5, PlannedPosts::META );

		PlannedPosts::forget_on_publish( 'publish', 'draft', (object) [ 'ID' => 5 ] );
		PlannedPosts::forget_on_publish( 'publish', 'publish', (object) [ 'ID' => 5 ] );
		PlannedPosts::forget_on_publish( 'future', 'draft', (object) [ 'ID' => 5 ] );
		$this->addToAssertionCount( 1 );
	}

	public function test_the_field_is_read_only_and_only_for_people_who_edit(): void {
		$field = [];
		Functions\when( 'register_rest_field' )->alias(
			static function ( string $type, string $name, array $args ) use ( &$field ): void {
				$field = [ $type, $name, $args ];
			}
		);
		Functions\when( 'get_post_meta' )->justReturn( self::PLANNED );

		PlannedPosts::register_field();

		[ $type, $name, $args ] = $field;
		$this->assertSame( [ 'post', 'plume_planned' ], [ $type, $name ] );
		$this->assertArrayNotHasKey( 'update_callback', $args );
		$this->assertSame( [ 'edit' ], $args['schema']['context'] );
		$this->assertTrue( $args['get_callback']( [ 'id' => 5 ] ) );
	}
}
