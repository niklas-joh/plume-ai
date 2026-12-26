<?php
/**
 * Integration tests for the review inbox: who sees what, applying as the approver, retention and privacy.
 *
 * They run on a real WordPress, so capabilities, the tool gate, PostWriter and the database behave as on a site.
 * Runs and proposals are written straight to the store, because how a run makes a proposal is covered in RunEngineTest.
 *
 * @package Plume\Pro\Tests\Integration\Runs
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\Runs;

use Plume\Pro\Runs\Schema;
use Plume\Pro\Runs\Inbox;
use Plume\Pro\Runs\ProposalApplier;
use Plume\Pro\Runs\RunPrivacy;
use Plume\Pro\Runs\RunRetention;
use Plume\Pro\Runs\RunStore;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\ToolPermissions;

/**
 * Tests Inbox, InboxRestController, ProposalApplier, RunRetention and RunPrivacy together.
 *
 * @since NEXT_VERSION
 */
class InboxTest extends IntegrationTestCase {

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
		update_option( 'plume_enable_write_tools', '1' );
		$this->store = new RunStore();
	}

	/**
	 * Restore what these tests change. Options written through the REST layer leak between tests.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function tear_down(): void {
		delete_option( ToolPermissions::OPTION );
		delete_option( 'plume_enable_write_tools' );
		delete_option( RunStore::USED_OPTION );
		remove_all_filters( 'plume_review_inbox_enabled' );
		remove_all_filters( 'plume_background_run_retention_days' );
		parent::tear_down();
	}

	/**
	 * Store a finished run for a user with one waiting proposal.
	 *
	 * @since NEXT_VERSION
	 * @param int                 $user_id User the run acts as.
	 * @param string              $tool    Tool name.
	 * @param array<string,mixed> $args    Stored arguments.
	 * @param array<string,mixed>|null $context Stored context. Null gives a new post a date three days ahead.
	 * @param string              $status  Run status.
	 * @return int The proposal id.
	 */
	private function propose( int $user_id, string $tool, array $args, ?array $context = null, string $status = RunStore::DONE ): int {
		$context ??= 'plan_post' === $tool ? [ 'scheduled_for' => $this->days_ahead( 3 ) ] : [];
		$run = $this->store->create( 'test-skill', $user_id, 10, 'now', '' );
		$this->store->update( $run, [ 'status' => $status ] );
		return $this->store->add_proposal( $run, $tool, $args, 'A change', $context );
	}

	/**
	 * A plan_post argument list.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $extra Values that replace the defaults.
	 * @return array<string,mixed>
	 */
	private function post_args( array $extra = [] ): array {
		return $extra + [
			'title'   => 'Proposed post',
			'content' => "# Heading\n\nBody text.",
			'status'  => 'draft',
		];
	}

	/**
	 * Call an inbox route as a user.
	 *
	 * @since NEXT_VERSION
	 * @param string              $method HTTP method.
	 * @param string              $path   Path after /plume-pro/v1/inbox.
	 * @param int                 $user   User id.
	 * @param array<string,mixed> $params Request parameters.
	 * @return \WP_REST_Response
	 */
	private function call( string $method, string $path, int $user, array $params = [] ): \WP_REST_Response {
		wp_set_current_user( $user );
		$request = new \WP_REST_Request( $method, '/plume-pro/v1/inbox' . $path );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_do_request( $request );
	}

	/**
	 * A person sees their own runs' proposals, an administrator sees all, anyone else gets 404.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_visibility_follows_the_run_owner_and_the_site_manager(): void {
		$owner = self::factory()->user->create( [ 'role' => 'editor' ] );
		$other = self::factory()->user->create( [ 'role' => 'editor' ] );
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$id    = $this->propose( $owner, 'plan_post', $this->post_args() );

		$this->assertSame( 1, $this->call( 'GET', '/proposals', $owner )->get_data()['total'] );
		$this->assertSame( 0, $this->call( 'GET', '/proposals', $other )->get_data()['total'] );
		$this->assertSame( 1, $this->call( 'GET', '/proposals', $admin )->get_data()['total'] );
		$this->assertSame( 404, $this->call( 'GET', "/proposals/{$id}", $other )->get_status() );
		$this->assertSame( 404, $this->call( 'POST', "/proposals/{$id}/approve", $other )->get_status() );
		$this->assertSame( 404, $this->call( 'POST', "/proposals/{$id}/reject", $other )->get_status() );
		$this->assertSame( 200, $this->call( 'GET', "/proposals/{$id}", $owner )->get_status() );
		$this->assertContains( $this->call( 'GET', '/proposals', self::factory()->user->create( [ 'role' => 'subscriber' ] ) )->get_status(), [ 401, 403 ] );
	}

	/**
	 * Approving makes the post as the approver, once, and refuses a second approval.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_approve_creates_the_post_once_as_the_approver(): void {
		$owner = self::factory()->user->create( [ 'role' => 'editor' ] );
		$id    = $this->propose( $owner, 'plan_post', $this->post_args() );

		$response = $this->call( 'POST', "/proposals/{$id}/approve", $owner );
		$this->assertSame( 200, $response->get_status() );
		$post = get_post( $response->get_data()['postId'] );
		$this->assertSame( 'future', $post->post_status );
		$this->assertSame( $owner, (int) $post->post_author );

		$stored = $this->store->proposal( $id );
		$this->assertSame( RunStore::PROPOSAL_APPLIED, $stored['status'] );
		$this->assertSame( $owner, $stored['decided_by'] );
		$this->assertSame( $post->ID, $stored['result']['post_id'] );

		$this->assertSame( 409, $this->call( 'POST', "/proposals/{$id}/approve", $owner )->get_status() );
	}

	/**
	 * Undo moves the post to the Trash and the change waits again, even while housekeeping runs, and an
	 * edited post is left alone.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_undo_bins_the_post_and_the_change_waits_again(): void {
		$owner = self::factory()->user->create( [ 'role' => 'editor' ] );
		$other = self::factory()->user->create( [ 'role' => 'editor' ] );
		$id    = $this->propose( $owner, 'plan_post', $this->post_args() );

		$approved = $this->call( 'POST', "/proposals/{$id}/approve", $owner )->get_data();
		$this->assertTrue( $approved['canUndo'] );
		$this->assertSame( 404, $this->call( 'POST', "/proposals/{$id}/undo", $other )->get_status() );

		// An approval made long ago must not be read as an interrupted apply while it is being undone.
		global $wpdb;
		$wpdb->update( Schema::table( 'proposals' ), [ 'decided_at' => '2020-01-01 00:00:00' ], [ 'id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertTrue( $this->store->take_back_proposal( $id, $owner ) );
		RunRetention::settle();
		$this->assertSame( RunStore::PROPOSAL_APPROVED, $this->store->proposal( $id )['status'] );
		$this->store->finish_proposal( $id, RunStore::PROPOSAL_APPLIED, '', $this->store->proposal( $id )['result'] );

		$this->assertSame( 200, $this->call( 'POST', "/proposals/{$id}/undo", $owner )->get_status() );
		$this->assertSame( 'trash', get_post_status( $approved['postId'] ) );
		$this->assertSame( RunStore::PROPOSAL_WAITING, $this->store->proposal( $id )['status'] );
		$this->assertSame( 409, $this->call( 'POST', "/proposals/{$id}/undo", $owner )->get_status(), 'Nothing left to undo.' );

		$again = $this->call( 'POST', "/proposals/{$id}/approve", $owner )->get_data();
		wp_update_post(
			[
				'ID'         => $again['postId'],
				'post_title' => 'Edited by hand',
			]
		);
		$wpdb->update( $wpdb->posts, [ 'post_modified_gmt' => '2031-01-01 00:00:00' ], [ 'ID' => $again['postId'] ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $again['postId'] );
		$this->assertSame( 409, $this->call( 'POST', "/proposals/{$id}/undo", $owner )->get_status() );
		$this->assertSame( 'future', get_post_status( $again['postId'] ) );
	}

	/**
	 * Keys a model slipped into the arguments cannot choose a date, a status or the kind of change.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_unknown_arguments_are_ignored_when_applying(): void {
		$owner = self::factory()->user->create( [ 'role' => 'editor' ] );
		$id    = $this->propose( $owner, 'plan_post', $this->post_args( [ 'post_date' => '2031-01-01 10:00:00', 'plan_type' => 'update', 'post_id' => 1, 'post_status' => 'publish' ] ) );

		$post = get_post( $this->call( 'POST', "/proposals/{$id}/approve", $owner )->get_data()['postId'] );
		$this->assertSame( 'future', $post->post_status );
		$this->assertStringStartsNotWith( '2031', $post->post_date );
	}

	/**
	 * A proposal of a cancelled or failed run cannot be applied, and one that is claimed twice is applied once.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_cancelled_or_failed_run_cannot_be_applied(): void {
		$owner = self::factory()->user->create( [ 'role' => 'editor' ] );
		foreach ( [ RunStore::CANCELLED, RunStore::FAILED ] as $status ) {
			$id = $this->propose( $owner, 'plan_post', $this->post_args(), null, $status );
			$this->assertSame( 409, $this->call( 'POST', "/proposals/{$id}/approve", $owner )->get_status(), $status );
			$this->assertFalse( $this->call( 'GET', "/proposals/{$id}", $owner )->get_data()['item']['canApply'] );
			$this->assertSame( 200, $this->call( 'POST', "/proposals/{$id}/reject", $owner )->get_status(), 'It can still be rejected.' );
		}

		$id = $this->propose( $owner, 'plan_post', $this->post_args() );
		$this->assertTrue( $this->store->claim_proposal( $id, $owner ) );
		$this->assertFalse( $this->store->claim_proposal( $id, $owner ) );
	}

	/**
	 * Bulk approval skips what has to be read first, and bulk rejection skips nothing.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_bulk_approve_skips_proposals_that_need_a_single_review(): void {
		$owner   = self::factory()->user->create( [ 'role' => 'editor' ] );
		$plain   = $this->propose( $owner, 'plan_post', $this->post_args( [ 'title' => 'Plain' ] ) );
		$publish = $this->propose( $owner, 'plan_post', $this->post_args( [ 'title' => 'Go live', 'status' => 'publish' ] ) );
		$tainted = $this->propose( $owner, 'plan_post', $this->post_args( [ 'title' => 'Tainted' ] ) );
		$this->store->update( $this->store->proposal( $tainted )['run_id'], [ 'tainted' => 1 ] );

		$results = array_column( $this->call( 'POST', '/proposals/bulk', $owner, [ 'action' => 'approve', 'ids' => [ $plain, $publish, $tainted, 999999 ] ] )->get_data()['results'], 'outcome', 'id' );
		$this->assertSame( [ 'skipped', 'skipped', 'skipped', 'error' ], array_values( $results ), 'A scheduled post goes live by itself, so each is read first.' );
		$this->assertSame( RunStore::PROPOSAL_WAITING, $this->store->proposal( $publish )['status'] );

		$results = array_column( $this->call( 'POST', '/proposals/bulk', $owner, [ 'action' => 'reject', 'ids' => [ $publish, $tainted ] ] )->get_data()['results'], 'outcome' );
		$this->assertSame( [ 'rejected', 'rejected' ], $results );
		$this->assertSame( 400, $this->call( 'POST', '/proposals/bulk', $owner, [ 'action' => 'approve', 'ids' => range( 1, 11 ) ] )->get_status() );
	}

	/**
	 * A person who may not schedule leaves the proposal waiting, and an administrator can then decide it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_person_who_may_not_schedule_leaves_the_proposal_waiting(): void {
		$contributor = self::factory()->user->create( [ 'role' => 'contributor' ] );
		$admin       = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$id          = $this->propose( $contributor, 'plan_post', $this->post_args() );

		$this->assertSame( 403, $this->call( 'POST', "/proposals/{$id}/approve", $contributor )->get_status() );
		$waiting = $this->store->proposal( $id );
		$this->assertSame( RunStore::PROPOSAL_WAITING, $waiting['status'] );
		$this->assertSame( 0, $waiting['decided_by'] );
		$this->assertSame( '', $waiting['decided_at'] );

		$post = get_post( $this->call( 'POST', "/proposals/{$id}/approve", $admin )->get_data()['postId'] );
		$this->assertSame( $admin, (int) $post->post_author );
	}

	/**
	 * When the post cannot be saved after the claim, the change waits again and somebody can approve it later.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_post_that_cannot_be_saved_leaves_the_change_waiting(): void {
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$id    = $this->propose( $admin, 'plan_post', $this->post_args() );

		add_filter( 'wp_insert_post_empty_content', '__return_true' );
		$refused = $this->call( 'POST', "/proposals/{$id}/approve", $admin );
		remove_filter( 'wp_insert_post_empty_content', '__return_true' );

		$this->assertGreaterThanOrEqual( 400, $refused->get_status() );
		$released = $this->store->proposal( $id );
		$this->assertSame( RunStore::PROPOSAL_WAITING, $released['status'] );
		$this->assertSame( 0, $released['decided_by'] );
		$this->assertSame( '', $released['decided_at'] );
		$this->assertNotSame( '', $released['error_code'], 'The claim was taken and given back.' );

		$post = get_post( $this->call( 'POST', "/proposals/{$id}/approve", $admin )->get_data()['postId'] );
		$this->assertSame( 'future', $post->post_status );
	}

	/**
	 * The kill switch closes the routes and the menu entry.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_kill_switch_closes_the_routes_and_the_menu(): void {
		$owner = self::factory()->user->create( [ 'role' => 'editor' ] );
		$this->propose( $owner, 'plan_post', $this->post_args() );
		$this->assertTrue( Inbox::listed(), 'A stored run lists the entry.' );

		add_filter( 'plume_review_inbox_enabled', '__return_false' );
		$this->assertFalse( Inbox::listed() );
		$this->assertSame( 404, $this->call( 'GET', '/proposals', $owner )->get_status() );
	}

	/**
	 * Waiting proposals expire, decided ones and ended runs go, and a run with something to decide stays.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_retention_expires_prunes_and_keeps_what_is_open(): void {
		global $wpdb;
		$owner = self::factory()->user->create( [ 'role' => 'editor' ] );
		$old   = gmdate( 'Y-m-d H:i:s', time() - 100 * DAY_IN_SECONDS );
		$mid   = gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS );

		$lapsing = $this->propose( $owner, 'plan_post', $this->post_args() );
		$fresh   = $this->propose( $owner, 'plan_post', $this->post_args() );
		$decided = $this->propose( $owner, 'plan_post', $this->post_args() );
		$wpdb->update( Schema::table( 'proposals' ), [ 'created_at' => $mid ], [ 'id' => $lapsing ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->store->reject_proposal( $decided, $owner );
		$wpdb->update( Schema::table( 'proposals' ), [ 'decided_at' => $old ], [ 'id' => $decided ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( [ $lapsing, $fresh, $decided ] as $id ) {
			$wpdb->update( Schema::table( 'runs' ), [ 'finished_at' => $old ], [ 'id' => $this->store->proposal( $id )['run_id'] ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		RunRetention::run();

		$this->assertSame( RunStore::PROPOSAL_EXPIRED, $this->store->proposal( $lapsing )['status'], 'Overdue waiting proposals expire, and are kept for their own retention.' );
		$this->assertNotNull( $this->store->proposal( $fresh ), 'A run with a waiting proposal is kept however old.' );
		$this->assertNull( $this->store->proposal( $decided ), 'A decided proposal past retention goes.' );
	}

	/**
	 * A claim that never finished becomes failed, never waiting.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_interrupted_claim_fails_and_is_not_offered_again(): void {
		global $wpdb;
		$owner = self::factory()->user->create( [ 'role' => 'editor' ] );
		$id    = $this->propose( $owner, 'plan_post', $this->post_args() );
		$this->store->claim_proposal( $id, $owner );
		$wpdb->update( Schema::table( 'proposals' ), [ 'decided_at' => gmdate( 'Y-m-d H:i:s', time() - 3600 ) ], [ 'id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		RunRetention::settle();

		$stored = $this->store->proposal( $id );
		$this->assertSame( RunStore::PROPOSAL_FAILED, $stored['status'] );
		$this->assertSame( 'apply_interrupted', $stored['error_code'] );
	}

	/**
	 * Deleting a user removes their runs and proposals, and forgets that they decided anything.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_deleting_a_user_removes_their_runs_and_decisions(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$gone  = self::factory()->user->create( [ 'role' => 'editor' ] );
		$other = self::factory()->user->create( [ 'role' => 'editor' ] );
		$mine  = $this->propose( $gone, 'plan_post', $this->post_args() );
		$theirs = $this->propose( $other, 'plan_post', $this->post_args() );
		$this->store->claim_proposal( $theirs, $gone );
		$this->store->finish_proposal( $theirs, RunStore::PROPOSAL_APPLIED, '', [] );

		wp_delete_user( $gone );

		$this->assertNull( $this->store->proposal( $mine ) );
		$this->assertSame( 0, $this->store->proposal( $theirs )['decided_by'] );
	}

	/**
	 * The privacy tools find runs acting as a user and runs whose text names the address, and erase them.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_privacy_tools_export_and_erase_runs_for_an_email(): void {
		$person  = self::factory()->user->create( [ 'role' => 'editor', 'user_email' => 'person@example.test' ] );
		$admin   = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$mine    = $this->propose( $person, 'plan_post', $this->post_args() );
		$named   = $this->propose( $admin, 'plan_post', $this->post_args( [ 'content' => 'Reply to person@example.test soon' ] ) );
		$unrelated = $this->propose( $admin, 'plan_post', $this->post_args() );

		$exported = RunPrivacy::export( 'person@example.test', 1 );
		$this->assertCount( 2, $exported['data'] );
		$this->assertStringNotContainsString( 'Reply to', (string) wp_json_encode( $exported ) );
		$this->assertStringNotContainsString( 'A change', (string) wp_json_encode( array_slice( $exported['data'], 1 ) ), 'A run that only mentions the address shows no proposals.' );

		$erased = RunPrivacy::erase( 'person@example.test', 1 );
		$this->assertTrue( $erased['items_removed'] );
		$this->assertTrue( $erased['done'] );
		$this->assertNull( $this->store->proposal( $mine ) );
		$this->assertNull( $this->store->proposal( $named ) );
		$this->assertNotNull( $this->store->proposal( $unrelated ) );
		$this->assertTrue( RunPrivacy::erase( 'person@example.test', 1 )['done'] );
	}

	/**
	 * A proposal longer than the cap is not saved, so what is approved is what was shown.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_oversize_proposal_is_not_saved(): void {
		$owner = self::factory()->user->create( [ 'role' => 'editor' ] );
		$run   = $this->store->create( 'test-skill', $owner, 10, 'now', '' );

		$this->assertSame( 0, $this->store->add_proposal( $run, 'plan_post', [ 'content' => str_repeat( 'a', RunStore::MAX_PROPOSAL_CHARS + 1 ) ], 'Huge' ) );
		$this->assertSame( 0, $this->store->proposals_for_review( $owner, true, 1, 1 )['total'] );
	}

	/**
	 * A run cancelled after the pre-checks passed still stops the claim, because the claim joins the run's status.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_run_cancelled_just_before_the_claim_stops_it(): void {
		$owner = self::factory()->user->create( [ 'role' => 'editor' ] );
		$id    = $this->propose( $owner, 'plan_post', $this->post_args() );
		$this->store->update( (int) $this->store->proposal( $id )['run_id'], [ 'status' => RunStore::CANCELLED ] );

		$this->assertFalse( $this->store->claim_proposal( $id, $owner ) );
		$this->assertSame( RunStore::PROPOSAL_WAITING, $this->store->proposal( $id )['status'] );
	}

	/**
	 * A stopped run keeps what it had saved: a proposal made before it ended can still be claimed.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_proposal_saved_before_its_run_was_stopped_can_still_be_claimed(): void {
		global $wpdb;
		$owner  = self::factory()->user->create( [ 'role' => 'editor' ] );
		$before = $this->propose( $owner, 'plan_post', $this->post_args(), null, RunStore::CANCELLED );
		$after  = $this->propose( $owner, 'plan_post', $this->post_args(), null, RunStore::CANCELLED );
		$ended  = gmdate( 'Y-m-d H:i:s', time() - 600 );
		foreach ( [ $before, $after ] as $id ) {
			$wpdb->update( Schema::table( 'runs' ), [ 'finished_at' => $ended ], [ 'id' => $this->store->proposal( $id )['run_id'] ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$wpdb->update( Schema::table( 'proposals' ), [ 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 900 ) ], [ 'id' => $before ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$this->assertFalse( $this->store->claim_proposal( $after, $owner ) );
		$this->assertTrue( $this->store->claim_proposal( $before, $owner ) );
	}

	/**
	 * A change to an existing post stored by an earlier version cannot be applied, only rejected.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_stored_edit_cannot_be_applied_and_can_be_rejected(): void {
		$owner = self::factory()->user->create( [ 'role' => 'editor' ] );
		$post  = self::factory()->post->create( [ 'post_author' => $owner, 'post_content' => 'Old body', 'post_status' => 'draft' ] );
		$id    = $this->propose( $owner, 'submit_post_content', [ 'post_id' => $post, 'content' => 'New body' ], [ 'post_id' => $post, 'base_hash' => 'x' ] );

		$this->assertFalse( $this->call( 'GET', "/proposals/{$id}", $owner )->get_data()['item']['canApply'] );
		$this->assertSame( 422, $this->call( 'POST', "/proposals/{$id}/approve", $owner )->get_status() );
		$this->assertSame( 'Old body', get_post( $post )->post_content );
		$this->assertSame( 200, $this->call( 'POST', "/proposals/{$id}/reject", $owner )->get_status() );
	}

	/**
	 * The daily job is scheduled once the engine has stored a run, and only once.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_housekeeping_job_is_scheduled_once_the_engine_is_in_use(): void {
		as_unschedule_all_actions( RunRetention::HOOK );
		delete_option( RunStore::USED_OPTION );
		RunRetention::maybe_schedule();
		$this->assertFalse( as_has_scheduled_action( RunRetention::HOOK ), 'Nothing stored yet.' );

		$this->store->create( 'test-skill', 1, 10, 'now', '' );
		RunRetention::maybe_schedule();
		RunRetention::maybe_schedule();

		$this->assertCount( 1, as_get_scheduled_actions( [ 'hook' => RunRetention::HOOK, 'status' => \ActionScheduler_Store::STATUS_PENDING ], 'ids' ) );
		as_unschedule_all_actions( RunRetention::HOOK );
	}

	/**
	 * A run that is still waiting to start is cancelled and removed with the user it acts as.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_deleting_a_user_removes_a_run_that_has_not_finished(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$gone = self::factory()->user->create( [ 'role' => 'editor' ] );
		$id   = $this->propose( $gone, 'plan_post', $this->post_args(), null, RunStore::QUEUED );

		wp_delete_user( $gone );

		$this->assertNull( $this->store->proposal( $id ) );
		$this->assertSame( [], $this->store->live_run_ids_for_user( $gone ) );
	}

	/**
	 * A local time on the site's clock this many days ahead, as a dated proposal stores it.
	 *
	 * @since NEXT_VERSION
	 * @param int $days Days from now.
	 * @return string `YYYY-MM-DDTHH:mm`.
	 */
	private function days_ahead( int $days ): string {
		return ( new \DateTimeImmutable( 'now', wp_timezone() ) )->modify( sprintf( '%+d days', $days ) )->format( 'Y-m-d\TH:i' );
	}

	/**
	 * A dated proposal lists its date, shows it in the preview, and approving schedules the post for that time.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_dated_proposal_is_listed_with_its_date_and_approving_schedules_the_post(): void {
		$owner = self::factory()->user->create( [ 'role' => 'editor' ] );
		$date  = $this->days_ahead( 3 );
		$id    = $this->propose( $owner, 'plan_post', $this->post_args( [ 'status' => 'draft' ] ), [ 'scheduled_for' => $date ] );

		$item = $this->call( 'GET', '/proposals', $owner )->get_data()['items'][0];
		$this->assertSame( $date, $item['scheduledFor'] );
		$this->assertSame( 'Proposed post', $item['title'] );
		$this->assertFalse( $item['datePassed'] );
		$this->assertTrue( $item['needsSingleReview'], 'A scheduled post goes live by itself, so it is read first.' );
		$this->assertSame( $date, $this->call( 'GET', "/proposals/{$id}", $owner )->get_data()['item']['preview']['scheduledFor'] );

		$post = get_post( $this->call( 'POST', "/proposals/{$id}/approve", $owner )->get_data()['postId'] );
		$this->assertSame( 'future', $post->post_status );
		$this->assertSame( str_replace( 'T', ' ', $date ) . ':00', $post->post_date );
	}

	/**
	 * A proposal that has no date lists none, whatever its arguments say.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_proposal_without_a_stored_date_has_none_even_if_the_arguments_name_one(): void {
		$owner = self::factory()->user->create( [ 'role' => 'editor' ] );
		$id = $this->propose( $owner, 'plan_post', $this->post_args( [ 'post_date' => $this->days_ahead( 3 ) ] ), [] );

		$item = $this->call( 'GET', '/proposals', $owner )->get_data()['items'][0];
		$this->assertSame( '', $item['scheduledFor'] );
		$this->assertSame( 422, $this->call( 'POST', "/proposals/{$id}/approve", $owner )->get_status(), 'It cannot be applied without a date.' );
	}

	/**
	 * A date that has passed is refused before the proposal is taken, so it stays waiting and can be moved.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_date_that_has_passed_is_refused_before_the_claim_and_can_be_moved(): void {
		$owner = self::factory()->user->create( [ 'role' => 'editor' ] );
		$id    = $this->propose( $owner, 'plan_post', $this->post_args(), [ 'scheduled_for' => $this->days_ahead( -2 ) ] );

		$this->assertTrue( $this->call( 'GET', '/proposals', $owner )->get_data()['items'][0]['datePassed'] );
		$refused = $this->call( 'POST', "/proposals/{$id}/approve", $owner );
		$this->assertSame( 409, $refused->get_status() );
		$this->assertSame( 'proposal_date_passed', $refused->get_data()['code'] );
		$waiting = $this->store->proposal( $id );
		$this->assertSame( RunStore::PROPOSAL_WAITING, $waiting['status'] );
		$this->assertSame( 0, $waiting['decided_by'], 'Nobody took it.' );

		$new   = $this->days_ahead( 5 );
		$moved = $this->call( 'POST', "/proposals/{$id}/reschedule", $owner, [ 'scheduledFor' => $new ] );
		$this->assertSame( 200, $moved->get_status() );
		$this->assertSame( $new, $moved->get_data()['item']['scheduledFor'] );
		$this->assertFalse( $moved->get_data()['item']['datePassed'] );
		$this->assertSame( 200, $this->call( 'POST', "/proposals/{$id}/approve", $owner )->get_status() );
	}

	/**
	 * Moving a date keeps the rest of what the server knew, and refuses what it should.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_moving_a_date_keeps_the_context_and_refuses_what_it_should(): void {
		$owner       = self::factory()->user->create( [ 'role' => 'editor' ] );
		$other       = self::factory()->user->create( [ 'role' => 'editor' ] );
		$contributor = self::factory()->user->create( [ 'role' => 'contributor' ] );
		$id          = $this->propose( $owner, 'plan_post', $this->post_args(), [ 'scheduled_for' => $this->days_ahead( 2 ), 'note' => 'kept' ] );
		$undated     = $this->propose( $owner, 'plan_post', $this->post_args(), [] );
		$new         = $this->days_ahead( 6 );

		$this->assertSame( 404, $this->call( 'POST', "/proposals/{$id}/reschedule", $other, [ 'scheduledFor' => $new ] )->get_status(), 'Not theirs.' );
		$this->assertSame( 422, $this->call( 'POST', "/proposals/{$undated}/reschedule", $owner, [ 'scheduledFor' => $new ] )->get_status(), 'It has no date to move.' );
		$this->assertSame( 422, $this->call( 'POST', "/proposals/{$id}/reschedule", $owner, [ 'scheduledFor' => $this->days_ahead( 0 ) ] )->get_status(), 'Too close.' );
		$this->assertSame( 422, $this->call( 'POST', "/proposals/{$id}/reschedule", $owner, [ 'scheduledFor' => 'soon' ] )->get_status() );

		$this->assertSame( 200, $this->call( 'POST', "/proposals/{$id}/reschedule", $owner, [ 'scheduledFor' => $new ] )->get_status() );
		$this->assertSame( [ 'scheduled_for' => $new, 'note' => 'kept' ], $this->store->proposal( $id )['context'] );

		$mine = $this->propose( $contributor, 'plan_post', $this->post_args(), [ 'scheduled_for' => $this->days_ahead( 2 ) ] );
		$this->assertSame( 403, $this->call( 'POST', "/proposals/{$mine}/reschedule", $contributor, [ 'scheduledFor' => $new ] )->get_status(), 'A contributor cannot schedule.' );

		$this->call( 'POST', "/proposals/{$id}/reject", $owner );
		$this->assertSame( 409, $this->call( 'POST', "/proposals/{$id}/reschedule", $owner, [ 'scheduledFor' => $this->days_ahead( 7 ) ] )->get_status(), 'Already decided.' );
	}

	/**
	 * A move cannot reach a proposal whose run was cancelled, and the kill switch closes the route.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_cancelled_run_and_the_kill_switch_stop_a_move(): void {
		$owner = self::factory()->user->create( [ 'role' => 'editor' ] );
		$id    = $this->propose( $owner, 'plan_post', $this->post_args(), [ 'scheduled_for' => $this->days_ahead( 2 ) ], RunStore::CANCELLED );

		$this->assertSame( 409, $this->call( 'POST', "/proposals/{$id}/reschedule", $owner, [ 'scheduledFor' => $this->days_ahead( 6 ) ] )->get_status() );

		add_filter( 'plume_review_inbox_enabled', '__return_false' );
		$this->assertSame( 404, $this->call( 'POST', "/proposals/{$id}/reschedule", $owner, [ 'scheduledFor' => $this->days_ahead( 6 ) ] )->get_status() );
	}

	/**
	 * Publishing switched off refuses a scheduled proposal, as it refuses a publish one.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_publishing_switched_off_refuses_a_dated_proposal(): void {
		$owner = self::factory()->user->create( [ 'role' => 'editor' ] );
		$id    = $this->propose( $owner, 'plan_post', $this->post_args(), [ 'scheduled_for' => $this->days_ahead( 3 ) ] );
		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_NEVER );

		$this->assertSame( 403, $this->call( 'POST', "/proposals/{$id}/approve", $owner )->get_status() );
		$this->assertSame( RunStore::PROPOSAL_WAITING, $this->store->proposal( $id )['status'] );
	}

	/**
	 * A date moved after the person opened the change is not approved unseen, over REST or in a race with a move.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_date_changed_since_it_was_shown_is_not_approved(): void {
		$owner = self::factory()->user->create( [ 'role' => 'editor' ] );
		$shown = $this->days_ahead( 3 );
		$moved = $this->days_ahead( 8 );
		$id    = $this->propose( $owner, 'plan_post', $this->post_args(), [ 'scheduled_for' => $moved ] );

		$stale = $this->call( 'POST', "/proposals/{$id}/approve", $owner, [ 'scheduledFor' => $shown ] );
		$this->assertSame( 409, $stale->get_status() );
		$this->assertSame( RunStore::PROPOSAL_WAITING, $this->store->proposal( $id )['status'], 'Nothing was taken.' );

		$post = get_post( $this->call( 'POST', "/proposals/{$id}/approve", $owner, [ 'scheduledFor' => $moved ] )->get_data()['postId'] );
		$this->assertSame( str_replace( 'T', ' ', $moved ) . ':00', $post->post_date );
	}

	/**
	 * A move that lands between the check and the claim is applied, not lost, or refused when the person saw the old date.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_move_between_the_check_and_the_claim_is_not_lost(): void {
		$owner = self::factory()->user->create( [ 'role' => 'editor' ] );
		$old   = $this->days_ahead( 3 );
		$new   = $this->days_ahead( 9 );
		$store = new class() extends RunStore {
			/**
			 * The date a rival moves the post to just before the claim.
			 *
			 * @var string
			 */
			public string $moves_to = '';

			/**
			 * Move the date, then claim, as a second tab would between the two.
			 *
			 * @param int $id          Proposal id.
			 * @param int $approver_id Approver.
			 * @return bool
			 */
			public function claim_proposal( int $id, int $approver_id ): bool {
				$this->set_proposal_context( $id, [ 'scheduled_for' => $this->moves_to ] );
				return parent::claim_proposal( $id, $approver_id );
			}
		};
		$store->moves_to = $new;

		$id      = $this->propose( $owner, 'plan_post', $this->post_args(), [ 'scheduled_for' => $old ] );
		$applied = ( new ProposalApplier( $store ) )->apply( $id, $owner );
		$this->assertSame( str_replace( 'T', ' ', $new ) . ':00', get_post( $applied['post_id'] )->post_date, 'The plan is built from what is stored after the claim.' );

		$id    = $this->propose( $owner, 'plan_post', $this->post_args(), [ 'scheduled_for' => $old ] );
		$seen  = ( new ProposalApplier( $store ) )->apply( $id, $owner, $old );
		$this->assertSame( ProposalApplier::CODE_STALE, $seen['code'], 'The person saw the old date.' );
		$this->assertSame( RunStore::PROPOSAL_WAITING, $this->store->proposal( $id )['status'], 'It went back to be decided again.' );
	}

	/**
	 * A date cannot be moved past the day the proposal expires, and a post type the person cannot schedule is left off their list.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_move_cannot_pass_the_expiry_and_pages_are_left_to_those_who_may_publish_them(): void {
		$owner = self::factory()->user->create( [ 'role' => 'editor' ] );
		$id    = $this->propose( $owner, 'plan_post', $this->post_args(), [ 'scheduled_for' => $this->days_ahead( 3 ) ] );

		$this->assertSame( 422, $this->call( 'POST', "/proposals/{$id}/reschedule", $owner, [ 'scheduledFor' => $this->days_ahead( 60 ) ] )->get_status() );
		$this->assertSame( 200, $this->call( 'POST', "/proposals/{$id}/reschedule", $owner, [ 'scheduledFor' => $this->days_ahead( 20 ) ] )->get_status() );

		$author = self::factory()->user->create( [ 'role' => 'author' ] );
		$this->propose( $author, 'plan_post', $this->post_args( [ 'post_type' => 'page' ] ), [ 'scheduled_for' => $this->days_ahead( 3 ) ] );
		$items  = $this->call( 'GET', '/proposals', $author )->get_data()['items'];
		$this->assertFalse( $items[0]['canSchedule'], 'An author may not publish pages.' );
	}
}
