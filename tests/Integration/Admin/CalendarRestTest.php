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
	 * The same rule as `isUndatedDraft()` in src/calendar/dateMath.js.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $post REST post data.
	 * @return bool
	 */
	private function is_undated_draft( array $post ): bool {
		return in_array( $post['status'], [ 'draft', 'pending' ], true )
			&& ( null === $post['date'] || $post['date'] === $post['modified'] );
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
