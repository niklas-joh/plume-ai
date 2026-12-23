<?php
/**
 * AI provider implementation for the Anthropic Claude API.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Providers\Streaming\ClaudeStreamAssembler;
use Plume\Providers\Streaming\SseParser;
use Plume\Providers\Streaming\StreamingHttp;
use Plume\Proxy\ProxyClient;
use Plume\Proxy\SiteRegistration;
use Plume\Telemetry\Surface;
use Plume\Tiers\WorkerConfig;
use Plume\Tools\ToolRegistry;
use Plume\Tools\ToolWireFormat;

/**
 * Handles completions, streaming, and key-aware routing for Anthropic Claude.
 *
 * Sites without a configured key route through the managed proxy so that
 * the service counts the credits; a configured API key calls the Anthropic API
 * directly, on any tier.
 *
 * @since 1.0.0
 */
class ClaudeProvider extends AbstractProvider {

	private const API_BASE         = 'https://api.anthropic.com/v1';
	private const API_VERSION      = '2023-06-01';
	private const DEFAULT_MODEL    = self::MODEL_SONNET_5_6;
	private const MODEL_OPUS_5_6   = 'claude-opus-5-6';
	private const MODEL_SONNET_5_6 = 'claude-sonnet-5-6';
	private const MODEL_SONNET_5_5 = 'claude-sonnet-5-5';
	private const MODEL_HAIKU_5_5  = 'claude-haiku-5-5';
	// Lets a request ask the API to drop a replayed thinking block it can no longer verify.
	private const THINKING_BINDING_BETA = 'thinking-binding-controls-2026-08-01';
	// Thinking counts towards max_tokens, so a model that always thinks is given this much on top.
	private const THINKING_HEADROOM_TOKENS = 1024;
	// English text averages ~4 chars/token; Anthropic's minimum cacheable prompt is 2,048 tokens.
	private const CACHE_MIN_CHARS = 8_192;
	// Stop reason the API returns when it cannot hold a tool call to its schema.
	private const STOP_SCHEMA_FAILED = 'schema_enforcement_failed';

	/**
	 * Tools whose input is streamed as Claude writes it (fine-grained tool streaming).
	 *
	 * These carry a plan's analysis or post content, so their arguments are worth showing
	 * before the call completes. Set only on streaming requests.
	 *
	 * @since 2.4.0
	 * @var string[]
	 */
	private const EAGER_INPUT_TOOLS = ToolRegistry::SINGLE_USE_TOOLS;

	/**
	 * Selectable model ids mapped to display labels.
	 *
	 * The list for a site's own key. It is not the managed list, which the Worker
	 * decides (TIER_MODELS in plume-proxy/src/index.ts), so adding a model here
	 * needs no Worker change. Public and read-only so ModelLabels can resolve a
	 * human name from one source.
	 *
	 * @since 2.2.0 Visibility widened from private to public.
	 * @since 2.6.0 Added Claude Sonnet 5.5 and Claude Haiku 5.5.
	 * @since NEXT_VERSION Claude Sonnet 5.6 replaces 5.5; added Claude Opus 5.6.
	 * @var array<string, string>
	 */
	public const MODELS = [
		self::MODEL_OPUS_5_6        => 'Claude Opus 5.6',
		'claude-opus-4-6'           => 'Claude Opus 4.6',
		self::MODEL_SONNET_5_6      => 'Claude Sonnet 5.6',
		'claude-sonnet-4-6'         => 'Claude Sonnet 4.6',
		self::MODEL_HAIKU_5_5       => 'Claude Haiku 5.5',
		'claude-haiku-4-5-20251001' => 'Claude Haiku 4.5',
	];

