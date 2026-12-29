<?php
/**
 * Integration tests for background runs: the engine, the store and the safety rules.
 *
 * They run on a real WordPress with Action Scheduler, so the tool gate, capabilities and
 * the database behave as they do on a site. Steps are run by calling run_step() directly,
 * which is what Action Scheduler does; that a step is queued is checked separately.
 *
 * @package Plume\Pro\Tests\Integration\Runs
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\Runs;

use Plume\Pro\Runs\PlannedPosts;
use Plume\Pro\Runs\Schema;
use Plume\Pro\Runs\RunContext;
use Plume\Pro\Runs\RunEngine;
use Plume\Pro\Core\Plugin;
use Plume\Pro\Runs\RunRetention;
use Plume\Pro\Runs\RunStore;
use Plume\Pro\Runs\Setup;
use Plume\Pro\Runs\StepHandler;
use Plume\Pro\Runs\StepResult;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\ToolPermissions;

/**
 * Tests RunEngine, RunStore and RunContext together.
 *
 * @since NEXT_VERSION
 */
class RunEngineTest extends IntegrationTestCase {

	/**
	 * Engine under test.
	 *
	 * @var RunEngine
	 */
	private RunEngine $engine;

	/**
	 * Store under test.
	 *
	 * @var RunStore
	 */
	private RunStore $store;

	/**
	 * Build the engine, make sure the tables exist and forget any registered handlers.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		$this->store    = new RunStore();
		$this->engine   = new RunEngine( $this->store );
		RunEngine::reset_handlers();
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
		RunEngine::reset_handlers();
		remove_all_filters( 'plume_background_runs_enabled' );
		remove_all_filters( 'plume_background_run_max_steps' );
		remove_all_filters( 'pre_as_enqueue_async_action' );
		parent::tear_down();
	}

	/**
	 * Register a skill whose step is the closure.
	 *
	 * @since NEXT_VERSION
	 * @param string   $skill Skill slug.
	 * @param \Closure $step  Receives the RunContext, returns a StepResult.
	 * @return void
	 */
	private function skill( string $skill, \Closure $step ): void {
		RunEngine::add_handler( $skill, new ScriptedHandler( $step ) );
	}

	/**
	 * Start a run and take every step it queues.
	 *
	 * @since NEXT_VERSION
	 * @param string $skill   Skill slug.
	 * @param int    $user_id User the run acts as.
	 * @param int    $budget  Credits allowed.
	 * @return array<string,mixed> The run after its last step.
	 */
	private function run_to_the_end( string $skill, int $user_id, int $budget ): array {
		$run_id = $this->engine->start( $skill, $user_id, $budget );
		$this->assertIsInt( $run_id );
		for ( $i = 0; $i < 30; $i++ ) {
			$before = $this->store->get( $run_id );
			$this->engine->run_step( $run_id );
			$after = $this->store->get( $run_id );
			if ( RunStore::QUEUED !== $after['status'] || $before === $after ) {
				break;
			}
		}
		return (array) $this->store->get( $run_id );
	}

