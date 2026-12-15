<?php
/**
 * Base class shared by all AI completion providers.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Providers\Streaming\NdjsonParser;
use Plume\Providers\Streaming\SseParser;
use Plume\Providers\Streaming\StreamAssembler;
use Plume\Providers\Streaming\StreamingHttp;
use Plume\Proxy\ProxyClient;
use Plume\Tiers\TierManager;
use Plume\Telemetry\ErrorCodes;
use Plume\Telemetry\Surface;
use Plume\Telemetry\Telemetry;

/**
 * Provides retry logic, usage logging, and media-library image saving for concrete providers.
 *
 * Concrete providers implement do_complete(), do_stream() and do_generate_image(); the
 * public complete(), stream() and generate_image() methods wrap those. complete() and
 * stream() add automatic exponential-back-off retry, and all three record an opt-in
 * `ai_request` usage event (a no-op unless Telemetry is active).
 *
 * @since 1.0.0
 * @since 2.3.0 generate_image() is final and wraps do_generate_image().
 * @since 2.4.0 stream() takes StreamEvent callbacks and an optional StreamControl, and never
 *                     retries once the response has started streaming.
 */
abstract class AbstractProvider implements ProviderInterface {

	private const MAX_RETRIES   = 3;
	private const RETRY_BASE_MS = 500; // Milliseconds.

	/**
	 * Image calls take longer than text completions, so they get their own timeout.
	 *
	 * @since 2.4.0
	 */
	private const IMAGE_TIMEOUT = 120;

	/**
	 * Whether the current stream attempt has accepted its first protocol frame.
	 *
	 * @var bool
	 */
	private bool $stream_committed = false;

	/**
	 * Run a completion request with automatic retry on retryable errors.
	 *
	 * @since 1.0.0
	 * @param CompletionRequest $request The completion request.
	 * @return CompletionResponse
	 * @throws ProviderException On non-retryable error or exhausted retries.
	 */
	final public function complete( CompletionRequest $request ): CompletionResponse {
		return $this->run_completion( $request, fn() => $this->do_complete( $request ) );
	}

	/**
	 * Run a streaming completion request.
	 *
	 * Failures before the response starts streaming are retried as in complete().
	 * Nothing is retried once the stream has committed (see mark_stream_committed()),
	 * once an event has reached the caller, or after a stop: a retry would bill a
	 * second provider call and replay events the caller has already shown.
	 *
	 * @since 1.0.0
	 * @since 2.4.0 Takes StreamEvent callbacks and an optional StreamControl.
	 * @param CompletionRequest  $request  The completion request.
	 * @param callable           $on_event Receives each StreamEvent.
	 * @param StreamControl|null $control  Stop signal and tick hook.
	 * @return CompletionResponse
	 * @throws ProviderException On non-retryable error or exhausted retries.
	 */
	final public function stream( CompletionRequest $request, callable $on_event, ?StreamControl $control = null ): CompletionResponse {
		$emitted = false;
		$relay   = static function ( StreamEvent $event ) use ( &$emitted, $on_event ): void {
			$emitted = true;
			$on_event( $event );
		};
		return $this->run_completion(
			$request,
			function () use ( $request, $relay, $control ): CompletionResponse {
				$this->stream_committed = false;
				return $this->do_stream( $request, $relay, $control );
			},
			function () use ( &$emitted, $control ): bool {
				return ! $this->stream_committed && ! $emitted && ! ( null !== $control && $control->is_stopped() );
			}
		);
	}

	/**
	 * Whether stream() delivers events as they arrive. Conservative default; providers override.
	 *
	 * @since 2.4.0
	 * @return bool
	 */
	public function supports_streaming(): bool {
		return false;
	}

	/**
	 * Mark the current stream attempt as committed: it will not be retried.
	 *
	 * Called by do_stream() implementations once their assembler has accepted the
	 * first protocol frame, before that frame's events are emitted. A protocol frame
	 * can only arrive on a 2xx response (error bodies are plain JSON), so this is an
	 * exact stand-in for "the 2xx status line has arrived" without reading it from
	 * the cURL handle. From then on a mid-stream error or invalid tool JSON is final,
	 * whatever HTTP status it maps to.
	 *
	 * @since 2.4.0
	 * @return void
	 */
	protected function mark_stream_committed(): void {
		$this->stream_committed = true;
	}

