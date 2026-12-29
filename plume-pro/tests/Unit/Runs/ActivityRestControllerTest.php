<?php
declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Runs;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use Plume\Pro\Runs\ActivityRestController;

class ActivityRestControllerTest extends TestCase {

	/**
	 * The $wpdb global before a test replaced it, so it can be put back.
	 *
	 * @var mixed
	 */
	private mixed $original_wpdb = null;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'as_unschedule_all_actions' )->justReturn( null );
		$this->original_wpdb = $GLOBALS['wpdb'] ?? null;
		Functions\when( '__' )->returnArg();
		Functions\when( 'rest_authorization_required_code' )->justReturn( 401 );
	}

	protected function tearDown(): void {
		if ( null === $this->original_wpdb ) {
			unset( $GLOBALS['wpdb'] );
		} else {
			$GLOBALS['wpdb'] = $this->original_wpdb;
		}
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Put a run in the database double, or none.
	 *
	 * @param array<string,mixed>|null $row     The row `get()` finds, or null for no such run.
	 * @param int|null                 $changed Rows the cancel statement changes, or null when it must not be sent.
	 * @return void
	 */
	private function stub_run( ?array $row, ?int $changed = null ): void {
		$wpdb         = Mockery::mock( 'stdClass' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn( string $sql, ...$args ): string => $sql );
		$wpdb->shouldReceive( 'get_row' )->andReturn( $row );
		if ( null === $changed ) {
			$wpdb->shouldNotReceive( 'query' );
		} else {
			$wpdb->shouldReceive( 'query' )->once()->andReturn( $changed );
		}
		$GLOBALS['wpdb'] = $wpdb;
	}

	/**
	 * A stored run row, as the database gives it.
	 *
	 * @param string $status  Status.
	 * @param int    $user_id Owner.
	 * @return array<string,mixed>
	 */
	private function row( string $status, int $user_id = 3 ): array {
		return [
			'id'           => 12,
			'skill'        => 'weekly_briefing',
			'trigger_type' => 'at',
			'trigger_ref'  => '',
			'user_id'      => (string) $user_id,
			'status'       => $status,
			'tainted'      => '0',
			'budget'       => '20',
			'spent'        => '0',
			'steps'        => '0',
			'state'        => '{}',
			'error_code'   => '',
			'summary'      => '',
		];
	}

	/**
	 * Call the stop route as a user.
	 *
	 * @param int  $user_id   Current user.
	 * @param bool $edit      Whether they hold edit_posts.
	 * @param bool $manage    Whether they hold manage_options.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function stop_as( int $user_id, bool $edit = true, bool $manage = false ) {
		Functions\when( 'get_current_user_id' )->justReturn( $user_id );
		Functions\when( 'user_can' )->alias(
			static fn( $user, string $cap ): bool => ( 'edit_posts' === $cap && $edit ) || ( 'manage_options' === $cap && $manage )
		);
		$request = new \WP_REST_Request( 'POST', '/plume/v1/activity/runs/12/stop' );
		$request->set_url_params( [ 'id' => '12' ] );
		return ActivityRestController::stop( $request );
	}

	// ── permission ──────────────────────────────────────────────────────────────

	public function test_the_run_routes_use_one_check_and_the_weekly_plan_route_its_own(): void {
		$registered = [];
		Functions\when( 'register_rest_route' )->alias(
			static function ( string $namespace, string $route, array $args ) use ( &$registered ): void {
				$registered[ $route ] = [ $namespace, $args ];
			}
		);

		ActivityRestController::register_routes();

		$this->assertSame( [ '/activity/runs', '/activity/schedule', '/activity/runs/(?P<id>\d+)/stop' ], array_keys( $registered ) );
		foreach ( $registered as $route => [ $namespace, $args ] ) {
			$this->assertSame( 'plume-pro/v1', $namespace );
			$expected = '/activity/schedule' === $route ? [ ActivityRestController::class, 'check_schedule_permission' ] : [ ActivityRestController::class, 'check_permission' ];
			$this->assertSame( $expected, $args['permission_callback'] );
		}
		$this->assertSame( 'GET', $registered['/activity/runs'][1]['methods'] );
		$this->assertSame( 'POST', $registered['/activity/runs/(?P<id>\d+)/stop'][1]['methods'] );
	}

	public function test_the_weekly_plan_needs_someone_who_manages_the_site(): void {
		Functions\when( 'apply_filters' )->alias( static fn( string $hook, $value ) => $value );
		Functions\when( 'current_user_can' )->alias( static fn( string $cap ) => 'edit_posts' === $cap );

		$this->assertInstanceOf( \WP_Error::class, ActivityRestController::check_schedule_permission() );

		Functions\when( 'current_user_can' )->justReturn( true );
		$this->assertTrue( ActivityRestController::check_schedule_permission() );
	}

	public function test_the_list_takes_a_required_view_and_a_page_size_of_at_most_20(): void {
		$args = [];
		Functions\when( 'register_rest_route' )->alias(
			static function ( string $namespace, string $route, array $route_args ) use ( &$args ): void {
				$args[ $route ] = $route_args['args'] ?? [];
			}
		);

		ActivityRestController::register_routes();

		$list = $args['/activity/runs'];
		$this->assertSame( [ 'upcoming', 'running', 'history' ], $list['view']['enum'] );
		$this->assertTrue( $list['view']['required'] );
		$this->assertSame( 1, $list['page']['minimum'] );
		$this->assertSame( 1, $list['page']['default'] );
		$this->assertSame( 1, $list['per_page']['minimum'] );
		$this->assertSame( 20, $list['per_page']['maximum'] );
		$this->assertSame( 20, $list['per_page']['default'] );
		$this->assertSame( [], $args['/activity/runs/(?P<id>\d+)/stop'] );
	}

	public function test_a_person_who_can_edit_posts_may_use_the_run_routes(): void {
		Functions\when( 'current_user_can' )->justReturn( true );

		$this->assertTrue( ActivityRestController::check_permission() );
	}

	public function test_a_person_who_cannot_edit_posts_is_refused(): void {
		Functions\when( 'current_user_can' )->justReturn( false );

		$result = ActivityRestController::check_permission();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'rest_forbidden', $result->get_error_code() );
	}

	public function test_the_kill_switch_answers_404_for_the_run_routes(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => 'plume_review_inbox_enabled' === $hook ? false : $value );

		$result = ActivityRestController::check_permission();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'plume_inbox_off', $result->get_error_code() );
		$this->assertSame( 404, $result->get_error_data()['status'] );
	}

	// ── stop ────────────────────────────────────────────────────────────────────

	public function test_a_missing_run_and_a_foreign_run_get_the_same_404(): void {
		$this->stub_run( null );
		$missing = $this->stop_as( 4 );

		$this->stub_run( $this->row( 'queued', 3 ) );
		$foreign = $this->stop_as( 4 );

		foreach ( [ $missing, $foreign ] as $result ) {
			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'plume_run_not_found', $result->get_error_code() );
			$this->assertSame( 404, $result->get_error_data()['status'] );
		}
		$this->assertEquals( $missing, $foreign, 'The two answers must be identical, so ids cannot be probed.' );
	}

	public function test_an_owner_who_has_lost_edit_posts_is_refused_with_the_404(): void {
		$this->stub_run( $this->row( 'queued', 3 ) );

		$result = $this->stop_as( 3, false );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'plume_run_not_found', $result->get_error_code() );
	}

	public function test_an_owner_stops_their_queued_run(): void {
		$this->stub_run( $this->row( 'queued', 3 ), 1 );

		$result = $this->stop_as( 3 );

		$this->assertInstanceOf( \WP_REST_Response::class, $result );
		$this->assertSame(
			[
				'stopped' => true,
				'id'      => 12,
			],
			$result->get_data()
		);
	}

	public function test_a_site_manager_stops_another_persons_running_run(): void {
		$this->stub_run( $this->row( 'running', 3 ), 1 );

		$result = $this->stop_as( 9, true, true );

		$this->assertInstanceOf( \WP_REST_Response::class, $result );
	}

	public function test_a_run_whose_skill_is_no_longer_registered_can_still_be_stopped(): void {
		// No handler is registered in this suite, and the route never looks one up.
		$this->stub_run( $this->row( 'running', 3 ), 1 );

		$this->assertInstanceOf( \WP_REST_Response::class, $this->stop_as( 3 ) );
	}

	/**
	 * @dataProvider ended_statuses
	 */
	public function test_a_run_that_has_ended_answers_409_and_is_not_touched( string $status ): void {
		// The database double fails the test if any statement is sent: paused would otherwise become cancelled.
		$this->stub_run( $this->row( $status, 3 ) );

		$result = $this->stop_as( 3 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'plume_run_ended', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function ended_statuses(): array {
		return [
			'done'      => [ 'done' ],
			'failed'    => [ 'failed' ],
			'cancelled' => [ 'cancelled' ],
			'stopped'   => [ 'stopped' ],
			'paused'    => [ 'paused' ],
		];
	}

	public function test_losing_the_race_to_a_step_that_finishes_answers_409(): void {
		$this->stub_run( $this->row( 'running', 3 ), 0 );

		$result = $this->stop_as( 3 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'plume_run_ended', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
	}
}