	/**
	 * A run takes its steps in turn, keeps state between them and adds up what they spend.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_run_takes_steps_until_it_is_done(): void {
		$this->skill(
			'count',
			static function ( RunContext $context ): StepResult {
				$n = (int) ( $context->state()['n'] ?? 0 ) + 1;
				$context->charge( 2 );
				return $n >= 3 ? StepResult::done( "Counted {$n}", [ 'n' => $n ] ) : StepResult::next( [ 'n' => $n ] );
			}
		);

		$run = $this->run_to_the_end( 'count', self::$editor_user_id, 100 );

		$this->assertSame( RunStore::DONE, $run['status'] );
		$this->assertSame( 3, $run['steps'] );
		$this->assertSame( 6, $run['spent'] );
		$this->assertSame( 'Counted 3', $run['summary'] );
		$this->assertSame( 3, $run['state']['n'] );
	}

	/**
	 * Starting queues a step in the Plume group, and cancelling takes it out again.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_start_queues_a_step_and_cancel_unqueues_it(): void {
		$this->skill( 'count', static fn(): StepResult => StepResult::done( 'x' ) );

		$run_id = $this->engine->start( 'count', self::$editor_user_id, 10, 'event', 'comment_post' );

		$this->assertIsInt( $run_id );
		$run = $this->store->get( $run_id );
		$this->assertSame( [ RunStore::QUEUED, 'event', 'comment_post' ], [ $run['status'], $run['trigger_type'], $run['trigger_ref'] ] );
		$this->assertNotFalse( as_next_scheduled_action( RunEngine::STEP_HOOK, [ $run_id ], RunEngine::GROUP ) );

		$this->assertTrue( $this->engine->cancel( $run_id ) );
		$this->assertSame( RunStore::CANCELLED, $this->store->get( $run_id )['status'] );
		$this->assertFalse( as_next_scheduled_action( RunEngine::STEP_HOOK, [ $run_id ], RunEngine::GROUP ) );
		$this->assertFalse( $this->engine->cancel( $run_id ), 'Cancelling twice changes nothing.' );

		$this->engine->run_step( $run_id );
		$this->assertSame( 0, $this->store->get( $run_id )['steps'], 'A step for a cancelled run does nothing.' );
	}

	/**
	 * A first run books daily housekeeping itself, because a run can start from a scheduled task, where admin_init never fires.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_start_books_daily_housekeeping(): void {
		$this->skill( 'count', static fn(): StepResult => StepResult::done( 'x' ) );
		delete_option( RunStore::USED_OPTION );
		as_unschedule_all_actions( RunRetention::HOOK );

		$this->assertIsInt( $this->engine->start( 'count', self::$editor_user_id, 10 ) );

		$this->assertTrue( as_has_scheduled_action( RunRetention::HOOK ) );
	}

	/**
	 * A delayed run schedules its first step for later.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_at_run_delays_its_first_step(): void {
		$this->skill( 'count', static fn(): StepResult => StepResult::done( 'x' ) );

		$run_id = $this->engine->start( 'count', self::$editor_user_id, 10, 'at', '', 3600 );

		$this->assertGreaterThan( time() + 3000, as_next_scheduled_action( RunEngine::STEP_HOOK, [ $run_id ], RunEngine::GROUP ) );
	}

	/**
	 * A run asked to wait is kept as a timed one, which is what lists it as upcoming.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_delayed_run_is_kept_as_timed(): void {
		$this->skill( 'count', static fn(): StepResult => StepResult::done( 'x' ) );

		$later = $this->engine->start( 'count', self::$editor_user_id, 10, 'now', '', 3600 );
		$now   = $this->engine->start( 'count', self::$editor_user_id, 10 );

		$this->assertSame( 'at', $this->store->get( $later )['trigger_type'] );
		$this->assertSame( 'now', $this->store->get( $now )['trigger_type'] );
	}

	/**
	 * Upgrading drops the table of proposals that older versions kept.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_upgrade_drops_the_table_of_proposals(): void {
		global $wpdb;
		// The test suite would otherwise make and drop a temporary table, which SHOW TABLES does not list.
		remove_filter( 'query', [ $this, '_create_temporary_tables' ] );
		remove_filter( 'query', [ $this, '_drop_temporary_tables' ] );
		$table = $wpdb->prefix . 'plume_proposals';
		$wpdb->query( "CREATE TABLE {$table} ( id INT )" ); // phpcs:ignore WordPress.DB
		$this->assertSame( $table, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) );

		$this->assertTrue( Schema::create_tables() );

		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) );
	}

	/**
	 * The tables are looked for once an hour, not on every request.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_tables_are_looked_for_once_an_hour(): void {
		global $wpdb;
		set_current_screen( 'dashboard' );
		delete_option( Schema::CHECK_AFTER_OPTION );
		Schema::maybe_upgrade();
		$this->assertGreaterThan( time(), (int) get_option( Schema::CHECK_AFTER_OPTION ) );

		$queries = $wpdb->num_queries;
		Schema::maybe_upgrade();
		$this->assertSame( $queries, $wpdb->num_queries, 'Within the hour nothing is asked of the database.' );

		update_option( Schema::CHECK_AFTER_OPTION, time() - 1 );
		Schema::maybe_upgrade();
		$this->assertGreaterThan( time(), (int) get_option( Schema::CHECK_AFTER_OPTION ) );
		set_current_screen( 'front' );
	}

	/**
	 * A failed table creation is not retried for an hour.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_failed_table_creation_is_not_retried_within_the_hour(): void {
		global $wpdb;
		set_current_screen( 'dashboard' );
		delete_option( Schema::CHECK_AFTER_OPTION );
		Schema::maybe_upgrade();

		update_option( Schema::CHECK_AFTER_OPTION, time() - 1 );
		set_transient( 'plume_pro_db_retry', 1, HOUR_IN_SECONDS );

		$queries = $wpdb->num_queries;
		Schema::maybe_upgrade();
		$this->assertSame( $queries, $wpdb->num_queries, 'Retry transient should short-circuit before any DB access.' );
		set_current_screen( 'front' );
	}

	/**
	 * Starting is refused for an unknown skill, a bad trigger and a user without the capability.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_start_refuses_what_it_should(): void {
		$this->skill( 'count', static fn(): StepResult => StepResult::done( 'x' ) );

		$this->assertSame( 'unknown_skill', $this->engine->start( 'nope', self::$editor_user_id, 10 )->get_error_code() );
		$this->assertSame( 'invalid_trigger', $this->engine->start( 'count', self::$editor_user_id, 10, 'bogus' )->get_error_code() );
		$this->assertSame( 'forbidden', $this->engine->start( 'count', self::$subscriber_user_id, 10 )->get_error_code() );
	}

	/**
	 * A queued run whose skill is no longer registered, for example because an add-on was deactivated, ends as failed
	 * with its own code instead of waiting for ever or throwing.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_queued_run_whose_skill_is_gone_fails_gracefully(): void {
		$this->skill( 'addon', static fn(): StepResult => StepResult::done( 'x' ) );
		$run_id = $this->engine->start( 'addon', self::$editor_user_id, 0 );
		$this->assertIsInt( $run_id );

		RunEngine::reset_handlers();
		$this->engine->run_step( $run_id );

		$run = (array) $this->store->get( $run_id );
		$this->assertSame( RunStore::FAILED, $run['status'] );
		$this->assertSame( 'unknown_skill', $run['error_code'] );
	}

	/**
	 * Spending the budget stops the run, and a run that spends nothing is held by the step cap.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_budget_and_the_step_cap_are_hard_stops(): void {
		$this->skill(
			'spend',
			static function ( RunContext $context ): StepResult {
				$context->charge( 5 );
				return StepResult::next( [] );
			}
		);
		$run = $this->run_to_the_end( 'spend', self::$editor_user_id, 12 );
		$this->assertSame( [ RunStore::STOPPED, 'budget_reached', 15, 3 ], [ $run['status'], $run['error_code'], $run['spent'], $run['steps'] ] );

		$this->skill( 'loop', static fn(): StepResult => StepResult::next( [] ) );
		add_filter( 'plume_background_run_max_steps', static fn(): int => 3 );
		$run = $this->run_to_the_end( 'loop', self::$editor_user_id, 0 );
		$this->assertSame( [ RunStore::STOPPED, 'step_limit', 3 ], [ $run['status'], $run['error_code'], $run['steps'] ] );
	}

	/**
	 * A step that throws fails its run without keeping the message, and the user is put back.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_step_that_throws_fails_the_run_and_restores_the_user(): void {
		$this->skill(
			'boom',
			static function (): StepResult {
				throw new \RuntimeException( 'secret detail' );
			}
		);
		wp_set_current_user( 0 );

		$run = $this->run_to_the_end( 'boom', self::$editor_user_id, 5 );

		$this->assertSame( [ RunStore::FAILED, 'step_exception' ], [ $run['status'], $run['error_code'] ] );
		$this->assertStringNotContainsString( 'secret detail', (string) wp_json_encode( $run ) );
		$this->assertSame( 0, get_current_user_id() );
	}

	/**
	 * The step runs as the run's user.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_step_runs_as_the_runs_user(): void {
		$seen = [];
		$this->skill(
			'who',
			static function () use ( &$seen ): StepResult {
				$seen[] = get_current_user_id();
				return StepResult::done( 'x' );
			}
		);

		$this->run_to_the_end( 'who', self::$editor_user_id, 5 );

		$this->assertSame( [ self::$editor_user_id ], $seen );
	}

	/**
	 * A user who is demoted or deleted pauses the run instead of letting it act.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_losing_the_user_or_the_capability_pauses_the_run(): void {
		$this->skill( 'count', static fn(): StepResult => StepResult::done( 'x' ) );

		$author = self::factory()->user->create( [ 'role' => 'editor' ] );
		$run_id = $this->engine->start( 'count', $author, 10 );
		wp_update_user(
			[
				'ID'   => $author,
				'role' => 'subscriber',
			]
		);
		$this->engine->run_step( $run_id );
		$run = $this->store->get( $run_id );
		$this->assertSame( [ RunStore::PAUSED, 'capability_lost', 0 ], [ $run['status'], $run['error_code'], $run['steps'] ] );

		// Deleting a user normally removes their runs (see RunRetention). Take that clean-up away to prove the
		// engine still refuses to act for a user who is gone, as when the account is removed some other way.
		remove_action( 'delete_user', [ Plugin::class, 'on_delete_user' ] );
		$gone   = self::factory()->user->create( [ 'role' => 'editor' ] );
		$run_id = $this->engine->start( 'count', $gone, 10 );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $gone );
		add_action( 'delete_user', [ Plugin::class, 'on_delete_user' ] );
		$this->engine->run_step( $run_id );
		$this->assertSame( 'user_gone', $this->store->get( $run_id )['error_code'] );
	}

	/**
	 * The site-wide switch pauses runs.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_filter_switches_background_runs_off(): void {
		$this->skill( 'count', static fn(): StepResult => StepResult::done( 'x' ) );
		add_filter( 'plume_background_runs_enabled', '__return_false' );

		$run = $this->run_to_the_end( 'count', self::$editor_user_id, 10 );

		$this->assertSame( [ RunStore::PAUSED, 'runs_off', 0 ], [ $run['status'], $run['error_code'], $run['steps'] ] );
	}

	/**
	 * A second action for a run that was already claimed does nothing.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_run_that_is_already_claimed_is_not_stepped_twice(): void {
		$this->skill( 'count', static fn(): StepResult => StepResult::done( 'x' ) );
		$run_id = $this->engine->start( 'count', self::$editor_user_id, 10 );
		$this->assertTrue( $this->store->claim( $run_id ) );
		$this->assertFalse( $this->store->claim( $run_id ) );

		$this->engine->run_step( $run_id );

		$this->assertSame( 0, $this->store->get( $run_id )['steps'] );
	}

	/**
	 * The first claim records when the run started, and later steps keep that time.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_first_claim_records_when_the_run_started_and_later_steps_keep_it(): void {
		global $wpdb;
		$this->skill( 'count', static fn(): StepResult => StepResult::next( [ 'n' => 1 ] ) );
		$run_id  = $this->engine->start( 'count', self::$editor_user_id, 10 );
		$started = static fn(): ?string => $wpdb->get_var( $wpdb->prepare( 'SELECT started_at FROM %i WHERE id = %d', Schema::table( 'runs' ), $run_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$this->assertNull( $started() );

		$this->engine->run_step( $run_id );
		$this->assertNotEmpty( $started() );

		$this->store->update(
			$run_id,
			[
				'started_at' => '2026-01-02 03:04:05',
				'status'     => RunStore::QUEUED,
			]
		);
		$this->engine->run_step( $run_id );

		$this->assertSame( '2026-01-02 03:04:05', $started() );
		$this->assertSame( 2, $this->store->get( $run_id )['steps'] );
	}

	/**
	 * A run cancelled during its own step stays cancelled and queues nothing more.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_cancelling_during_a_step_wins(): void {
		$this->skill(
			'selfcancel',
			function ( RunContext $context ): StepResult {
				$this->engine->cancel( $context->run_id() );
				return StepResult::next( [ 'x' => 1 ] );
			}
		);

		$run_id = $this->engine->start( 'selfcancel', self::$editor_user_id, 10 );
		$this->engine->run_step( $run_id );

		$this->assertSame( RunStore::CANCELLED, $this->store->get( $run_id )['status'] );
		$this->assertFalse( as_next_scheduled_action( RunEngine::STEP_HOOK, [ $run_id ], RunEngine::GROUP ) );
	}

	/**
	 * If the next step cannot be queued the run fails at once, and a run that cannot be queued
	 * at all is never started.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_step_that_cannot_be_queued_fails_the_run(): void {
		$this->skill( 'loop', static fn(): StepResult => StepResult::next( [] ) );
		$run_id = $this->engine->start( 'loop', self::$editor_user_id, 0 );
		add_filter( 'pre_as_enqueue_async_action', '__return_zero' );

		$this->engine->run_step( $run_id );

		$run = $this->store->get( $run_id );
		$this->assertSame( [ RunStore::FAILED, 'queue_unavailable', 1 ], [ $run['status'], $run['error_code'], $run['steps'] ] );
		$this->assertSame( 'queue_unavailable', $this->engine->start( 'loop', self::$editor_user_id, 0 )->get_error_code() );
		remove_filter( 'pre_as_enqueue_async_action', '__return_zero' );
	}

	/**
	 * A run whose budget is already used up stops before it takes another step.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_spent_budget_stops_the_run_before_its_next_step(): void {
		$this->skill( 'loop', static fn(): StepResult => StepResult::next( [] ) );
		$run_id = $this->engine->start( 'loop', self::$editor_user_id, 10 );
		$this->store->update( $run_id, [ 'spent' => 10 ] );

		$this->engine->run_step( $run_id );

		$run = $this->store->get( $run_id );
		$this->assertSame( [ RunStore::STOPPED, 'budget_reached', 0 ], [ $run['status'], $run['error_code'], $run['steps'] ] );
	}

	/**
	 * A paused run can still be cancelled.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_paused_run_can_be_cancelled(): void {
		$this->skill( 'count', static fn(): StepResult => StepResult::done( 'x' ) );
		add_filter( 'plume_background_runs_enabled', '__return_false' );
		$run_id = $this->engine->start( 'count', self::$editor_user_id, 10 );
		$this->engine->run_step( $run_id );
		$this->assertSame( RunStore::PAUSED, $this->store->get( $run_id )['status'] );

		$this->assertTrue( $this->engine->cancel( $run_id ) );
		$this->assertSame( RunStore::CANCELLED, $this->store->get( $run_id )['status'] );
	}

	/**
	 * A failure code is cut to the column's 40 characters, and state that cannot be stored fails the run.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_failure_codes_are_cut_and_unstorable_state_fails_the_run(): void {
		$this->skill( 'long', static fn(): StepResult => StepResult::fail( str_repeat( 'a', 60 ) ) );
		$run = $this->run_to_the_end( 'long', self::$editor_user_id, 5 );
		$this->assertSame( str_repeat( 'a', 40 ), $run['error_code'] );

		$this->skill( 'inf', static fn(): StepResult => StepResult::next( [ 'x' => INF ] ) );
		$run = $this->run_to_the_end( 'inf', self::$editor_user_id, 5 );
		$this->assertSame( [ RunStore::FAILED, 'state_not_saved' ], [ $run['status'], $run['error_code'] ] );
	}

	/**
	 * A step that says it read outside text taints the run, and the taint stays for the next step.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_taint_stays_with_the_run_for_good(): void {
		$seen = [];
		$this->skill(
			'reader',
			function ( RunContext $context ) use ( &$seen ): StepResult {
				if ( 0 === $context->steps() ) {
					$seen['before'] = $this->is_tainted( $context );
					$context->taint();
					return StepResult::next( [] );
				}
				$seen['next_step'] = $this->is_tainted( $context );
				return StepResult::done( 'x' );
			}
		);

		$run = $this->run_to_the_end( 'reader', self::$editor_user_id, 5 );

		$this->assertFalse( $seen['before'] );
		$this->assertTrue( $seen['next_step'] );
		$this->assertTrue( $run['tainted'] );
	}

	/**
	 * A proposed post is saved for a person to decide and changes nothing, and one that cannot work is not saved.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_proposed_post_is_stored_and_changes_nothing(): void {
		$replies = [];
		$date    = ( new \DateTimeImmutable( 'now', wp_timezone() ) )->modify( '+3 days' )->format( 'Y-m-d\TH:i' );
		$this->skill(
			'writer',
			static function ( RunContext $context ) use ( &$replies, $date ): StepResult {
				$replies['ok']      = $context->propose_post(
					[
						'analysis' => 'A',
						'title'    => 'From a run',
						'content'  => 'Body',
						'status'   => 'publish',
					],
					$date
				);
				$replies['invalid'] = $context->propose_post( [ 'title' => 'No content' ], $date );
				return StepResult::done( 'x' );
			}
		);
		$run_id = $this->engine->start( 'writer', self::$editor_user_id, 5 );
		$this->engine->run_step( $run_id );

		$this->assertTrue( $replies['ok']['proposed'] );
		$post = get_post( $replies['ok']['post_id'] );
		$this->assertSame( [ 'draft', 'From a run' ], [ $post->post_status, $post->post_title ], 'The status asked for is ignored.' );
		$this->assertSame( str_replace( 'T', ' ', $date ) . ':00', $post->post_date );
		$this->assertSame( $post->post_date, get_post_meta( $post->ID, PlannedPosts::META, true ) );
		$this->assertArrayHasKey( 'error', $replies['invalid'] );
		$this->assertSame( [ $post->ID ], $this->drafts(), 'Nothing else was created, and nothing published.' );
	}

	/**
	 * The site owner's switches still apply to a run: writing off, and an action set to never.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_owners_switches_apply_inside_a_run(): void {
		$replies = [];
		$date    = ( new \DateTimeImmutable( 'now', wp_timezone() ) )->modify( '+3 days' )->format( 'Y-m-d\TH:i' );
		$this->skill(
			'gated',
			static function ( RunContext $context ) use ( &$replies, $date ): StepResult {
				$replies = $context->propose_post( [ 'title' => 'T', 'content' => 'C' ], $date );
				return StepResult::done( 'x' );
			}
		);

		update_option( 'plume_enable_write_tools', '0' );
		$run_id = $this->engine->start( 'gated', self::$editor_user_id, 5 );
		$this->engine->run_step( $run_id );
		$this->assertArrayHasKey( 'error', $replies );
		$this->assertSame( [], $this->drafts() );

		update_option( 'plume_enable_write_tools', '1' );
		ToolPermissions::set( ToolPermissions::CREATE_POST, ToolPermissions::MODE_NEVER );
		$run_id = $this->engine->start( 'gated', self::$editor_user_id, 5 );
		$this->engine->run_step( $run_id );
		$this->assertArrayHasKey( 'error', $replies );
		$this->assertSame( [], $this->drafts() );
	}

	/**
	 * Passing an unknown or already-purged action id leaves every run row untouched.
	 *
	 * Action Scheduler returns an ActionScheduler_NullAction for an unknown id; its get_hook()
	 * returns '' so on_action_died() bails before it touches any run. This locks that contract.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_on_action_died_with_unknown_id_touches_no_run(): void {
		$this->skill( 'count', static fn(): StepResult => StepResult::done( 'x' ) );
		$run_id = $this->engine->start( 'count', self::$editor_user_id, 10 );
		$this->store->claim( $run_id );

		$this->engine->on_action_died( 0 );

		$this->assertSame( RunStore::RUNNING, $this->store->get( $run_id )['status'] );
	}

	/**
	 * A step that dies is marked failed through Action Scheduler's own hook; other plugins' jobs are ignored.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_dead_step_fails_its_run_and_other_jobs_are_ignored(): void {
		$this->skill( 'count', static fn(): StepResult => StepResult::done( 'x' ) );
		$run_id = $this->engine->start( 'count', self::$editor_user_id, 10 );
		$this->store->claim( $run_id );
		$action = (string) \ActionScheduler::store()->query_action(
			[
				'hook'   => RunEngine::STEP_HOOK,
				'args'   => [ $run_id ],
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			]
		);

		$this->engine->on_action_died( $action );

		$run = $this->store->get( $run_id );
		$this->assertSame( [ RunStore::FAILED, 'step_died' ], [ $run['status'], $run['error_code'] ] );

		$other_run = $this->engine->start( 'count', self::$editor_user_id, 10 );
		$this->store->claim( $other_run );
		$this->engine->on_action_died( as_enqueue_async_action( 'some_other_plugin_hook', [ $other_run ], 'other' ) );
		$this->assertSame( RunStore::RUNNING, $this->store->get( $other_run )['status'] );
	}

	/**
	 * A step gives a new draft its date; a date that could never be scheduled is refused.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_step_can_save_a_dated_draft_and_the_server_refuses_dates_that_cannot_work(): void {
		$replies = [];
		$ahead   = static fn( int $days ): string => ( new \DateTimeImmutable( 'now', wp_timezone() ) )->modify( "+{$days} days" )->format( 'Y-m-d\TH:i' );
		$post    = [
			'analysis' => 'A',
			'title'    => 'Dated',
			'content'  => 'Body',
		];
		$this->skill(
			'dated',
			static function ( RunContext $context ) use ( &$replies, $post, $ahead ): StepResult {
				$replies['ok']    = $context->propose_post( $post, $ahead( 3 ) );
				$replies['close'] = $context->propose_post( $post, $ahead( 0 ) );
				$replies['junk']  = $context->propose_post( $post, 'soon' );
				return StepResult::done( 'x' );
			}
		);

		$run_id = $this->engine->start( 'dated', self::$editor_user_id, 5 );
		$this->engine->run_step( $run_id );

		$this->assertTrue( $replies['ok']['proposed'] );
		$this->assertArrayHasKey( 'error', $replies['close'] );
		$this->assertArrayHasKey( 'error', $replies['junk'] );
		$this->assertSame( [ $replies['ok']['post_id'] ], $this->drafts(), 'Only the valid dated post was saved.' );
	}

	/**
	 * Publishing switched off, or a person who cannot publish, stops a dated draft being saved at all.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_dated_draft_is_not_saved_where_it_could_never_be_scheduled(): void {
		$replies = [];
		$date    = ( new \DateTimeImmutable( 'now', wp_timezone() ) )->modify( '+3 days' )->format( 'Y-m-d\TH:i' );
		$this->skill(
			'dated',
			static function ( RunContext $context ) use ( &$replies, $date ): StepResult {
				$replies[] = $context->propose_post( [ 'analysis' => 'A', 'title' => 'T', 'content' => 'Body' ], $date );
				return StepResult::done( 'x' );
			}
		);

		$contributor = self::factory()->user->create( [ 'role' => 'contributor' ] );
		$run_id      = $this->engine->start( 'dated', $contributor, 5 );
		$this->engine->run_step( $run_id );
		$this->assertArrayHasKey( 'error', $replies[0], 'A contributor cannot schedule.' );

		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_NEVER );
		$run_id = $this->engine->start( 'dated', self::$editor_user_id, 5 );
		$this->engine->run_step( $run_id );
		$this->assertArrayHasKey( 'error', $replies[1], 'Publishing is switched off.' );
		$this->assertSame( [], $this->drafts() );
	}

	/**
	 * A job id for the engine's notes.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	private const JOB = '0b9d3c1e-1f2a-4b3c-8d4e-5f6a7b8c9d0e';

	/**
	 * Start a run, put the engine's notes in its state as an earlier step would have left them, and take one step.
	 *
	 * @since NEXT_VERSION
	 * @param string              $skill Skill slug.
	 * @param array<string,mixed> $notes The engine's notes, or [] for none.
	 * @param array<string,mixed> $row   Other run fields to set first, for example `steps` or `spent`.
	 * @param int                 $budget Credits allowed.
	 * @return array<string,mixed> The run after the step.
	 */
	private function step_with_notes( string $skill, array $notes, array $row = [], int $budget = 20 ): array {
		$run_id = $this->engine->start( $skill, self::$editor_user_id, $budget );
		$this->assertIsInt( $run_id );
		// start() queued the first step at once. The test takes that step by hand, so only what the step queues is left to look at.
		as_unschedule_all_actions( RunEngine::STEP_HOOK, [ $run_id ], RunEngine::GROUP );
		$state = [] === $notes ? [] : [ '__plume_engine' => $notes ];
		$this->store->update( $run_id, array_merge( [ 'state' => $state ], $row ) );
		$this->engine->run_step( $run_id );

		return (array) $this->store->get( $run_id );
	}

