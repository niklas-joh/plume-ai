<?php
namespace Plume\Tests\Unit\Providers\Streaming;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Providers\StreamControl;
use Plume\Providers\Streaming\StreamingHttp;
use Plume\Tests\Helpers\StreamingHttpFake;
use PHPUnit\Framework\TestCase;

class StreamingHttpTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'wp_generate_uuid4' )->justReturn( '00000000-0000-4000-8000-00000000000a' );
	}
	protected function tearDown(): void { Monkey\tearDown(); parent::tearDown(); }

	private array $received = [];

	private function http( ?StreamControl $control = null, int $idle = 60, ?callable $on_bytes = null ): StreamingHttp {
		return new StreamingHttp( $on_bytes ?? function ( string $b ): void { $this->received[] = $b; }, $control, $idle );
	}

	public function test_chunks_reach_on_bytes_in_order(): void {
		$fake = StreamingHttpFake::install( 'abcdefghij', [ 3 ] );
		$http = $this->http();
		$res  = $http->post( 'https://example.test/x', [ 'body' => '{}' ] );
		$this->assertSame( [ 'abc', 'def', 'ghi', 'j' ], $this->received );
		$this->assertSame( 200, $res['response']['code'] );
		$this->assertTrue( $http->incremental() );
		$this->assertSame( '', $http->abort_reason() );
		$this->assertFalse( $http->stopped() );
		$this->assertSame( 1, $fake->calls );
	}

	public function test_hooks_are_registered_with_core_arg_counts(): void {
		$fake = StreamingHttpFake::install( 'x' );
		$this->http()->post( 'https://example.test/x', [] );
		$this->assertSame( [ 'requests-request.progress' => 1, 'http_api_curl' => 3 ], $fake->accepted_args );
	}

	public function test_on_progress_works_with_exactly_one_argument(): void {
		$http = $this->http();
		$m    = new \ReflectionMethod( $http, 'on_progress' );
		$this->assertSame( 1, $m->getNumberOfParameters() );
	}

	public function test_request_carries_stream_id_and_hard_ceiling_timeout(): void {
		$fake = StreamingHttpFake::install( 'x' );
		$this->http( null, 30 )->post( 'https://example.test/x', [ 'timeout' => 5 ] );
		$args = $fake->requests[0]['args'];
		$this->assertSame( StreamingHttp::HARD_CEILING_S, $args['timeout'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f-]{36}$/', $args['plume_stream_id'] );
	}

	public function test_idle_timeout_above_the_ceiling_wins(): void {
		$fake = StreamingHttpFake::install( 'x' );
		$this->http( null, 400 )->post( 'https://example.test/x', [] );
		$this->assertSame( 400, $fake->requests[0]['args']['timeout'] );
	}

	public function test_chunks_before_arming_are_ignored(): void {
		$http = $this->http();
		$http->on_progress( 'early' );
		$this->assertSame( [], $this->received );
	}

	public function test_unarmed_instance_ignores_chunks_and_falls_back_to_the_whole_body(): void {
		$fake = StreamingHttpFake::install( 'abcdef', [ 2 ] );
		// Replace the scripted step with one whose http_api_curl call carries another stream's tag.
		$prop = new \ReflectionProperty( $fake, 'script' );
		$prop->setValue( $fake, [] );
		$fake->then( 'abcdef', [ 2 ], 200, [], true, 'another-stream' );
		$http = $this->http();
		$http->post( 'https://example.test/x', [] );
		$this->assertFalse( $http->incremental() );
		$this->assertSame( [ 'abcdef' ], $this->received );
	}

	public function test_chunk_delivered_during_on_bytes_is_ignored(): void {
		$fake = null;
		$http = $this->http(
			null,
			60,
			function ( string $b ) use ( &$fake ): void {
				$this->received[] = $b;
				$fake->deliver( 'nested' ); // A nested HTTP request's progress.
			}
		);
		$fake = StreamingHttpFake::install( 'abcd', [ 2 ] );
		$http->post( 'https://example.test/x', [] );
		$this->assertSame( [ 'ab', 'cd' ], $this->received );
	}

	public function test_chunk_delivered_during_tick_is_ignored(): void {
		$fake    = StreamingHttpFake::install( 'abcd', [ 2 ] );
		$control = new StreamControl( null, function () use ( $fake ): void { $fake->deliver( 'nested' ); } );
		$this->http( $control )->post( 'https://example.test/x', [] );
		$this->assertSame( [ 'ab', 'cd' ], $this->received );
	}

	public function test_first_tick_after_arming_is_not_idle(): void {
		$fake = StreamingHttpFake::install( 'abcd', [ 2 ], 200, [ 0 => 1 ] );
		$http = $this->http( null, 60 );
		$http->post( 'https://example.test/x', [] );
		$this->assertSame( 0, $fake->tick_results[0] ?? null );
		$this->assertFalse( $http->idle_timed_out() );
	}

	public function test_actions_are_removed_even_when_wp_remote_post_throws(): void {
		StreamingHttpFake::install( 'x' );
		Functions\when( 'wp_remote_post' )->alias( function () { throw new \RuntimeException( 'boom' ); } );
		$http = $this->http();
		try {
			$http->post( 'https://example.test/x', [] );
			$this->fail( 'Expected exception.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'boom', $e->getMessage() );
		}
		$this->assertFalse( has_action( 'requests-request.progress', [ $http, 'on_progress' ] ) );
		$this->assertFalse( has_action( 'http_api_curl', [ $http, 'configure_curl' ] ) );
	}

	public function test_actions_are_removed_after_success(): void {
		StreamingHttpFake::install( 'x' );
		$http = $this->http();
		$http->post( 'https://example.test/x', [] );
		$this->assertFalse( has_action( 'requests-request.progress', [ $http, 'on_progress' ] ) );
		$this->assertFalse( has_action( 'http_api_curl', [ $http, 'configure_curl' ] ) );
	}

	public function test_stop_aborts_at_the_next_tick(): void {
		$fake    = StreamingHttpFake::install( 'abcdef', [ 2 ] );
		$control = new StreamControl( fn() => $fake->delivered >= 2 );
		$http    = $this->http( $control );
		$res     = $http->post( 'https://example.test/x', [] );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( [ 'ab', 'cd' ], $this->received );
		$this->assertSame( 'stop', $http->abort_reason() );
		$this->assertTrue( $http->stopped() );
		$this->assertSame( [ 0, 1 ], $fake->tick_results );
	}

	public function test_idle_with_zero_timeout_aborts_on_first_tick(): void {
		$fake = StreamingHttpFake::install( 'abcd', [ 2 ], 200, [ 0 => 1 ] );
		$http = new StreamingHttp( fn( $b ) => null, null, 0 );
		usleep( 1000 );
		$res = $http->post( 'https://example.test/x', [] );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'idle', $http->abort_reason() );
		$this->assertTrue( $http->idle_timed_out() );
		$this->assertSame( [ 1 ], $fake->tick_results );
		$this->assertSame( 0, $fake->delivered );
	}

	public function test_throw_in_on_bytes_aborts_and_is_rethrown_unchanged(): void {
		$boom = new \DomainException( 'listener boom' );
		$fake = StreamingHttpFake::install( 'abcdef', [ 2 ] );
		$http = $this->http( null, 60, function () use ( $boom ): void { throw $boom; } );
		try {
			$http->post( 'https://example.test/x', [] );
			$this->fail( 'Expected exception.' );
		} catch ( \DomainException $e ) {
			$this->assertSame( $boom, $e );
		}
		$this->assertSame( 'error', $http->abort_reason() );
		$this->assertSame( [ 1 ], $fake->tick_results );
		$this->assertSame( 1, $fake->delivered );
		$this->assertSame( 1, $fake->calls );
	}

	public function test_throw_in_tick_aborts_and_is_rethrown(): void {
		$boom    = new \DomainException( 'tick boom' );
		$fake    = StreamingHttpFake::install( 'abcd', [ 2 ] );
		$control = new StreamControl( null, function () use ( $boom ): void { throw $boom; } );
		$http    = $this->http( $control );
		try {
			$http->post( 'https://example.test/x', [] );
			$this->fail( 'Expected exception.' );
		} catch ( \DomainException $e ) {
			$this->assertSame( $boom, $e );
		}
		$this->assertSame( [ 1 ], $fake->tick_results );
	}

	public function test_without_curl_the_whole_body_is_fed_once(): void {
		StreamingHttpFake::install_no_curl( 'abcdef' );
		$http = $this->http();
		$http->post( 'https://example.test/x', [] );
		$this->assertSame( [ 'abcdef' ], $this->received );
		$this->assertFalse( $http->incremental() );
	}

	public function test_without_curl_an_error_status_body_is_not_fed(): void {
		StreamingHttpFake::install_no_curl( '{"error":"x"}', 500 );
		$this->http()->post( 'https://example.test/x', [] );
		$this->assertSame( [], $this->received );
	}

	public function test_second_post_throws(): void {
		StreamingHttpFake::install( 'x' );
		$http = $this->http();
		$http->post( 'https://example.test/x', [] );
		$this->expectException( \LogicException::class );
		$http->post( 'https://example.test/x', [] );
	}

	public function test_is_supported_follows_curl(): void {
		$this->assertSame( function_exists( 'curl_init' ), StreamingHttp::is_supported() );
	}
}
