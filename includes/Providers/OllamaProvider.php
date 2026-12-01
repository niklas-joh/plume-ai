<?php
/**
 * AI provider implementation for locally-hosted Ollama models.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Providers\Streaming\NdjsonParser;
use Plume\Providers\Streaming\OllamaStreamAssembler;
use Plume\Providers\Streaming\StreamingHttp;

/**
 * Handles completions via a local Ollama instance.
 *
 * Ollama does not support function/tool calling in the plugin's tool-use
 * protocol, so tool definitions are never forwarded to this provider.
 *
 * @since 1.0.0
 */
class OllamaProvider extends AbstractProvider {

	private const DEFAULT_MODEL = 'llama3.2';

	/** Seconds; Ollama can be slow on first run. */
	private const DEFAULT_TIMEOUT = 120;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param string $base_url      Base URL of the Ollama HTTP server.
	 * @param string $default_model Default model tag to use when none is specified.
	 */
	public function __construct(
		private readonly string $base_url = 'http://localhost:11434',
		private readonly string $default_model = self::DEFAULT_MODEL,
	) {}

	/**
	 * Return the provider slug used throughout the plugin.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	public function get_slug(): string {
		return 'ollama';
	}

	/**
	 * Return the available model identifiers keyed by model tag.
	 *
	 * @since 1.0.0
	 * @return array<string, string>
	 */
	public function get_models(): array {
		return [ $this->default_model => $this->default_model ];
	}

	/**
	 * Return the default model identifier.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	public function get_default_model(): string {
		return $this->default_model;
	}

	/**
	 * Return true when a base URL is configured.
	 *
	 * @since 1.0.0
	 * @return bool
	 */
	public function is_available(): bool {
		return '' !== $this->base_url;
	}

	/**
	 * Ollama does not support function/tool calling in the plugin's tool-use protocol.
	 *
	 * @since 1.0.0
	 * @return bool
	 */
	public function supports_tools(): bool {
		return false;
	}

	/**
	 * Send a completion request to Ollama and return the response.
	 *
	 * @since 1.0.0
	 * @param CompletionRequest $request The completion request.
	 * @return CompletionResponse
	 * @throws ProviderException On HTTP failure or non-2xx status.
	 */
	protected function do_complete( CompletionRequest $request ): CompletionResponse {
		$raw = $this->post( '/api/chat', $this->build_body( $request ), HttpTimeout::resolve( $request->timeout, self::DEFAULT_TIMEOUT ) );
		return $this->parse_response( $raw );
	}

	/**
	 * Stream a completion from Ollama's NDJSON chat endpoint.
	 *
	 * @since 1.0.0
	 * @since NEXT_VERSION Streams for real instead of word-splitting a completion.
	 * @param CompletionRequest  $request  The completion request.
	 * @param callable           $on_event Receives each StreamEvent.
	 * @param StreamControl|null $control  Stop signal and tick hook.
	 * @return CompletionResponse
	 * @throws ProviderException On HTTP failure, timeout, non-2xx status or a stream error.
	 */
	protected function do_stream( CompletionRequest $request, callable $on_event, ?StreamControl $control ): CompletionResponse {
		$body              = $this->build_body( $request );
		$body['stream']    = true;
		[ $raw, $stopped ] = $this->stream_request(
			rtrim( $this->base_url, '/' ) . '/api/chat',
			$this->http_args( $body, self::DEFAULT_TIMEOUT ),
			new NdjsonParser(),
			new OllamaStreamAssembler(),
			$on_event,
			$control,
			HttpTimeout::resolve( $request->timeout, self::DEFAULT_TIMEOUT ),
			fn( $response ) => $this->check_response( $response )
		);
		$response          = $this->parse_response( $raw );
		return $stopped ? $response->with_partial() : $response;
	}

