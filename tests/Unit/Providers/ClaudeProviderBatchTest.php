<?php
/**
 * Unit tests for the batch job methods of ClaudeProvider.
 *
 * @package Plume\Tests\Unit\Providers
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Providers;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use Plume\Providers\ClaudeProvider;
use Plume\Providers\CompletionRequest;
use Plume\Providers\ManagedCatalogue;
use Plume\Providers\ProviderException;
use Plume\Proxy\SiteRegistration;
use Plume\Background\BackgroundScope;
use Plume\Tests\Helpers\WpdbStubFactory;

/**
 * A provider that holds a key of its own never batches. On the managed route it submits and collects, and a failure
 * keeps the Worker's code and none of its text.
 *
 * @since NEXT_VERSION
 */
class ClaudeProviderBatchTest extends TestCase {

	private const JOB    = '0b7c1f2e-3d4a-4e5b-8c9d-0123456789ab';
	private const SECRET = 'WORKER TEXT THAT MUST NOT BE SHOWN';

	/**
	 * Requests made, as [ method, url ].
	 *
	 * @var array<int, array{0: string, 1: string}>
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
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'delete_option' )->justReturn( true );
		Functions\when( 'get_option' )->alias(
			static fn( $key, $fallback = false ) => SiteRegistration::OPTION_TOKEN === $key ? 'test-token' : $fallback
		);
		Functions\when( 'get_transient' )->alias(
			static fn( $key ) => 0 === strpos( (string) $key, ManagedCatalogue::TRANSIENT_PREFIX )
				? [
					'enabled_providers' => [ 'claude' ],
					'models'            => [],
					'default_models'    => [],
					'streaming'         => false,
					'background'        => true,
					'batch'             => true,
				]
				: false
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
	 * Make the Worker answer every request.
	 *
	 * @param int                  $code HTTP status.
	 * @param array<string, mixed> $body Decoded body.
	 * @return void
	 */
	private function reply( int $code, array $body ): void {
		$record = function ( string $method ) {
			return function ( $url ) use ( $method ) {
				$this->sent[] = [ $method, (string) $url ];
				return [];
			};
		};
		Functions\when( 'wp_remote_post' )->alias( $record( 'POST' ) );
		Functions\when( 'wp_remote_get' )->alias( $record( 'GET' ) );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( $code );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( (string) json_encode( $body ) );
	}

	/**
	 * A request for a post.
	 *
	 * @return CompletionRequest
	 */
	private function request(): CompletionRequest {
		return new CompletionRequest(
			messages: [
				[
					'role'    => 'user',
					'content' => 'hi',
				],
			],
			system:   'You are kind.',
			model:    'claude-sonnet-4-6',
			metadata: [ 'feature' => 'generator' ],
		);
	}

	public function test_a_provider_with_a_key_of_its_own_never_submits_a_job(): void {
		$this->reply( 202, [ 'job_id' => self::JOB ] );
		BackgroundScope::enter( 42 );

		try {
			( new ClaudeProvider( 'sk-ant-test' ) )->submit_job( $this->request() );
			$this->fail( 'A key of its own must not reach the batch address.' );
		} catch ( ProviderException $e ) {
			$this->assertSame( 'background_batch_unavailable', $e->get_error_code() );
		}

		$this->assertSame( [], $this->sent );
	}

	public function test_a_managed_provider_submits_and_gets_the_job_id_and_the_gap(): void {
		$this->reply(
			202,
			[
				'job_id'      => self::JOB,
				'state'       => 'pending',
				'retry_after' => 240,
			]
		);
		BackgroundScope::enter( 42 );

		$job = ( new ClaudeProvider( '' ) )->submit_job( $this->request() );

		$this->assertSame(
			[
				'job_id'      => self::JOB,
				'retry_after' => 240,
			],
			$job
		);
		$this->assertCount( 1, $this->sent );
		$this->assertStringEndsWith( '/v1/chat/background/jobs', $this->sent[0][1] );
	}

	public function test_a_refusal_keeps_the_workers_code_and_none_of_its_text(): void {
		$this->reply(
			429,
			[
				'code'  => 'background_unbilled_limit',
				'error' => self::SECRET,
			]
		);
		BackgroundScope::enter( 42 );

		try {
			( new ClaudeProvider( '' ) )->submit_job( $this->request() );
			$this->fail( 'A refusal must throw.' );
		} catch ( ProviderException $e ) {
			$this->assertSame( 'background_unbilled_limit', $e->get_error_code() );
			$this->assertStringNotContainsString( self::SECRET, $e->getMessage() );
			$this->assertSame( [], $e->get_raw_response() );
		}
	}

	public function test_a_submit_that_may_have_made_a_job_says_so(): void {
		$this->reply( 200, [ 'unexpected' => true ] );
		BackgroundScope::enter( 42 );

		try {
			( new ClaudeProvider( '' ) )->submit_job( $this->request() );
			$this->fail( 'A body with no job id must throw.' );
		} catch ( ProviderException $e ) {
			$this->assertSame( [ 'uncertain' => true ], $e->get_raw_response() );
		}
	}

	public function test_a_pending_job_gives_the_gap_and_no_credits(): void {
		$this->reply(
			200,
			[
				'state'       => 'pending',
				'retry_after' => 300,
			]
		);
		BackgroundScope::enter( 42 );

		$this->assertSame(
			[
				'state'       => 'pending',
				'retry_after' => 300,
				'credits'     => 0,
			],
			( new ClaudeProvider( '' ) )->collect_job( self::JOB )
		);
		$this->assertStringEndsWith( '/v1/chat/background/jobs/' . self::JOB, $this->sent[0][1] );
	}

	public function test_a_succeeded_job_gives_the_reply_and_the_credits_the_worker_charged(): void {
		$this->reply(
			200,
			[
				'state'           => 'succeeded',
				'content'         => 'A post.',
				'model'           => 'claude-sonnet-4-6',
				'credits_charged' => 5,
			]
		);
		BackgroundScope::enter( 42 );

		$answer = ( new ClaudeProvider( '' ) )->collect_job( self::JOB );

		$this->assertSame( 'succeeded', $answer['state'] );
		$this->assertSame( 'A post.', $answer['response']->content );
		$this->assertSame( 5, $answer['credits'] );
	}

	public function test_a_refused_job_gives_its_code_and_any_credits_without_a_reply(): void {
		$this->reply(
			200,
			[
				'state'           => 'refused',
				'code'            => 'job_refused',
				'credits_charged' => 0,
			]
		);
		BackgroundScope::enter( 42 );

		$answer = ( new ClaudeProvider( '' ) )->collect_job( self::JOB );

		$this->assertSame( 'refused', $answer['state'] );
		$this->assertSame( 'job_refused', $answer['code'] );
		$this->assertArrayNotHasKey( 'response', $answer );
	}

	public function test_a_job_the_worker_does_not_know_throws_its_code(): void {
		$this->reply( 404, [ 'code' => 'background_job_not_found' ] );
		BackgroundScope::enter( 42 );

		try {
			( new ClaudeProvider( '' ) )->collect_job( self::JOB );
			$this->fail( 'A lost job must throw.' );
		} catch ( ProviderException $e ) {
			$this->assertSame( 'background_job_not_found', $e->get_error_code() );
		}
	}
}
