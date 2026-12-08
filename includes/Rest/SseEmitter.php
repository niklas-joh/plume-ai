<?php
/**
 * Writes a server-sent event stream to the browser.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Rest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns a REST request into a `text/event-stream` response.
 *
 * Dropped versus stopped: begin() calls ignore_user_abort( true ), and a failed write is
 * swallowed, so a browser that goes away (closed tab, lost network, a proxy cutting the
 * connection) does not stop PHP. The run finishes, is stored and is charged in full, as
 * on the JSON path. Only the explicit Stop request (RunControl) ends a run early.
 *
 * The response bypasses WP_REST_Server's output: end() exits after the terminal event,
 * so `rest_post_dispatch` and `rest_pre_serve_request` do not run for a streamed
 * response. Shutdown hooks still run.
 *
 * Every side effect goes through an injectable callable, so tests can run it without
 * sending headers, clearing PHPUnit's buffers or exiting.
 *
 * @since NEXT_VERSION
 */
final class SseEmitter {

	/**
	 * Size of the `:` padding comment that pushes the first frames past small proxy buffers.
	 *
	 * @since NEXT_VERSION
	 */
	public const PADDING_BYTES = 2048;

	/**
	 * Minimum seconds between two pings.
	 *
	 * @since NEXT_VERSION
	 */
	public const PING_INTERVAL_S = 10;

	/**
	 * Response headers, in the order they are sent.
	 *
	 * @since NEXT_VERSION
	 */
	public const HEADERS = [
		'Content-Type: text/event-stream; charset=utf-8',
		'Cache-Control: no-cache, no-transform',
		'X-Accel-Buffering: no',
		'X-Content-Type-Options: nosniff',
	];

	/**
	 * Writes bytes to the response.
	 *
	 * @var callable
	 */
	private $write;

	/**
	 * Flushes the response.
	 *
	 * @var callable
	 */
	private $flush;

	/**
	 * Sends one header line.
	 *
	 * @var callable
	 */
	private $send_header;

	/**
	 * Ends the request.
	 *
	 * @var callable
	 */
	private $finish;

	/**
	 * Returns the current time in seconds.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Discards open output buffers.
	 *
	 * @var callable
	 */
	private $clear_buffers;

	/**
	 * Reports whether PHP has already sent response headers.
	 *
	 * @var callable
	 */
	private $headers_sent;

	/**
	 * Run ID added to every payload.
	 *
	 * @var string
	 */
	private string $run_id = '';

	/**
	 * Last frame id sent.
	 *
	 * @var int
	 */
	private int $seq = 0;

	/**
	 * Time of the last write, for the ping throttle.
	 *
	 * @var float
	 */
	private float $last_write = 0.0;

	/**
	 * Whether begin() has run.
	 *
	 * @var bool
	 */
	private bool $open = false;

	/**
	 * Whether end() has run.
	 *
	 * @var bool
	 */
	private bool $ended = false;

	/**
	 * Constructor. Every argument defaults to the real side effect.
	 *
	 * @since NEXT_VERSION
	 * @param callable|null $write         Receives the bytes to send.
	 * @param callable|null $flush         Flushes the response.
	 * @param callable|null $send_header   Receives one header line.
	 * @param callable|null $finish        Ends the request (exit in production).
	 * @param callable|null $clock         Returns the current time in seconds (float).
	 * @param callable|null $clear_buffers Discards open output buffers.
	 * @param callable|null $headers_sent  Returns whether response headers have already been sent.
	 */
	public function __construct(
		?callable $write = null,
		?callable $flush = null,
		?callable $send_header = null,
		?callable $finish = null,
		?callable $clock = null,
		?callable $clear_buffers = null,
		?callable $headers_sent = null
	) {
		$this->headers_sent  = $headers_sent ?? static fn(): bool => headers_sent();
		$this->write         = $write ?? static function ( string $bytes ): void {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SSE frames: fixed event names and wp_json_encode() output.
			echo $bytes;
		};
		$this->flush         = $flush ?? static function (): void {
			flush();
		};
		$this->send_header   = $send_header ?? static function ( string $line ): void {
			if ( ! headers_sent() ) {
				header( $line );
			}
		};
		$this->finish        = $finish ?? static function (): void {
			exit;
		};
		$this->clock         = $clock ?? static fn(): float => microtime( true );
		$this->clear_buffers = $clear_buffers ?? static function (): void {
			while ( ob_get_level() > 0 && ob_end_clean() ) {
				// Each pass removes one buffer; stops at a buffer that cannot be removed.
				continue;
			}
		};
	}

