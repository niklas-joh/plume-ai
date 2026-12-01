<?php
/**
 * Incremental body delivery for one provider HTTP call through the WordPress HTTP API.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Providers\Streaming;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Providers\StreamControl;

/**
 * Streams one wp_remote_post() call: body chunks reach a callback as they arrive,
 * and the transfer can be stopped or ended when idle.
 *
 * It uses two core actions and no transport of its own:
 * - `requests-request.progress` fires for every body chunk written by the cURL
 *   transport. Core passes it 3 arguments ($data, $bytes, $limit) and no request
 *   context, so the listener takes one parameter.
 * - `http_api_curl` fires once per request with the parsed args. The per-call
 *   `plume_stream_id` arg is matched there, so only our request is armed and
 *   configured; any other HTTP request made during the transfer is left alone.
 *
 * Aborting is done only from libcurl's XFERINFO callback. Aborting from the write
 * callback, or letting an exception escape it, ends the transfer with a write error,
 * and Requests then re-sends the whole request with encoding disabled: a second,
 * billed provider call.
 *
 * Use one instance per call.
 *
 * @since NEXT_VERSION
 */
final class StreamingHttp {

	/**
	 * Upper bound in seconds for the whole transfer (the HTTP API timeout).
	 *
	 * @since NEXT_VERSION
	 */
	public const HARD_CEILING_S = 300;

	/**
	 * Request arg used to recognise this call in http_api_curl.
	 */
	private const ARG = 'plume_stream_id';

	private const ABORT_STOP  = 'stop';
	private const ABORT_IDLE  = 'idle';
	private const ABORT_ERROR = 'error';

	/**
	 * Receives each body chunk.
	 *
	 * @var callable
	 */
	private $on_bytes;

	/**
	 * Unique tag for this call.
	 *
	 * @var string
	 */
	private string $id;

	/**
	 * Whether http_api_curl matched this call and configured the handle.
	 *
	 * @var bool
	 */
	private bool $armed = false;

	/**
	 * Set while our own callbacks run, so a nested request's chunks are ignored.
	 *
	 * @var bool
	 */
	private bool $in_callback = false;

	/**
	 * Whether post() has been called.
	 *
	 * @var bool
	 */
	private bool $posted = false;

	/**
	 * Time (hrtime) of the last body chunk, or of arming.
	 *
	 * @var int
	 */
	private int $last_data_ns = 0;

	/**
	 * '' while running, or one of the ABORT_* constants.
	 *
	 * @var string
	 */
	private string $abort_reason = '';

	/**
	 * Throwable caught in a callback, rethrown by post().
	 *
	 * @var \Throwable|null
	 */
	private ?\Throwable $failure = null;

	/**
	 * Constructor.
	 *
	 * @since NEXT_VERSION
	 * @param callable           $on_bytes       Receives each chunk of (decoded) body bytes.
	 * @param StreamControl|null $control        Stop signal and tick hook.
	 * @param int                $idle_timeout_s Seconds without body data before the transfer is ended.
	 */
	public function __construct(
		callable $on_bytes,
		private readonly ?StreamControl $control,
		private readonly int $idle_timeout_s
	) {
		$this->on_bytes = $on_bytes;
		$this->id       = wp_generate_uuid4();
	}