	/**
	 * A wait for the job already outstanding goes on without a step, and is queued later than now.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_wait_for_the_same_job_continues_the_series_without_a_step(): void {
		$this->skill( 'waits', static fn(): StepResult => StepResult::wait( [ 'mine' => 1 ], 180 ) );
		$since = time() - 600;

		$run = $this->step_with_notes(
			'waits',
			[
				'job'  => self::JOB,
				'wait' => [
					'since' => $since,
					'tries' => 2,
				],
			],
			[ 'steps' => 2 ]
		);

		$this->assertSame( RunStore::QUEUED, $run['status'] );
		$this->assertSame( 2, $run['steps'], 'a check that collected nothing is not a step' );
		$this->assertSame( 1, $run['state']['mine'] );
		$this->assertSame(
			[
				'since' => $since,
				'tries' => 3,
			],
			$run['state']['__plume_engine']['wait']
		);
		$this->assertSame( self::JOB, $run['state']['__plume_engine']['job'] );
		$this->assertGreaterThan( time() + 100, (int) as_next_scheduled_action( RunEngine::STEP_HOOK, [ (int) $run['id'] ], RunEngine::GROUP ), 'the next check is scheduled, not immediate' );
	}

	/**
	 * While a wait is open the budget and the step cap do not stop it: the job is already paid for at the Worker.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_open_wait_is_not_stopped_by_the_budget_or_the_step_cap(): void {
		$ran = false;
		$this->skill(
			'waits',
			static function () use ( &$ran ): StepResult {
				$ran = true;
				return StepResult::wait( [], 180 );
			}
		);
		add_filter( 'plume_background_run_max_steps', static fn(): int => 3 );

		$run = $this->step_with_notes(
			'waits',
			[
				'job'  => self::JOB,
				'wait' => [
					'since' => time() - 600,
					'tries' => 1,
				],
			],
			[
				'steps' => 3,
				'spent' => 20,
			]
		);

		$this->assertTrue( $ran );
		$this->assertSame( [ RunStore::QUEUED, 3 ], [ $run['status'], $run['steps'] ] );
	}

	/**
	 * A series of waits that has gone on for more than 26 hours ends the run with its own code.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_series_that_has_waited_longer_than_a_day_ends_with_results_timeout(): void {
		$this->skill( 'waits', static fn(): StepResult => StepResult::wait( [], 180 ) );

		$run = $this->step_with_notes(
			'waits',
			[
				'job'  => self::JOB,
				'wait' => [
					'since' => time() - 27 * HOUR_IN_SECONDS,
					'tries' => 40,
				],
			]
		);

		$this->assertSame( [ RunStore::FAILED, 'results_timeout' ], [ $run['status'], $run['error_code'] ] );
	}

	/**
	 * A wait that starts a new series counts as a step and meets the step cap and the budget like any other step.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_new_series_of_waits_is_checked_against_the_step_cap_and_the_budget(): void {
		$this->skill( 'waits', static fn(): StepResult => StepResult::wait( [], 180 ) );
		add_filter( 'plume_background_run_max_steps', static fn(): int => 3 );

		$run = $this->step_with_notes( 'waits', [], [ 'steps' => 2 ] );
		$this->assertSame( [ RunStore::STOPPED, 'step_limit', 3 ], [ $run['status'], $run['error_code'], $run['steps'] ] );

		remove_all_filters( 'plume_background_run_max_steps' );
		$this->skill(
			'spends',
			static function ( RunContext $context ): StepResult {
				$context->charge( 5 );
				return StepResult::wait( [], 180 );
			}
		);
		$run = $this->step_with_notes( 'spends', [], [], 5 );
		$this->assertSame( [ RunStore::STOPPED, 'budget_reached' ], [ $run['status'], $run['error_code'] ] );
	}

	/**
	 * What a skill writes under the engine's key is replaced by the engine's own notes on every path.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_skill_cannot_forge_the_engine_notes(): void {
		$forged = [
			'__plume_engine' => [
				'job'  => self::JOB,
				'wait' => [
					'since' => 1,
					'tries' => 1,
				],
			],
		];
		$this->skill( 'forges', static fn(): StepResult => StepResult::next( $forged ) );
		$this->skill( 'ends', static fn(): StepResult => StepResult::done( 'Done', $forged ) );

		$next = $this->step_with_notes( 'forges', [] );
		$done = $this->step_with_notes( 'ends', [] );

		$this->assertArrayNotHasKey( '__plume_engine', $next['state'] );
		$this->assertArrayNotHasKey( '__plume_engine', $done['state'] );
	}

	/**
	 * A step that does not wait drops the series, and the job the run still holds is kept.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_step_that_does_not_wait_drops_the_series_and_keeps_the_job(): void {
		$this->skill( 'moves', static fn(): StepResult => StepResult::next( [] ) );

		$run = $this->step_with_notes(
			'moves',
			[
				'job'  => self::JOB,
				'wait' => [
					'since' => time() - 600,
					'tries' => 2,
				],
			],
			[ 'steps' => 2 ]
		);

		$this->assertSame( 3, $run['steps'] );
		$this->assertSame( [ 'job' => self::JOB ], $run['state']['__plume_engine'] );
	}

	/**
	 * The skill's own state never contains the engine's notes, and a job it did not submit cannot be collected.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_skill_sees_neither_the_notes_nor_a_job_it_did_not_submit(): void {
		$seen = [];
		$this->skill(
			'looks',
			static function ( RunContext $context ) use ( &$seen ): StepResult {
				$seen = [
					'state'   => $context->state(),
					'collect' => $context->collect_draft( '11111111-2222-4333-8444-555555555555' ),
				];
				return StepResult::done( 'x' );
			}
		);

		$this->step_with_notes( 'looks', [ 'job' => self::JOB ] );

		$this->assertArrayNotHasKey( '__plume_engine', $seen['state'] );
		$this->assertSame( 'background_job_not_found', $seen['collect']['error'] );
	}

	/**
	 * Whether the stored run is marked as having read outside text.
	 *
	 * @param RunContext $context The step's context.
	 * @return bool
	 */
	private function is_tainted( RunContext $context ): bool {
		return $this->store->get( $context->run_id() )['tainted'];
	}