	/**
	 * Whether the response can still become an event stream.
	 *
	 * False once PHP has sent headers (a plugin or theme printed output earlier): the
	 * event-stream content type can no longer be set, so the caller answers in JSON.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function can_begin(): bool {
		return ! ( $this->headers_sent )();
	}

	/**
	 * Switch the response to an event stream and send `run.open`.
	 *
	 * Call can_begin() first; without it a response whose headers are already out would
	 * carry event frames under the wrong content type.
	 *
	 * @since NEXT_VERSION
	 * @param string               $run_id       Run ID, added to every payload.
	 * @param array<string, mixed> $open_payload The `run.open` payload.
	 * @return void
	 */
	public function begin( string $run_id, array $open_payload ): void {
		$this->run_id = $run_id;
		$this->prepare_runtime();
		( $this->clear_buffers )();
		foreach ( self::HEADERS as $line ) {
			( $this->send_header )( $line );
		}
		$this->open = true;
		$this->send( ':' . str_repeat( ' ', self::PADDING_BYTES ) . "\n\n" );
		$this->event( 'run.open', $open_payload );
	}

	/**
	 * Send one event.
	 *
	 * @since NEXT_VERSION
	 * @param string               $type    Event name.
	 * @param array<string, mixed> $payload Payload; `run_id` is added.
	 * @return void
	 */
	public function event( string $type, array $payload ): void {
		if ( ! $this->open || $this->ended ) {
			return;
		}
		$payload['run_id'] = $this->run_id;
		$json              = \wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
		++$this->seq;
		$this->send( 'id: ' . $this->seq . "\nevent: " . $type . "\ndata: " . ( false === $json ? '{}' : $json ) . "\n\n" );
	}

	/**
	 * Send a keep-alive comment, at most once per PING_INTERVAL_S since the last write.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function ping(): void {
		if ( ! $this->open || $this->ended ) {
			return;
		}
		if ( ( $this->clock )() - $this->last_write < self::PING_INTERVAL_S ) {
			return;
		}
		$this->send( ": ping\n\n" );
	}

	/**
	 * End the response (exit in production). Runs once.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function end(): void {
		if ( $this->ended ) {
			return;
		}
		$this->ended = true;
		( $this->finish )();
	}

	/**
	 * Whether begin() has run.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function is_open(): bool {
		return $this->open;
	}

	/**
	 * Keep PHP running for the whole run, whatever the browser does.
	 *
	 * @return void
	 */
	private function prepare_runtime(): void {
		ignore_user_abort( true );
		// Hosts may disable these; a disabled function does not exist on PHP 8.
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 );
		}
		if ( function_exists( 'ini_get' ) && function_exists( 'ini_set' ) && ! headers_sent() && ini_get( 'zlib.output_compression' ) ) {
			// phpcs:ignore WordPress.PHP.IniSet.Risky -- Compression buffers the whole stream; switched off for this response only.
			ini_set( 'zlib.output_compression', '0' );
		}
		if ( function_exists( 'apache_setenv' ) ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_apache_setenv -- mod_deflate would buffer the whole stream; this response only.
			apache_setenv( 'no-gzip', '1' );
		}
	}

	/**
	 * Write and flush, swallowing any failure so a dropped connection never stops the run.
	 *
	 * @param string $bytes Bytes to send.
	 * @return void
	 */
	private function send( string $bytes ): void {
		$this->last_write = ( $this->clock )();
		try {
			( $this->write )( $bytes );
			( $this->flush )();
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- A dropped connection must not end the run.
			unset( $e );
		}
	}
}