	/**
	 * Models that think when a request does not say, with the setting that turns it
	 * off or down.
	 *
	 * Mirrors MODEL_THINKING in plume-proxy/src/providers.ts, so a call with an own
	 * key sends what the managed route sends. Claude Sonnet 5.5 answers `disabled`
	 * with a 400, so `between_tools` (its lowest setting) is what it gets, and its
	 * thinking blocks come back in the reply and are given back with the tool
	 * results (ToolExchange::append_tool_exchange()). Claude Haiku 5.5 takes
	 * `disabled`, so it has none to give back. Any model not named here is left to
	 * its own default. Claude 5.6 cannot turn thinking off: see
	 * ALWAYS_THINKING_EFFORT.
	 *
	 * @since 2.6.0
	 * @var array<string, array{type: string}>
	 */
	private const MODEL_THINKING = [
		self::MODEL_SONNET_5_5 => [ 'type' => 'between_tools' ],
		self::MODEL_HAIKU_5_5  => [ 'type' => 'disabled' ],
	];

	/**
	 * Effort level chat sends for a model that thinks.
	 *
	 * Mirrors CHAT_EFFORT in plume-proxy/src/providers.ts. It is the same on every
	 * request to that model, because Anthropic answers an effort that differs from
	 * one message to the next of a conversation with a 400.
	 *
	 * @since 2.6.0
	 * @var array<string, string>
	 */
	private const CHAT_EFFORT = [
		self::MODEL_SONNET_5_5 => 'medium',
	];

	/**
	 * Models whose thinking cannot be turned off, with the effort every request to
	 * them carries, whatever the feature.
	 *
	 * Mirrors ALWAYS_THINKING_EFFORT in plume-proxy/src/providers.ts. Their
	 * thinking blocks come back in the reply and are given back with the tool
	 * results, like Claude Sonnet 5.5's.
	 *
	 * @since NEXT_VERSION
	 * @var array<string, string>
	 */
	private const ALWAYS_THINKING_EFFORT = [
		self::MODEL_SONNET_5_6 => 'low',
		self::MODEL_OPUS_5_6   => 'low',
	];

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param string $api_key Anthropic API key; empty string for proxy-routed tiers.
	 */
	public function __construct( private readonly string $api_key ) {}

	/**
	 * Return the provider slug used throughout the plugin.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	public function get_slug(): string {
		return 'claude';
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
	 * Build an Anthropic user message with a base64 image block followed by the text.
	 *
	 * @since 2.4.0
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
					'type'   => 'image',
					'source' => [
						'type'       => 'base64',
						'media_type' => $mime,
						'data'       => $base64,
					],
				],
				[
					'type' => 'text',
					'text' => $text,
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
	 *   - no API key  → managed proxy (ProxyClient records the credit count)
	 *   - own API key → direct Anthropic API call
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

		$body = $this->build_body( $request );
		$raw  = $this->post( '/messages', $body, HttpTimeout::resolve( $request->timeout, PLUME_HTTP_TIMEOUT ) );
		return $this->parse_response( $raw, $request );
	}

	/**
	 * Hand a completion to the managed service as a batch job and return its id.
	 *
	 * Only the managed Claude route has jobs, so this is not on ProviderInterface, and a provider that
	 * holds an own key refuses it with nothing sent: an own-key call must never reach the jobs address.
	 * It builds the request the same way a synchronous call does (system prompt caching, tools and
	 * model included). The exception has status 0, so nothing retries it, and carries the Worker's code.
	 * Its raw response has `uncertain` set when the job may exist all the same.
	 *
	 * @since 2.6.0
	 * @param CompletionRequest $request The completion request.
	 * @return array{job_id: string, retry_after: int}
	 * @throws ProviderException When the job was not accepted, or may not have been.
	 */
	public function submit_job( CompletionRequest $request ): array {
		if ( '' !== $this->api_key ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new ProviderException( \__( 'Batch jobs need the managed service.', 'plume' ), 'claude', 0, [], null, 'background_batch_unavailable' );
		}

		$result = ProxyClient::submit_job( $request->messages, $request->metadata['feature'] ?? 'chat', $this->proxy_options( $request ), 'claude' );
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new ProviderException( $result->get_error_message(), 'claude', 0, is_array( $data ) && ! empty( $data['uncertain'] ) ? [ 'uncertain' => true ] : [], null, $result->get_error_code() );
		}

