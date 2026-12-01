<?php
/**
 * AI provider implementation for the Google Gemini API.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Providers\Streaming\GeminiStreamAssembler;
use Plume\Providers\Streaming\SseParser;
use Plume\Providers\Streaming\StreamingHttp;
use Plume\Proxy\ProxyClient;
use Plume\Proxy\SiteRegistration;
use Plume\Telemetry\Surface;
use Plume\Tools\ToolRegistry;

/**
 * Handles completions, streaming, and image generation for Google Gemini models.
 *
 * Image generation uses the Nano Banana image model through the Interactions API,
 * which returns the image as base64 data in the response.
 *
 * @since 1.0.0
 */
class GeminiProvider extends AbstractProvider {

	private const API_BASE      = 'https://generativelanguage.googleapis.com/v1beta';
	private const DEFAULT_MODEL = 'gemini-3.6-flash';
	private const IMAGE_MODEL   = 'gemini-nano-banana-2.1';

	/**
	 * Aspect ratios offered on the Images screen; anything else falls back to square.
	 *
	 * @since NEXT_VERSION
	 * @var string[]
	 */
	private const ALLOWED_ASPECT_RATIOS = [ '1:1', '4:3', '16:9', '9:16' ];

	/**
	 * Mirrors the union of the Worker's DEFAULT_TIER_MODELS.gemini.free and
	 * .pro_managed allow-lists (plume-proxy/src/index.ts) so the dropdown
	 * never offers a model the Worker will reject for proxy-routed (non-BYOK)
	 * requests — see #906. free -> gemini-3.1-flash-lite, pro_managed ->
	 * gemini-3.6-flash; the Worker alone decides which tier gets which.
	 *
	 * @since 2.2.0 Visibility widened from private to public.
	 * @var array<string, string>
	 */
	public const MODELS = [
		'gemini-3.1-flash-lite' => 'Gemini 3.1 Flash Lite',
		'gemini-3.6-flash'      => 'Gemini 3.6 Flash',
	];

	/**
	 * Tracks whether the proxy handled logging so maybe_log() can skip double-logging.
	 *
	 * Mutable flag reset in do_complete() (pro_byok path) and maybe_log() (proxy path).
	 * PHP does not run concurrent requests on the same instance, so there is no race risk
	 * in practice; a future async runtime should replace this with a tagged return value.
	 *
	 * @var bool
	 */
	private bool $proxy_logged = false;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param string $api_key Google AI Studio API key; empty string for proxy-routed tiers.
	 */
	public function __construct( private readonly string $api_key ) {}

	/**
	 * Return the provider slug used throughout the plugin.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	public function get_slug(): string {
		return 'gemini';
	}

	/**
	 * Return the available model identifiers keyed by model ID.
	 *
	 * @since 1.0.0
	 * @return array<string, string>
	 */
	public function get_models(): array {
		return self::MODELS;
	}

	/**
	 * Return the default model identifier.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	public function get_default_model(): string {
		return self::DEFAULT_MODEL;
	}

	/**
	 * Build a Gemini user message with an inline_data image part followed by the text.
	 *
	 * Uses `parts` so messages_to_contents() passes it through unchanged.
	 *
	 * @since NEXT_VERSION
	 * @param string $text   Prompt text.
	 * @param string $mime   Image MIME type.
	 * @param string $base64 Base64-encoded image bytes.
	 * @return array<string,mixed>
	 */
	public function image_message( string $text, string $mime, string $base64 ): ?array {
		return [
			'role'  => 'user',
			'parts' => [
				[
					'inline_data' => [
						'mime_type' => $mime,
						'data'      => $base64,
					],
				],
				[ 'text' => $text ],
			],
		];
	}

	/**
	 * Return true if the provider can handle requests for the current user.
	 *
	 * Available when an API key is set (direct calls), or when the site is
	 * registered with the managed proxy. Never tier-dependent — any tier may
	 * bring its own key (WP.org Guideline 5).
	 *
	 * @since 1.0.0
	 * @since 1.12.0 Tier no longer consulted; key presence or proxy
	 *                      registration alone decides availability.
	 * @return bool
	 */
	public function is_available(): bool {
		return '' !== $this->api_key || SiteRegistration::is_registered();
	}

