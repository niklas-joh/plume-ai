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

	/**
	 * Option names written or deleted, in order.
	 *
	 * @var string[]
	 */
	private array $written = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->options = [];
		$this->calls   = [];
		$this->written = [];
		\Patchwork\redefine( 'Plume\Tiers\TierManager::get_user_tier', fn() => $this->options['tier_under_test'] ?? 'free' );
		Functions\when( '__' )->returnArg();
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'get_option' )->alias( fn( $key, $fallback = false ) => $this->options[ $key ] ?? $fallback );
		Functions\when( 'update_option' )->alias(
			function ( $key, $value ) {
				$this->options[ $key ] = $value;
				$this->written[]       = $key;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( $key ) {
				unset( $this->options[ $key ] );
				$this->written[] = $key;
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
		foreach ( [ 'CLAUDE_API_KEY', 'OPENAI_API_KEY' ] as $name ) {
			putenv( $name );
		}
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

	public function test_route_is_required_and_checked_against_the_known_routes(): void {
		$routes = [];
		Functions\when( 'register_rest_route' )->alias(
			function ( $ns, $route, $definition ) use ( &$routes ) {
				$this->assertSame( 'plume/v1', $ns );
				$routes[ $route ] = $definition;
				return true;
			}
		);

		ConnectionRestController::register_routes();
		$args = $routes['/connection'][1]['args'];

		$this->assertTrue( $args['route']['required'] );
		$this->assertSame( [ 'managed', 'connected', 'own_key' ], $args['route']['enum'] );
		// A sanitize_callback without rest_validate_request_arg would switch off the enum check.
		$this->assertArrayNotHasKey( 'sanitize_callback', $args['route'] );
		$this->assertSame( 'boolean', $args['share_usage']['type'] );
		$this->assertFalse( $args['share_usage']['required'] );
	}

	public function test_a_dismissed_notice_is_remembered_for_the_administrator(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\expect( 'update_user_meta' )->once()->with( 7, 'plume_own_key_notice', 'claude_2027-01' );
		$request = new \WP_REST_Request();
		$request->set_param( 'kind', 'claude' );

		$this->assertSame( [ 'dismissed' => true ], ConnectionRestController::dismiss_notice( $request )->get_data() );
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
	 * A site writing with its own Claude key, as `init` would have recorded it.
	 */
	private function writes_with_claude_key(): void {
		putenv( 'CLAUDE_API_KEY=k' );
		$this->options['plume_own_writer'] = 1;
	}

	/**
	 * A site that wrote with OpenAI, lost that key and waits, with a spare Claude key.
	 */
	private function waits_with_a_spare_claude_key(): void {
		putenv( 'CLAUDE_API_KEY=k' );
		$this->options['plume_own_writer']       = 1;
		$this->options['plume_default_provider'] = 'openai';
	}

	public function test_plume_credits_beside_a_saved_key_take_over_once_the_site_is_registered(): void {
		$this->writes_with_claude_key();
		$this->registration_answers( 'tok' );

		$data = $this->save( [ 'route' => 'managed' ] );

		$this->assertSame( 'ready', $data['status'] );
		$this->assertSame( 'claude', $this->options['plume_own_key_unused'] );
		$this->assertSame( 'native', $this->options['plume_text_route'] );
		$this->assertArrayNotHasKey( 'plume_own_writer', $this->options );
		$this->assertFalse( Connection::must_choose() );
	}

	public function test_a_choice_that_does_not_get_ready_leaves_the_saved_key_in_use(): void {
		$this->writes_with_claude_key();
		$this->registration_answers( new \WP_Error( 'http_request_failed', 'offline' ) );
		Actions\expectDone( 'plume_connection_chosen' )->never();
		$log = ini_set( 'error_log', '/dev/null' );

		$data = $this->save( [ 'route' => 'managed' ] );
		ini_set( 'error_log', (string) $log );

		$this->assertSame( 'retry', $data['status'] );
		$this->assertSame( 'Plume could not connect just now, so it keeps using your saved key.', $data['message'] );
		$this->assertArrayNotHasKey( 'plume_connection', $this->options );
		$this->assertArrayNotHasKey( 'plume_own_key_unused', $this->options );
		$this->assertSame( 1, $this->options['plume_own_writer'] );
		$this->assertSame( [], array_filter( $this->calls, fn( $call ) => 'event' === $call[0] ) );
	}

	public function test_a_choice_that_does_not_get_ready_puts_the_earlier_route_back(): void {
		$this->writes_with_claude_key();
		$this->options['plume_connection'] = 'connected';
		$this->registration_answers( new \WP_Error( 'http_request_failed', 'offline' ) );
		$log = ini_set( 'error_log', '/dev/null' );

		$this->save( [ 'route' => 'managed' ] );
		ini_set( 'error_log', (string) $log );

		$this->assertSame( 'connected', Connection::get() );
	}

	public function test_wordpress_beside_a_saved_key_sets_the_key_aside(): void {
		$this->writes_with_claude_key();
		$this->connected_provider_answers( true );

		$this->save( [ 'route' => 'connected' ] );

		$this->assertSame( 'connected', Connection::get() );
		$this->assertSame( 'claude', $this->options['plume_own_key_unused'] );
		$this->assertArrayNotHasKey( 'plume_own_writer', $this->options );
	}

	public function test_an_ollama_site_that_chooses_keeps_its_address_and_moves_to_claude(): void {
		$this->options['plume_own_writer']       = 1;
		$this->options['plume_default_provider'] = 'ollama';
		$this->options['plume_ollama_url']       = 'http://box:11434';
		$this->options['plume_chat_model']       = 'llama3.2';
		$this->connected_provider_answers( true );

		$this->save( [ 'route' => 'connected' ] );

		$this->assertSame( 'ollama', $this->options['plume_own_key_unused'] );
		$this->assertSame( 'claude', $this->options['plume_default_provider'] );
		$this->assertSame( '', $this->options['plume_chat_model'] );
		$this->assertSame( 'http://box:11434', $this->options['plume_ollama_url'] );
	}

	/**
	 * Text must never be free to move to another connected provider in between.
	 */
	public function test_text_is_kept_off_connected_providers_before_the_own_route_is_dropped(): void {
		$this->writes_with_claude_key();
		$this->registration_answers( 'tok' );

		$this->save( [ 'route' => 'managed' ] );

		$native = array_search( 'plume_text_route', $this->written, true );
		$writer = array_search( 'plume_own_writer', $this->written, true );
		$this->assertIsInt( $native );
		$this->assertIsInt( $writer );
		$this->assertLessThan( $writer, $native );
	}

	public function test_a_waiting_site_sets_a_spare_claude_key_aside(): void {
		$this->waits_with_a_spare_claude_key();
		$this->registration_answers( 'tok' );

		$this->save( [ 'route' => 'managed' ] );

		$this->assertSame( 'claude', $this->options['plume_own_key_unused'] );
		$this->assertSame( 'claude', $this->options['plume_default_provider'] );
		$this->assertSame( 'native', $this->options['plume_text_route'] );
		$this->assertArrayNotHasKey( 'plume_own_writer', $this->options );
	}

	public function test_a_waiting_site_keeps_its_choice_when_it_cannot_register_yet(): void {
		$this->waits_with_a_spare_claude_key();
		$this->registration_answers( new \WP_Error( 'http_request_failed', 'offline' ) );
		$log = ini_set( 'error_log', '/dev/null' );

		$data = $this->save( [ 'route' => 'managed' ] );
		ini_set( 'error_log', (string) $log );

		$this->assertSame( 'retry', $data['status'] );
		$this->assertSame( 'managed', Connection::get() );
		$this->assertArrayNotHasKey( 'plume_own_writer', $this->options );
		// Registering happened with the choice already stored.
		$this->assertContains( [ 'register', 'managed' ], $this->calls );
	}

	/**
	 * OpenAI and Gemini keys are not moved yet: the choice only says what happens to the rest.
	 */
	public function test_a_site_writing_with_openai_keeps_writing_with_it(): void {
		putenv( 'OPENAI_API_KEY=k' );
		$this->options['plume_own_writer']       = 1;
		$this->options['plume_default_provider'] = 'openai';
		$this->registration_answers( 'tok' );

		$this->save( [ 'route' => 'managed' ] );

		$this->assertSame( 'openai', $this->options['plume_default_provider'] );
		$this->assertSame( 1, $this->options['plume_own_writer'] );
		$this->assertSame( 'native', $this->options['plume_text_route'] );
	}

	public function test_a_key_for_images_only_keeps_text_on_plume_credits(): void {
		putenv( 'OPENAI_API_KEY=k' );
		$this->registration_answers( 'tok' );

		$this->save( [ 'route' => 'managed' ] );

		$this->assertSame( 'native', $this->options['plume_text_route'] );
		$this->assertArrayNotHasKey( 'plume_own_key_unused', $this->options );
	}

	public function test_a_site_without_any_key_still_lets_a_connected_provider_write_text(): void {
		$this->registration_answers( 'tok' );

		$this->save( [ 'route' => 'managed' ] );

		$this->assertArrayNotHasKey( 'plume_text_route', $this->options );
	}

	public function test_the_saved_key_comes_back_without_contacting_anyone(): void {
		putenv( 'CLAUDE_API_KEY=k' );
		$this->options['plume_own_key_unused'] = 'claude';
		$this->options['plume_connection']     = 'connected';
		$this->connected_provider_answers( false );

		$data = $this->save( [ 'route' => 'own_key' ] );

		$this->assertSame( 'ready', $data['status'] );
		$this->assertArrayNotHasKey( 'plume_own_key_unused', $this->options );
		$this->assertSame( 'connected', Connection::get() );
	}

	public function test_using_a_saved_key_that_is_gone_is_refused(): void {
		$data = $this->save( [ 'route' => 'own_key' ] );

		$this->assertSame( 'refused', $data['status'] );
		$this->assertSame( 'There is no saved key to use.', $data['message'] );
	}

	public function test_the_old_own_key_plan_is_not_moved_to_plume_credits(): void {
		$this->writes_with_claude_key();
		$this->options['tier_under_test'] = 'pro_byok';
		$this->registration_answers( 'tok' );

		$data = $this->save( [ 'route' => 'managed' ] );

		$this->assertSame( 'refused', $data['status'] );
		$this->assertArrayNotHasKey( 'plume_connection', $this->options );
		$this->assertArrayNotHasKey( 'plume_own_key_unused', $this->options );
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
