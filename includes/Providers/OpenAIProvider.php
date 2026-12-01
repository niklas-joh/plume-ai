<?php
/**
 * AI provider implementation for the OpenAI API.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Providers\Streaming\OpenAIStreamAssembler;
use Plume\Providers\Streaming\SseParser;
use Plume\Providers\Streaming\StreamingHttp;
use Plume\Proxy\ProxyClient;
use Plume\Proxy\SiteRegistration;
use Plume\Telemetry\Surface;
use Plume\Tools\ToolRegistry;

/**
 * Handles completions, streaming, and image generation for OpenAI models.
 *
 * Sites without a configured key route through the managed proxy so that
 * usage is logged centrally; a configured API key calls the OpenAI API
 * directly, on any tier.
 *
 * @since 1.0.0
 */
class OpenAIProvider extends AbstractProvider {

	private const API_BASE      = 'https://api.openai.com/v1';
	private const DEFAULT_MODEL = 'gpt-6-sol';
	private const IMAGE_MODEL   = 'gpt-image-2.6-sunburst';
	private const IMAGE_QUALITY = 'medium';

	/**
	 * Sizes documented for the GPT Image models; anything else falls back to square.
	 *
	 * @since NEXT_VERSION
	 * @var string[]
	 */
	private const ALLOWED_IMAGE_SIZES = [ '1024x1024', '1536x1024', '1024x1536' ];