	/**
	 * Route completion by key presence:
	 *   - no API key  → managed proxy (ProxyClient handles usage logging)
	 *   - own API key → direct Gemini API call (AbstractProvider logs usage)
	 *
	 * @since 1.0.0
	 * @since 1.12.0 Routes on the configured API key instead of the tier,
	 *                      so every tier can use its own key.
	 * @param CompletionRequest $request The completion request.
	 * @return CompletionResponse
	 * @throws ProviderException On API or proxy failure.
	 */
	protected function do_complete( CompletionRequest $request ): CompletionResponse {
		if ( '' === $this->api_key ) {
			return $this->complete_via_proxy( $request );
		}

		// Own key configured — direct Gemini API call; AbstractProvider::complete() will log usage.
		$this->proxy_logged = false;
		$model              = ! empty( $request->model ) ? $request->model : self::DEFAULT_MODEL;
		$body               = $this->build_body( $request );
		$raw                = $this->post( "/models/{$model}:generateContent", $body, HttpTimeout::resolve( $request->timeout, PLUME_HTTP_TIMEOUT ) );
		return $this->parse_response( $raw, $model );
	}

	/**
	 * Suppress AbstractProvider usage logging when the proxy already logged it.
	 *
	 * @since 1.0.0
	 * @param CompletionRequest  $request  The original completion request.
	 * @param CompletionResponse $response The completed response.
	 * @return void
	 */
	protected function maybe_log( CompletionRequest $request, CompletionResponse $response ): void {
		if ( $this->proxy_logged ) {
			$this->proxy_logged = false; // Reset for re-use.
			return;
		}
		parent::maybe_log( $request, $response );
	}

