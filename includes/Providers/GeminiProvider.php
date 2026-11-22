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

use Plume\Proxy\ProxyClient;
use Plume\Proxy\SiteRegistration;
use Plume\Tools\ToolRegistry;

/**
 * Handles completions, streaming, and image generation for Google Gemini models.
 *
 * Image generation uses the Imagen 3 model, decoding the base64-encoded response
 * directly to a temp file to avoid a second HTTP round trip.
 *
 * @since 1.0.0
 */
class GeminiProvider extends AbstractProvider {

	private const API_BASE      = 'https://generativelanguage.googleapis.com/v1beta';
	private const DEFAULT_MODEL = 'gemini-3.6-flash';
	private const IMAGE_MODEL   = 'imagen-3.0-generate-001';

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
		$contents           = $this->messages_to_contents( $request->messages );
		$body               = [ 'contents' => $contents ];
		if ( '' !== $request->system ) {
			$body['systemInstruction'] = [ 'parts' => [ [ 'text' => $request->system ] ] ];
		}
		if ( ! empty( $request->tools ) ) {
			$body['tools'] = $request->tools; // Already in Gemini wire format (functionDeclarations).
			if ( $request->force_tool_use ) {
				$body['tool_config'] = [ 'function_calling_config' => [ 'mode' => 'ANY' ] ];
			}
		}
		$raw = $this->post( "/models/{$model}:generateContent", $body, HttpTimeout::resolve( $request->timeout, PLUME_HTTP_TIMEOUT ) );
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
			'surface'    => is_string( $request->metadata['surface'] ?? null ) ? $request->metadata['surface'] : '',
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
	 * Simulate streaming by word-chunking a non-streaming completion.
	 *
	 * @since 1.0.0
	 * @param CompletionRequest $request  The completion request.
	 * @param callable          $on_chunk Callback invoked with each word token.
	 * @return CompletionResponse
	 * @throws ProviderException On HTTP failure or non-2xx status.
	 */
	protected function do_stream( CompletionRequest $request, callable $on_chunk ): CompletionResponse {
		$response = $this->do_complete( $request );
		foreach ( explode( ' ', $response->content ) as $i => $word ) {
			$on_chunk( ( $i > 0 ? ' ' : '' ) . $word );
		}
		return $response;
	}

	/**
	 * Generate an image using the Imagen 3 model.
	 *
	 * The base64-encoded image is decoded directly to a temp file to avoid a
	 * second HTTP request, then handed off to media_handle_sideload.
	 *
	 * @since 1.0.0
	 * @since NEXT_VERSION Renamed from generate_image(); AbstractProvider::generate_image() wraps it.
	 * @param string $prompt  Image generation prompt.
	 * @param array  $options Optional overrides: 'aspect_ratio'.
	 * @return int WordPress attachment ID.
	 * @throws ProviderException When the API returns no image data or sideload fails.
	 */
	protected function do_generate_image( string $prompt, array $options ): int {
		$body = [
			'instances'  => [ [ 'prompt' => $prompt ] ],
			'parameters' => [
				'sampleCount'       => 1,
				'aspectRatio'       => $options['aspect_ratio'] ?? '1:1',
				'safetyFilterLevel' => 'block_only_high',
			],
		];
		$raw  = $this->post( '/models/' . self::IMAGE_MODEL . ':predict', $body );
		$b64  = $raw['predictions'][0]['bytesBase64Encoded'] ?? '';
		$mime = $raw['predictions'][0]['mimeType'] ?? 'image/png';

		if ( empty( $b64 ) ) {
			throw new ProviderException( 'No image data in Imagen 3 response', 'gemini', 0, [], null, 'invalid_response' );
		}

		// Decode base64 directly to temp file (avoids second HTTP request).
		$tmp_file = tempnam( sys_get_temp_dir(), 'plume_img_' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writing AI-generated image to temp file; WP_Filesystem is not available in this context.
		file_put_contents( $tmp_file, base64_decode( $b64 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Decoding AI-generated image data; temp file write before media_handle_sideload.
		$ext      = str_contains( $mime, 'png' ) ? 'png' : 'jpg';
		$filename = 'imagen3-' . time() . '.' . $ext;

		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$attachment_id = media_handle_sideload(
			[
				'name'     => $filename,
				'tmp_name' => $tmp_file,
			],
			0,
			$prompt
		);
		wp_delete_file( $tmp_file );

		if ( is_wp_error( $attachment_id ) ) {
			throw new ProviderException(
				'Failed to save Imagen 3 image: ' . $attachment_id->get_error_message(), // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				'gemini',
				0,
				[],
				null,
				'media_save_failed'
			);
		}
		update_post_meta( $attachment_id, '_plume_prompt', sanitize_textarea_field( $prompt ) );
		return $attachment_id;
	}

	/**
	 * Route for usage events: keyless sites go through the managed proxy.
	 *
	 * @since NEXT_VERSION
	 * @return string 'proxy' or 'byok'.
	 */
	protected function telemetry_route(): string {
		return '' === $this->api_key ? 'proxy' : 'byok';
	}

	/**
	 * Image model ID for usage events.
	 *
	 * @since NEXT_VERSION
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
	 * POST a JSON body to the Gemini API and return the decoded response.
	 *
	 * @since 1.0.0
	 * @param string $path API endpoint path (e.g. '/models/gemini-3.6-flash:generateContent').
	 * @param array  $body    Request payload.
	 * @param int    $timeout Request timeout in seconds; the default is a defensive fallback for callers that omit it (e.g. image generation).
	 * @return array
	 * @throws ProviderException On HTTP failure, timeout or non-2xx status.
	 *
	 * phpcs:ignore Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- HttpTimeout::to_exception() returns a ProviderException the sniff cannot resolve.
	 */
	private function post( string $path, array $body, int $timeout = PLUME_HTTP_TIMEOUT ): array {
		$url      = self::API_BASE . $path . '?key=' . rawurlencode( $this->api_key );
		$response = wp_remote_post(
			$url,
			[
				'timeout' => $timeout,
				'headers' => [ 'Content-Type' => 'application/json' ],
				'body'    => wp_json_encode( $body ),
			]
		);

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