	/**
	 * Ids of every draft on the site.
	 *
	 * @return int[]
	 */
	private function drafts(): array {
		return get_posts(
			[
				'post_status' => 'draft',
				'numberposts' => -1,
				'fields'      => 'ids',
			]
		);
	}

	/**
	 * Store an unfinished run, with a step waiting in the queue or without one.
	 *
	 * @since NEXT_VERSION
	 * @param string $status  Run status.
	 * @param int    $age     Seconds since the run was made.
	 * @param bool   $has_job Whether a step is waiting for it.
	 * @return int The run id.
	 */
	private function open_run( string $status, int $age = 0, bool $has_job = false ): int {
		global $wpdb;
		$id = $this->store->create( 'test-skill', self::$editor_user_id, 10, 'now', '' );
		$wpdb->update(
			Schema::table( 'runs' ),
			[
				'status'     => $status,
				'created_at' => gmdate( 'Y-m-d H:i:s', time() - $age ),
			],
			[ 'id' => $id ]
		);
		if ( $has_job ) {
			as_enqueue_async_action( RunEngine::STEP_HOOK, [ $id ], RunEngine::GROUP );
		}
		return $id;
	}

	/**
	 * How many steps wait in the queue for a run.
	 *
	 * @since NEXT_VERSION
	 * @param int $run_id Run id.
	 * @return int
	 */
	private function waiting_steps( int $run_id ): int {
		return count(
			as_get_scheduled_actions(
				[
					'hook'   => RunEngine::STEP_HOOK,
					'args'   => [ $run_id ],
					'status' => \ActionScheduler_Store::STATUS_PENDING,
				],
				'ids'
			)
		);
	}