	/**
	 * Stream by running a normal completion and emitting its events in one burst.
	 *
	 * Used on the managed (proxy) route when the Worker does not stream (see managed_streams()).
	 * Emits usage, then each tool call's start and arguments, then the text.
	 *
	 * @since 2.4.0
	 * @param CompletionRequest $request  The completion request.
	 * @param callable          $on_event Receives each StreamEvent.
	 * @return CompletionResponse The do_complete() result, unchanged.
	 */
	protected function stream_via_complete( CompletionRequest $request, callable $on_event ): CompletionResponse {
		$response = $this->do_complete( $request );
		$usage    = is_array( $response->raw ) && is_array( $response->raw['usage'] ?? null )
			? $response->raw['usage']
			: [
				'input_tokens'  => $response->prompt_tokens,
				'output_tokens' => $response->completion_tokens,
			];
		$on_event( StreamEvent::usage( $usage ) );

		[ , $calls ] = CompletionResponse::first_and_all_tool_calls_from_proxy( $response->raw );
		if ( [] === $calls && null !== $response->tool_call ) {
			$calls = [ $response->tool_call ];
		}
		foreach ( array_values( $calls ) as $index => $call ) {
			$on_event( StreamEvent::tool_start( $index, (string) ( $call['id'] ?? '' ), (string) ( $call['name'] ?? '' ) ) );
			$on_event( StreamEvent::tool_args_delta( $index, (string) wp_json_encode( (object) ( $call['arguments'] ?? [] ) ) ) );
		}
		if ( '' !== $response->content ) {
			$on_event( StreamEvent::text_delta( $response->content ) );
		}
		return $response;
	}

	/**
	 * Whether the managed Worker streams `/v1/chat` for this site's tier.
	 *
	 * The single gate for the managed streaming route, read by supports_streaming() and
	 * do_stream() alike. It fails closed: a Worker that does not report `streaming: true` on
	 * `/v1/config` (an old Worker, a failed fetch, an unregistered site) never gets a stream
	 * request, so it never sees the `stream` field.
	 *
	 * @since 2.4.0
	 * @return bool
	 */
	protected function managed_streams(): bool {
		return ManagedCatalogue::streaming( TierManager::get_user_tier() );
	}

