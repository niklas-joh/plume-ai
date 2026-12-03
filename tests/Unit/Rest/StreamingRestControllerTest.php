<?php

declare( strict_types=1 );

namespace Plume\Tests\Unit\Rest;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Rest\StreamingRestController;
use PHPUnit\Framework\TestCase;

/**
 * Route registration, permissions and the Stop owner check.
 */
class StreamingRestControllerTest extends TestCase {

	private const RUN = '0b7e3c1a-1111-4222-8333-944455556666';

	/** @var array<string, mixed> */
	private array $transients = [];

	/** @var array<string, array> */
	private array $routes = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		Functions\when( 'rest_authorization_required_code' )->justReturn( 401 );
		Functions\when( 'get_transient' )->alias( fn( $k ) => $this->transients[ $k ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( $k, $v ) {
				$this->transients[ $k ] = $v;
				return true;
			}
		);
		Functions\when( 'register_rest_route' )->alias(
			function ( $ns, $route, $args ) {
				$this->routes[ $route ] = $args;
				return true;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function stop( int $user ): \WP_REST_Response {
		Functions\when( 'get_current_user_id' )->justReturn( $user );
		$request = new \WP_REST_Request( 'POST' );
		$request->set_url_params( [ 'run_id' => self::RUN ] );
		return ( new StreamingRestController() )->stop_run( $request );
	}

	public function test_routes_declare_permission_callbacks_and_argument_rules(): void {
		( new StreamingRestController() )->register_routes();
		$stop       = $this->routes[ '/runs/(?P<run_id>' . StreamingRestController::RUN_ID_PATTERN . ')/stop' ];
		$capability = $this->routes['/streaming-capability'];

		foreach ( [ $stop, $capability ] as $route ) {
			$this->assertIsCallable( $route['permission_callback'] );
			$this->assertSame( 'POST', $route['methods'] );
		}
		$this->assertSame( 'sanitize_key', $stop['args']['run_id']['sanitize_callback'] );
		$this->assertSame( 'rest_validate_request_arg', $stop['args']['run_id']['validate_callback'] );
		$this->assertMatchesRegularExpression( '/' . $stop['args']['run_id']['pattern'] . '/', self::RUN );
		$this->assertDoesNotMatchRegularExpression( '/' . $stop['args']['run_id']['pattern'] . '/', 'x' . self::RUN );
		$this->assertSame( [ 'streaming', 'buffered' ], $capability['args']['verdict']['enum'] );
		$this->assertSame( 'rest_validate_request_arg', $capability['args']['verdict']['validate_callback'] );
		$this->assertSame( 'sanitize_key', $capability['args']['verdict']['sanitize_callback'] );
	}

	public function test_permission_needs_a_logged_in_editor(): void {
		$controller = new StreamingRestController();

		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->assertInstanceOf( \WP_Error::class, $controller->check_permission() );

		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( false );
		$this->assertInstanceOf( \WP_Error::class, $controller->check_permission() );

		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => 'edit_posts' === $cap );
		$this->assertTrue( $controller->check_permission() );
	}

	public function test_stop_answers_200_for_the_owner(): void {
		$this->transients[ 'plume_run_' . self::RUN ] = [ 'user_id' => 3, 'feature' => 'chat' ];
		$response = $this->stop( 3 );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ 'stopped' => true ], $response->data );
		$this->assertSame( 1, $this->transients[ 'plume_run_stop_' . self::RUN ] );
	}

	public function test_stop_answers_404_for_another_users_run_exactly_like_an_unknown_run(): void {
		$this->transients[ 'plume_run_' . self::RUN ] = [ 'user_id' => 3, 'feature' => 'chat' ];
		$other   = $this->stop( 4 );
		$this->assertArrayNotHasKey( 'plume_run_stop_' . self::RUN, $this->transients );

		$this->transients = [];
		$unknown          = $this->stop( 4 );

		$this->assertSame( 404, $other->get_status() );
		$this->assertSame( $unknown->get_status(), $other->get_status() );
		$this->assertSame( $unknown->data, $other->data );
	}

	public function test_stop_answers_404_for_an_unknown_run(): void {
		$this->assertSame( 404, $this->stop( 3 )->get_status() );
	}

	public function test_recording_a_verdict_returns_the_client_view(): void {
		$stored = false;
		Functions\when( 'get_option' )->alias( static fn( $n, $d = false ) => false === $stored ? $d : $stored );
		Functions\when( 'update_option' )->alias(
			static function ( $n, $v ) use ( &$stored ) {
				$stored = $v;
				return true;
			}
		);
		$request = new \WP_REST_Request( 'POST' );
		$request->set_body_params( [ 'verdict' => 'buffered' ] );
		$response = ( new StreamingRestController() )->record_capability( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'auto', $response->data['mode'] );
		$this->assertSame( 1, $stored['streak'] );
	}
}
