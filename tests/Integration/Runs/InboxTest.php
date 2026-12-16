<?php
/**
 * Integration tests for the review inbox: who sees what, applying as the approver, retention and privacy.
 *
 * They run on a real WordPress, so capabilities, the tool gate, PostWriter and the database behave as on a site.
 * Runs and proposals are written straight to the store, because how a run makes a proposal is covered in RunEngineTest.
 *
 * @package Plume\Tests\Integration\Runs
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Runs;

use Plume\DB\Schema;
use Plume\Runs\Inbox;
use Plume\Runs\RunPrivacy;
use Plume\Runs\RunRetention;
use Plume\Runs\RunStore;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\ToolExecutor;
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
		Schema::create_tables();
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
	 * @param array<string,mixed> $context Stored context.
	 * @param string              $status  Run status.
	 * @return int The proposal id.
	 */
	private function propose( int $user_id, string $tool, array $args, array $context = [], string $status = RunStore::DONE ): int {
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
	 * @param string              $path   Path after /plume/v1/inbox.
	 * @param int                 $user   User id.
	 * @param array<string,mixed> $params Request parameters.
	 * @return \WP_REST_Response
	 */
	private function call( string $method, string $path, int $user, array $params = [] ): \WP_REST_Response {
		wp_set_current_user( $user );
		$request = new \WP_REST_Request( $method, '/plume/v1/inbox' . $path );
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
		$this->assertSame( 'draft', $post->post_status );
		$this->assertSame( $owner, (int) $post->post_author );

		$stored = $this->store->proposal( $id );
		$this->assertSame( RunStore::PROPOSAL_APPLIED, $stored['status'] );
		$this->assertSame( $owner, $stored['decided_by'] );
		$this->assertSame( $post->ID, $stored['result']['post_id'] );

		$this->assertSame( 409, $this->call( 'POST', "/proposals/{$id}/approve", $owner )->get_status() );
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
		$this->assertSame( 'draft', $post->post_status );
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
			$id = $this->propose( $owner, 'plan_post', $this->post_args(), [], $status );
			$this->assertSame( 409, $this->call( 'POST', "/proposals/{$id}/approve", $owner )->get_status(), $status );
			$this->assertFalse( $this->call( 'GET', "/proposals/{$id}", $owner )->get_data()['item']['canApply'] );
			$this->assertSame( 200, $this->call( 'POST', "/proposals/{$id}/reject", $owner )->get_status(), 'It can still be rejected.' );
		}

		$id = $this->propose( $owner, 'plan_post', $this->post_args() );
		$this->assertTrue( $this->store->claim_proposal( $id, $owner ) );
		$this->assertFalse( $this->store->claim_proposal( $id, $owner ) );
	}

	/**
	 * An edit is refused when the post changed since the run read it, and one with no version is not applicable.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_edit_needs_the_version_the_run_read(): void {
		$owner  = self::factory()->user->create( [ 'role' => 'editor' ] );
		$post   = self::factory()->post->create( [ 'post_author' => $owner, 'post_content' => 'Old body', 'post_status' => 'draft' ] );
		$hash   = ToolExecutor::post_version( get_post( $post ) );
		$stale  = $this->propose( $owner, 'submit_post_content', [ 'post_id' => $post, 'content' => 'New body' ], [ 'post_id' => $post, 'base_hash' => $hash ] );
		$nohash = $this->propose( $owner, 'submit_post_content', [ 'post_id' => $post, 'content' => 'New body', 'base_hash' => 'evil' ], [ 'post_id' => $post ] );

		$this->assertFalse( $this->call( 'GET', "/proposals/{$nohash}", $owner )->get_data()['item']['canApply'], 'A proposal with no stored version is not applied.' );
		$this->assertSame( 422, $this->call( 'POST', "/proposals/{$nohash}/approve", $owner )->get_status() );

		wp_update_post( [ 'ID' => $post, 'post_content' => 'Edited meanwhile' ] );
		$this->assertSame( 409, $this->call( 'POST', "/proposals/{$stale}/approve", $owner )->get_status() );
		$this->assertStringContainsString( 'Edited meanwhile', get_post( $post )->post_content );
	}

	/**
	 * The current text of a post is shown only to a person who may edit it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_current_post_text_is_hidden_from_someone_who_cannot_edit_it(): void {
		$contributor = self::factory()->user->create( [ 'role' => 'contributor' ] );
		$post        = self::factory()->post->create( [ 'post_content' => 'Private text', 'post_status' => 'publish' ] );
		$id          = $this->propose( $contributor, 'submit_post_content', [ 'post_id' => $post, 'content' => 'Proposed' ], [ 'post_id' => $post, 'base_hash' => 'x' ] );

		$data = $this->call( 'GET', "/proposals/{$id}", $contributor )->get_data();
		$this->assertFalse( $data['item']['preview']['visible'] );
		$this->assertStringNotContainsString( 'Private text', (string) wp_json_encode( $data ) );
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
		$this->assertSame( [ 'applied', 'skipped', 'skipped', 'error' ], array_values( $results ) );
		$this->assertSame( RunStore::PROPOSAL_WAITING, $this->store->proposal( $publish )['status'] );

		$results = array_column( $this->call( 'POST', '/proposals/bulk', $owner, [ 'action' => 'reject', 'ids' => [ $publish, $tainted ] ] )->get_data()['results'], 'outcome' );
		$this->assertSame( [ 'rejected', 'rejected' ], $results );
		$this->assertSame( 400, $this->call( 'POST', '/proposals/bulk', $owner, [ 'action' => 'approve', 'ids' => range( 1, 11 ) ] )->get_status() );
	}

	/**
	 * The site's own switch for publishing is honoured when a proposal is approved.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_publishing_switched_off_refuses_a_publish_proposal(): void {
		$owner = self::factory()->user->create( [ 'role' => 'editor' ] );
		$id    = $this->propose( $owner, 'plan_post', $this->post_args( [ 'status' => 'publish' ] ) );
		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_NEVER );

		$this->assertSame( 403, $this->call( 'POST', "/proposals/{$id}/approve", $owner )->get_status() );
		$this->assertSame( RunStore::PROPOSAL_WAITING, $this->store->proposal( $id )['status'] );
	}

	/**
	 * A refusal from the writer gives the proposal back, and an administrator can then decide it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_refusal_from_the_writer_releases_the_proposal(): void {
		$contributor = self::factory()->user->create( [ 'role' => 'contributor' ] );
		$admin       = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$id          = $this->propose( $contributor, 'plan_post', $this->post_args( [ 'status' => 'publish' ] ) );

		$this->assertGreaterThanOrEqual( 400, $this->call( 'POST', "/proposals/{$id}/approve", $contributor )->get_status() );
		$released = $this->store->proposal( $id );
		$this->assertSame( RunStore::PROPOSAL_WAITING, $released['status'] );
		$this->assertSame( 0, $released['decided_by'] );
		$this->assertSame( '', $released['decided_at'] );

		$post = get_post( $this->call( 'POST', "/proposals/{$id}/approve", $admin )->get_data()['postId'] );
		$this->assertSame( $admin, (int) $post->post_author );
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
		$this->assertSame( [], $this->store->proposals( $run ) );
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
	 * The daily job is scheduled once the engine has stored a run, and again after a reactivation cleared it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_housekeeping_job_is_scheduled_once_the_engine_is_in_use(): void {
		wp_clear_scheduled_hook( RunRetention::CRON_HOOK );
		delete_option( RunStore::USED_OPTION );
		RunRetention::maybe_schedule();
		$this->assertFalse( wp_next_scheduled( RunRetention::CRON_HOOK ), 'Nothing stored yet.' );

		$this->store->create( 'test-skill', 1, 10, 'now', '' );
		RunRetention::maybe_schedule();
		$first = wp_next_scheduled( RunRetention::CRON_HOOK );
		$this->assertNotFalse( $first );

		RunRetention::maybe_schedule();
		$this->assertSame( $first, wp_next_scheduled( RunRetention::CRON_HOOK ), 'It is not scheduled twice.' );
		wp_clear_scheduled_hook( RunRetention::CRON_HOOK );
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
		$id   = $this->propose( $gone, 'plan_post', $this->post_args(), [], RunStore::QUEUED );

		wp_delete_user( $gone );

		$this->assertNull( $this->store->proposal( $id ) );
		$this->assertSame( [], $this->store->live_run_ids_for_user( $gone ) );
	}
}
