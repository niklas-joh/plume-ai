<?php
/**
 * Integration tests for stopping a run from Activity.
 *
 * They run on a real WordPress with Action Scheduler, so the route, the capability checks, the database and the
 * queue behave as on a site.
 *
 * @package Plume\Tests\Integration\Runs
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Runs;

use Plume\DB\Schema;
use Plume\Runs\RunEngine;
use Plume\Runs\RunStore;
use Plume\Runs\StepResult;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Tests ActivityRestController::stop() with Inbox::can_see_run() and RunEngine::cancel().
 *
 * @since NEXT_VERSION
 */
class ActivityStopTest extends IntegrationTestCase {

	/**
	 * Store under test.
	 *
	 * @var RunStore
	 */
	private RunStore $store;

	/**
	 * Engine under test.
	 *
	 * @var RunEngine
	 */
	private RunEngine $engine;

	/**
	 * Handlers the filter hands the engine, by skill slug.
	 *
	 * @var array<string,\Plume\Runs\StepHandler>
	 */
	private array $handlers = [];

	/**
	 * Make sure the tables exist, start from none of their rows and register a skill.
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
		$this->store    = new RunStore();
		$this->engine   = new RunEngine( $this->store );
		$this->handlers = [ 'later' => new ScriptedHandler( static fn(): StepResult => StepResult::done( 'x' ) ) ];
		add_filter( 'plume_background_run_handlers', fn(): array => $this->handlers );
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
		remove_all_filters( 'plume_background_run_handlers' );
		as_unschedule_all_actions( RunEngine::STEP_HOOK );
		parent::tear_down();
	}

	/**
	 * Call the stop route as a user.
	 *
	 * @since NEXT_VERSION
	 * @param int $run_id Run id.
	 * @param int $user   User id.
	 * @return \WP_REST_Response
	 */
	private function stop( int $run_id, int $user ): \WP_REST_Response {
		wp_set_current_user( $user );
		return rest_do_request( new \WP_REST_Request( 'POST', "/plume/v1/activity/runs/{$run_id}/stop" ) );
	}

	/**
	 * Start a run that waits an hour, so a step is queued for it.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id User the run acts as.
	 * @return int The run id.
	 */
	private function start_later( int $user_id ): int {
		$run_id = $this->engine->start( 'later', $user_id, 10, 'at', '', 3600 );
		$this->assertIsInt( $run_id );
		return $run_id;
	}

