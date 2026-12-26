<?php
/**
 * Integration tests for the Activity tabs: which tab a run is in, who sees it, and the list route.
 *
 * They run on a real WordPress with Action Scheduler, so the database, capabilities and the queue behave as on
 * a site. Runs are written straight to the store, because how a run takes its steps is covered in RunEngineTest.
 *
 * @package Plume\Pro\Tests\Integration\Runs
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\Runs;

use Plume\Pro\Runs\Schema;
use Plume\Pro\Runs\Inbox;
use Plume\Pro\Runs\RunEngine;
use Plume\Pro\Runs\RunPresenter;
use Plume\Pro\Runs\RunStore;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Tests RunStore's Activity queries, RunPresenter and ActivityRestController::index() together.
 *
 * @since NEXT_VERSION
 */
class ActivityStoreTest extends IntegrationTestCase {

	/**
	 * Store under test.
	 *
	 * @var RunStore
	 */
	private RunStore $store;

	/**
	 * Make sure the tables exist and start from none of their rows.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Schema::table( 'runs' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( 'DELETE FROM ' . Schema::table( 'proposals' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->store    = new RunStore();
		RunEngine::reset_handlers();
	}

	/**
	 * Restore what these tests change.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function tear_down(): void {
		delete_option( RunStore::USED_OPTION );
		remove_all_filters( 'plume_review_inbox_enabled' );
		RunEngine::reset_handlers();
		as_unschedule_all_actions( RunEngine::STEP_HOOK );
		parent::tear_down();
	}

	/**
	 * Store a run with the given facts.
	 *
	 * @since NEXT_VERSION
	 * @param int         $user_id  User the run acts as.
	 * @param string      $status   Run status.
	 * @param string      $trigger  now, at, schedule or event.
	 * @param int         $steps    Steps taken.
	 * @param string|null $finished UTC finish time, or null for none.
	 * @return int The run id.
	 */
	private function make_run( int $user_id, string $status, string $trigger = 'now', int $steps = 0, ?string $finished = null ): int {
		$id     = $this->store->create( 'sk', $user_id, 10, $trigger, '' );
		$fields = [
			'status' => $status,
			'steps'  => $steps,
		];
		if ( null !== $finished ) {
			$fields['finished_at'] = $finished;
		}
		$this->store->update( $id, $fields );
		return $id;
	}

	/**
	 * Ids of a tab, read with no paging limit that matters.
	 *
	 * @since NEXT_VERSION
	 * @param string   $view  upcoming, running or history.
	 * @param int|null $owner Owner filter.
	 * @return int[] Sorted.
	 */
	private function tab( string $view, ?int $owner = null ): array {
		$ids = array_map( static fn( array $run ): int => $run['id'], $this->store->runs_for_activity( $view, $owner, 1, 100 )['items'] );
		sort( $ids );
		return $ids;
	}

	/**
	 * Call the list route as a user.
	 *
	 * @since NEXT_VERSION
	 * @param int                 $user   User id, 0 for nobody.
	 * @param array<string,mixed> $params Request parameters.
	 * @return \WP_REST_Response
	 */
	private function list_as( int $user, array $params ): \WP_REST_Response {
		wp_set_current_user( $user );
		$request = new \WP_REST_Request( 'GET', '/plume-pro/v1/activity/runs' );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_do_request( $request );
	}