	/**
	 * Models offered in the selector.
	 *
	 * Mirrors the union of plume-proxy/src/index.ts DEFAULT_TIER_MODELS.openai
	 * (free + pro_managed) so the selector never offers a model the Worker will
	 * reject for proxy-routed (non-BYOK) requests. The Worker still enforces
	 * per-tier (getModelForTier returns allowed[0] for any non-tier model), so a
	 * model from the other tier is substituted cross-tier and the response reports
	 * the Worker-returned model. Keep the two in sync.
	 *
	 * @since 2.2.0 Visibility widened from private to public.
	 * @var array<string, string>
	 */
	public const MODELS = [
		'gpt-6-luna' => 'GPT-6 Luna',
		'gpt-6-sol'  => 'GPT-6 Sol',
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
	 * @param string $api_key OpenAI API key; empty string for proxy-routed tiers.
	 */
	public function __construct( private readonly string $api_key ) {}

	/**
	 * Return the provider slug used throughout the plugin.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	public function get_slug(): string {
		return 'openai';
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
	 * Build an OpenAI Chat Completions user message with the text and a data URL image part.
	 *
	 * Low detail keeps the image at a small, fixed token cost, which is plenty for alt text.
	 *
	 * @since NEXT_VERSION
	 * @param string $text   Prompt text.
	 * @param string $mime   Image MIME type.
	 * @param string $base64 Base64-encoded image bytes.
	 * @return array<string,mixed>
	 */
	public function image_message( string $text, string $mime, string $base64 ): ?array {
		return [
			'role'    => 'user',
			'content' => [
				[
					'type' => 'text',
					'text' => $text,
				],
				[
					'type'      => 'image_url',
					'image_url' => [
						'url'    => "data:{$mime};base64,{$base64}",
						'detail' => 'low',
					],
				],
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
	 *   - own API key → direct OpenAI API call (AbstractProvider logs usage)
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

		// Own key configured — direct OpenAI API call; AbstractProvider::complete() will log usage.
		$this->proxy_logged = false;
		$model              = ! empty( $request->model ) ? $request->model : self::DEFAULT_MODEL;
		$body               = $this->build_body( $request, $model );
		$raw                = $this->post( '/chat/completions', $body, HttpTimeout::resolve( $request->timeout, PLUME_HTTP_TIMEOUT ) );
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
	 * @since 1.0.0
	 * @param CompletionRequest $request The completion request.
	 * @return CompletionResponse
	 * @throws ProviderException When the proxy returns a WP_Error.
	 */
	private function complete_via_proxy( CompletionRequest $request ): CompletionResponse {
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
			// $request->tools carries OpenAI wire format so we cannot forward it directly.
			// TODO: have the caller pass tools in canonical proxy format so providers do not
			// need to re-register on every proxied request (SRP concern, tracked in #485).
			$options['tools'] = ( new ToolRegistry() )->get_for_provider( 'proxy' );
		}
		$feature = $request->metadata['feature'] ?? 'chat';
		$result  = ProxyClient::chat( $request->messages, $feature, $options, 'openai' );

		if ( is_wp_error( $result ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new ProviderException( $result->get_error_message(), 'openai', 0, [], null, $result->get_error_code() );
		}

		// ProxyClient::chat() already called UsageTracker::log_usage() — flag to suppress parent logging.
		$this->proxy_logged = true;

		// Build CompletionResponse directly from the proxy's normalised shape { content, usage, model, tool_calls? }.
		// parse_response() expects the upstream OpenAI wire format and cannot handle the normalised response.
		$worker_model = \sanitize_text_field( $result['model'] ?? '' );
		$model        = '' !== $worker_model ? $worker_model : $model;

		// Worker sends tool_calls (plural array); build_proxy_response() centralises the plural/singular
		// contract and response assembly shared with Claude and Gemini to prevent drift (see #893).
		return $this->build_proxy_response( $result, $model );
	}

	/**
	 * Stream a chat completion.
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
		$this->proxy_logged     = false;
		$model                  = ! empty( $request->model ) ? $request->model : self::DEFAULT_MODEL;
		$body                   = $this->build_body( $request, $model );
		$body['stream']         = true;
		$body['stream_options'] = [ 'include_usage' => true ];
		[ $raw, $stopped ]      = $this->stream_request(
			self::API_BASE . '/chat/completions',
			$this->http_args( $body, PLUME_HTTP_TIMEOUT ),
			new SseParser(),
			new OpenAIStreamAssembler(),
			$on_event,
			$control,
			HttpTimeout::resolve( $request->timeout, PLUME_HTTP_TIMEOUT ),
			fn( $response ) => $this->check_response( $response )
		);
		$response               = $this->parse_response( $raw, $model );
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
	 * Generate an image using the GPT Image model.
	 *
	 * @since 1.0.0
	 * @since 2.3.0 Renamed from generate_image(); AbstractProvider::generate_image() wraps it.
	 * @since NEXT_VERSION Moved from DALL-E 3 (removed from the API) to GPT Image, which returns base64 data.
	 * @param string $prompt  Image generation prompt.
	 * @param array  $options Optional overrides: 'size'.
	 * @since NEXT_VERSION Returns a GeneratedImage instead of saving to the media library.
	 * @return GeneratedImage
	 * @throws ProviderException When the API returns no image data.
	 */
	protected function do_generate_image( string $prompt, array $options ): GeneratedImage {
		// Style is composed by ImageLook before this call; see #1166 before adding provider-specific style code.
		$size = (string) ( $options['size'] ?? '1024x1024' );
		if ( ! in_array( $size, self::ALLOWED_IMAGE_SIZES, true ) ) {
			$size = '1024x1024';
		}

		// GPT Image models always return base64 and reject DALL-E-only parameters
		// (response_format, style, 'hd' quality), so none of those are sent.
		$body = [
			'model'   => self::IMAGE_MODEL,
			'prompt'  => $prompt,
			'n'       => 1,
			'size'    => $size,
			'quality' => self::IMAGE_QUALITY,
		];
		$raw  = $this->post( '/images/generations', $body, $this->image_timeout() );
		$b64  = (string) ( $raw['data'][0]['b64_json'] ?? '' );
		if ( '' === $b64 ) {
			throw new ProviderException( 'No image data in response', 'openai', 0, [], null, 'invalid_response' );
		}
		return GeneratedImage::from_base64( $b64, 'openai' );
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
	 * Build the Chat Completions request body.
	 *
	 * @since NEXT_VERSION
	 * @param CompletionRequest $request The completion request.
	 * @param string            $model   Resolved model ID.
	 * @return array
	 */
	private function build_body( CompletionRequest $request, string $model ): array {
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
		// Mirrors callOpenAI() in plume-proxy/src/index.ts: `max_tokens` is deprecated
		// for OpenAI reasoning models, and gpt-6-luna/sol allow function calling on
		// Chat Completions only with reasoning_effort 'none'.
		$body = [
			'model'                 => $model,
			'messages'              => $messages,
			'max_completion_tokens' => $request->max_tokens,
			'reasoning_effort'      => 'none',
			'temperature'           => $request->temperature,
		];
		if ( ! empty( $request->tools ) ) {
			$body['tools']       = $request->tools; // Already in OpenAI wire format from ToolRegistry.
			$body['tool_choice'] = $request->force_tool_use ? 'required' : 'auto';
		}
		return $body;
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
			'headers' => [
				'Authorization' => 'Bearer ' . $this->api_key,
				'Content-Type'  => 'application/json',
			],
			'body'    => wp_json_encode( $body ),
		];
	}

	/**
	 * POST a JSON body to the OpenAI API and return the decoded response.
	 *
	 * @since 1.0.0
	 * @param string $path API endpoint path (e.g. '/chat/completions').
	 * @param array  $body    Request payload.
	 * @param int    $timeout Request timeout in seconds; the default is a defensive fallback for callers that omit it (e.g. image generation).
	 * @return array
	 * @throws ProviderException On HTTP failure, timeout or non-2xx status.
	 */
	private function post( string $path, array $body, int $timeout = PLUME_HTTP_TIMEOUT ): array {
		return $this->check_response( wp_remote_post( self::API_BASE . $path, $this->http_args( $body, $timeout ) ) );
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
				throw HttpTimeout::to_exception( 'openai' );
			}
			throw new ProviderException( $response->get_error_message(), 'openai', 0, [], null, $response->get_error_code() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true ) ?? [];

		if ( $code < 200 || $code >= 300 ) {
			$msg = $data['error']['message'] ?? "HTTP {$code}";
			throw new ProviderException( $msg, 'openai', $code, $data ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return $data;
	}

	/**
	 * Parse a raw OpenAI API response into a CompletionResponse value object.
	 *
	 * Detects tool_calls finish reason and populates tool_call on the response
	 * when the model has invoked a function.
	 *
	 * @since 1.0.0
	 * @param array  $data  Decoded API response body.
	 * @param string $model Model identifier used when the response omits one.
	 * @return CompletionResponse
	 */
	private function parse_response( array $data, string $model ): CompletionResponse {
		$in_tokens  = (int) ( $data['usage']['prompt_tokens'] ?? 0 );
		$out_tokens = (int) ( $data['usage']['completion_tokens'] ?? 0 );

		$message       = $data['choices'][0]['message'] ?? [];
		$finish_reason = $data['choices'][0]['finish_reason'] ?? '';

		// Detect tool call response.
		if ( 'tool_calls' === $finish_reason ) {
			$tool_call_data = $message['tool_calls'][0] ?? null;
			if ( $tool_call_data ) {
				$arguments = json_decode( $tool_call_data['function']['arguments'] ?? '{}', true ) ?? [];
				return new CompletionResponse(
					content: '',
					model: $data['model'] ?? $model,
					prompt_tokens: $in_tokens,
					completion_tokens: $out_tokens,
					raw: $data,
					tool_call: [
						'id'        => $tool_call_data['id'],
						'name'      => $tool_call_data['function']['name'],
						'arguments' => $arguments,
					],
				);
			}
		}

		$content = $message['content'] ?? '';
		return new CompletionResponse(
			content:           $content,
			model:             $model,
			prompt_tokens:     $in_tokens,
			completion_tokens: $out_tokens,
			raw:               $data,
		);
	}
}