	/**
	 * Send the completion request through the NJ proxy client.
	 *
	 * The proxy receives messages in standard user/assistant roles; the Worker
	 * translates them to Gemini's user/model convention before forwarding.
	 *
	 * @since 1.0.0
	 * @param CompletionRequest $request The completion request.
	 * @return CompletionResponse
	 * @throws ProviderException When the proxy returns a WP_Error.
	 */
	private function complete_via_proxy( CompletionRequest $request ): CompletionResponse {
		// The model sent here is a hint only — the Worker's getModelForTier() may override
		// it to enforce the tier's allowed model list.
		$model       = ! empty( $request->model ) ? $request->model : self::DEFAULT_MODEL;
		$raw_options = [
			'model'      => $model,
			'max_tokens' => $request->max_tokens,
			'system'     => '' !== $request->system ? $this->build_system_field( $request->system ) : null,
			'timeout'    => $request->timeout > 0 ? $request->timeout : null,
			'surface'    => Surface::from_metadata( $request->metadata ),
		];
		$options     = array_filter( $raw_options, fn( $v ) => null !== $v );
		if ( ! empty( $request->tools ) ) {
			// Re-instantiate ToolRegistry to obtain the canonical proxy format.
			// $request->tools carries Gemini wire format so we cannot forward it directly.
			// TODO: have the caller pass tools in canonical proxy format so providers do not
			// need to re-register on every proxied request (SRP concern, tracked in #485).
			$options['tools'] = ( new ToolRegistry() )->get_for_provider( 'proxy' );
		}
		$feature = $request->metadata['feature'] ?? 'chat';
		$result  = ProxyClient::chat( $request->messages, $feature, $options, 'gemini' );

		if ( is_wp_error( $result ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new ProviderException( $result->get_error_message(), 'gemini', 0, [], null, $result->get_error_code() );
		}

		// ProxyClient::chat() already called UsageTracker::log_usage() — flag to suppress parent logging.
		$this->proxy_logged = true;

		// Build CompletionResponse directly from the proxy's normalised shape { content, usage, model, tool_calls? }.
		// parse_response() expects the upstream Gemini wire format and cannot handle the normalised response.
		$worker_model = \sanitize_text_field( $result['model'] ?? '' );
		$model        = '' !== $worker_model ? $worker_model : $model;

		// Worker sends tool_calls (plural array); build_proxy_response() centralises the plural/singular
		// contract and response assembly shared with Claude and OpenAI to prevent drift (see #893).
		return $this->build_proxy_response( $result, $model );
	}

	/**
	 * Stream a completion through streamGenerateContent (SSE).
	 *
	 * Keyless sites go through the managed proxy, which does not stream yet: the
	 * completion's events are then delivered in one burst at the end.
	 *
	 * @since 1.0.0
	 * @since NEXT_VERSION Streams own-key calls for real instead of word-splitting a completion.
	 * @param CompletionRequest  $request  The completion request.
	 * @param callable           $on_event Receives each StreamEvent.
	 * @param StreamControl|null $control  Stop signal and tick hook.
	 * @return CompletionResponse
	 * @throws ProviderException On HTTP failure, timeout, non-2xx status or a stream error.
	 */
	protected function do_stream( CompletionRequest $request, callable $on_event, ?StreamControl $control ): CompletionResponse {
		if ( '' === $this->api_key ) {
			return $this->stream_via_complete( $request, $on_event );
		}
		$this->proxy_logged = false;
		$model              = ! empty( $request->model ) ? $request->model : self::DEFAULT_MODEL;
		[ $raw, $stopped ]  = $this->stream_request(
			$this->url( "/models/{$model}:streamGenerateContent", [ 'alt' => 'sse' ] ),
			$this->http_args( $this->build_body( $request ), PLUME_HTTP_TIMEOUT ),
			new SseParser(),
			new GeminiStreamAssembler(),
			$on_event,
			$control,
			HttpTimeout::resolve( $request->timeout, PLUME_HTTP_TIMEOUT ),
			fn( $response ) => $this->check_response( $response )
		);
		$response           = $this->parse_response( $raw, $model );
		return $stopped ? $response->with_partial() : $response;
	}

	/**
	 * Own-key calls stream when the cURL transport is available; the proxy route does not yet.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function supports_streaming(): bool {
		return '' !== $this->api_key && StreamingHttp::is_supported();
	}

	/**
	 * Generate an image using the Nano Banana image model.
	 *
	 * @since 1.0.0
	 * @since 2.3.0 Renamed from generate_image(); AbstractProvider::generate_image() wraps it.
	 * @since NEXT_VERSION Moved from Imagen 3 (shut down) to Nano Banana via the Interactions API.
	 * @param string $prompt  Image generation prompt.
	 * @param array  $options Optional overrides: 'aspect_ratio'.
	 * @since NEXT_VERSION Returns a GeneratedImage instead of saving to the media library.
	 * @return GeneratedImage
	 * @throws ProviderException When the API returns no image data.
	 */
	protected function do_generate_image( string $prompt, array $options ): GeneratedImage {
		// Style is composed by ImageLook before this call; see #1166 before adding provider-specific style code.
		$aspect_ratio = (string) ( $options['aspect_ratio'] ?? '1:1' );
		if ( ! in_array( $aspect_ratio, self::ALLOWED_ASPECT_RATIOS, true ) ) {
			$aspect_ratio = '1:1';
		}

		$body  = [
			'model'           => self::IMAGE_MODEL,
			'input'           => $prompt,
			'response_format' => [
				'type'         => 'image',
				'aspect_ratio' => $aspect_ratio,
				'image_size'   => '1K',
			],
		];
		$raw   = $this->post( '/interactions', $body, $this->image_timeout() );
		$image = self::find_image_data( $raw );

		if ( '' === $image ) {
			throw new ProviderException( 'No image data in Gemini image response', 'gemini', 0, [], null, 'invalid_response' );
		}

		// The MIME type is read from the bytes; the response's mime_type is not trusted.
		return GeneratedImage::from_base64( $image, 'gemini' );
	}

	/**
	 * Find the first image's base64 data in an Interactions API response.
	 *
	 * The response nests output as steps[] -> content[]; scanning every step keeps
	 * this working if the API adds thinking or text steps before the image.
	 *
	 * @since NEXT_VERSION
	 * @param array $raw Decoded Interactions API response.
	 * @return string Base64 image data, or '' when none is present.
	 */
	private static function find_image_data( array $raw ): string {
		foreach ( (array) ( $raw['steps'] ?? [] ) as $step ) {
			foreach ( (array) ( $step['content'] ?? [] ) as $block ) {
				if ( 'image' === ( $block['type'] ?? '' ) && is_string( $block['data'] ?? null ) && '' !== $block['data'] ) {
					return $block['data'];
				}
			}
		}
		return '';
	}

	/**
	 * Route for usage events: keyless sites go through the managed proxy.
	 *
	 * @since 2.3.0
	 * @return string 'proxy' or 'byok'.
	 */
	protected function telemetry_route(): string {
		return '' === $this->api_key ? 'proxy' : 'byok';
	}

	/**
	 * Image model ID for usage events.
	 *
	 * @since 2.3.0
	 * @return string
	 */
	protected function telemetry_image_model(): string {
		return self::IMAGE_MODEL;
	}

	/**
	 * Convert OpenAI-style message array to Gemini contents format.
	 *
	 * Tool-exchange turns built by ChatRestController::append_tool_exchange()'s
	 * 'gemini' case already carry Gemini-native `role`/`parts` (functionCall/
	 * functionResponse), not `content` — passed through verbatim here instead of
	 * being re-wrapped as `{text: null}`, which Gemini rejects (a Part must have
	 * exactly one of its oneof fields — text, functionCall, functionResponse, etc. —
	 * initialized; a missing `content` produces an empty, invalid Part otherwise).
	 *
	 * @since 1.0.0
	 * @param array $messages Array of messages with 'role' + either 'content' or 'parts'.
	 * @return array
	 */
	private function messages_to_contents( array $messages ): array {
		return array_map(
			fn( $m ) => isset( $m['parts'] )
				? [
					'role'  => $m['role'],
					'parts' => $m['parts'],
				]
				: [
					'role'  => 'assistant' === $m['role'] ? 'model' : 'user',
					'parts' => [ [ 'text' => $m['content'] ] ],
				],
			$messages
		);
	}

	/**
	 * Build the generateContent request body.
	 *
	 * @since NEXT_VERSION
	 * @param CompletionRequest $request The completion request.
	 * @return array
	 */
	private function build_body( CompletionRequest $request ): array {
		$body = [ 'contents' => $this->messages_to_contents( $request->messages ) ];
		if ( '' !== $request->system ) {
			$body['systemInstruction'] = [ 'parts' => [ [ 'text' => $request->system ] ] ];
		}
		if ( ! empty( $request->tools ) ) {
			$body['tools'] = $request->tools; // Already in Gemini wire format (functionDeclarations).
			if ( $request->force_tool_use ) {
				$body['tool_config'] = [ 'function_calling_config' => [ 'mode' => 'ANY' ] ];
			}
		}
		return $body;
	}

	/**
	 * Full API URL with the key (and any extra query args) appended.
	 *
	 * @since NEXT_VERSION
	 * @param string               $path  API endpoint path.
	 * @param array<string,string> $query Extra query args, placed before the key.
	 * @return string
	 */
	private function url( string $path, array $query = [] ): string {
		$query['key'] = $this->api_key;
		return self::API_BASE . $path . '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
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
	 * POST a JSON body to the Gemini API and return the decoded response.
	 *
	 * @since 1.0.0
	 * @param string $path API endpoint path (e.g. '/models/gemini-3.6-flash:generateContent').
	 * @param array  $body    Request payload.
	 * @param int    $timeout Request timeout in seconds; the default is a defensive fallback for callers that omit it (e.g. image generation).
	 * @return array
	 * @throws ProviderException On HTTP failure, timeout or non-2xx status.
	 */
	private function post( string $path, array $body, int $timeout = PLUME_HTTP_TIMEOUT ): array {
		return $this->check_response( wp_remote_post( $this->url( $path ), $this->http_args( $body, $timeout ) ) );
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
				throw HttpTimeout::to_exception( 'gemini' );
			}
			throw new ProviderException( $response->get_error_message(), 'gemini', 0, [], null, $response->get_error_code() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true ) ?? [];

		if ( $code < 200 || $code >= 300 ) {
			$msg = $data['error']['message'] ?? "HTTP {$code}";
			throw new ProviderException( $msg, 'gemini', $code, $data ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		return $data;
	}

	/**
	 * Parse a raw Gemini API response into a CompletionResponse value object.
	 *
	 * Detects functionCall parts and populates tool_call on the response when the
	 * model has invoked a function. Gemini does not always return a stable call ID,
	 * so one is generated locally when absent.
	 *
	 * @since 1.0.0
	 * @param array  $data  Decoded API response body.
	 * @param string $model Model identifier used when the response omits one.
	 * @return CompletionResponse
	 */
	private function parse_response( array $data, string $model ): CompletionResponse {
		$meta       = $data['usageMetadata'] ?? [];
		$in_tokens  = (int) ( $meta['promptTokenCount'] ?? 0 );
		$out_tokens = (int) ( $meta['candidatesTokenCount'] ?? 0 );

		// Check for a functionCall in the response parts.
		$parts = $data['candidates'][0]['content']['parts'] ?? [];
		foreach ( $parts as $part ) {
			if ( isset( $part['functionCall'] ) ) {
				$fc = $part['functionCall'];
				// Gemini does not always return a stable call ID; generate one for history use.
				$call_id = $fc['id'] ?? \uniqid( 'gemini_', true );
				return new CompletionResponse(
					content: '',
					model: $data['modelVersion'] ?? $model,
					prompt_tokens: $in_tokens,
					completion_tokens: $out_tokens,
					raw: [
						'data'    => $data,
						'call_id' => $call_id,
					], // Preserve generated call_id for history reconstruction.
					tool_call: [
						'id'        => $call_id,
						'name'      => $fc['name'],
						'arguments' => $fc['args'] ?? [],
					],
				);
			}
		}

		// Gemini 3.x's thought-signature mechanism can prepend a signature-only part
		// with no `text` before the actual answer — reading only parts[0] silently
		// drops the reply, so every text part is concatenated in order instead.
		$content = implode(
			'',
			array_map(
				static fn( array $part ): string => $part['text'] ?? '',
				$data['candidates'][0]['content']['parts'] ?? []
			)
		);
		return new CompletionResponse(
			content:           $content,
			model:             $model,
			prompt_tokens:     $in_tokens,
			completion_tokens: $out_tokens,
			raw:               $data,
		);
	}
}
