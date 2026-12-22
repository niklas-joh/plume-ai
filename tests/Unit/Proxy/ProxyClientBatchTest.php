<?php
/**
 * Unit tests for ProxyClient's batch jobs: submitting one, polling one, and what never reaches the meters.
 *
 * @package Plume\Tests\Unit\Proxy
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Proxy;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use Plume\Providers\HttpTimeout;
use Plume\Providers\ManagedCatalogue;
use Plume\Proxy\ProxyClient;
use Plume\Proxy\SiteRegistration;
use Plume\Background\BackgroundScope;
use Plume\Tests\Helpers\WpdbStubFactory;

/**
 * A job goes to its own address, only in a run's step and only when the Worker said batch is on. A poll
 * works whatever the flags say now, maps on the Worker's code and never on its text, and never writes a meter.
 *
 * @since NEXT_VERSION
 */
class ProxyClientBatchTest extends TestCase {

	private const MESSAGES = [ [ 'role' => 'user', 'content' => 'hi' ] ];
	private const JOB      = '0b7c1f2e-3d4a-4e5b-8c9d-0123456789ab';
	private const SECRET   = 'WORKER TEXT THAT MUST NOT BE SHOWN';

	/**
	 * Requests the test made, as [ method, url, args ].
	 *
	 * @var array<int, array{0: string, 1: string, 2: array<string, mixed>}>
	 */
	private array $sent = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->sent = [];
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'delete_option' )->justReturn( true );
		Functions\when( 'get_option' )->alias(
			static fn( $key, $fallback = false ) => SiteRegistration::OPTION_TOKEN === $key ? 'test-token' : $fallback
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
	 * Make the cached catalogue say what the Worker said about the lane and batch.
	 *
	 * @param bool $lane  Whether `/v1/config` reported the lane.
	 * @param bool $batch Whether it reported batch.
	 * @return void
	 */
	private function catalogue( bool $lane, bool $batch ): void {
		Functions\when( 'get_transient' )->alias(
			static function ( $key ) use ( $lane, $batch ) {
				if ( 0 !== strpos( (string) $key, ManagedCatalogue::TRANSIENT_PREFIX ) ) {
					return false;
				}
				return [
					'enabled_providers' => [ 'claude' ],
					'models'            => [],
					'default_models'    => [],
					'streaming'         => false,
					'background'        => $lane,
					'batch'             => $batch && $lane,
				];
			}
		);
	}

	/**
	 * Make the Worker answer every POST and GET, and note what was sent.
	 *
	 * @param int                  $code HTTP status.
	 * @param array<string, mixed> $body Decoded body.
	 * @return void
	 */
	private function reply( int $code, array $body ): void {
		$this->answer( [], $code, json_encode( $body ) );
	}

	/**
	 * Make the Worker answer with raw text, so a body that is not JSON can be tested.
	 *
	 * @param array<string, mixed>|\WP_Error $response Value the HTTP API returns.
	 * @param int                            $code     HTTP status.
	 * @param string                         $raw      Raw body.
	 * @return void
	 */
	private function answer( $response, int $code, string $raw ): void {
		$record = function ( string $method ) use ( $response ) {
			return function ( $url, $args = [] ) use ( $method, $response ) {
				$this->sent[] = [ $method, (string) $url, (array) $args ];
				return $response;
			};
		};
		Functions\when( 'wp_remote_post' )->alias( $record( 'POST' ) );
		Functions\when( 'wp_remote_get' )->alias( $record( 'GET' ) );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( $code );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( $raw );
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

	/**
	 * Submit as a run's step would.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	private function submit(): array|\WP_Error {
		return ProxyClient::submit_job( self::MESSAGES, 'generator', [ 'max_tokens' => 900, 'timeout' => 5 ] );
	}

	// ── submit_job ──────────────────────────────────────────────────────────────

	public function test_a_job_goes_to_its_own_address_with_the_run_id_and_no_stream(): void {
		$this->catalogue( true, true );
		$this->reply( 202, [ 'job_id' => self::JOB, 'state' => 'pending', 'retry_after' => 180 ] );

		BackgroundScope::enter( 42 );
		$result = $this->submit();

		$this->assertSame( [ 'job_id' => self::JOB, 'retry_after' => 180 ], $result );
		$this->assertCount( 1, $this->sent, 'one request, and never a retry' );
		[ $method, $url, $args ] = $this->sent[0];
		$this->assertSame( 'POST', $method );
		$this->assertStringEndsWith( '/v1/chat/background/jobs', $url );
		$body = json_decode( $args['body'], true );
		$this->assertSame( '42', $body['run_id'] );
		$this->assertArrayNotHasKey( 'stream', $body );
		$this->assertSame( 60, $args['timeout'], 'the caller\'s own timeout never shortens it below the Worker\'s 30 second limit' );
		$this->assertSame( 'Bearer test-token', $args['headers']['Authorization'] );
	}

	public function test_a_job_body_is_byte_for_byte_the_body_the_synchronous_lane_gets(): void {
		$this->catalogue( true, true );
		$this->reply( 200, [ 'content' => 'x' ] );
		BackgroundScope::enter( 42 );
		$options = [ 'model' => 'claude-sonnet-4-6', 'max_tokens' => 700, 'system' => 'You are kind.', 'tools' => [ [ 'name' => 'a' ] ], 'tool_choice' => 'any', 'timeout' => 45 ];

		ProxyClient::chat( self::MESSAGES, 'chat', $options );
		$this->reply( 202, [ 'job_id' => self::JOB, 'retry_after' => 180 ] );
		ProxyClient::submit_job( self::MESSAGES, 'chat', $options );

		$this->assertCount( 2, $this->sent );
		$this->assertStringEndsWith( '/v1/chat/background', $this->sent[0][1] );
		$this->assertSame( $this->sent[0][2]['body'], $this->sent[1][2]['body'] );
	}

	public function test_nothing_is_sent_outside_a_runs_step(): void {
		$this->catalogue( true, true );
		$this->reply( 202, [ 'job_id' => self::JOB ] );

		$result = $this->submit();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'background_unavailable', $result->get_error_code() );
		$this->assertSame( [], $this->sent );
	}

	/**
	 * @dataProvider flags_that_are_not_both_on
	 * @param bool $lane  Whether the lane is on.
	 * @param bool $batch Whether batch is on.
	 */
	public function test_nothing_is_sent_unless_the_worker_said_batch_is_on( bool $lane, bool $batch ): void {
		$this->catalogue( $lane, $batch );
		$this->reply( 202, [ 'job_id' => self::JOB ] );

		BackgroundScope::enter( 42 );
		$result = $this->submit();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'background_batch_unavailable', $result->get_error_code() );
		$this->assertSame( [], $this->sent );
	}

	/**
	 * @return array<string, array{bool, bool}>
	 */
	public static function flags_that_are_not_both_on(): array {
		return [
			'batch off'            => [ true, false ],
			'lane off, batch on'   => [ false, true ],
			'both off'             => [ false, false ],
		];
	}

	/**
	 * @dataProvider retry_figures
	 * @param mixed $given    What the Worker sent.
	 * @param int   $expected What Plume uses.
	 */
	public function test_retry_after_is_kept_between_three_minutes_and_an_hour( mixed $given, int $expected ): void {
		$this->catalogue( true, true );
		$body = [ 'job_id' => self::JOB ];
		if ( null !== $given ) {
			$body['retry_after'] = $given;
		}
		$this->reply( 202, $body );

		BackgroundScope::enter( 42 );

		$this->assertSame( $expected, $this->submit()['retry_after'] );
	}

	/**
	 * @return array<string, array{mixed, int}>
	 */
	public static function retry_figures(): array {
		return [
			'missing'       => [ null, 180 ],
			'too short'     => [ 5, 180 ],
			'in range'      => [ 600, 600 ],
			'too long'      => [ 99999, 3600 ],
			'numeric text'  => [ '900', 900 ],
			'not a number'  => [ 'soon', 180 ],
			'negative'      => [ -50, 180 ],
		];
	}

	/**
	 * @dataProvider bad_job_ids
	 * @param mixed $id What the Worker sent as the job id.
	 */
	public function test_a_2xx_without_a_valid_job_id_is_a_service_error_that_may_have_made_a_job( mixed $id ): void {
		$this->catalogue( true, true );
		$body = [ 'state' => 'pending' ];
		if ( null !== $id ) {
			$body['job_id'] = $id;
		}
		$this->reply( 202, $body );

		BackgroundScope::enter( 42 );
		$result = $this->submit();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'service_error', $result->get_error_code() );
		$this->assertSame( [ 'uncertain' => true ], $result->get_error_data() );
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function bad_job_ids(): array {
		return [
			'missing'                 => [ null ],
			'empty'                   => [ '' ],
			'not a uuid'              => [ 'job-1' ],
			'upper case'              => [ strtoupper( self::JOB ) ],
			'trailing newline'        => [ self::JOB . "\n" ],
			'a number'                => [ 123456 ],
			'a list'                  => [ [ self::JOB ] ],
			'too long'                => [ self::JOB . 'ab' ],
		];
	}

	public function test_a_bare_404_is_a_worker_without_the_jobs_address(): void {
		$this->catalogue( true, true );
		$this->reply( 404, [ 'error' => self::SECRET ] );

		BackgroundScope::enter( 42 );
		$result = $this->submit();

		$this->assertSame( 'background_batch_unavailable', $result->get_error_code() );
		$this->assertStringNotContainsString( self::SECRET, $result->get_error_message() );
		$this->assertNull( $result->get_error_data() );
	}

	/**
	 * @dataProvider job_refusals
	 * @param int    $status HTTP status of the refusal.
	 * @param string $code   The Worker's code.
	 * @param string $kept   The code Plume keeps.
	 */
	public function test_each_refusal_keeps_its_code_and_never_shows_the_workers_text( int $status, string $code, string $kept ): void {
		$this->catalogue( true, true );
		$this->meters_must_stay_still();
		$this->reply( $status, [ 'error' => self::SECRET, 'code' => $code, 'used' => 80, 'credits_month' => gmdate( 'Y-m' ) ] );

		BackgroundScope::enter( 42 );
		$result = $this->submit();

		$this->assertSame( $kept, $result->get_error_code() );
		$this->assertStringNotContainsString( self::SECRET, $result->get_error_message() );
		$this->assertNull( $result->get_error_data(), 'a refusal is a certain answer: nothing was accepted' );
	}

	/**
	 * @return array<string, array{int, string, string}>
	 */
	public static function job_refusals(): array {
		return [
			'three jobs pending'      => [ 429, 'background_jobs_limit', 'background_jobs_limit' ],
			'uncharged jobs capped'   => [ 429, 'background_unbilled_limit', 'background_unbilled_limit' ],
			'batch switched off'      => [ 503, 'background_batch_unavailable', 'background_batch_unavailable' ],
			'job not found'           => [ 404, 'background_job_not_found', 'background_job_not_found' ],
			'run limit'               => [ 429, 'background_run_limit', 'background_run_limit' ],
			'allowance used up'       => [ 429, 'background_budget_exhausted', 'background_budget_exhausted' ],
			'lane off'                => [ 503, 'background_unavailable', 'background_unavailable' ],
			'bad run id'              => [ 400, 'background_run_required', 'background_run_required' ],
			'an unknown code'         => [ 503, 'background_made_up', 'background_unavailable' ],
			'a code that is not one'  => [ 503, 'background_' . 'x', 'background_unavailable' ],
		];
	}

	/**
	 * @dataProvider unmapped_failures
	 * @param int                  $status HTTP status.
	 * @param array<string, mixed> $body   Worker body.
	 * @param bool                 $uncertain Whether the job may exist.
	 */
	public function test_any_other_failure_carries_plumes_words_only( int $status, array $body, bool $uncertain ): void {
		$this->catalogue( true, true );
		$this->meters_must_stay_still();
		$this->reply( $status, $body + [ 'error' => self::SECRET ] );

		BackgroundScope::enter( 42 );
		$result = $this->submit();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringNotContainsString( self::SECRET, $result->get_error_message() );
		$this->assertSame( $uncertain ? [ 'uncertain' => true ] : null, $result->get_error_data() );
	}

	/**
	 * @return array<string, array{int, array<string, mixed>, bool}>
	 */
	public static function unmapped_failures(): array {
		return [
			'400 with no code'        => [ 400, [], false ],
			'403 with a code'         => [ 403, [ 'code' => 'forbidden' ], false ],
			'429 without a code'      => [ 429, [], false ],
			'401'                     => [ 401, [], false ],
			'provider unavailable'    => [ 503, [ 'code' => 'provider_unavailable' ], false ],
			'500 without a code'      => [ 500, [], true ],
			'502 without a code'      => [ 502, [], true ],
			'500 with internal_error' => [ 500, [ 'code' => 'internal_error' ], true ],
		];
	}

	public function test_a_timeout_may_have_made_a_job_and_is_never_retried(): void {
		$this->catalogue( true, true );
		$this->answer( new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ), 0, '' );

		BackgroundScope::enter( 42 );
		$result = $this->submit();

		$this->assertSame( HttpTimeout::ERROR_CODE, $result->get_error_code() );
		$this->assertSame( [ 'uncertain' => true ], $result->get_error_data() );
		$this->assertCount( 1, $this->sent );
	}

	public function test_a_dropped_connection_may_have_made_a_job_too(): void {
		$this->catalogue( true, true );
		$this->answer( new \WP_Error( 'http_request_failed', 'cURL error 56: Recv failure' ), 0, '' );

		BackgroundScope::enter( 42 );
		$result = $this->submit();

		$this->assertSame( 'service_error', $result->get_error_code() );
		$this->assertSame( [ 'uncertain' => true ], $result->get_error_data() );
		$this->assertStringNotContainsString( 'cURL', $result->get_error_message() );
	}

	public function test_submitting_never_writes_a_meter(): void {
		$this->catalogue( true, true );
		$this->meters_must_stay_still();
		$this->reply( 202, [ 'job_id' => self::JOB, 'credits_charged' => 7, 'credits_used' => 70, 'credits_month' => gmdate( 'Y-m' ) ] );

		BackgroundScope::enter( 42 );

		$this->assertSame( self::JOB, $this->submit()['job_id'] );
	}

	public function test_a_site_that_is_not_registered_sends_nothing(): void {
		$this->catalogue( true, true );
		Functions\when( 'get_option' )->alias( static fn( $key, $fallback = false ) => $fallback );
		$this->reply( 202, [ 'job_id' => self::JOB ] );

		BackgroundScope::enter( 42 );
		$result = $this->submit();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( [], $this->sent );
	}

	// ── poll_job ────────────────────────────────────────────────────────────────

	/**
	 * Poll as a run's step would.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	private function poll(): array|\WP_Error {
		return ProxyClient::poll_job( self::JOB );
	}

	/**
	 * @dataProvider unusable_ids
	 * @param string $id Something that is not a job id.
	 */
	public function test_an_id_that_is_not_a_job_id_is_never_sent( string $id ): void {
		$this->catalogue( true, true );
		$this->reply( 200, [ 'state' => 'pending' ] );

		BackgroundScope::enter( 42 );
		$result = ProxyClient::poll_job( $id );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'background_job_not_found', $result->get_error_code() );
		$this->assertSame( [], $this->sent );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function unusable_ids(): array {
		return [
			'empty'             => [ '' ],
			'a path'            => [ '../../v1/config' ],
			'upper case'        => [ strtoupper( self::JOB ) ],
			'trailing newline'  => [ self::JOB . "\n" ],
			'a query'           => [ self::JOB . '?x=1' ],
			'one character off' => [ substr( self::JOB, 0, -1 ) ],
		];
	}

	public function test_a_poll_outside_a_runs_step_is_never_sent(): void {
		$this->catalogue( true, true );
		$this->reply( 200, [ 'state' => 'pending' ] );

		$result = $this->poll();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( [], $this->sent );
	}

	public function test_a_poll_goes_to_the_job_address_with_the_token_and_a_size_limit(): void {
		$this->catalogue( true, true );
		$this->reply( 200, [ 'state' => 'pending', 'retry_after' => 180 ] );

		BackgroundScope::enter( 42 );
		$this->poll();

		[ $method, $url, $args ] = $this->sent[0];
		$this->assertSame( 'GET', $method );
		$this->assertStringEndsWith( '/v1/chat/background/jobs/' . self::JOB, $url );
		$this->assertSame( 'Bearer test-token', $args['headers']['Authorization'] );
		$this->assertSame( 60, $args['timeout'] );
		$this->assertGreaterThan( 0, $args['limit_response_size'] );
	}

	public function test_a_job_already_submitted_is_still_collected_with_the_lane_and_batch_switched_off(): void {
		$this->catalogue( false, false );
		$this->reply( 200, [ 'state' => 'succeeded', 'content' => 'Hello', 'credits_charged' => 5, 'model' => 'claude-sonnet-4-6' ] );

		BackgroundScope::enter( 42 );
		$result = $this->poll();

		$this->assertSame( 'succeeded', $result['state'] );
		$this->assertCount( 1, $this->sent );
	}

	/**
	 * @dataProvider retry_figures
	 * @param mixed $given    What the Worker sent.
	 * @param int   $expected What Plume uses.
	 */
	public function test_a_pending_job_keeps_the_workers_retry_between_the_limits( mixed $given, int $expected ): void {
		$this->catalogue( true, true );
		$body = [ 'state' => 'pending' ];
		if ( null !== $given ) {
			$body['retry_after'] = $given;
		}
		$this->reply( 200, $body );

		BackgroundScope::enter( 42 );

		$this->assertSame( [ 'state' => 'pending', 'retry_after' => $expected ], $this->poll() );
	}

	public function test_a_finished_job_returns_its_reply_and_writes_no_meter(): void {
		$this->catalogue( true, true );
		$this->meters_must_stay_still();
		$reply = [
			'state'           => 'succeeded',
			'content'         => 'The post',
			'usage'           => [ 'input_tokens' => 10, 'output_tokens' => 20 ],
			'credits_charged' => 5,
			'model'           => 'claude-sonnet-4-6',
			'credits_used'    => 70,
			'credits_month'   => gmdate( 'Y-m' ),
		];
		$this->reply( 200, $reply );

		BackgroundScope::enter( 42 );
		$result = $this->poll();

		$this->assertSame( $reply, $result );
	}

	/**
	 * @dataProvider credit_figures
	 * @param mixed $given    What the Worker sent as `credits_charged`.
	 * @param int   $expected What Plume counts.
	 */
	public function test_credits_are_clamped_before_they_are_cast_on_every_finished_answer( mixed $given, int $expected ): void {
		$this->catalogue( true, true );
		BackgroundScope::enter( 42 );

		$this->reply( 200, [ 'state' => 'succeeded', 'content' => 'x', 'credits_charged' => $given ] );
		$this->assertSame( $expected, $this->poll()['credits_charged'] );

		foreach ( [ 'refused', 'failed', 'expired' ] as $state ) {
			$this->reply( 200, [ 'state' => $state, 'code' => 'job_expired', 'credits_charged' => $given ] );
			$this->assertSame( $expected, $this->poll()['credits_charged'], $state );
		}
	}

	/**
	 * @return array<string, array{mixed, int}>
	 */
	public static function credit_figures(): array {
		return [
			'normal'          => [ 5, 5 ],
			'zero'            => [ 0, 0 ],
			'negative'        => [ -4, 0 ],
			'numeric text'    => [ '12', 12 ],
			'the largest'     => [ 240, 240 ],
			'just over'       => [ 241, 240 ],
			'huge'            => [ 9.9e99, 240 ],
			'huge as text'    => [ '1e99', 240 ],
			'not a number'    => [ 'lots', 0 ],
			'a list'          => [ [ 5 ], 0 ],
			'null'            => [ null, 0 ],
		];
	}

	public function test_the_credit_cap_is_the_workers_monthly_background_allowance_for_pro(): void {
		$worker = (string) file_get_contents( dirname( __DIR__, 3 ) . '/plume-proxy/src/credits.ts' );

		$this->assertSame( 1, preg_match( '/BACKGROUND_PRO_MONTHLY_CREDITS\s*=\s*(\d+)/', $worker, $m ) );
		$this->assertSame( (int) $m[1], ProxyClient::MAX_JOB_CREDITS );
	}

	public function test_a_settled_job_polled_inside_the_workers_gap_has_no_content_and_adds_no_credits(): void {
		$this->catalogue( true, true );
		$this->reply( 200, [ 'state' => 'succeeded', 'credits_charged' => 5, 'retry_after' => 120 ] );

		BackgroundScope::enter( 42 );
		$result = $this->poll();

		$this->assertSame( [ 'state' => 'pending', 'retry_after' => 180 ], $result );
		$this->assertArrayNotHasKey( 'credits_charged', $result );
	}

	public function test_an_empty_string_of_content_is_still_an_answer_and_carries_its_credits(): void {
		$this->catalogue( true, true );
		$this->reply( 200, [ 'state' => 'succeeded', 'content' => '', 'credits_charged' => 5 ] );

		BackgroundScope::enter( 42 );
		$result = $this->poll();

		$this->assertSame( 'succeeded', $result['state'] );
		$this->assertSame( '', $result['content'] );
		$this->assertSame( 5, $result['credits_charged'] );
	}

	/**
	 * @dataProvider ended_jobs
	 * @param string $state    The Worker's state.
	 * @param string $code     The Worker's code.
	 * @param string $kept     The code Plume keeps.
	 * @param int    $credits  What the Worker charged.
	 */
	public function test_a_job_that_ended_without_a_reply_keeps_only_a_known_code_and_its_credits( string $state, string $code, string $kept, int $credits ): void {
		$this->catalogue( true, true );
		$this->reply( 200, [ 'state' => $state, 'code' => $code, 'credits_charged' => $credits, 'error' => self::SECRET ] );

		BackgroundScope::enter( 42 );
		$result = $this->poll();

		$this->assertSame( [ 'state' => $state, 'code' => $kept, 'credits_charged' => $credits ], $result );
	}

	/**
	 * @return array<string, array{string, string, string, int}>
	 */
	public static function ended_jobs(): array {
		return [
			'refused'                          => [ 'refused', 'job_refused', 'job_refused', 0 ],
			'expired'                          => [ 'expired', 'job_expired', 'job_expired', 0 ],
			'expired after it had settled'     => [ 'expired', 'job_expired', 'job_expired', 5 ],
			'empty answer'                     => [ 'failed', 'empty_answer', 'empty_answer', 0 ],
			'no result'                        => [ 'failed', 'job_no_result', 'job_no_result', 0 ],
			'not submitted'                    => [ 'failed', 'job_not_submitted', 'job_not_submitted', 0 ],
			'errored batch'                    => [ 'failed', 'job_errored', 'job_errored', 0 ],
			'cancelled batch'                  => [ 'failed', 'job_canceled', 'job_canceled', 0 ],
			'an unknown code'                  => [ 'failed', 'job_made_up', 'job_failed', 0 ],
			'text that looks like a sentence'  => [ 'failed', 'Something went wrong', 'job_failed', 0 ],
		];
	}

	/**
	 * @dataProvider lost_jobs
	 * @param array<string, mixed> $body What the Worker sent with its 404.
	 */
	public function test_a_404_ends_the_wait_with_or_without_a_code( array $body ): void {
		$this->catalogue( true, true );
		$this->reply( 404, $body + [ 'error' => self::SECRET ] );

		BackgroundScope::enter( 42 );
		$result = $this->poll();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'background_job_not_found', $result->get_error_code() );
		$this->assertStringNotContainsString( self::SECRET, $result->get_error_message() );
	}

	/**
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function lost_jobs(): array {
		return [
			'with its code' => [ [ 'code' => 'background_job_not_found' ] ],
			'bare'          => [ [] ],
		];
	}

	/**
	 * @dataProvider troubles_that_read_as_pending
	 * @param int    $status HTTP status.
	 * @param string $raw    Raw body.
	 */
	public function test_trouble_reaching_the_worker_reads_as_pending_after_the_shortest_wait( int $status, string $raw ): void {
		$this->catalogue( true, true );
		$this->answer( [], $status, $raw );

		BackgroundScope::enter( 42 );

		$this->assertSame( [ 'state' => 'pending', 'retry_after' => 180 ], $this->poll() );
	}

	/**
	 * @return array<string, array{int, string}>
	 */
	public static function troubles_that_read_as_pending(): array {
		return [
			'408'                    => [ 408, '' ],
			'425'                    => [ 425, '' ],
			'429'                    => [ 429, '{"code":"x"}' ],
			'500'                    => [ 500, '{"error":"boom"}' ],
			'503'                    => [ 503, '' ],
			'502 with html'          => [ 502, '<html>Bad gateway</html>' ],
			'a redirect'             => [ 302, '' ],
			'200 that is not json'   => [ 200, 'not json' ],
			'200 with no state'      => [ 200, '{"content":"x"}' ],
			'200 with an unknown state' => [ 200, '{"state":"working","retry_after":9999}' ],
			'200 with a list'        => [ 200, '[1,2]' ],
		];
	}

	public function test_a_timeout_or_a_transport_error_reads_as_pending(): void {
		$this->catalogue( true, true );
		$this->answer( new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ), 0, '' );

		BackgroundScope::enter( 42 );

		$this->assertSame( [ 'state' => 'pending', 'retry_after' => 180 ], $this->poll() );
	}

	public function test_a_401_clears_the_stale_token_and_reads_as_pending_so_the_next_check_uses_the_new_one(): void {
		$this->catalogue( true, true );
		$deleted = [];
		Functions\when( 'delete_option' )->alias(
			static function ( $key ) use ( &$deleted ) {
				$deleted[] = $key;
				return true;
			}
		);
		$this->reply( 401, [ 'error' => self::SECRET ] );

		BackgroundScope::enter( 42 );

		$this->assertSame( [ 'state' => 'pending', 'retry_after' => 180 ], $this->poll() );
		$this->assertSame( [ SiteRegistration::OPTION_TOKEN ], $deleted );
	}

	/**
	 * @dataProvider other_client_errors
	 * @param int $status HTTP status.
	 */
	public function test_any_other_4xx_ends_the_wait_as_a_failed_job_with_no_credits( int $status ): void {
		$this->catalogue( true, true );
		$this->reply( $status, [ 'error' => self::SECRET, 'code' => 'whatever' ] );

		BackgroundScope::enter( 42 );

		$this->assertSame( [ 'state' => 'failed', 'code' => 'job_failed', 'credits_charged' => 0 ], $this->poll() );
	}

	/**
	 * @return array<string, array{int}>
	 */
	public static function other_client_errors(): array {
		return [
			'400' => [ 400 ],
			'403' => [ 403 ],
			'410' => [ 410 ],
			'422' => [ 422 ],
		];
	}

	public function test_a_site_with_no_token_polls_nothing_and_reads_as_pending(): void {
		$this->catalogue( true, true );
		Functions\when( 'get_option' )->alias( static fn( $key, $fallback = false ) => $fallback );
		$this->reply( 200, [ 'state' => 'pending' ] );

		BackgroundScope::enter( 42 );
		$result = $this->poll();

		$this->assertSame( 'pending', $result['state'] );
		$this->assertSame( [], $this->sent );
	}

	public function test_no_error_from_a_poll_carries_the_workers_text(): void {
		$this->catalogue( true, true );
		BackgroundScope::enter( 42 );

		foreach ( [ 404, 401, 400, 500 ] as $status ) {
			$this->reply( $status, [ 'error' => self::SECRET, 'code' => 'x' ] );
			$result = $this->poll();
			$this->assertStringNotContainsString( self::SECRET, is_wp_error( $result ) ? $result->get_error_message() : (string) json_encode( $result ), (string) $status );
		}
	}

	// ── the id check ────────────────────────────────────────────────────────────

	public function test_only_a_lower_case_uuid_with_nothing_around_it_is_a_job_id(): void {
		$this->assertTrue( ProxyClient::is_job_id( self::JOB ) );
		$this->assertFalse( ProxyClient::is_job_id( self::JOB . "\n" ) );
		$this->assertFalse( ProxyClient::is_job_id( strtoupper( self::JOB ) ) );
		$this->assertFalse( ProxyClient::is_job_id( ' ' . self::JOB ) );
		$this->assertFalse( ProxyClient::is_job_id( 12345 ) );
		$this->assertFalse( ProxyClient::is_job_id( null ) );
		$this->assertFalse( ProxyClient::is_job_id( [ self::JOB ] ) );
	}
}