	/**
	 * The owner stops a queued run: it is cancelled and its step leaves the queue.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_owner_stops_a_queued_run_and_its_step_is_unscheduled(): void {
		$run_id = $this->start_later( self::$editor_user_id );
		$this->assertIsInt( as_next_scheduled_action( RunEngine::STEP_HOOK, [ $run_id ], RunEngine::GROUP ) );

		$response = $this->stop( $run_id, self::$editor_user_id );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			[
				'stopped' => true,
				'id'      => $run_id,
			],
			$response->get_data()
		);
		$this->assertSame( RunStore::CANCELLED, $this->store->get( $run_id )['status'] );
		$this->assertFalse( as_next_scheduled_action( RunEngine::STEP_HOOK, [ $run_id ], RunEngine::GROUP ) );
	}

	/**
	 * A site manager stops another person's run.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_manager_stops_another_persons_run(): void {
		$admin  = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$run_id = $this->start_later( self::$editor_user_id );

		$this->assertSame( 200, $this->stop( $run_id, $admin )->get_status() );
		$this->assertSame( RunStore::CANCELLED, $this->store->get( $run_id )['status'] );
	}

	/**
	 * Another editor gets the same 404 for a run that is not theirs as for one that does not exist, and nothing changes.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_foreign_run_and_a_missing_run_answer_the_same_404(): void {
		$other   = self::factory()->user->create( [ 'role' => 'editor' ] );
		$run_id  = $this->start_later( self::$editor_user_id );
		$foreign = $this->stop( $run_id, $other );
		$missing = $this->stop( 999999, $other );

		$this->assertSame( [ 404, 404 ], [ $foreign->get_status(), $missing->get_status() ] );
		$this->assertSame( $missing->get_data(), $foreign->get_data() );
		$this->assertSame( 'plume_run_not_found', $foreign->get_data()['code'] );
		$this->assertSame( RunStore::QUEUED, $this->store->get( $run_id )['status'] );
	}

	/**
	 * Someone without edit_posts is refused, including an owner who has since lost it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_person_without_edit_posts_is_refused_even_as_the_owner(): void {
		$run_id = $this->start_later( self::$editor_user_id );
		$this->assertContains( $this->stop( $run_id, self::$subscriber_user_id )->get_status(), [ 401, 403 ] );

		$demoted = self::factory()->user->create( [ 'role' => 'editor' ] );
		$own_run = $this->start_later( $demoted );
		( new \WP_User( $demoted ) )->set_role( 'subscriber' );

		$this->assertContains( $this->stop( $own_run, $demoted )->get_status(), [ 401, 403 ] );
		$this->assertSame( RunStore::QUEUED, $this->store->get( $own_run )['status'] );
	}

	/**
	 * A run whose skill's plugin has been deactivated can still be stopped: stopping needs no handler.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_run_whose_skill_is_no_longer_registered_can_still_be_stopped(): void {
		$run_id         = $this->start_later( self::$editor_user_id );
		$this->handlers = [];

		$this->assertSame( 200, $this->stop( $run_id, self::$editor_user_id )->get_status() );
		$this->assertSame( RunStore::CANCELLED, $this->store->get( $run_id )['status'] );
	}

	/**
	 * A running run can be stopped.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_running_run_can_be_stopped(): void {
		$run_id = $this->store->create( 'later', self::$editor_user_id, 10, 'now', '' );
		$this->store->update( $run_id, [ 'status' => RunStore::RUNNING ] );

		$this->assertSame( 200, $this->stop( $run_id, self::$editor_user_id )->get_status() );
		$this->assertSame( RunStore::CANCELLED, $this->store->get( $run_id )['status'] );
	}

	/**
	 * A run that has ended answers 409 and is left as it was. A paused run is the one cancel() would
	 * otherwise change to cancelled.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_ended_run_answers_409_and_a_paused_run_stays_paused(): void {
		foreach ( [ 'done', 'failed', 'cancelled', 'stopped', 'paused' ] as $status ) {
			$run_id = $this->store->create( 'later', self::$editor_user_id, 10, 'now', '' );
			$this->store->update( $run_id, [ 'status' => $status ] );

			$response = $this->stop( $run_id, self::$editor_user_id );

			$this->assertSame( [ 409, 'plume_run_ended' ], [ $response->get_status(), $response->get_data()['code'] ], $status );
			$this->assertSame( $status, $this->store->get( $run_id )['status'], $status );
		}
	}

	/**
	 * Stopping twice: the second call finds the run ended.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_stopping_twice_answers_409_the_second_time(): void {
		$run_id = $this->start_later( self::$editor_user_id );

		$this->assertSame( 200, $this->stop( $run_id, self::$editor_user_id )->get_status() );
		$this->assertSame( 409, $this->stop( $run_id, self::$editor_user_id )->get_status() );
	}

	/**
	 * The kill switch answers 404 on the stop route too.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_kill_switch_answers_404(): void {
		$run_id = $this->start_later( self::$editor_user_id );
		add_filter( 'plume_review_inbox_enabled', '__return_false' );

		$response = $this->stop( $run_id, self::$editor_user_id );

		$this->assertSame( [ 404, 'plume_inbox_off' ], [ $response->get_status(), $response->get_data()['code'] ] );
		$this->assertSame( RunStore::QUEUED, $this->store->get( $run_id )['status'] );
	}
}
