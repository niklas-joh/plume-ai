<?php
/**
 * StreamingHttp against a real slow server, through real WordPress.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Providers;

use Plume\Providers\CompletionRequest;
use Plume\Providers\OllamaProvider;
use Plume\Providers\StreamControl;
use Plume\Providers\StreamEvent;
use Plume\Providers\Streaming\StreamingHttp;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Proves incremental delivery, Stop latency, a single server hit on abort, idle
 * abort and an end-to-end provider stream in real WordPress (wp_remote_post + Requests).
 */
class StreamingHttpTest extends IntegrationTestCase {

	/** @var resource|null */
	private static $server = null;

	private static int $port = 0;

	private static string $hits = '';

	private static string $skip = '';

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		if ( ! function_exists( 'proc_open' ) || ! StreamingHttp::is_supported() ) {
			self::$skip = 'proc_open or cURL is not available.';
			return;
		}
		$probe = @stream_socket_server( 'tcp://127.0.0.1:0' );
		if ( false === $probe ) {
			self::$skip = 'No free local port.';
			return;
		}
		self::$port = (int) substr( strrchr( (string) stream_socket_get_name( $probe, false ), ':' ), 1 );
		fclose( $probe );
		self::$hits = (string) tempnam( sys_get_temp_dir(), 'plume-sse-hits' );
		// Several workers: a stopped request leaves its handler sleeping, which would otherwise delay later requests and their hit-log lines.
		$env        = array_merge( getenv(), [ 'PLUME_SSE_HITS' => self::$hits, 'PHP_CLI_SERVER_WORKERS' => '4' ] );
		$pipes      = [];
		self::$server = proc_open(
			[ PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/fixtures/sse-server.php' ],
			[ 1 => [ 'file', '/dev/null', 'w' ], 2 => [ 'file', '/dev/null', 'w' ] ],
			$pipes,
			null,
			$env
		);
		for ( $i = 0; $i < 50; $i++ ) {
			$socket = @fsockopen( '127.0.0.1', self::$port, $errno, $errstr, 0.1 );
			if ( false !== $socket ) {
				fclose( $socket );
				return;
			}
			usleep( 100000 );
		}
		self::$skip = 'The test server did not start.';
	}

	public static function tearDownAfterClass(): void {
		if ( is_resource( self::$server ) ) {
			proc_terminate( self::$server );
			proc_close( self::$server );
		}
		if ( '' !== self::$hits && file_exists( self::$hits ) ) {
			unlink( self::$hits );
		}
		parent::tearDownAfterClass();
	}

	public function setUp(): void {
		parent::setUp();
		if ( '' !== self::$skip ) {
			$this->markTestSkipped( self::$skip );
		}
		file_put_contents( self::$hits, '' );
	}

	private function url( string $query = '' ): string {
		return 'http://127.0.0.1:' . self::$port . '/' . $query;
	}

	private function hit_count(): int {
		usleep( 300000 ); // Let a re-sent request, if any, reach the log.
		return count( array_filter( explode( "\n", (string) file_get_contents( self::$hits ) ) ) );
	}

	public function test_chunks_arrive_before_the_response_completes(): void {
		$times = [];
		$http  = new StreamingHttp( function () use ( &$times ): void { $times[] = hrtime( true ); }, null, 60 );
		$res   = $http->post( $this->url(), [ 'body' => '{}' ] );

		$this->assertSame( 200, wp_remote_retrieve_response_code( $res ) );
		$this->assertTrue( $http->incremental() );
		$this->assertGreaterThanOrEqual( 3, count( $times ) );
		$this->assertGreaterThanOrEqual( 600, ( end( $times ) - $times[0] ) / 1e6 );
		$this->assertSame( 1, $this->hit_count() );
	}

	public function test_stop_ends_the_transfer_within_a_second_with_one_server_hit(): void {
		$chunks     = 0;
		$first_true = null;
		$control    = new StreamControl(
			function () use ( &$chunks, &$first_true ): bool {
				if ( $chunks >= 2 ) {
					$first_true ??= hrtime( true );
					return true;
				}
				return false;
			}
		);
		$notices = [];
		set_error_handler( function ( $no, $str ) use ( &$notices ) { $notices[] = $str; return true; } );
		try {
			$http = new StreamingHttp( function () use ( &$chunks ): void { ++$chunks; }, $control, 60 );
			$res  = $http->post( $this->url( '?hang=1' ), [ 'body' => '{}' ] );
		} finally {
			restore_error_handler();
		}
		$latency_ms = ( hrtime( true ) - $first_true ) / 1e6;
		fwrite( STDERR, sprintf( "\n[streaming] Stop latency: %.1f ms\n", $latency_ms ) );

		$this->assertSame( 'stop', $http->abort_reason() );
		$this->assertLessThan( 1000, $latency_ms );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'http_request_failed', $res->get_error_code() );
		$this->assertStringContainsString( 'cURL error 42', $res->get_error_message() );
		$this->assertSame( [], $notices );
		$this->assertSame( 1, $this->hit_count(), 'Requests must not re-send the request' );
	}

	public function test_idle_transfer_is_ended(): void {
		$started = hrtime( true );
		$http    = new StreamingHttp( fn() => null, null, 2 );
		$http->post( $this->url( '?hang=1' ), [ 'body' => '{}' ] );
		$this->assertSame( 'idle', $http->abort_reason() );
		$this->assertLessThan( 4500, ( hrtime( true ) - $started ) / 1e6 ); // ~0.6 s of frames + 2 s idle + one tick.
		$this->assertSame( 1, $this->hit_count() );
	}

	public function test_ollama_provider_streams_end_to_end(): void {
		$provider = new OllamaProvider( 'http://127.0.0.1:' . self::$port );
		$deltas   = [];
		$res      = $provider->stream(
			new CompletionRequest( [ [ 'role' => 'user', 'content' => 'why is the sky blue?' ] ] ),
			function ( StreamEvent $e ) use ( &$deltas ): void {
				if ( StreamEvent::TEXT_DELTA === $e->kind ) {
					$deltas[] = $e->text;
				}
			}
		);
		$this->assertSame( [ 'The', ' sky', ' is', ' blue.' ], $deltas );
		$this->assertSame( 'The sky is blue.', $res->content );
		$this->assertSame( 26, $res->prompt_tokens );
		$this->assertFalse( $res->partial );
		$this->assertSame( 1, $this->hit_count() );
	}
}