	/**
	 * Whether this site can stream at all (the cURL transport is available).
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function is_supported(): bool {
		return function_exists( 'curl_init' );
	}

	/**
	 * Send the request and stream its body to the callback.
	 *
	 * When another transport handled the request (no cURL), the whole body of a
	 * 2xx response is passed to the callback once at the end, so the result is
	 * still correct, only not incremental.
	 *
	 * @since NEXT_VERSION
	 * @param string $url  Request URL.
	 * @param array  $args wp_remote_post() args; `timeout` is replaced by the hard ceiling.
	 * @return array|\WP_Error The wp_remote_post() result. A stop or idle abort gives core's
	 *                         `http_request_failed` WP_Error ("cURL error 42").
	 * @throws \LogicException When called twice on one instance. Also rethrows, unchanged,
	 *                         whatever the chunk callback or tick threw.
	 */
	public function post( string $url, array $args ): array|\WP_Error {
		if ( $this->posted ) {
			throw new \LogicException( 'StreamingHttp::post() can only be called once per instance.' );
		}
		$this->posted      = true;
		$args[ self::ARG ] = $this->id;
		$args['timeout']   = max( self::HARD_CEILING_S, $this->idle_timeout_s );

		add_action( 'requests-request.progress', [ $this, 'on_progress' ], 10, 1 );
		add_action( 'http_api_curl', [ $this, 'configure_curl' ], 10, 3 );
		try {
			$response = wp_remote_post( $url, $args );
		} finally {
			remove_action( 'requests-request.progress', [ $this, 'on_progress' ], 10 );
			remove_action( 'http_api_curl', [ $this, 'configure_curl' ], 10 );
		}

		if ( ! $this->armed && ! is_wp_error( $response ) ) {
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code >= 200 && $code < 300 ) {
				$this->feed( (string) wp_remote_retrieve_body( $response ) );
			}
		}
		if ( null !== $this->failure ) {
			throw $this->failure;
		}
		return $response;
	}

	/**
	 * Why the transfer was ended early: '' while running, or one of the ABORT_* constants.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public function abort_reason(): string {
		return $this->abort_reason;
	}

	/**
	 * Whether the caller stopped the transfer.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function stopped(): bool {
		return self::ABORT_STOP === $this->abort_reason;
	}

	/**
	 * Whether the transfer was ended for lack of data.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function idle_timed_out(): bool {
		return self::ABORT_IDLE === $this->abort_reason;
	}

	/**
	 * Whether chunks were delivered as they arrived (the cURL transport was used).
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function incremental(): bool {
		return $this->armed;
	}

	/**
	 * Internal: `http_api_curl` listener. Arms this call and enables the XFERINFO callback.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $handle      cURL handle.
	 * @param mixed $parsed_args Parsed request args.
	 * @param mixed $url         Request URL.
	 * @return void
	 */
	public function configure_curl( $handle, $parsed_args, $url ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Signature fixed by the http_api_curl action.
		if ( $this->armed || ! is_array( $parsed_args ) || ( $parsed_args[ self::ARG ] ?? '' ) !== $this->id ) {
			return;
		}
		$this->armed = true;
		// Starts the idle clock here; left at 0 the first tick would report idle.
		$this->last_data_ns = hrtime( true );
		curl_setopt( $handle, CURLOPT_NOPROGRESS, false ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Core http_api_curl extension point; Stop and idle abort are impossible otherwise, and aborting from the write callback makes Requests re-send the request.
		// CURLOPT_XFERINFOFUNCTION only exists from PHP 8.2; the older PROGRESSFUNCTION has the same callback arguments and also aborts on a non-zero return.
		$progress_option = defined( 'CURLOPT_XFERINFOFUNCTION' ) ? CURLOPT_XFERINFOFUNCTION : CURLOPT_PROGRESSFUNCTION;
		curl_setopt( $handle, $progress_option, [ $this, 'on_xferinfo' ] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Core http_api_curl extension point; Stop and idle abort are impossible otherwise, and aborting from the write callback makes Requests re-send the request.
	}

	/**
	 * Internal: `requests-request.progress` listener (one argument, as core passes 3).
	 *
	 * Never aborts by itself: a failure is stored and the next XFERINFO tick ends the transfer.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $data Body chunk.
	 * @return void
	 */
	public function on_progress( $data ): void {
		if ( ! $this->armed || $this->in_callback || '' !== $this->abort_reason ) {
			return;
		}
		$this->last_data_ns = hrtime( true );
		$this->feed( is_string( $data ) ? $data : '' );
	}

	/**
	 * Internal: libcurl XFERINFO callback. Returns 1 to abort the transfer.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $handle  cURL handle.
	 * @param mixed $dltotal Bytes expected.
	 * @param mixed $dlnow   Bytes received.
	 * @param mixed $ultotal Bytes to send.
	 * @param mixed $ulnow   Bytes sent.
	 * @return int
	 */
	public function on_xferinfo( $handle, $dltotal, $dlnow, $ultotal, $ulnow ): int { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Signature fixed by CURLOPT_XFERINFOFUNCTION.
		try {
			if ( '' !== $this->abort_reason ) {
				return 1;
			}
			if ( null !== $this->control && $this->control->should_stop() ) {
				$this->abort_reason = self::ABORT_STOP;
				return 1;
			}
			if ( hrtime( true ) - $this->last_data_ns > $this->idle_timeout_s * 1_000_000_000 ) {
				$this->abort_reason = self::ABORT_IDLE;
				return 1;
			}
			if ( null !== $this->control ) {
				$this->in_callback = true;
				try {
					$this->control->tick();
				} finally {
					$this->in_callback = false;
				}
			}
			return 0;
		} catch ( \Throwable $t ) {
			$this->failure      = $t;
			$this->abort_reason = self::ABORT_ERROR;
			return 1;
		}
	}

	/**
	 * Pass bytes to the callback, catching anything it throws.
	 *
	 * @param string $bytes Body bytes.
	 * @return void
	 */
	private function feed( string $bytes ): void {
		$this->in_callback = true;
		try {
			( $this->on_bytes )( $bytes );
		} catch ( \Throwable $t ) {
			$this->failure      = $t;
			$this->abort_reason = self::ABORT_ERROR;
		} finally {
			$this->in_callback = false;
		}
	}
}
