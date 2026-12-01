<?php
/**
 * Fake transport for StreamingHttp unit tests.
 *
 * @package Plume\Tests
 */

declare( strict_types=1 );

namespace Plume\Tests\Helpers;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

/**
 * Stands in for wp_remote_post() + Requests' cURL transport.
 *
 * Captures the hook callbacks a StreamingHttp instance registers (through Brain
 * Monkey's add_action expectations), then replays a scripted body the way WordPress
 * does: http_api_curl with the parsed args, one requests-request.progress call per
 * chunk with a single argument, and XFERINFO ticks. A tick that returns 1 ends the
 * transfer with core's "cURL error 42" WP_Error. Call install() after Monkey\setUp().
 */
final class StreamingHttpFake {

	/** @var int Number of wp_remote_post() calls. */
	public int $calls = 0;

	/** @var array<int, array{url: string, args: array}> */
	public array $requests = [];

	/** @var array<string, int> accepted_args per hook, as registered. */
	public array $accepted_args = [];

	/** @var int Chunks delivered in the current call. */
	public int $delivered = 0;

	/** @var array<int, int> Tick results of the current call. */
	public array $tick_results = [];

	/** @var callable|null */
	private $progress = null;

	/** @var callable|null */
	private $configure = null;

	/** @var array<int, array{bytes: string, chunks: array<int>|int, status: int, ticks: array<int, int>, curl: bool, stream_id: ?string}> */
	private array $script = [];

	/**
	 * Install the fake with one scripted response; queue more with then().
	 *
	 * @param string         $bytes     Response body.
	 * @param array<int>|int $chunks    Chunk sizes (cycled; [] = whole body) or a seed for random sizes 1–24.
	 * @param int            $status    HTTP status.
	 * @param array<int,int> $tick_plan Ticks after N chunks (key 0 = right after configure_curl). Default: 1 after each chunk.
	 * @param bool           $stub_uuid Whether to stub wp_generate_uuid4() (off when another harness owns it).
	 * @return self
	 */
	public static function install( string $bytes, array|int $chunks = [], int $status = 200, array $tick_plan = [], bool $stub_uuid = true ): self {
		$fake = new self();
		$fake->then( $bytes, $chunks, $status, $tick_plan );
		$fake->register( $stub_uuid );
		return $fake;
	}

	/**
	 * Like install(), but the transport is not cURL: http_api_curl never fires.
	 *
	 * @param string $bytes  Response body.
	 * @param int    $status HTTP status.
	 * @return self
	 */
	public static function install_no_curl( string $bytes, int $status = 200 ): self {
		$fake = new self();
		$fake->then( $bytes, [], $status, [], false );
		$fake->register( true );
		return $fake;
	}

	/**
	 * Queue the response for the next wp_remote_post() call.
	 *
	 * @param string         $bytes     Response body.
	 * @param array<int>|int $chunks    Chunk sizes or seed.
	 * @param int            $status    HTTP status.
	 * @param array<int,int> $tick_plan Tick plan.
	 * @param bool           $curl      Whether http_api_curl fires.
	 * @param string|null    $stream_id Override the plume_stream_id passed to configure_curl.
	 * @return self
	 */
	public function then( string $bytes, array|int $chunks = [], int $status = 200, array $tick_plan = [], bool $curl = true, ?string $stream_id = null ): self {
		$this->script[] = compact( 'bytes', 'chunks', 'status', 'curl', 'stream_id' ) + [ 'ticks' => $tick_plan ];
		return $this;
	}

	/**
	 * Deliver a chunk straight to the captured progress listener (re-entrancy tests).
	 *
	 * @param string $chunk Bytes.
	 * @return void
	 */
	public function deliver( string $chunk ): void {
		if ( null !== $this->progress ) {
			( $this->progress )( $chunk );
		}
	}

	/**
	 * Split bytes into chunks.
	 *
	 * @param string         $bytes  Body.
	 * @param array<int>|int $chunks Sizes or seed.
	 * @return string[]
	 */
	public static function split( string $bytes, array|int $chunks ): array {
		if ( [] === $chunks || '' === $bytes ) {
			return '' === $bytes ? [] : [ $bytes ];
		}
		$out = [];
		$i   = 0;
		$pos = 0;
		if ( is_int( $chunks ) ) {
			mt_srand( $chunks );
		}
		while ( $pos < strlen( $bytes ) ) {
			$size  = is_int( $chunks ) ? mt_rand( 1, 24 ) : max( 1, $chunks[ $i++ % count( $chunks ) ] );
			$out[] = substr( $bytes, $pos, $size );
			$pos  += $size;
		}
		if ( is_int( $chunks ) ) {
			mt_srand();
		}
		return $out;
	}

