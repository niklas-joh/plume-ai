<?php
/**
 * Integration tests for what the Calendar screen reads and writes through core REST.
 *
 * The screen has no routes of its own. It relies on core's `wp/v2/posts` shapes to
 * tell a draft with no date from a dated one, and on `wp/v2/users/me` to remember
 * the Pro box dismissal. Both are checked here against real WordPress, because
 * the JavaScript tests can only use fixtures.
 *
 * @package Plume\Tests\Integration\Admin
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Admin;

use Plume\Admin\CalendarPage;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Covers the post shapes behind isUndatedDraft() and the dismissal meta.
 *
 * @since NEXT_VERSION
 */
class CalendarRestTest extends IntegrationTestCase {

	/**
	 * Administrator used for the requests.
	 *
	 * @var int
	 */
	private int $admin_id;

	/**
	 * Create an administrator and make them the current user.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();

		$this->admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin_id );
	}

	/**
	 * Insert a post and return its id.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $args Arguments for wp_insert_post().
	 * @return int
	 */
	private function insert( array $args ): int {
		$id = wp_insert_post( $args, true );
		$this->assertIsInt( $id );
		return $id;
	}

	/**
	 * Create the four kinds of post the calendar has to tell apart.
	 *
	 * @since NEXT_VERSION
	 * @return array{undated: int, dated: int, scheduled: int, pending: int}
	 */
	private function create_posts(): array {
		$later     = gmdate( 'Y-m-d H:i:s', strtotime( '+1 year' ) );
		$later_gmt = get_gmt_from_date( $later );

		// A draft the author gave a date. WordPress stamps a brand new post's
		// modified time with its date, so saving it once more is what a real
		// edit does and what makes the two differ.
		$dated = $this->insert(
			[
				'post_status'   => 'draft',
				'post_title'    => 'Dated draft',
				'post_date'     => $later,
				'post_date_gmt' => $later_gmt,
			]
		);
		wp_update_post(
			[
				'ID'         => $dated,
				'post_title' => 'Dated draft, edited',
			]
		);

		return [
			// A draft given no date at all.
			'undated'   => $this->insert(
				[
					'post_status' => 'draft',
					'post_title'  => 'Undated draft',
				]
			),
			'dated'     => $dated,
			'scheduled' => $this->insert(
				[
					'post_status'   => 'future',
					'post_title'    => 'Scheduled post',
					'post_date'     => $later,
					'post_date_gmt' => $later_gmt,
				]
			),
			// A pending post given no date.
			'pending'   => $this->insert(
				[
					'post_status' => 'pending',
					'post_title'  => 'Pending post',
				]
			),
		];
	}

	/**
	 * The same rule as `isUndatedDraft()` in src/calendar/dateMath.js: no date, or a date
	 * within two seconds of `modified`.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $post REST post data.
	 * @return bool
	 */
	private function is_undated_draft( array $post ): bool {
		return in_array( $post['status'], [ 'draft', 'pending' ], true )
			&& ( null === $post['date'] || abs( strtotime( $post['date'] ) - strtotime( $post['modified'] ) ) <= 2 );
	}

	/**
	 * Request the posts the way the calendar does and key them by id.
	 *
	 * @since NEXT_VERSION
	 * @param int[] $ids Posts to return.
	 * @return array<int, array<string, mixed>>
	 */
	private function fetch_by_id( array $ids ): array {
		$request = new \WP_REST_Request( 'GET', '/wp/v2/posts' );
		$request->set_query_params(
			[
				'context' => 'edit',
				'status'  => 'draft,pending,future',
				'include' => $ids,
				'_fields' => 'id,status,date,date_gmt,modified',
			]
		);
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );

		$by_id = [];
		foreach ( $response->get_data() as $post ) {
			$by_id[ $post['id'] ] = $post;
		}
		return $by_id;
	}

	/**
	 * A draft or pending post with no date is recognised, one with its own date is not.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_posts_endpoint_gives_the_shapes_the_undated_draft_rule_relies_on(): void {
		$ids   = $this->create_posts();
		$posts = $this->fetch_by_id( array_values( $ids ) );

		$this->assertCount( 4, $posts, 'All four posts are returned for a status list.' );

		foreach ( $posts as $post ) {
			// REST shims the GMT date, so it cannot be used to spot a missing date.
			$this->assertNotNull( $post['date_gmt'], 'date_gmt is filled in for every post.' );
			$this->assertNotNull( $post['modified'] );
		}

		$undated = $posts[ $ids['undated'] ];
		$this->assertSame( 'draft', $undated['status'] );
		$this->assertTrue( $this->is_undated_draft( $undated ), 'A draft with no date is undated.' );

		$pending = $posts[ $ids['pending'] ];
		$this->assertSame( 'pending', $pending['status'] );
		$this->assertTrue( $this->is_undated_draft( $pending ), 'A pending post with no date is undated.' );

		$dated = $posts[ $ids['dated'] ];
		$this->assertSame( 'draft', $dated['status'] );
		$this->assertNotNull( $dated['date'], 'A draft given a date keeps it.' );
		$this->assertNotSame( $dated['modified'], $dated['date'] );
		$this->assertFalse( $this->is_undated_draft( $dated ), 'A draft with its own date is dated.' );

		$scheduled = $posts[ $ids['scheduled'] ];
		$this->assertSame( 'future', $scheduled['status'] );
		$this->assertFalse( $this->is_undated_draft( $scheduled ), 'A scheduled post is never undated.' );
	}

	/**
	 * Write a post through core REST, the way the calendar does, and return the answer.
	 *
	 * @since NEXT_VERSION
	 * @param int                  $id   Post to change.
	 * @param array<string, mixed> $body Fields to send (`date` may be null).
	 * @return \WP_REST_Response
	 */
	private function write( int $id, array $body ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', '/wp/v2/posts/' . $id );
		$request->set_query_params(
			[
				'context' => 'edit',
				'_fields' => 'id,status,date,date_gmt,modified',
			]
		);
		$request->set_body_params( $body );
		return rest_do_request( $request );
	}

	/**
	 * Insert a scheduled post a few days ahead and return its id and site-local date.
	 *
	 * @since NEXT_VERSION
	 * @return array{0: int, 1: string}
	 */
	private function scheduled_post(): array {
		$local = gmdate( 'Y-m-d H:i:s', time() + 3 * DAY_IN_SECONDS + (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ) );
		$gmt   = get_gmt_from_date( $local );
		$id    = $this->insert(
			[
				'post_status'   => 'future',
				'post_title'    => 'Scheduled',
				'post_date'     => $local,
				'post_date_gmt' => $gmt,
			]
		);
		return [ $id, $local ];
	}

	/**
	 * "Move back to drafts" keeps the date, so the post stays on its day.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_scheduled_post_sent_back_to_drafts_keeps_its_date(): void {
		[ $id, $local ] = $this->scheduled_post();

		$response = $this->write( $id, [ 'status' => 'draft' ] );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'draft', $data['status'] );
		$this->assertSame( str_replace( ' ', 'T', $local ), $data['date'] );
		$this->assertFalse( $this->is_undated_draft( $data ), 'It is dated, so the calendar keeps it on its day.' );
	}

	/**
	 * A draft given a status of future and a date is scheduled for it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_draft_can_be_scheduled_with_a_date(): void {
		$id    = $this->insert(
			[
				'post_status' => 'draft',
				'post_title'  => 'Draft',
			]
		);
		$local = gmdate( 'Y-m-d\TH:i:s', time() + 3 * DAY_IN_SECONDS + (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ) );

		$response = $this->write(
			$id,
			[
				'status' => 'future',
				'date'   => $local,
			]
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'future', $response->get_data()['status'] );
		$this->assertSame( $local, $response->get_data()['date'] );
	}

	/**
	 * Publish now sends no date, so the server's clock decides.
	 *
	 * If this fails, the screen must send `date_gmt` of the browser's now minus a minute instead.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_publish_now_with_a_null_date_publishes_at_the_servers_now(): void {
		[ $id ] = $this->scheduled_post();

		$response = $this->write(
			$id,
			[
				'status' => 'publish',
				'date'   => null,
			]
		);
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'publish', $data['status'] );
		$this->assertLessThan( 10, abs( strtotime( $data['date_gmt'] . ' UTC' ) - time() ), 'Published at the server\'s own now.' );
	}

	/**
	 * Core turns a scheduled post with a time that has passed into a published one.
	 *
	 * This is why the screen refuses such a time before it writes.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_core_publishes_a_scheduled_post_given_a_past_date(): void {
		[ $id ] = $this->scheduled_post();
		$past   = gmdate( 'Y-m-d\TH:i:s', time() - DAY_IN_SECONDS + (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ) );

		$response = $this->write(
			$id,
			[
				'status' => 'future',
				'date'   => $past,
			]
		);

		$this->assertSame( 'publish', $response->get_data()['status'] );
	}

	/**
	 * A contributor cannot schedule: core refuses, whatever the screen shows.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_contributor_cannot_schedule_a_post(): void {
		$contributor = self::factory()->user->create( [ 'role' => 'contributor' ] );
		wp_set_current_user( $contributor );
		$id    = $this->insert(
			[
				'post_status' => 'draft',
				'post_title'  => 'Mine',
				'post_author' => $contributor,
			]
		);
		$local = gmdate( 'Y-m-d\TH:i:s', time() + 3 * DAY_IN_SECONDS + (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ) );

		$response = $this->write(
			$id,
			[
				'status' => 'future',
				'date'   => $local,
			]
		);

		$this->assertSame( 403, $response->get_status() );
	}

	/**
	 * Undo puts a moved post back on exactly its old date and status.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_undo_restores_the_exact_date_and_status(): void {
		[ $id, $local ] = $this->scheduled_post();
		$before         = get_post( $id );

		$this->write( $id, [ 'status' => 'draft' ] );
		$response = $this->write(
			$id,
			[
				'status' => 'future',
				'date'   => str_replace( ' ', 'T', $local ),
			]
		);
		$after    = get_post( $id );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'future', $after->post_status );
		$this->assertSame( $before->post_date, $after->post_date );
		$this->assertSame( $before->post_date_gmt, $after->post_date_gmt );
	}

	/**
	 * Sending a null date to a dated draft makes it undated again, within the rule's tolerance.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_null_date_makes_a_dated_draft_undated_again(): void {
		$ids = $this->create_posts();

		$response = $this->write( $ids['dated'], [ 'date' => null ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $this->is_undated_draft( $response->get_data() ) );
	}

	/**
	 * The dismissal meta is registered for users and exposed to REST.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_dismissal_meta_is_registered_on_init(): void {
		$this->assertNotFalse( has_action( 'init', [ CalendarPage::class, 'register_meta' ] ) );
		$this->assertTrue( registered_meta_key_exists( 'user', 'plume_calendar_pro_box_dismissed' ) );
	}

	/**
	 * An administrator can set their own dismissal through `users/me`.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_administrator_can_dismiss_the_pro_box_for_themselves(): void {
		$request = new \WP_REST_Request( 'POST', '/wp/v2/users/me' );
		$request->set_body_params( [ 'meta' => [ 'plume_calendar_pro_box_dismissed' => true ] ] );

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( (bool) get_user_meta( $this->admin_id, 'plume_calendar_pro_box_dismissed', true ) );
		$this->assertNull( CalendarPage::data()['calendar']['proBox'], 'The box is gone once dismissed.' );
	}

	/**
	 * A user who may not edit someone else cannot write that person's dismissal.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_dismissal_cannot_be_set_for_another_user(): void {
		wp_set_current_user( self::$editor_user_id );

		$request = new \WP_REST_Request( 'POST', '/wp/v2/users/' . $this->admin_id );
		$request->set_body_params( [ 'meta' => [ 'plume_calendar_pro_box_dismissed' => true ] ] );

		$response = rest_do_request( $request );

		$this->assertSame( 403, $response->get_status() );
		$this->assertEmpty( get_user_meta( $this->admin_id, 'plume_calendar_pro_box_dismissed', true ) );
	}
}