		return $result;
	}

	/**
	 * Ask the managed service for a batch job's result.
	 *
	 * Credits come only from the one answer that carries the reply: ProxyClient::poll_job() reads a job it
	 * has already settled, polled too soon, as pending.
	 *
	 * @since 2.6.0
	 * @param string $job_id Job id, as submit_job() returned it.
	 * @return array{state: string, retry_after?: int, response?: CompletionResponse, code?: string, credits: int} `state` is pending, succeeded, refused, failed or expired.
	 *         `credits` is what the Worker charged: normally 0 unless the job succeeded.
	 * @throws ProviderException With the Worker's code when the job is lost (`background_job_not_found`) or cannot be asked about.
	 */
	public function collect_job( string $job_id ): array {
		$result = ProxyClient::poll_job( $job_id );
		if ( is_wp_error( $result ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new ProviderException( $result->get_error_message(), 'claude', 0, [], null, $result->get_error_code() );
		}

		$state = (string) ( $result['state'] ?? 'pending' );
		if ( 'pending' === $state ) {
			return [
				'state'       => 'pending',
				'retry_after' => (int) ( $result['retry_after'] ?? WorkerConfig::known( 'pro_managed' )['background']['poll_seconds'] ),
				'credits'     => 0,
			];
		}
		if ( 'succeeded' === $state ) {
			$result['content'] = is_string( $result['content'] ?? null ) ? $result['content'] : '';
			$worker_model      = \sanitize_text_field( (string) ( $result['model'] ?? '' ) );
			$response          = $this->build_proxy_response( $result, '' !== $worker_model ? $worker_model : self::DEFAULT_MODEL );

			return [
				'state'    => 'succeeded',
				'response' => $response,
				'credits'  => $response->credits_charged,
			];
		}

		return [
			'state'   => $state,
			'code'    => (string) ( $result['code'] ?? 'job_failed' ),
			'credits' => (int) ( $result['credits_charged'] ?? 0 ),
		];
	}

	/**
	 * The options both the complete and the stream route send to the proxy, so they cannot differ.
	 *
	 * @since 2.4.0
	 * @param CompletionRequest $request The completion request.
	 * @return array<string, mixed>
	 */
	private function proxy_options( CompletionRequest $request ): array {
		$raw_options = [
			'model'      => ! empty( $request->model ) ? $request->model : null,
			'max_tokens' => $request->max_tokens,
			'system'     => '' !== $request->system ? $this->build_system_field( $request->system ) : null,
			'timeout'    => $request->timeout > 0 ? $request->timeout : null,
			'surface'    => Surface::from_metadata( $request->metadata ),
		];
		$options     = array_filter( $raw_options, fn( $v ) => null !== $v );
		if ( ! empty( $request->tools ) ) {
			// The request already carries the canonical list the Worker expects.
			$options['tools'] = $request->tools;
		}
		return $options;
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
		$options = $this->proxy_options( $request );
		$feature = $request->metadata['feature'] ?? 'chat';
		$result  = ProxyClient::chat( $request->messages, $feature, $options, 'claude' );

		if ( is_wp_error( $result ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new ProviderException( $result->get_error_message(), 'claude', 0, [], null, $result->get_error_code() );
		}

		// Build CompletionResponse directly from the proxy's normalised shape { content, usage, model, tool_calls? }.
		// parse_response() expects the upstream Claude wire format and cannot handle the normalised response.
		// Prefer the model slug the Worker resolved (it may differ from what the request asked for), then
		// fall back to the requested model, then the plugin default.
		$worker_model = \sanitize_text_field( $result['model'] ?? '' );
		$model        = '' !== $worker_model ? $worker_model : ( ! empty( $request->model ) ? $request->model : self::DEFAULT_MODEL );

		// Detect a tool-call response. build_proxy_response() centralises the plural/singular contract
		// and response assembly so the three providers cannot drift apart: the full array is preserved
		// in `raw` for extract_tool_calls() and `tool_call` holds the first entry (null-check friendly).
		return $this->build_proxy_response( $result, $model );
	}

	/**
	 * Stream a Messages API call (SSE).
	 *
	 * Keyless sites go through the managed proxy: it streams when the Worker reports it
	 * (see managed_streams()); otherwise the completion's events are delivered in one burst
	 * at the end.
	 *
	 * @since 1.0.0
	 * @since 2.4.0 Streams own-key calls for real instead of word-splitting a completion,
	 *                     and streams the managed route when the Worker supports it.
	 * @param CompletionRequest  $request  The completion request.
	 * @param callable           $on_event Receives each StreamEvent.
	 * @param StreamControl|null $control  Stop signal and tick hook.
	 * @return CompletionResponse
	 * @throws ProviderException On HTTP failure, timeout, non-2xx status, a stream error or invalid tool input.
	 */
	protected function do_stream( CompletionRequest $request, callable $on_event, ?StreamControl $control ): CompletionResponse {
		if ( '' === $this->api_key ) {
			if ( ! $this->managed_streams() ) {
				return $this->stream_via_complete( $request, $on_event );
			}
			return $this->stream_via_proxy( $request, $this->proxy_options( $request ), ! empty( $request->model ) ? $request->model : self::DEFAULT_MODEL, $on_event, $control );
		}
		$body              = $this->build_body( $request, true );
		$body['stream']    = true;
		[ $raw, $stopped ] = $this->stream_request(
			self::API_BASE . '/messages',
			$this->http_args( $body, PLUME_HTTP_TIMEOUT ),
			new SseParser(),
			new ClaudeStreamAssembler(),
			$on_event,
			$control,
			HttpTimeout::resolve( $request->timeout, PLUME_HTTP_TIMEOUT )
		);
		$response          = $this->parse_response( $raw, $request );
		return $stopped ? $response->with_partial() : $response;
	}

	/**
	 * Own-key calls stream when the cURL transport is available; keyless calls also need the
	 * managed Worker to report that it streams.
	 *
	 * @since 2.4.0
	 * @return bool
	 */
	public function supports_streaming(): bool {
		return StreamingHttp::is_supported() && ( '' !== $this->api_key || $this->managed_streams() );
	}

	/**
	 * Image generation is not supported by Claude.
	 *
	 * @since 1.0.0
	 * @since 2.3.0 Renamed from generate_image(); throws with code `image_unsupported`.
	 * @param string $prompt  Image generation prompt.
	 * @param array  $options Optional generation options.
	 * @throws ProviderException Always — Claude does not support image generation.
	 */
	protected function do_generate_image( string $prompt, array $options ): never {
		throw new ProviderException(
			'Claude does not support image generation. Use Gemini or OpenAI.',
			'claude',
			0,
			[],
			null,
			'image_unsupported'
		);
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

	// ── Private helpers ───────────────────────────────────────────────────────

	/**
	 * Format the system prompt for Claude's API, adding a cache_control block when
	 * the prompt exceeds CACHE_MIN_CHARS. Anthropic requires at least 2,048 tokens to
	 * activate prompt caching; at ~4 chars/token that is roughly 8,192 characters.
	 * Short prompts are passed through unchanged to avoid the 1.25× cache-write surcharge.
	 *
	 * @since 1.10.0
	 * @param string $system Raw system prompt text.
	 * @return string|array Plain string for short prompts; cache-control block array for long ones.
	 */
	protected function build_system_field( string $system ): string|array {
		if ( mb_strlen( $system ) <= self::CACHE_MIN_CHARS ) {
			return $system;
		}
		return [
			[
				'type'          => 'text',
				'text'          => $system,
				'cache_control' => [ 'type' => 'ephemeral' ],
			],
		];
	}

	/**
	 * Marks the tools array for prompt caching.
	 *
	 * Anthropic caches everything up to and including the tool carrying cache_control
	 * as a single prefix, mirroring how build_system_field() caches the system prompt.
	 * Below Anthropic's per-model minimum (1,024 tokens for Sonnet 5) the API simply
	 * skips caching rather than erroring, so no size gate is needed here: the agentic
	 * loop in TurnRunner re-sends the full tool list on every iteration, and
	 * tool definitions routinely exceed the minimum on their own.
	 *
	 * @since 1.11.0
	 * @param array<int, array<string, mixed>> $tools Claude-wire-format tool definitions.
	 * @return array<int, array<string, mixed>> Tools with cache_control on the last entry.
	 */
	private function apply_tools_cache_control( array $tools ): array {
		if ( empty( $tools ) ) {
			return $tools;
		}
		$last                            = array_key_last( $tools );
		$tools[ $last ]['cache_control'] = [ 'type' => 'ephemeral' ];
		return $tools;
	}

	/**
	 * Build the Anthropic API request body from a completion request.
	 *
	 * @since 1.0.0
	 * @since 2.4.0 Added $streaming.
	 * @since 2.6.0 Adds the thinking (and, for chat, effort) setting of Claude Sonnet 5.5 and Claude Haiku 5.5.
	 * @since NEXT_VERSION Adds the effort, headroom and thinking block settings of Claude 5.6.
	 * @param CompletionRequest $request   The completion request.
	 * @param bool              $streaming Whether the body is for a streaming request (adds eager_input_streaming).
	 * @return array
	 */
	private function build_body( CompletionRequest $request, bool $streaming = false ): array {
		$body = [
			'model'      => ! empty( $request->model ) ? $request->model : self::DEFAULT_MODEL,
			'max_tokens' => $request->max_tokens,
			'messages'   => $request->messages,
		];
		if ( '' !== $request->system ) {
			$body['system'] = $this->build_system_field( $request->system );
		}
		if ( isset( self::MODEL_THINKING[ $body['model'] ] ) ) {
			$body['thinking'] = self::MODEL_THINKING[ $body['model'] ];
		}
		// A request that names no feature is chat, as on the managed route.
		$feature = (string) ( $request->metadata['feature'] ?? 'chat' );
		if ( 'chat' === $feature && isset( self::CHAT_EFFORT[ $body['model'] ] ) ) {
			$body['output_config'] = [ 'effort' => self::CHAT_EFFORT[ $body['model'] ] ];
		}
		if ( isset( self::ALWAYS_THINKING_EFFORT[ $body['model'] ] ) ) {
			$body['output_config'] = [ 'effort' => self::ALWAYS_THINKING_EFFORT[ $body['model'] ] ];
			$body['max_tokens']   += self::THINKING_HEADROOM_TOKENS;
			// A turn can change the tools after the model has thought (the plan tools are
			// dropped after refused plans), which the API would answer with a 400.
			if ( self::replays_thinking( $request->messages ) ) {
				$body['thinking'] = [
					'type'          => 'adaptive',
					'block_binding' => [ 'prefix_mismatch_behavior' => 'drop_block' ],
				];
			}
		}
		if ( ! empty( $request->tools ) ) {
			// The request carries the canonical list; turn it into Claude's wire format here.
			$tools = ToolWireFormat::claude( $request->tools );
			if ( $streaming ) {
				foreach ( $tools as $i => $tool ) {
					if ( in_array( $tool['name'] ?? '', self::EAGER_INPUT_TOOLS, true ) ) {
						$tools[ $i ]['eager_input_streaming'] = true;
					}
				}
			}
			$body['tools'] = $this->apply_tools_cache_control( $tools );
		}
		return $body;
	}

	/**
	 * Whether any message gives a thinking block back to the model.
	 *
	 * @since NEXT_VERSION
	 * @param array $messages Request messages.
	 * @return bool
	 */
	private static function replays_thinking( array $messages ): bool {
		foreach ( $messages as $message ) {
			$content = $message['content'] ?? null;
			if ( ! is_array( $content ) ) {
				continue;
			}
			foreach ( $content as $block ) {
				if ( is_array( $block ) && in_array( $block['type'] ?? '', [ 'thinking', 'redacted_thinking' ], true ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * A reply that broke a tool's schema is not sent again here: every try is a new
	 * paid reply on the site owner's key, and the person can simply ask again.
	 *
	 * @since NEXT_VERSION
	 * @param ProviderException $e The failure.
	 * @return bool
	 */
	protected function may_resend( ProviderException $e ): bool {
		return self::STOP_SCHEMA_FAILED !== $e->get_error_code();
	}

	/**
	 * Adds the beta header a request body needs to the usual ones.
	 *
	 * @since NEXT_VERSION
	 * @param array $body    Request payload.
	 * @param int   $timeout Request timeout in seconds.
	 * @return array Arguments for wp_remote_post() or the streaming transport.
	 */
	protected function http_args( array $body, int $timeout ): array {
		$args = parent::http_args( $body, $timeout );
		if ( isset( $body['thinking']['block_binding'] ) ) {
			$args['headers']['anthropic-beta'] = self::THINKING_BINDING_BETA;
		}
		return $args;
	}

	/**
	 * Anthropic authentication headers.
	 *
	 * @since 2.4.0
	 * @return array<string, string> Header name => value.
	 */
	protected function auth_headers(): array {
		return [
			'x-api-key'         => $this->api_key,
			'anthropic-version' => self::API_VERSION,
		];
	}

	/**
	 * POST a JSON body to the Anthropic API and return the decoded response.
	 *
	 * @since 1.0.0
	 * @param string $path API endpoint path (e.g. '/messages').
	 * @param array  $body    Request payload.
	 * @param int    $timeout Request timeout in seconds; the default is a defensive fallback for callers that omit it.
	 * @return array
	 * @throws ProviderException On HTTP failure, timeout or non-2xx status.
	 */
	private function post( string $path, array $body, int $timeout = PLUME_HTTP_TIMEOUT ): array {
		return $this->post_json( self::API_BASE . $path, $body, $timeout );
	}

	/**
	 * Parse a raw Anthropic API response into a CompletionResponse value object.
	 *
	 * Detects tool_use content blocks and populates tool_call on the response
	 * when the model has invoked a function.
	 *
	 * @since 1.0.0
	 * @param array             $data    Decoded API response body.
	 * @param CompletionRequest $request The originating request (used for model fallback).
	 * @return CompletionResponse
	 * @throws ProviderException When the model could not hold a tool call to its schema.
	 */
	protected function parse_response( array $data, CompletionRequest $request ): CompletionResponse {
		// Nothing in such a reply may be used, least of all its tool calls.
		if ( self::STOP_SCHEMA_FAILED === ( $data['stop_reason'] ?? '' ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new ProviderException( __( 'Claude could not complete that reply. Please try again.', 'plume' ), 'claude', 503, $data, null, self::STOP_SCHEMA_FAILED );
		}

		$model       = $data['model'] ?? ( ! empty( $request->model ) ? $request->model : self::DEFAULT_MODEL );
		$in_tokens   = (int) ( $data['usage']['input_tokens'] ?? 0 );
		$out_tokens  = (int) ( $data['usage']['output_tokens'] ?? 0 );
		$cache_read  = (int) ( $data['usage']['cache_read_input_tokens'] ?? 0 );
		$cache_write = (int) ( $data['usage']['cache_creation_input_tokens'] ?? 0 );

		// Check for a tool_use block in the response content.
		$content_blocks = $data['content'] ?? [];
		$tool_use_block = null;
		foreach ( $content_blocks as $block ) {
			if ( ( $block['type'] ?? '' ) === 'tool_use' ) {
				$tool_use_block = $block;
				break;
			}
		}

		if ( null !== $tool_use_block ) {
			return new CompletionResponse(
				content:            '',
				model:              $model,
				prompt_tokens:      $in_tokens,
				completion_tokens:  $out_tokens,
				raw:                $data,
				tool_call:          [
					'id'        => $tool_use_block['id'],
					'name'      => $tool_use_block['name'],
					'arguments' => $tool_use_block['input'] ?? [],
				],
				cache_read_tokens:  $cache_read,
				cache_write_tokens: $cache_write,
			);
		}

		// Normal text response — extract text from the first text block.
		$text_content = '';
		foreach ( $content_blocks as $block ) {
			if ( ( $block['type'] ?? '' ) === 'text' ) {
				$text_content = $block['text'] ?? '';
				break;
			}
		}

		return new CompletionResponse(
			content:            $text_content,
			model:              $model,
			prompt_tokens:      $in_tokens,
			completion_tokens:  $out_tokens,
			raw:                $data,
			cache_read_tokens:  $cache_read,
			cache_write_tokens: $cache_write,
		);
	}
}
