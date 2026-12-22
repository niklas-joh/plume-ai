<?php
/**
 * Unit tests for the route that stores the connection choice.
 *
 * @package Plume\Tests\Unit\Admin
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Admin\ConnectionRestController;
use Plume\Core\Connection;
use Plume\Proxy\SiteRegistration;

/**
 * Covers the permission check, the arguments, and what the callback does.
 */
class ConnectionRestControllerTest extends TestCase {

	/**
	 * Option store behind the option stubs.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = [];

	/**
	 * What the consent and usage event stand-ins were called with, in order.
	 *
	 * @var array<int, array<int, mixed>>
	 */
	private array $calls = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->options = [];
		$this->calls   = [];
		Functions\when( '__' )->returnArg();
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'get_option' )->alias( fn( $key, $fallback = false ) => $this->options[ $key ] ?? $fallback );
		Functions\when( 'update_option' )->alias(
			function ( $key, $value ) {
				$this->options[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( $key ) {
				unset( $this->options[ $key ] );
				return true;
			}
		);
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'rest_sanitize_boolean' )->alias( 'boolval' );
		\Patchwork\redefine(
			'Plume\Telemetry\Consent::set',
			function ( string $value, string $source ) {
				$this->calls[] = [ 'consent', $value, $source ];
				return true;
			}
		);
		\Patchwork\redefine(
			'Plume\Telemetry\Telemetry::record',
			function ( string $event, array $props = [] ) {
				$this->calls[] = [ 'event', $event, $props ];
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Make register() answer without any request.
	 *
	 * @param string|\WP_Error $result What register() returns.
	 */
	private function registration_answers( string|\WP_Error $result ): void {
		\Patchwork\redefine(
			'Plume\Proxy\SiteRegistration::register',
			function () use ( $result ) {
				// The choice must be stored before anything is sent.
				$this->calls[] = [ 'register', Connection::get() ];
				if ( is_string( $result ) ) {
					$this->options[ SiteRegistration::OPTION_TOKEN ] = $result;
				}
				return $result;
			}
		);
	}

	/**
	 * Run the callback.
	 *
	 * @param array<string, mixed> $params Request parameters.
	 * @return array<string, mixed>
	 */
	private function save( array $params ): array {
		$request = new \WP_REST_Request();
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$response = ConnectionRestController::save( $request );
		$this->assertSame( 200, $response->get_status() );
		return $response->get_data();
	}

	public function test_permission_refuses_without_manage_options(): void {
		Functions\when( 'current_user_can' )->justReturn( false );

		$result = ConnectionRestController::check_permission();

		$this->assertSame( 'rest_forbidden', $result->get_error_code() );
		$this->assertSame( [ 'status' => 403 ], $result->get_error_data() );
	}

	public function test_permission_allows_an_administrator(): void {
		Functions\expect( 'current_user_can' )->once()->with( 'manage_options' )->andReturn( true );

		$this->assertTrue( ConnectionRestController::check_permission() );
	}

	public function test_route_is_required_and_checked_against_the_known_routes(): void {
		$args = [];
		Functions\expect( 'register_rest_route' )->once()->andReturnUsing(
			function ( $ns, $route, $definition ) use ( &$args ) {
				$this->assertSame( 'plume/v1', $ns );
				$this->assertSame( '/connection', $route );
				$args = $definition['args'];
				return true;
			}
		);

		ConnectionRestController::register_routes();

		$this->assertTrue( $args['route']['required'] );
		$this->assertSame( Connection::ROUTES, $args['route']['enum'] );
		// A sanitize_callback without rest_validate_request_arg would switch off the enum check.
		$this->assertArrayNotHasKey( 'sanitize_callback', $args['route'] );
		$this->assertSame( 'boolean', $args['share_usage']['type'] );
		$this->assertFalse( $args['share_usage']['required'] );
	}

	public function test_stores_the_choice_then_registers(): void {
		$this->registration_answers( 'tok' );
		Actions\expectDone( 'plume_connection_chosen' )->once()->with( 'managed' );

		$data = $this->save( [ 'route' => 'managed' ] );

		$this->assertSame(
			[
				'route'   => 'managed',
				'status'  => 'ready',
				'message' => '',
			],
			$data
		);
		$this->assertSame( [ 'register', 'managed' ], $this->calls[0] );
		$this->assertContains( [ 'event', 'onboarding_done', [ 'route' => 'managed' ] ], $this->calls );
	}

	/**
	 * Answer the connected provider's one check, and fail on any registration.
	 *
	 * @param bool $ready Whether the provider can write text.
	 */
	private function connected_provider_answers( bool $ready ): void {
		\Patchwork\redefine( 'Plume\Providers\ProviderFactory::check_connected_provider', fn() => $ready );
		\Patchwork\redefine(
			'Plume\Proxy\SiteRegistration::register',
			function () {
				$this->fail( 'Choosing the WordPress AI provider must not contact the service.' );
			}
		);
	}

	public function test_the_connected_route_is_stored_without_registering(): void {
		$this->connected_provider_answers( true );
		Actions\expectDone( 'plume_connection_chosen' )->once()->with( 'connected' );

		$data = $this->save( [ 'route' => 'connected', 'share_usage' => false ] );

		$this->assertSame(
			[
				'route'   => 'connected',
				'status'  => 'ready',
				'message' => '',
			],
			$data
		);
		$this->assertSame( 'connected', Connection::get() );
		$this->assertContains( [ 'event', 'onboarding_done', [ 'route' => 'connected' ] ], $this->calls );
	}

	public function test_changing_the_route_drops_the_answer_kept_for_the_other_one(): void {
		$this->options['plume_wp_ai_text_available'] = [ 'at' => time(), 'ok' => false ];
		$this->registration_answers( 'tok' );

		$this->save( [ 'route' => 'managed' ] );

		$this->assertArrayNotHasKey( 'plume_wp_ai_text_available', $this->options );
	}

	public function test_a_connected_provider_that_is_not_ready_is_refused_and_nothing_is_stored(): void {
		$this->connected_provider_answers( false );
		Actions\expectDone( 'plume_connection_chosen' )->never();

		$data = $this->save( [ 'route' => 'connected', 'share_usage' => true ] );

		$this->assertSame( 'refused', $data['status'] );
		$this->assertSame( 'Claude is not ready to use through WordPress yet. Check Settings → Connectors in WordPress, then try again.', $data['message'] );
		$this->assertSame( [], $this->options );
		$this->assertSame( [], $this->calls );
	}

	public function test_a_registered_site_is_not_registered_again(): void {
		$this->options[ SiteRegistration::OPTION_TOKEN ] = 'tok';
		\Patchwork\redefine(
			'Plume\Proxy\SiteRegistration::register',
			function () {
				$this->fail( 'register() must not run for a registered site.' );
			}
		);

		$this->assertSame( 'ready', $this->save( [ 'route' => 'managed' ] )['status'] );
	}

	public function test_a_permanent_failure_is_unreachable_and_keeps_the_choice(): void {
		$this->registration_answers(
			new \WP_Error(
				'site_unreachable',
				'Could not reach this site.',
				[
					'permanent' => true,
					'reason'    => 'network_error',
				]
			)
		);
		$log = ini_set( 'error_log', '/dev/null' );

		$data = $this->save( [ 'route' => 'managed' ] );
		ini_set( 'error_log', (string) $log );

		$this->assertSame( 'unreachable', $data['status'] );
		$this->assertSame( 'Could not reach this site.', $data['message'] );
		$this->assertSame( 'managed', Connection::get() );
	}

	public function test_any_other_failure_is_retry(): void {
		$this->registration_answers( new \WP_Error( 'http_request_failed', 'offline' ) );
		$log = ini_set( 'error_log', '/dev/null' );

		$data = $this->save( [ 'route' => 'managed' ] );
		ini_set( 'error_log', (string) $log );

		$this->assertSame( 'retry', $data['status'] );
		$this->assertSame( '', $data['message'] );
		$this->assertSame( 'managed', Connection::get() );
	}

	/**
	 * @dataProvider usage_answers
	 *
	 * @param mixed                  $sent     share_usage in the request, or null when absent.
	 * @param array<int, mixed>|null $expected Consent call, or null for none.
	 */
	public function test_the_usage_answer_is_recorded_only_when_it_was_given( mixed $sent, ?array $expected ): void {
		$this->registration_answers( 'tok' );

		$this->save( null === $sent ? [ 'route' => 'managed' ] : [ 'route' => 'managed', 'share_usage' => $sent ] );

		$consent = array_values( array_filter( $this->calls, fn( $call ) => 'consent' === $call[0] ) );
		$this->assertSame( null === $expected ? [] : [ $expected ], $consent );
	}

	/**
	 * @return array<string, array{0: mixed, 1: array<int, mixed>|null}>
	 */
	public static function usage_answers(): array {
		return [
			'yes'    => [ true, [ 'consent', 'yes', 'onboarding' ] ],
			'no'     => [ false, [ 'consent', 'no', 'onboarding' ] ],
			'absent' => [ null, null ],
		];
	}
}