	/**
	 * A run with nothing behind it is put right, and one that still has its step is left alone.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_runs_that_lost_their_step_are_put_right(): void {
		$dead    = $this->open_run( RunStore::RUNNING );
		$lost    = $this->open_run( RunStore::QUEUED, HOUR_IN_SECONDS );
		$healthy = $this->open_run( RunStore::QUEUED, 2 * DAY_IN_SECONDS, true );
		$paused  = $this->open_run( RunStore::PAUSED );

		$this->engine->reconcile();
		$this->engine->reconcile();

		$this->assertSame( [ RunStore::FAILED, 'step_died' ], [ $this->store->get( $dead )['status'], $this->store->get( $dead )['error_code'] ] );
		$this->assertSame( [ RunStore::QUEUED, 1 ], [ $this->store->get( $lost )['status'], $this->waiting_steps( $lost ) ] );
		$this->assertSame( [ RunStore::QUEUED, 1 ], [ $this->store->get( $healthy )['status'], $this->waiting_steps( $healthy ) ] );
		$this->assertSame( [ RunStore::PAUSED, 0 ], [ $this->store->get( $paused )['status'], $this->waiting_steps( $paused ) ] );
	}

	/**
	 * A run interrupted longer than a run may wait is ended, so it cannot spend credits on a week that has passed.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_old_interrupted_run_is_ended_and_not_carried_on(): void {
		$old = $this->open_run( RunStore::QUEUED, 27 * HOUR_IN_SECONDS );

		$this->engine->reconcile();

		$run = $this->store->get( $old );
		$this->assertSame( [ RunStore::FAILED, 'run_interrupted' ], [ $run['status'], $run['error_code'] ] );
		$this->assertSame( 0, $this->waiting_steps( $old ) );
	}

	/**
	 * The first start replaces the old daily job, repairs the runs, and does it once.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_engine_takes_over_from_the_old_schedule_once(): void {
		delete_option( Setup::STARTED_OPTION );
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'plume_runs_housekeeping' );
		$lost = $this->open_run( RunStore::QUEUED );

		Setup::first_start();
		$this->assertFalse( get_option( Setup::STARTED_OPTION ), 'A visitor does not start it.' );

		set_current_screen( 'dashboard' );
		Setup::first_start();
		$this->assertFalse( wp_next_scheduled( 'plume_runs_housekeeping' ) );
		$this->assertTrue( as_has_scheduled_action( RunRetention::HOOK ) );
		$this->assertSame( 1, $this->waiting_steps( $lost ) );

		as_unschedule_all_actions( RunEngine::STEP_HOOK );
		Setup::first_start();
		$this->assertSame( 0, $this->waiting_steps( $lost ), 'The second time does nothing.' );
		set_current_screen( 'front' );
	}
}
