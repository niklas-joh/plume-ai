<?php
/**
 * Unit tests for ProxyClient inside a background run: the lane address, the capability check and the credit meters.
 *
 * @package Plume\Tests\Unit\Proxy
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Proxy;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use Plume\Tests\Helpers\WorkerAnswers;
use Plume\Proxy\ProxyClient;
use Plume\Proxy\SiteRegistration;
use Plume\Background\BackgroundScope;
use Plume\Tests\Helpers\WpdbStubFactory;

/**
 * The scope the run engine sets decides the address. Nothing else does.
 *
 * @since NEXT_VERSION
 */
class ProxyClientBackgroundTest extends TestCase {

	private const MESSAGES = [ [ 'role' => 'user', 'content' => 'hi' ] ];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		\Plume\Tiers\WorkerConfig::reset_memo();
		\Brain\Monkey\Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		$stored = WorkerAnswers::remembered();
		Functions\when( 'get_option' )->alias(
			static fn( $key, $fallback = false ) => match ( $key ) {
				SiteRegistration::OPTION_TOKEN => 'test-token',
				'plume_worker_config'          => $stored,
				default                        => $fallback,
			}
		);
	}

	protected function tearDown(): void {
		while ( BackgroundScope::active() ) {
			BackgroundScope::leave();
		}
		global $wpdb;
		$wpdb = WpdbStubFactory::create(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		Monkey\tearDown();
		Mockery::close();
		parent::tearDown();
	}

	/**
	 * A registered site whose remembered /v1/config answer has these switches.
	 *
	 * @param bool $lane Whether `/v1/config` reported the lane.
	 * @return void
	 */
	private function catalogue( bool $lane ): void {
		$stored = WorkerAnswers::remembered( 'free', [ 'background' => $lane ] );
		Functions\when( 'get_option' )->alias(
			static fn( $key, $fallback = false ) => match ( $key ) {
				SiteRegistration::OPTION_TOKEN => 'test-token',
				'plume_worker_config' => $stored,
				default => $fallback,
			}
		);
	}

	/**
	 * Make the Worker answer.
	 *
	 * @param int                  $code HTTP status.
	 * @param array<string, mixed> $body Decoded body.
	 * @return void
	 */
	private function reply( int $code, array $body ): void {
		Functions\when( 'wp_remote_post' )->justReturn( [] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( $code );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( json_encode( $body ) );
	}

	/**
	 * Make the meters fail the test if anything writes to them.
	 *
	 * @return void
	 */
	private function meters_must_stay_still(): void {
		global $wpdb;
		$wpdb = Mockery::mock( \wpdb::class ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wpdb->shouldNotReceive( 'query' );
		Functions\expect( 'update_option' )->never();
		Functions\expect( 'add_user_meta' )->never();
	}

	public function test_a_call_in_the_scope_goes_to_the_lane_with_the_run_id_and_no_stream(): void {
		$this->catalogue( true );
		Functions\expect( 'wp_remote_post' )
			->once()
			->with(
				Mockery::on( static fn( $url ) => str_ends_with( (string) $url, '/v1/chat/background' ) ),
				Mockery::on(
					static function ( $args ) {
						$body = json_decode( $args['body'], true );
						return '42' === $body['run_id'] && ! array_key_exists( 'stream', $body ) && 'generator' === $body['feature'];
					}
				)
			)
			->andReturn( [] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( json_encode( [ 'content' => 'x', 'credits_charged' => 3 ] ) );

		BackgroundScope::enter( 42 );
		$result = ProxyClient::chat( self::MESSAGES, 'generator' );

		$this->assertIsArray( $result );
		$this->assertSame( 3, $result['credits_charged'] );
	}

	public function test_a_call_outside_the_scope_keeps_the_interactive_address_and_has_no_run_id(): void {
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\expect( 'wp_remote_post' )
			->once()
			->with(
				Mockery::on( static fn( $url ) => str_ends_with( (string) $url, '/v1/chat' ) ),
				Mockery::on( static fn( $args ) => ! array_key_exists( 'run_id', json_decode( $args['body'], true ) ) )
			)
			->andReturn( [] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( json_encode( [ 'content' => 'x' ] ) );

		$this->assertIsArray( ProxyClient::chat( self::MESSAGES, 'chat' ) );
	}

	public function test_nothing_is_sent_unless_the_worker_said_the_lane_is_on(): void {
		$this->catalogue( false );
		Functions\expect( 'wp_remote_post' )->never();

		BackgroundScope::enter( 42 );
		$result = ProxyClient::chat( self::MESSAGES, 'generator' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'background_unavailable', $result->get_error_code() );
	}

	public function test_streaming_is_never_used_in_the_scope(): void {
		$this->catalogue( true );
		Functions\expect( 'wp_remote_post' )->never();

		BackgroundScope::enter( 42 );
		$result = ProxyClient::chat_stream( self::MESSAGES, 'chat', [], 'claude', static function (): void {} );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'background_unavailable', $result->get_error_code() );
	}

	public function test_a_404_in_the_scope_means_a_worker_without_the_lane(): void {
		$this->catalogue( true );
		$this->reply( 404, [ 'error' => 'Not found' ] );

		BackgroundScope::enter( 42 );
		$result = ProxyClient::chat( self::MESSAGES, 'generator' );

		$this->assertSame( 'background_unavailable', $result->get_error_code() );
		$this->assertStringNotContainsString( 'Not found', $result->get_error_message() );
	}

	public function test_a_404_outside_the_scope_is_not_changed(): void {
		Functions\when( 'get_transient' )->justReturn( false );
		$this->reply( 404, [ 'error' => 'Not found' ] );

		$result = ProxyClient::chat( self::MESSAGES, 'chat' );

		$this->assertSame( 'service_error', $result->get_error_code() );
	}

	/**
	 * @dataProvider lane_refusals
	 * @param int    $status HTTP status of the refusal.
	 * @param string $code   The Worker's code.
	 */
	public function test_each_lane_refusal_keeps_its_code_and_never_touches_the_meters( int $status, string $code ): void {
		$this->catalogue( true );
		$this->meters_must_stay_still();
		// Even a body that carries site figures must not reach the meters.
		$this->reply( $status, [ 'error' => 'English text', 'code' => $code, 'used' => 80, 'credits_month' => gmdate( 'Y-m' ) ] );

		BackgroundScope::enter( 42 );
		$result = ProxyClient::chat( self::MESSAGES, 'generator' );

		$this->assertSame( $code, $result->get_error_code() );
		$this->assertStringNotContainsString( 'English text', $result->get_error_message() );
	}

	/**
	 * @return array<string, array{int, string}>
	 */
	public static function lane_refusals(): array {
		return [
			'allowance used up' => [ 429, 'background_budget_exhausted' ],
			'run limit'         => [ 429, 'background_run_limit' ],
			'runs limit'        => [ 429, 'background_runs_limit' ],
			'busy'              => [ 429, 'background_busy' ],
			'lane off'          => [ 503, 'background_unavailable' ],
			'bad run id'        => [ 400, 'background_run_required' ],
		];
	}

	public function test_an_unknown_background_code_becomes_the_general_unavailable_code(): void {
		$this->catalogue( true );
		$this->reply( 503, [ 'code' => 'background_' . str_repeat( 'x', 80 ) ] );

		BackgroundScope::enter( 42 );
		$result = ProxyClient::chat( self::MESSAGES, 'generator' );

		$this->assertSame( 'background_unavailable', $result->get_error_code() );
	}

	public function test_a_429_with_no_code_in_the_scope_does_not_move_the_site_figure(): void {
		$this->catalogue( true );
		$this->meters_must_stay_still();
		$this->reply( 429, [ 'error' => 'Rate limit exceeded', 'used' => 100, 'credits_month' => gmdate( 'Y-m' ) ] );

		BackgroundScope::enter( 42 );
		$result = ProxyClient::chat( self::MESSAGES, 'generator' );

		$this->assertSame( 'rate_limit_exceeded', $result->get_error_code() );
	}

	public function test_a_plain_503_outage_in_the_scope_keeps_the_ordinary_wording(): void {
		$this->catalogue( true );
		$this->reply( 503, [ 'error' => 'down', 'code' => 'provider_unavailable' ] );

		BackgroundScope::enter( 42 );
		$result = ProxyClient::chat( self::MESSAGES, 'generator' );

		$this->assertSame( 'provider_unavailable', $result->get_error_code() );
	}

	public function test_a_successful_call_in_the_scope_never_reaches_the_meters_whatever_the_reply_carries(): void {
		$this->catalogue( true );
		$this->meters_must_stay_still();
		$this->reply(
			200,
			[
				'content'         => 'hello',
				'credits_charged' => 5,
				'credits_used'    => 73,
				'credits_month'   => gmdate( 'Y-m' ),
			]
		);

		BackgroundScope::enter( 42 );
		$result = ProxyClient::chat( self::MESSAGES, 'generator' );

		$this->assertSame( 5, $result['credits_charged'], 'the run still counts what the call cost' );
	}
}