	/**
	 * Stream a request through the managed proxy and build the response from the Worker's `done` body.
	 *
	 * Events reach `$on_event` for display only. The response comes from the `done` body, never
	 * from the streamed events: for Gemini and OpenAI a reply with text and a tool call streams
	 * text that `done` does not contain, so `done.content` is empty. The attempt is marked
	 * committed when the first Worker event arrives, so nothing is retried (and billed twice)
	 * once the stream has started. After a stop there is no `done`; the response is then partial,
	 * and its tokens and `credits_charged` are estimates.
	 *
	 * @since 2.4.0
	 * @param CompletionRequest  $request        The completion request.
	 * @param array              $options         Proxy options, as for complete (see ProxyClient::chat()).
	 * @param string             $fallback_model  Model used when the Worker reports none.
	 * @param callable           $on_event        Receives each StreamEvent.
	 * @param StreamControl|null $control         Stop signal and tick hook.
	 * @return CompletionResponse
	 * @throws ProviderException When the proxy returns a WP_Error.
	 */
	protected function stream_via_proxy( CompletionRequest $request, array $options, string $fallback_model, callable $on_event, ?StreamControl $control ): CompletionResponse {
		$feature = $request->metadata['feature'] ?? 'chat';
		$result  = ProxyClient::chat_stream(
			$request->messages,
			$feature,
			$options,
			$this->get_slug(),
			$on_event,
			$control,
			function (): void {
				$this->mark_stream_committed();
			}
		);

		if ( is_wp_error( $result ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new ProviderException( $result->get_error_message(), $this->get_slug(), 0, [], null, $result->get_error_code() );
		}

		$worker_model = \sanitize_text_field( $result['model'] ?? '' );
		$response     = $this->build_proxy_response( $result, '' !== $worker_model ? $worker_model : $fallback_model );
		return true === ( $result['partial'] ?? false ) ? $response->with_partial() : $response;
	}

	/**
	 * POST a streaming request and run its frames through a parser and an assembler.
	 *
	 * The attempt is marked committed as soon as the assembler accepts its first
	 * protocol frame, before that frame's events reach the caller.
	 *
	 * @since 2.4.0
	 * @param string                 $url            Request URL.
	 * @param array                  $args           wp_remote_post() args (headers, body).
	 * @param SseParser|NdjsonParser $parser         Body parser.
	 * @param StreamAssembler        $assembler      Provider assembler.
	 * @param callable               $on_event       Receives each StreamEvent.
	 * @param StreamControl|null     $control        Stop signal and tick hook.
	 * @param int                    $idle_timeout_s Seconds without data before the call times out.
	 * @return array{0: array, 1: bool} The native body for parse_response(), and whether the caller stopped the stream.
	 * @throws ProviderException On timeout, HTTP failure, a mid-stream provider error or invalid tool
	 *                           input. Whatever $on_event throws is rethrown unchanged.
	 */
	protected function stream_request( string $url, array $args, SseParser|NdjsonParser $parser, StreamAssembler $assembler, callable $on_event, ?StreamControl $control, int $idle_timeout_s ): array {
		$emit     = function ( StreamEvent $event ) use ( $assembler, $on_event ): void {
			if ( $assembler->committed() ) {
				$this->mark_stream_committed();
			}
			$on_event( $event );
		};
		$consume  = function ( array $frames ) use ( $assembler, $emit ): void {
			foreach ( $frames as $frame ) {
				$assembler->consume( $frame, $emit );
				if ( $assembler->committed() ) {
					$this->mark_stream_committed();
				}
			}
		};
		$http     = new StreamingHttp(
			static function ( string $bytes ) use ( $parser, $consume ): void {
				$consume( $parser->feed( $bytes ) );
			},
			$control,
			$idle_timeout_s
		);
		$response = $http->post( $url, $args );
		if ( '' === $http->abort_reason() ) {
			$consume( $parser->finish() );
		}

		if ( $http->idle_timed_out() ) {
			$timeout = HttpTimeout::to_exception( $this->get_slug() );
			throw $timeout;
		}
		if ( ! $http->stopped() ) {
			$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			if ( is_wp_error( $response ) || $code < 200 || $code >= 300 ) {
				$this->check_response( $response );
			}
		}
		$error = $assembler->has_error();
		if ( null !== $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Provider message, not output.
			throw new ProviderException( $error['message'], $this->get_slug(), $error['status'], $error['raw'], null, 'stream_error' );
		}
		return [ $assembler->final_body(), $http->stopped() ];
	}

	/**
	 * Generate an image, recording an opt-in `ai_request` usage event.
	 *
	 * There is no retry, as before. The internal `turn_id` and `surface` options are
	 * removed before the provider sees the options.
	 *
	 * @since 2.3.0
	 * @since 2.4.0 Returns the image itself; saving it is up to the caller (ImageDrafts).
	 * @param string $prompt  The image prompt.
	 * @param array  $options Image generation options; `turn_id` groups the images of one request,
	 *                        `surface` is the plugin screen it came from (Surface::VALUES).
	 * @return GeneratedImage
	 * @throws \Throwable Whatever do_generate_image() throws, unchanged.
	 */
	final public function generate_image( string $prompt, array $options = [] ): GeneratedImage {
		$turn_id = is_string( $options['turn_id'] ?? null ) ? $options['turn_id'] : '';
		$surface = Surface::from_metadata( $options );
		unset( $options['turn_id'], $options['surface'] );
		$started = hrtime( true );
		try {
			$image = $this->do_generate_image( $prompt, $options );
		} catch ( \Throwable $e ) {
			$this->record_image_request( false, $e, $started, $turn_id, $surface );
			throw $e;
		}
		$this->record_image_request( true, null, $started, $turn_id, $surface );
		return $image;
	}

	/**
	 * Run a completion callback with retry, logging and the usage event.
	 *
	 * @param CompletionRequest $request   The completion request.
	 * @param callable          $callback  Provider call returning a CompletionResponse.
	 * @param callable|null     $may_retry Returns false when a failed try must not be retried.
	 * @return CompletionResponse
	 * @throws \Throwable Whatever the callback throws once retries are exhausted, unchanged.
	 */
	private function run_completion( CompletionRequest $request, callable $callback, ?callable $may_retry = null ): CompletionResponse {
		$started     = hrtime( true );
		$attempts    = 0;
		$first_error = '';
		try {
			$response = $this->with_retry( $callback, $attempts, $first_error, $may_retry );
		} catch ( \Throwable $e ) {
			$this->record_ai_request( $request, null, $e, $started, $attempts, $first_error );
			throw $e;
		}
		$this->maybe_log( $request, $response );
		$this->record_ai_request( $request, $response, null, $started, $attempts, $first_error );
		return $response;
	}

	/**
	 * Default implementation — most providers support tool calling.
	 * Providers that do not (e.g. Ollama) override this to return false.
	 *
	 * @return bool
	 */
	public function supports_tools(): bool {
		return true;
	}

	/**
	 * Default: no image input. Providers whose models can see images override this.
	 *
	 * @since 2.4.0
	 * @param string $text   Prompt text.
	 * @param string $mime   Image MIME type.
	 * @param string $base64 Base64-encoded image bytes.
	 * @return array<string,mixed>|null Always null here.
	 */
	public function image_message( string $text, string $mime, string $base64 ): ?array {
		return null;
	}

	/**
	 * The tool options both managed routes (complete and stream) add to the proxy payload.
	 *
	 * Returns `tool_choice => 'any'` only when the request offers tools and asks for one to be
	 * called, so a tool-less request never carries it. The Worker decides whether to pass it on
	 * (switch and model allow-list), and an older Worker ignores the field.
	 *
	 * @since NEXT_VERSION
	 * @param CompletionRequest $request The completion request.
	 * @return array<string, string>
	 */
	protected function proxy_tool_options( CompletionRequest $request ): array {
		if ( empty( $request->tools ) || ! $request->force_tool_use ) {
			return [];
		}
		return [ 'tool_choice' => 'any' ];
	}

	/**
	 * Format the system prompt for transmission to the provider API.
	 *
	 * The default returns the plain string, which is correct for OpenAI, Gemini,
	 * and Ollama (their caching is either automatic or not applicable). Providers
	 * that support explicit cache-control blocks (e.g. Claude) override this method
	 * to return a structured array when the prompt exceeds the minimum cacheable length.
	 *
	 * @since 1.10.0
	 * @param string $system Raw system prompt text.
	 * @return string|array Plain string for most providers; structured block array for Claude.
	 */
	protected function build_system_field( string $system ): string|array {
		return $system;
	}

	/**
	 * Perform the actual completion API call (no retry wrapper).
	 *
	 * @since 1.0.0
	 * @param CompletionRequest $request The completion request.
	 * @return CompletionResponse
	 */
	abstract protected function do_complete( CompletionRequest $request ): CompletionResponse;

	/**
	 * Perform the actual streaming API call (no retry wrapper).
	 *
	 * @since 1.0.0
	 * @since 2.4.0 Signature changed: StreamEvent callback and StreamControl.
	 * @param CompletionRequest  $request  The completion request.
	 * @param callable           $on_event Receives each StreamEvent.
	 * @param StreamControl|null $control  Stop signal and tick hook.
	 * @return CompletionResponse
	 */
	abstract protected function do_stream( CompletionRequest $request, callable $on_event, ?StreamControl $control ): CompletionResponse;

	/**
	 * Perform the actual image generation call (no telemetry wrapper).
	 *
	 * @since 2.3.0
	 * @since 2.4.0 Returns a GeneratedImage instead of an attachment ID.
	 * @param string $prompt  The image prompt.
	 * @param array  $options Image generation options.
	 * @return GeneratedImage
	 * @throws ProviderException On generation failure or unsupported provider.
	 */
	abstract protected function do_generate_image( string $prompt, array $options ): GeneratedImage;

	/**
	 * Provider-specific request headers, merged over the shared JSON content type.
	 *
	 * The default is none; providers that authenticate in a header override it.
	 *
	 * @since 2.4.0
	 * @return array<string, string> Header name => value.
	 */
	protected function auth_headers(): array {
		return [];
	}

	/**
	 * Request args for wp_remote_post() with a JSON body.
	 *
	 * @since 2.4.0
	 * @param array $body    Request payload.
	 * @param int   $timeout Request timeout in seconds.
	 * @return array wp_remote_post() args (timeout, headers, body).
	 */
	protected function http_args( array $body, int $timeout ): array {
		return [
			'timeout' => $timeout,
			'headers' => array_merge( [ 'Content-Type' => 'application/json' ], $this->auth_headers() ),
			'body'    => wp_json_encode( $body ),
		];
	}

	/**
	 * POST a JSON body and return the decoded response.
	 *
	 * @since 2.4.0
	 * @param string $url     Full request URL.
	 * @param array  $body    Request payload.
	 * @param int    $timeout Request timeout in seconds.
	 * @return array Decoded response body.
	 * @throws ProviderException On HTTP failure, timeout or non-2xx status.
	 */
	protected function post_json( string $url, array $body, int $timeout ): array {
		return $this->check_response( wp_remote_post( $url, $this->http_args( $body, $timeout ) ) );
	}

	/**
	 * Map a wp_remote_post() result to the decoded body, or throw.
	 *
	 * @since 2.4.0
	 * @param array|\WP_Error $response wp_remote_post() result.
	 * @return array Decoded response body; empty when the body is empty or not JSON.
	 * @throws ProviderException On HTTP failure, timeout or non-2xx status.
	 *
	 * phpcs:ignore Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- HttpTimeout::to_exception() returns a ProviderException the sniff cannot resolve.
	 */
	protected function check_response( array|\WP_Error $response ): array {
		if ( is_wp_error( $response ) ) {
			if ( HttpTimeout::is_timeout( $response ) ) {
				$timeout = HttpTimeout::to_exception( $this->get_slug() );
				throw $timeout;
			}
			throw new ProviderException( $response->get_error_message(), $this->get_slug(), 0, [], null, $response->get_error_code() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true ) ?? [];

		if ( $code < 200 || $code >= 300 ) {
			$message = $this->error_message( $data, $code );
			throw new ProviderException( $message, $this->get_slug(), $code, $data ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return $data;
	}

	/**
	 * Pull the message out of a non-2xx response body.
	 *
	 * Override for an API whose error body is not shaped `{"error": {"message": "…"}}`.
	 *
	 * @since 2.4.0
	 * @param array $data Decoded response body.
	 * @param int   $code HTTP status code.
	 * @return string Error message.
	 */
	protected function error_message( array $data, int $code ): string {
		return $data['error']['message'] ?? "HTTP {$code}";
	}

	/**
	 * Which route a request takes, for usage events: 'proxy', 'byok' or 'ollama'.
	 *
	 * @since 2.3.0
	 * @return string
	 */
	protected function telemetry_route(): string {
		return 'byok';
	}

	/**
	 * Model ID used for image generation, for usage events ('' when unsupported).
	 *
	 * @since 2.3.0
	 * @return string
	 */
	protected function telemetry_image_model(): string {
		return '';
	}

	/**
	 * Resolve the HTTP timeout for an image generation call.
	 *
	 * Image generation is slower than text completion, so it uses the larger of the
	 * default HTTP timeout and IMAGE_TIMEOUT.
	 *
	 * @since 2.4.0
	 * @return int Timeout in seconds.
	 */
	protected function image_timeout(): int {
		return max( PLUME_HTTP_TIMEOUT, self::IMAGE_TIMEOUT );
	}

	/**
	 * Wrap a provider call with exponential back-off retry (max 3 attempts).
	 *
	 * @since 1.0.0
	 * @since 2.3.0 Added the by-reference $attempts and $first_error_code parameters.
	 * @since 2.4.0 Added $may_retry.
	 * @param callable      $callback          Provider call to retry.
	 * @param int           $attempts          By reference: number of tries made.
	 * @param string        $first_error_code  By reference: normalised error code of the first failed
	 *                                         try; only filled while Telemetry is active.
	 * @param callable|null $may_retry         Returns false when the failed try must not be retried.
	 * @return CompletionResponse
	 * @throws ProviderException When all retries are exhausted or the error is not retryable.
	 */
	private function with_retry( callable $callback, int &$attempts = 0, string &$first_error_code = '', ?callable $may_retry = null ): CompletionResponse {
		$last_exception = null;
		for ( $attempt = 0; $attempt <= self::MAX_RETRIES; $attempt++ ) {
			++$attempts;
			try {
				return $callback();
			} catch ( ProviderException $e ) {
				$last_exception = $e;
				if ( '' === $first_error_code && Telemetry::is_active() ) {
					$first_error_code = ErrorCodes::normalise( $e );
				}
				if ( ! $e->is_retryable() || self::MAX_RETRIES === $attempt || ( null !== $may_retry && ! $may_retry() ) ) {
					throw $e;
				}
				// Exponential back-off: 500ms, 1000ms, 2000ms.
				usleep( ( self::RETRY_BASE_MS * ( 2 ** $attempt ) ) * 1000 );
			}
		}
		throw $last_exception;
	}

	/**
	 * No-op for the BYOK tier, which bypasses the proxy and has no credit limit.
	 *
	 * Child providers (ClaudeProvider, OpenAIProvider, GeminiProvider) override this
	 * method and call parent only when proxy_logged is false (the BYOK path). BYOK
	 * users see "Unlimited" in the dashboard, so storing a raw token count against
	 * a null limit has no value.
	 *
	 * @since 1.0.0
	 * @param CompletionRequest  $request  Originating request.
	 * @param CompletionResponse $response Completed response.
	 * @return void
	 */
	protected function maybe_log( CompletionRequest $request, CompletionResponse $response ): void {
		// Intentional no-op: BYOK users have no credit limit and "Unlimited" is shown in the UI.
	}

	/**
	 * Build a CompletionResponse from the proxy's normalised shape `{ content, usage, model, tool_calls? }`.
	 *
	 * Centralises the response assembly shared by all three proxy providers (Claude, OpenAI, Gemini)
	 * so the plural/singular tool-call contract cannot drift between them (see #893). Token counts are
	 * read from `$result['usage']`; the first proxy tool call (or null) is exposed via `tool_call` so
	 * is_tool_call() stays a simple null-check while the full array is preserved in `raw`.
	 * Prompt-cache counts (`cache_read_input_tokens` / `cache_creation_input_tokens`, reported by
	 * the Worker since NEXT_VERSION) map onto `cache_read_tokens` / `cache_write_tokens`, matching BYOK.
	 *
	 * @since 1.11.0
	 * @param array  $result The proxy's normalised response payload.
	 * @param string $model  The resolved model slug (Worker-reported, requested, or default).
	 * @return CompletionResponse
	 */
	protected function build_proxy_response( array $result, string $model ): CompletionResponse {
		$in_tokens  = (int) ( $result['usage']['input_tokens'] ?? 0 );
		$out_tokens = (int) ( $result['usage']['output_tokens'] ?? 0 );

		[ $first_tool_call ] = CompletionResponse::first_and_all_tool_calls_from_proxy( $result );

		return new CompletionResponse(
			content:            $result['content'] ?? '',
			model:              $model,
			prompt_tokens:      $in_tokens,
			completion_tokens:  $out_tokens,
			raw:                $result,
			tool_call:          $first_tool_call,
			credits_charged:    (int) ( $result['credits_charged'] ?? 0 ),
			cache_read_tokens:  (int) ( $result['usage']['cache_read_input_tokens'] ?? 0 ),
			cache_write_tokens: (int) ( $result['usage']['cache_creation_input_tokens'] ?? 0 ),
		);
	}

	/**
	 * Allowlisted model ID for a usage event.
	 *
	 * Only IDs from this provider's compiled list are sent, or the base ID of a dated
	 * snapshot of one (the longest matching ID wins, so `gpt-6-luna-2026-04-14` maps to
	 * `gpt-6-luna`, not a shorter listed prefix). Anything else, and every Ollama model, is `custom`,
	 * because free-text model names can identify a site or organisation.
	 *
	 * @param string $model Model ID from the response or request ('' = provider default).
	 * @return string
	 */
	private function telemetry_model( string $model ): string {
		if ( 'ollama' === $this->telemetry_route() ) {
			return 'custom';
		}
		if ( '' === $model ) {
			$model = $this->get_default_model();
		}
		$known = array_map( 'strval', array_keys( $this->get_models() ) );
		if ( in_array( $model, $known, true ) ) {
			return $model;
		}
		usort( $known, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		foreach ( $known as $id ) {
			if ( '' !== $id && str_starts_with( $model, $id . '-' ) ) {
				return $id;
			}
		}
		return 'custom';
	}

	/**
	 * Record the `ai_request` event for a completion or stream.
	 *
	 * @param CompletionRequest       $request     Originating request.
	 * @param CompletionResponse|null $response    Response on success.
	 * @param \Throwable|null         $error       Failure, when the call threw.
	 * @param int                     $started_ns  hrtime() at the start of the call.
	 * @param int                     $attempts    Number of tries.
	 * @param string                  $first_error Normalised code of the first failed try.
	 * @return void
	 */
	private function record_ai_request( CompletionRequest $request, ?CompletionResponse $response, ?\Throwable $error, int $started_ns, int $attempts, string $first_error ): void {
		if ( ! Telemetry::is_active() ) {
			return;
		}
		try {
			$route   = $this->telemetry_route();
			$feature = (string) ( $request->metadata['feature'] ?? '' );
			$model   = null !== $response && '' !== $response->model ? $response->model : $request->model;
			$turn_id = is_string( $request->metadata['turn_id'] ?? null ) ? $request->metadata['turn_id'] : '';
			$surface = Surface::from_metadata( $request->metadata );
			// Proxy-route token counts are sent, except when the site turned off
			// managed-service request statistics (#1076), so that switch keeps its meaning.
			$zero_tokens = 'proxy' === $route && ! ProxyClient::shares_usage_stats();
			Telemetry::record(
				'ai_request',
				array_merge(
					$this->common_event_props( $route, $error, $started_ns, $turn_id ),
					[
						'feature'          => in_array( $feature, [ 'chat', 'generator', 'seo', 'images' ], true ) ? $feature : 'other',
						'model'            => $this->telemetry_model( (string) $model ),
						'first_error_code' => $first_error,
						'input_tokens'     => null === $response || $zero_tokens ? 0 : $response->prompt_tokens,
						'output_tokens'    => null === $response || $zero_tokens ? 0 : $response->completion_tokens,
						'image_count'      => 0,
						'attempts'         => max( 1, $attempts ),
						// Not normalised here: EventSchema::sanitise() enforces Surface::VALUES.
						'surface'          => $surface,
					]
				)
			);
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Telemetry must never break an AI request.
		}
	}

	/**
	 * Record the `ai_request` event for an image generation.
	 *
	 * @param bool            $ok            Whether an image was generated.
	 * @param \Throwable|null $error         Failure, when the call threw.
	 * @param int             $started_ns    hrtime() at the start of the call.
	 * @param string          $turn_id       Request group ID from the options.
	 * @param string          $surface       Plugin screen from the options (since NEXT_VERSION).
	 * @return void
	 */
	private function record_image_request( bool $ok, ?\Throwable $error, int $started_ns, string $turn_id, string $surface ): void {
		if ( ! Telemetry::is_active() ) {
			return;
		}
		try {
			$route = $this->telemetry_route();
			Telemetry::record(
				'ai_request',
				array_merge(
					$this->common_event_props( $route, $error, $started_ns, $turn_id ),
					[
						'feature'          => 'images',
						'model'            => 'ollama' === $route ? 'custom' : $this->telemetry_image_model(),
						'first_error_code' => null === $error ? '' : ErrorCodes::normalise( $error ),
						'input_tokens'     => 0,
						'output_tokens'    => 0,
						'image_count'      => $ok ? 1 : 0,
						'attempts'         => 1,
						'surface'          => $surface,
					]
				)
			);
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Telemetry must never break image generation.
		}
	}

	/**
	 * Event properties shared by completions and images.
	 *
	 * @param string          $route      Telemetry route.
	 * @param \Throwable|null $error      Failure, if any.
	 * @param int             $started_ns hrtime() at the start of the call.
	 * @param string          $turn_id    Request group ID ('' = new one).
	 * @return array<string, string|int>
	 */
	private function common_event_props( string $route, ?\Throwable $error, int $started_ns, string $turn_id ): array {
		return [
			'provider'    => $this->get_slug(),
			'route'       => $route,
			'outcome'     => null === $error ? 'ok' : 'error',
			'error_code'  => null === $error ? '' : ErrorCodes::normalise( $error ),
			'http_status' => null === $error ? 200 : ( $error instanceof ProviderException ? $error->get_http_status() : 0 ),
			'latency_ms'  => (int) ( ( hrtime( true ) - $started_ns ) / 1_000_000 ),
			'turn_id'     => '' !== $turn_id ? $turn_id : Telemetry::new_turn_id(),
		];
	}
}