	/**
	 * Register Brain Monkey expectations and function stubs.
	 *
	 * @param bool $stub_uuid Whether to stub wp_generate_uuid4().
	 * @return void
	 */
	private function register( bool $stub_uuid ): void {
		Actions\expectAdded( 'requests-request.progress' )->zeroOrMoreTimes()->whenHappen(
			function ( $callback, $priority, $accepted_args ): void {
				$this->progress                                     = $callback;
				$this->accepted_args['requests-request.progress'] = (int) $accepted_args;
			}
		);
		Actions\expectAdded( 'http_api_curl' )->zeroOrMoreTimes()->whenHappen(
			function ( $callback, $priority, $accepted_args ): void {
				$this->configure                        = $callback;
				$this->accepted_args['http_api_curl'] = (int) $accepted_args;
			}
		);
		if ( $stub_uuid ) {
			$n = 0;
			Functions\when( 'wp_generate_uuid4' )->alias(
				function () use ( &$n ): string {
					return sprintf( '00000000-0000-4000-8000-%012d', ++$n );
				}
			);
		}
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( fn( $r ) => is_array( $r ) ? ( $r['response']['code'] ?? '' ) : '' );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => is_array( $r ) ? ( $r['body'] ?? '' ) : '' );
		Functions\when( 'wp_json_encode' )->alias( fn( $v, $f = 0 ) => json_encode( $v, $f ) );
		Functions\when( 'wp_remote_post' )->alias( fn( $url, $args ) => $this->post( (string) $url, (array) $args ) );
	}

	/**
	 * The fake wp_remote_post().
	 *
	 * @param string $url  URL.
	 * @param array  $args Request args.
	 * @return array|\WP_Error
	 */
	private function post( string $url, array $args ): array|\WP_Error {
		++$this->calls;
		$this->requests[]   = compact( 'url', 'args' );
		$this->delivered    = 0;
		$this->tick_results = [];
		$step               = $this->script[ min( $this->calls, count( $this->script ) ) - 1 ];
		$response           = [
			'response' => [ 'code' => $step['status'] ],
			'body'     => $step['bytes'],
		];

		if ( ! $step['curl'] ) {
			return $response;
		}
		if ( 1 !== ( $this->accepted_args['requests-request.progress'] ?? 0 ) || 3 !== ( $this->accepted_args['http_api_curl'] ?? 0 ) ) {
			throw new \LogicException( 'StreamingHttp must register progress with 1 arg and http_api_curl with 3.' );
		}
		$parsed = $args;
		if ( null !== $step['stream_id'] ) {
			$parsed['plume_stream_id'] = $step['stream_id'];
		}
		( $this->configure )( curl_init(), $parsed, $url );
		if ( $this->tick( $step['ticks'][0] ?? 0 ) ) {
			return $this->aborted();
		}
		foreach ( self::split( $step['bytes'], $step['chunks'] ) as $chunk ) {
			( $this->progress )( $chunk );
			++$this->delivered;
			if ( $this->tick( $step['ticks'][ $this->delivered ] ?? 1 ) ) {
				return $this->aborted();
			}
		}
		return $response;
	}

	/**
	 * Run XFERINFO ticks.
	 *
	 * @param int $count Number of ticks.
	 * @return bool True when a tick asked to abort.
	 */
	private function tick( int $count ): bool {
		$owner = is_array( $this->configure ) ? $this->configure[0] : null;
		if ( null === $owner || ! $owner->incremental() ) {
			return false; // libcurl only calls XFERINFO when configure_curl() set it.
		}
		for ( $i = 0; $i < $count; $i++ ) {
			$result               = ( $this->configure_target() )( null, 0, $this->delivered, 0, 0 );
			$this->tick_results[] = $result;
			if ( 0 !== $result ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The XFERINFO callable of the captured StreamingHttp instance.
	 *
	 * @return callable
	 */
	private function configure_target(): callable {
		$owner = is_array( $this->configure ) ? $this->configure[0] : null;
		return [ $owner, 'on_xferinfo' ];
	}

	/**
	 * Core's WP_Error for an aborted transfer.
	 *
	 * @return \WP_Error
	 */
	private function aborted(): \WP_Error {
		return new \WP_Error( 'http_request_failed', 'cURL error 42: Callback aborted' );
	}
}
