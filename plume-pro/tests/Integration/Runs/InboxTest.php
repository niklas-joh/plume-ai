<?php
/**
 * Integration tests for stored runs: the Activity switch, retention, user deletion and the privacy tools.
 *
 * They run on a real WordPress, so capabilities, Action Scheduler and the database behave as on a site.
 * Runs are written straight to the store, because how a run is made is covered in RunEngineTest.
 *
 * @package Plume\Pro\Tests\Integration\Runs
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\Runs;

use Plume\Pro\Runs\Schema;
use Plume\Pro\Runs\Inbox;
use Plume\Pro\Runs\RunPrivacy;
use Plume\Pro\Runs\RunRetention;
use Plume\Pro\Runs\RunStore;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Tests Inbox, the activity routes, RunRetention and RunPrivacy together.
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
		$this->store = new RunStore();
	}

	/**
	 * Restore what these tests change. Options written through the REST layer leak between tests.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function tear_down(): void {
		delete_option( RunStore::USED_OPTION );
		remove_all_filters( 'plume_review_inbox_enabled' );
		remove_all_filters( 'plume_background_run_retention_days' );
		parent::tear_down();
	}

	/**
	 * Store a run for a user.
	 *
	 * @since NEXT_VERSION
	 * @param int                 $user_id User the run acts as.
	 * @param array<string,mixed> $columns Values written after the run is created.
	 * @return int The run id.
	 */
	private function stored( int $user_id, array $columns = [] ): int {
		$run = $this->store->create( 'test-skill', $user_id, 10, 'now', '' );
		$this->store->update( $run, $columns + [ 'status' => RunStore::DONE ] );
		return $run;
	}

	/**
	 * The kill switch closes the routes and the menu entry.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_kill_switch_closes_the_routes_and_the_menu(): void {
		$owner = self::factory()->user->create( [ 'role' => 'editor' ] );
		$this->stored( $owner );
		$this->assertTrue( Inbox::listed(), 'A stored run lists the entry.' );

		add_filter( 'plume_review_inbox_enabled', '__return_false' );
		$this->assertFalse( Inbox::listed() );
		wp_set_current_user( $owner );
		$request = new \WP_REST_Request( 'GET', '/plume-pro/v1/activity/runs' );
		$request->set_param( 'view', 'history' );
		$this->assertSame( 404, rest_do_request( $request )->get_status() );
	}

	/**
	 * Ended runs past retention go, and the others stay.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_retention_prunes_only_old_ended_runs(): void {
		$owner = self::factory()->user->create( [ 'role' => 'editor' ] );
		$old   = gmdate( 'Y-m-d H:i:s', time() - 100 * DAY_IN_SECONDS );
		$gone  = $this->stored( $owner, [ 'finished_at' => $old ] );
		$kept  = $this->stored( $owner, [ 'finished_at' => gmdate( 'Y-m-d H:i:s' ) ] );

		RunRetention::run();

		$this->assertNull( $this->store->get( $gone ) );
		$this->assertNotNull( $this->store->get( $kept ) );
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
	 * Deleting a user removes their runs, finished or still waiting to start, and nobody else's.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_deleting_a_user_removes_their_runs(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$gone     = self::factory()->user->create( [ 'role' => 'editor' ] );
		$other    = self::factory()->user->create( [ 'role' => 'editor' ] );
		$finished = $this->stored( $gone );
		$waiting  = $this->stored( $gone, [ 'status' => RunStore::QUEUED ] );
		$theirs   = $this->stored( $other );

		wp_delete_user( $gone );

		$this->assertNull( $this->store->get( $finished ) );
		$this->assertNull( $this->store->get( $waiting ) );
		$this->assertSame( [], $this->store->live_run_ids_for_user( $gone ) );
		$this->assertNotNull( $this->store->get( $theirs ) );
	}

	/**
	 * The privacy tools find runs acting as a user and runs whose text names the address, and erase them.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_privacy_tools_export_and_erase_runs_for_an_email(): void {
		$person    = self::factory()->user->create( [ 'role' => 'editor', 'user_email' => 'person@example.test' ] );
		$admin     = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$mine      = $this->stored( $person, [ 'summary' => 'My own result' ] );
		$named     = $this->stored( $admin, [ 'summary' => 'Reply to person@example.test soon' ] );
		$unrelated = $this->stored( $admin );

		$exported = RunPrivacy::export( 'person@example.test', 1 );
		$this->assertCount( 2, $exported['data'] );
		$this->assertStringContainsString( 'My own result', (string) wp_json_encode( $exported ) );
		$this->assertStringNotContainsString( 'Reply to', (string) wp_json_encode( $exported ), 'A run that only mentions the address shows no result.' );

		$erased = RunPrivacy::erase( 'person@example.test', 1 );
		$this->assertTrue( $erased['items_removed'] );
		$this->assertTrue( $erased['done'] );
		$this->assertNull( $this->store->get( $mine ) );
		$this->assertNull( $this->store->get( $named ) );
		$this->assertNotNull( $this->store->get( $unrelated ) );
		$this->assertTrue( RunPrivacy::erase( 'person@example.test', 1 )['done'] );
	}
}
