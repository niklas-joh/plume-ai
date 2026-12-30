<?php
/**
 * Integration tests for planned drafts: what publishing does to their date, and what REST shows of them.
 *
 * They run on a real WordPress, so the post dates and the REST server behave as on a site. How a run saves a
 * planned draft is covered in RunEngineTest.
 *
 * @package Plume\Pro\Tests\Integration\Runs
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\Runs;

use Plume\Pro\Runs\PlannedPosts;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Tests PlannedPosts.
 *
 * @since NEXT_VERSION
 */
class PlannedPostsTest extends IntegrationTestCase {

	protected function tearDown(): void {
		PlannedPosts::reset_cache();
		parent::tearDown();
	}

	/**
	 * A date and time on the site's clock, days from now.
	 *
	 * @param int $days Days, negative for the past.
	 * @return string `Y-m-d H:i:s`.
	 */
	private function day( int $days ): string {
		return ( new \DateTimeImmutable( 'now', wp_timezone() ) )->modify( sprintf( '%+d days', $days ) )->format( 'Y-m-d 09:00:00' );
	}

	/**
	 * A dated draft, planned unless asked otherwise.
	 *
	 * @param string $date    Its date.
	 * @param bool   $planned Whether to mark it.
	 * @return int The post id.
	 */
	private function draft( string $date, bool $planned = true ): int {
		$id = self::factory()->post->create(
			[
				'post_author'   => self::$editor_user_id,
				'post_status'   => 'draft',
				'post_date'     => $date,
				'post_date_gmt' => get_gmt_from_date( $date ),
			]
		);
		if ( $planned ) {
			PlannedPosts::mark( $id );
		}
		return $id;
	}

	/**
	 * Call the posts route as the editor.
	 *
	 * @param string              $method HTTP method.
	 * @param int                 $id     Post id.
	 * @param array<string,mixed> $params Request parameters.
	 * @return \WP_REST_Response
	 */
	private function rest( string $method, int $id, array $params = [] ): \WP_REST_Response {
		wp_set_current_user( self::$editor_user_id );
		$request = new \WP_REST_Request( $method, '/wp/v2/posts/' . $id );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_do_request( $request );
	}

	public function test_publishing_after_the_planned_day_dates_the_post_now_and_only_once(): void {
		$id = $this->draft( $this->day( -3 ) );

		$this->assertSame( 200, $this->rest( 'POST', $id, [ 'status' => 'publish' ] )->get_status() );

		$published = get_post( $id )->post_date;
		$this->assertEqualsWithDelta( time(), get_post_time( 'U', true, $id ), MINUTE_IN_SECONDS );
		$this->assertSame( '', get_post_meta( $id, PlannedPosts::META, true ) );

		$this->rest( 'POST', $id, [ 'title' => 'Edited' ] );
		$this->assertSame( $published, get_post( $id )->post_date );
	}

	public function test_a_date_somebody_changed_is_kept_on_publishing(): void {
		$id      = $this->draft( $this->day( -3 ) );
		$changed = $this->day( -1 );
		$this->rest( 'POST', $id, [ 'date' => str_replace( ' ', 'T', $changed ) ] );

		$this->rest( 'POST', $id, [ 'status' => 'publish' ] );

		$this->assertSame( $changed, get_post( $id )->post_date );
	}

	public function test_the_field_is_read_only_in_the_edit_context_and_the_meta_stays_private(): void {
		$id = $this->draft( $this->day( 3 ) );

		$edit = $this->rest( 'GET', $id, [ 'context' => 'edit' ] )->get_data();
		$this->assertTrue( $edit[ PlannedPosts::FIELD ] );
		$this->assertArrayNotHasKey( PlannedPosts::META, $edit['meta'] );
		$this->assertArrayNotHasKey( PlannedPosts::FIELD, $this->rest( 'GET', $id )->get_data() );
	}

	public function test_saving_an_unplanned_post_that_sends_the_meta_still_succeeds(): void {
		$id = $this->draft( $this->day( 3 ), false );

		$response = $this->rest(
			'POST',
			$id,
			[
				'title' => 'Saved',
				'meta'  => [ PlannedPosts::META => 'x' ],
			]
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '', get_post_meta( $id, PlannedPosts::META, true ) );
	}

	public function test_the_menu_counts_planned_drafts_dated_today_or_later(): void {
		$this->draft( $this->day( 0 ) );
		$this->draft( $this->day( 3 ) );
		$this->draft( $this->day( -1 ) );
		$this->draft( $this->day( 3 ), false );

		wp_set_current_user( self::$editor_user_id );

		$this->assertSame( 2, PlannedPosts::waiting_count() );
	}

	public function test_the_calendar_opens_on_the_earliest_draft_waiting_for_review(): void {
		$this->draft( $this->day( 70 ) );
		$this->draft( $this->day( 40 ) );
		$this->draft( $this->day( -40 ) );
		$this->draft( $this->day( 0 ), false );

		wp_set_current_user( self::$editor_user_id );

		$this->assertSame( substr( $this->day( 40 ), 0, 7 ), PlannedPosts::first_waiting_month() );
	}

	public function test_the_calendar_has_no_month_to_open_on_when_nothing_is_waiting(): void {
		$this->draft( $this->day( -1 ) );

		wp_set_current_user( self::$editor_user_id );

		$this->assertSame( '', PlannedPosts::first_waiting_month() );
	}
}