	/**
	 * Only a queued or working run of the same skill is under way.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_run_is_live_from_when_it_is_queued_until_it_ends(): void {
		$this->assertFalse( $this->store->has_live_run( 'sk' ), 'No run was ever stored.' );

		$id = $this->make_run( self::$editor_user_id, 'queued' );
		$this->assertTrue( $this->store->has_live_run( 'sk' ) );
		$this->assertFalse( $this->store->has_live_run( 'other' ) );

		$this->store->update( $id, [ 'status' => 'running' ] );
		$this->assertTrue( $this->store->has_live_run( 'sk' ) );

		$this->store->update( $id, [ 'status' => 'done' ] );
		$this->assertFalse( $this->store->has_live_run( 'sk' ) );
	}

	/**
	 * Every run is in exactly one tab, by its status, steps and trigger.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_every_run_is_in_exactly_one_tab(): void {
		$user = self::$editor_user_id;
		$ids  = [
			'up_at'       => $this->make_run( $user, 'queued', 'at', 0 ),
			'up_schedule' => $this->make_run( $user, 'queued', 'schedule', 0 ),
			'now_queued'  => $this->make_run( $user, 'queued', 'now', 0 ),
			'event_queue' => $this->make_run( $user, 'queued', 'event', 0 ),
			'at_between'  => $this->make_run( $user, 'queued', 'at', 2 ),
			'sched_betw'  => $this->make_run( $user, 'queued', 'schedule', 1 ),
			'running_at'  => $this->make_run( $user, 'running', 'at', 1 ),
			'running_now' => $this->make_run( $user, 'running', 'now', 0 ),
			'done'        => $this->make_run( $user, 'done', 'now', 3, '2026-12-10 10:00:00' ),
			'failed'      => $this->make_run( $user, 'failed', 'now', 1, '2026-12-11 10:00:00' ),
			'cancelled'   => $this->make_run( $user, 'cancelled', 'at', 0, '2026-12-12 10:00:00' ),
			'stopped'     => $this->make_run( $user, 'stopped', 'now', 5, '2026-12-13 10:00:00' ),
			'paused'      => $this->make_run( $user, 'paused', 'now', 0, '2026-12-14 10:00:00' ),
		];
		$odd  = $this->make_run( $user, 'unheard_of', 'now', 0 );

		$upcoming = [ $ids['up_at'], $ids['up_schedule'] ];
		$running  = [ $ids['now_queued'], $ids['event_queue'], $ids['at_between'], $ids['sched_betw'], $ids['running_at'], $ids['running_now'] ];
		$history  = [ $ids['done'], $ids['failed'], $ids['cancelled'], $ids['stopped'], $ids['paused'] ];
		sort( $upcoming );
		sort( $running );
		sort( $history );

		$this->assertSame( $upcoming, $this->tab( 'upcoming' ) );
		$this->assertSame( $running, $this->tab( 'running' ) );
		$this->assertSame( $history, $this->tab( 'history' ) );
		$this->assertSame( [], array_intersect( $this->tab( 'upcoming' ), $this->tab( 'running' ), $this->tab( 'history' ) ) );
		$this->assertNotContains( $odd, array_merge( $this->tab( 'upcoming' ), $this->tab( 'running' ), $this->tab( 'history' ) ), 'A status outside the known ones is in no tab.' );
		$this->assertSame( [], $this->store->runs_for_activity( 'bogus', null, 1, 20 )['items'] );
	}

	/**
	 * A person sees their own runs, a site manager every run, and the totals match.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_person_sees_their_own_runs_and_a_manager_sees_all(): void {
		$other = self::factory()->user->create( [ 'role' => 'editor' ] );
		$mine  = $this->make_run( self::$editor_user_id, 'queued', 'at' );
		$theirs = $this->make_run( $other, 'queued', 'at' );

		$this->assertSame( [ $mine ], $this->tab( 'upcoming', self::$editor_user_id ) );
		$this->assertSame( [ $mine, $theirs ], $this->tab( 'upcoming', null ) );
		$this->assertSame( 1, $this->store->runs_for_activity( 'upcoming', self::$editor_user_id, 1, 20 )['total'] );
		$this->assertSame( 2, $this->store->runs_for_activity( 'upcoming', null, 1, 20 )['total'] );

		$editor_total = $this->list_as( self::$editor_user_id, [ 'view' => 'upcoming' ] )->get_data()['total'];
		$admin        = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$admin_total  = $this->list_as( $admin, [ 'view' => 'upcoming' ] )->get_data()['total'];
		$this->assertSame( [ 1, 2 ], [ $editor_total, $admin_total ] );
	}

	/**
	 * History is newest finish first, a run with no finish time is last, and paging keeps the total.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_history_order_and_paging(): void {
		$user   = self::$editor_user_id;
		$old    = $this->make_run( $user, 'done', 'now', 1, '2026-12-10 10:00:00' );
		$new    = $this->make_run( $user, 'failed', 'now', 1, '2026-12-14 10:00:00' );
		$none   = $this->make_run( $user, 'done', 'now', 1, null );
		$mid    = $this->make_run( $user, 'stopped', 'now', 1, '2026-12-12 10:00:00' );
		$same_a = $this->make_run( $user, 'done', 'now', 1, '2026-12-12 10:00:00' );

		$order = array_map( static fn( array $run ): int => $run['id'], $this->store->runs_for_activity( 'history', null, 1, 50 )['items'] );
		$this->assertSame( [ $new, $same_a, $mid, $old, $none ], $order );

		$page_one = $this->store->runs_for_activity( 'history', null, 1, 2 );
		$page_two = $this->store->runs_for_activity( 'history', null, 2, 2 );
		$page_end = $this->store->runs_for_activity( 'history', null, 3, 2 );
		$this->assertSame( [ 5, 5, 5 ], [ $page_one['total'], $page_two['total'], $page_end['total'] ] );
		$this->assertSame( [ 2, 2, 1 ], [ count( $page_one['items'] ), count( $page_two['items'] ), count( $page_end['items'] ) ] );

		$body = $this->list_as( self::$editor_user_id, [ 'view' => 'history', 'per_page' => 2, 'page' => 3 ] )->get_data();
		$this->assertSame( [ 3, 1 ], [ $body['totalPages'], count( $body['items'] ) ] );
	}

	/**
	 * The proposals of a run are counted by status, with the codes of the failed ones, and the applied ones are listed.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_tallies_and_applied_proposals(): void {
		global $wpdb;
		$run = $this->make_run( self::$editor_user_id, 'done', 'now', 2, '2026-12-16 08:00:00' );
		foreach ( [ 'applied', 'applied', 'rejected', 'failed', 'failed', 'waiting', 'approved' ] as $index => $status ) {
			$id = $this->store->add_proposal( $run, 'plan_post', [ 'title' => "t{$index}" ], "Change {$index}", [] );
			$wpdb->update( Schema::table( 'proposals' ), [ 'status' => $status, 'error_code' => 'failed' === $status ? ( 3 === $index ? 'apply_exception' : 'apply_interrupted' ) : '', 'result' => wp_json_encode( [ 'post_id' => 0 ] ) ], [ 'id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		$tallies = $this->store->proposal_tallies( [ $run, 999999 ] );
		$counts  = $tallies[ $run ]['counts'];
		ksort( $counts );
		$this->assertSame(
			[
				'applied'  => 2,
				'approved' => 1,
				'failed'   => 2,
				'rejected' => 1,
				'waiting'  => 1,
			],
			$counts
		);
		$this->assertSame( [ 'apply_exception', 'apply_interrupted' ], $tallies[ $run ]['codes'] );
		$this->assertArrayNotHasKey( 999999, $tallies );
		$this->assertSame( [], $this->store->proposal_tallies( [] ) );
		$this->assertCount( 2, $this->store->applied_proposals( [ $run ] ) );
		$this->assertSame( [], $this->store->applied_proposals( [] ) );
	}

	/**
	 * The route reports the outcome, the errors and the applied changes, and says how many more there are.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_history_items_carry_the_outcome_errors_and_links(): void {
		global $wpdb;
		$author = self::factory()->user->create( [ 'role' => 'editor' ] );
		$post   = self::factory()->post->create( [ 'post_author' => $author, 'post_status' => 'draft' ] );
		$run    = $this->make_run( self::$editor_user_id, 'done', 'now', 2, '2026-12-16 08:00:00' );
		$this->store->update( $run, [ 'summary' => '<script>alert(1)</script>Reviewed ' . str_repeat( 'y', 300 ) ] );
		for ( $i = 0; $i < 7; $i++ ) {
			$id = $this->store->add_proposal( $run, 'plan_post', [ 'title' => 't' ], "Draft {$i} <b>bold</b>", [] );
			$wpdb->update( Schema::table( 'proposals' ), [ 'status' => 'applied', 'result' => wp_json_encode( [ 'post_id' => 0 === $i ? $post : 0 ] ) ], [ 'id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		$item = $this->list_as( self::$editor_user_id, [ 'view' => 'history' ] )->get_data()['items'][0];

		$this->assertSame( 'Proposed 7 changes: 7 approved.', $item['outcome'] );
		$this->assertSame( RunPresenter::MAX_LINKS, count( $item['links'] ) );
		$this->assertSame( 7 - RunPresenter::MAX_LINKS, $item['moreLinks'] );
		$this->assertSame( get_edit_post_link( $post, 'raw' ), $item['links'][0]['url'], 'An editor may open a post by another editor.' );
		$this->assertSame( '', $item['links'][1]['url'], 'A change that made no post has no link.' );
		$this->assertStringNotContainsString( '<', $item['links'][0]['summary'] );
		$this->assertStringNotContainsString( '<', $item['summary'] );
		$this->assertStringEndsWith( '…', $item['summary'] );
		$this->assertSame( '', $item['ownerName'] );
	}

	/**
	 * A contributor gets no link to a post they may not edit, and an administrator sees whose run it is.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_link_needs_the_right_to_edit_that_post_and_an_administrator_sees_the_owner(): void {
		global $wpdb;
		$contributor = self::factory()->user->create( [ 'role' => 'contributor', 'display_name' => 'Casey Contributor' ] );
		$admin       = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$post        = self::factory()->post->create( [ 'post_author' => self::$editor_user_id, 'post_status' => 'draft' ] );
		$run         = $this->make_run( $contributor, 'done', 'now', 1, '2026-12-16 09:00:00' );
		$id          = $this->store->add_proposal( $run, 'plan_post', [ 'title' => 't' ], 'Made a draft', [] );
		$wpdb->update( Schema::table( 'proposals' ), [ 'status' => 'applied', 'result' => wp_json_encode( [ 'post_id' => $post ] ) ], [ 'id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$own   = $this->list_as( $contributor, [ 'view' => 'history' ] )->get_data()['items'][0];
		$admin_view = $this->list_as( $admin, [ 'view' => 'history' ] )->get_data()['items'][0];

		$this->assertSame( '', $own['links'][0]['url'] );
		$this->assertSame( get_edit_post_link( $post, 'raw' ), $admin_view['links'][0]['url'] );
		$this->assertSame( 'Casey Contributor', $admin_view['ownerName'] );
	}

	/**
	 * The badge count is the inbox total for the same person.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_badge_count_equals_the_inbox_total(): void {
		global $wpdb;
		$other = self::factory()->user->create( [ 'role' => 'editor' ] );
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$mine  = $this->make_run( self::$editor_user_id, 'done', 'now', 1, gmdate( 'Y-m-d H:i:s' ) );
		$theirs = $this->make_run( $other, 'done', 'now', 1, gmdate( 'Y-m-d H:i:s' ) );
		foreach ( [ [ $mine, 'waiting' ], [ $mine, 'approved' ], [ $mine, 'applied' ], [ $theirs, 'waiting' ] ] as [ $run, $status ] ) {
			$id = $this->store->add_proposal( $run, 'plan_post', [ 'title' => 't' ], 'w', [] );
			$wpdb->update( Schema::table( 'proposals' ), [ 'status' => $status ], [ 'id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		foreach ( [ self::$editor_user_id, $admin ] as $user ) {
			wp_set_current_user( $user );
			$request = new \WP_REST_Request( 'GET', '/plume-pro/v1/inbox/proposals' );
			$request->set_param( 'status', 'waiting' );
			$total = rest_do_request( $request )->get_data()['total'];
			$this->assertSame( $total, Inbox::waiting_count( $user ) );
		}
		$this->assertSame( 2, Inbox::waiting_count( self::$editor_user_id ) );
		$this->assertSame( 3, Inbox::waiting_count( $admin ) );
	}

	/**
	 * The badge count is cached, so a second look costs no query, and it follows every change to what is waiting.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_cached_badge_count_follows_every_change(): void {
		$user = self::$editor_user_id;
		$run  = $this->make_run( $user, 'done', 'now', 1, gmdate( 'Y-m-d H:i:s' ) );
		$ids  = [];
		for ( $i = 0; $i < 3; $i++ ) {
			$ids[] = $this->store->add_proposal( $run, 'plan_post', [ 'title' => 't' ], 'w', [] );
		}
		$this->assertSame( 3, $this->store->count_waiting( $user ) );

		$queries = get_num_queries();
		$this->assertSame( 3, $this->store->count_waiting( $user ) );
		$this->assertSame( $queries, get_num_queries(), 'A second look costs no query.' );

		$this->assertTrue( $this->store->reject_proposal( $ids[0], $user ) );
		$this->assertSame( 2, $this->store->count_waiting( $user ), 'After a rejection.' );

		$this->assertTrue( $this->store->claim_proposal( $ids[1], $user ) );
		$this->assertTrue( $this->store->finish_proposal( $ids[1], 'applied', '', [] ) );
		$this->assertSame( 1, $this->store->count_waiting( $user ), 'After an approval.' );

		$this->store->settle_proposals( gmdate( 'Y-m-d H:i:s', time() + MINUTE_IN_SECONDS ), gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) );
		$this->assertSame( 0, $this->store->count_waiting( $user ), 'After expiry.' );

		$this->store->add_proposal( $run, 'plan_post', [ 'title' => 't' ], 'w', [] );
		$this->assertSame( 1, $this->store->count_waiting( $user ), 'After a new proposal.' );

		$this->store->delete_for_user( $user );
		$this->assertSame( 0, $this->store->count_waiting( $user ), 'After the runs are deleted.' );
	}

	/**
	 * A background run holds the options it loaded when it started. A count an admin page stores while the run is
	 * still working has to go all the same when the run adds a proposal.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_long_running_request_still_drops_a_count_stored_meanwhile(): void {
		$user = self::$editor_user_id;
		$run  = $this->make_run( $user, 'done', 'now', 1, gmdate( 'Y-m-d H:i:s' ) );
		update_option( RunStore::WAITING_OPTION, [], true );
		$loaded_at_start = wp_load_alloptions();

		// Another request: an admin page stores a count.
		$this->assertSame( 0, $this->store->count_waiting( $user ) );
		wp_cache_set( 'alloptions', $loaded_at_start, 'options' );

		$this->store->add_proposal( $run, 'plan_post', [ 'title' => 't' ], 'w', [] );

		wp_cache_flush();
		$this->assertSame( 1, $this->store->count_waiting( $user ) );
	}

	/**
	 * The route needs the inbox switched on and edit_posts, and rejects bad arguments.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_list_permissions_and_arguments(): void {
		$this->assertContains( $this->list_as( self::$subscriber_user_id, [ 'view' => 'history' ] )->get_status(), [ 401, 403 ] );
		$this->assertContains( $this->list_as( 0, [ 'view' => 'history' ] )->get_status(), [ 401, 403 ] );

		$bad_view = $this->list_as( self::$editor_user_id, [ 'view' => 'nonsense' ] );
		$this->assertSame( [ 400, 'rest_invalid_param' ], [ $bad_view->get_status(), $bad_view->get_data()['code'] ] );
		$missing = $this->list_as( self::$editor_user_id, [] );
		$this->assertSame( [ 400, 'rest_missing_callback_param' ], [ $missing->get_status(), $missing->get_data()['code'] ] );
		$this->assertSame( 400, $this->list_as( self::$editor_user_id, [ 'view' => 'history', 'per_page' => 21 ] )->get_status() );
		$this->assertSame( 400, $this->list_as( self::$editor_user_id, [ 'view' => 'history', 'per_page' => 0 ] )->get_status() );
		$this->assertSame( 400, $this->list_as( self::$editor_user_id, [ 'view' => 'history', 'page' => 0 ] )->get_status() );

		add_filter( 'plume_review_inbox_enabled', '__return_false' );
		$off = $this->list_as( self::$editor_user_id, [ 'view' => 'history' ] );
		$this->assertSame( [ 404, 'plume_inbox_off' ], [ $off->get_status(), $off->get_data()['code'] ] );
	}

	/**
	 * The next time comes from Action Scheduler: a time for a later step, "due" for a step waiting to be picked up,
	 * and nothing when the queue has no step for the run.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_next_run_time_comes_from_action_scheduler(): void {
		RunEngine::add_handler( 'later', new ScriptedHandler( static fn() => \Plume\Pro\Runs\StepResult::done( 'x' ) ) );
		$engine                  = new RunEngine( $this->store );
		$presenter               = new RunPresenter();

		$future = $engine->start( 'later', self::$editor_user_id, 10, 'at', '', 3600 );
		$next   = $presenter->next_run( (int) $future );
		$this->assertFalse( $next['due'] );
		$this->assertEqualsWithDelta( time() + 3600, strtotime( $next['at'] ), 30 );

		$async = $engine->start( 'later', self::$editor_user_id, 10, 'at', '', 0 );
		$this->assertSame(
			[
				'at'  => '',
				'due' => true,
			],
			$presenter->next_run( (int) $async )
		);

		$bare = $this->make_run( self::$editor_user_id, 'queued', 'at' );
		$this->assertSame(
			[
				'at'  => '',
				'due' => false,
			],
			$presenter->next_run( $bare )
		);

		$body = $this->list_as( self::$editor_user_id, [ 'view' => 'upcoming' ] )->get_data();
		$this->assertTrue( $body['queueAvailable'] );
		$times = array_column( $body['items'], 'nextRunAt' );
		$this->assertSame( $future, $body['items'][0]['id'], 'A run with a known time comes before runs with none.' );
		$this->assertSame( '', end( $times ) );
	}
}