	/**
	 * Ollama streams whenever the cURL transport is available.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function supports_streaming(): bool {
		return StreamingHttp::is_supported();
	}

	/**
	 * Image generation is not supported by Ollama.
	 *
	 * @since 1.0.0
	 * @since 2.3.0 Renamed from generate_image(); throws with code `image_unsupported`.
	 * @param string $prompt  Image generation prompt.
	 * @param array  $options Optional generation options.
	 * @throws ProviderException Always — Ollama does not support image generation.
	 */
	protected function do_generate_image( string $prompt, array $options ): never {
		throw new ProviderException(
			'Ollama does not support image generation. Use Gemini or OpenAI.',
			'ollama',
			0,
			[],
			null,
			'image_unsupported'
		);
	}

	/**
	 * Route for usage events.
	 *
	 * @since 2.3.0
	 * @return string Always 'ollama'.
	 */
	protected function telemetry_route(): string {
		return 'ollama';
	}

	/**
	 * Build the /api/chat request body (non-streaming; do_stream() turns streaming on).
	 *
	 * @since NEXT_VERSION
	 * @param CompletionRequest $request The completion request.
	 * @return array
	 */
	private function build_body( CompletionRequest $request ): array {
		$messages = $request->messages;
		if ( '' !== $request->system ) {
			array_unshift(
				$messages,
				[
					'role'    => 'system',
					'content' => $request->system,
				]
			);
		}
		return [
			'model'    => ! empty( $request->model ) ? $request->model : $this->default_model,
			'messages' => $messages,
			'stream'   => false,
			'options'  => [ 'temperature' => $request->temperature ],
		];
	}

	/**
	 * Turn a decoded /api/chat response into a CompletionResponse.
	 *
	 * @since NEXT_VERSION
	 * @param array $raw Decoded response body.
	 * @return CompletionResponse
	 */
	private function parse_response( array $raw ): CompletionResponse {
		return new CompletionResponse(
			$raw['message']['content'] ?? '',
			$raw['model'] ?? $this->default_model,
			(int) ( $raw['prompt_eval_count'] ?? 0 ),
			(int) ( $raw['eval_count'] ?? 0 ),
			raw: $raw
		);
	}

	/**
	 * Request args for wp_remote_post() with a JSON body.
	 *
	 * @param array $body    Request payload.
	 * @param int   $timeout Request timeout in seconds.
	 * @return array
	 */
	private function http_args( array $body, int $timeout ): array {
		return [
			'timeout' => $timeout,
			'headers' => [ 'Content-Type' => 'application/json' ],
			'body'    => wp_json_encode( $body ),
		];
	}

	/**
	 * POST a JSON body to the Ollama API and return the decoded response.
	 *
	 * @since 1.0.0
	 * @param string $path API endpoint path (e.g. '/api/chat').
	 * @param array  $body    Request payload.
	 * @param int    $timeout Request timeout in seconds; the default is a defensive fallback for callers that omit it.
	 * @return array
	 * @throws ProviderException On HTTP failure, timeout or non-2xx status.
	 */
	private function post( string $path, array $body, int $timeout = self::DEFAULT_TIMEOUT ): array {
		return $this->check_response( wp_remote_post( rtrim( $this->base_url, '/' ) . $path, $this->http_args( $body, $timeout ) ) );
	}

	/**
	 * Map a wp_remote_post() result to the decoded body, or throw.
	 *
	 * @since NEXT_VERSION
	 * @param array|\WP_Error $response wp_remote_post() result.
	 * @return array
	 * @throws ProviderException On HTTP failure, timeout or non-2xx status.
	 *
	 * phpcs:ignore Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- HttpTimeout::to_exception() returns a ProviderException the sniff cannot resolve.
	 */
	private function check_response( array|\WP_Error $response ): array {
		if ( is_wp_error( $response ) ) {
			if ( HttpTimeout::is_timeout( $response ) ) {
				throw HttpTimeout::to_exception( 'ollama' );
			}
			throw new ProviderException( $response->get_error_message(), 'ollama', 0, [], null, $response->get_error_code() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true ) ?? [];

		if ( $code < 200 || $code >= 300 ) {
			throw new ProviderException( $data['error'] ?? "HTTP {$code}", 'ollama', $code, $data ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		return $data;
	}
}
