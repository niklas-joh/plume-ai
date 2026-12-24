<?php
/**
 * Immutable value object representing an AI completion response.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Captures content, token counts and optional tool-call data from a provider response.
 *
 * @since 1.0.0
 */
final class CompletionResponse {
	/**
	 * Sum of prompt and completion token counts.
	 *
	 * @var int
	 */
	public readonly int $total_tokens;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param string     $content             The completion content.
	 * @param string     $model               The model used.
	 * @param int        $prompt_tokens       Tokens used in the prompt.
	 * @param int        $completion_tokens   Tokens used in the completion.
	 * @param mixed      $raw                 Raw API response (array or structured value).
	 * @param array|null $tool_call           Tool call data if the response is a tool invocation.
	 * @param int        $cache_read_tokens   Tokens served from the prompt cache (Anthropic cache_read_input_tokens).
	 * @param int        $cache_write_tokens  Tokens written to the prompt cache (Anthropic cache_creation_input_tokens).
	 * @param int        $credits_charged     Credits charged by the Worker for this call; 0 on the BYOK path (no Worker).
	 * @param bool       $partial             True when a stream was stopped before the provider finished (since NEXT_VERSION).
	 *                                        On the managed route no final figures exist for a stopped reply, so when this is
	 *                                        true the token counts and `credits_charged` are estimates (the last figures the
	 *                                        Worker reported while streaming), not what was billed.
	 */
	public function __construct(
		public readonly string $content,
		public readonly string $model,
		public readonly int $prompt_tokens,
		public readonly int $completion_tokens,
		public readonly mixed $raw = [],
		public readonly ?array $tool_call = null,
		public readonly int $cache_read_tokens = 0,
		public readonly int $cache_write_tokens = 0,
		public readonly int $credits_charged = 0,
		public readonly bool $partial = false,
	) {
		$this->total_tokens = $prompt_tokens + $completion_tokens;
	}

	/**
	 * Returns true if this response represents a tool call rather than a text completion.
	 *
	 * @return bool
	 */
	public function is_tool_call(): bool {
		return null !== $this->tool_call;
	}

	/**
	 * Whether the model stopped because it reached the output limit, so the reply is unfinished.
	 *
	 * Each provider says so in its own field: Claude (direct and through the Worker), OpenAI,
	 * Gemini (whose tool replies nest the body under `data`), Ollama and the WordPress AI Client,
	 * which ResultMapper marks as `cut_off`.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function is_cut_off(): bool {
		$raw  = is_array( $this->raw ) ? $this->raw : [];
		$body = is_array( $raw['data'] ?? null ) ? $raw['data'] : $raw;
		return 'max_tokens' === ( $raw['stop_reason'] ?? '' )
			|| true === ( $raw['cut_off'] ?? false )
			|| 'length' === ( $raw['done_reason'] ?? '' )
			|| 'length' === ( $body['choices'][0]['finish_reason'] ?? '' )
			|| 'MAX_TOKENS' === ( $body['candidates'][0]['finishReason'] ?? '' );
	}

	/**
	 * Extract tool calls from a normalised proxy result.
	 *
	 * The Worker sends `tool_calls` (plural array); older in-flight responses used
	 * `tool_call` (singular). Centralising this contract here prevents the per-provider
	 * drift that let Claude diverge from OpenAI/Gemini (see #892/#893). Returns the first
	 * call (or null) so callers can keep is_tool_call() a simple null-check, plus the full
	 * array for multi-call execution in a single turn.
	 *
	 * @since 1.11.0
	 * @param mixed $result Normalised proxy response; non-array input yields no calls.
	 * @return array{0: array|null, 1: array<int, array>} [first_tool_call_or_null, all_tool_calls].
	 */
	public static function first_and_all_tool_calls_from_proxy( mixed $result ): array {
		if ( ! \is_array( $result ) ) {
			return [ null, [] ];
		}
		if ( ! empty( $result['tool_calls'] ) && \is_array( $result['tool_calls'] ) ) {
			$all = array_values( $result['tool_calls'] );
			return [ $all[0] ?? null, $all ];
		}
		if ( ! empty( $result['tool_call'] ) ) {
			return [ $result['tool_call'], [ $result['tool_call'] ] ];
		}
		return [ null, [] ];
	}

	/**
	 * Return a new instance with the content replaced.
	 *
	 * Used by the agentic loop to set the text a turn ends with, such as a plan's
	 * analysis or a fixed line, without mutating readonly properties.
	 *
	 * @since 1.0.0
	 * @param string $text Replacement content.
	 * @return static
	 */
	public function with_text( string $text ): self {
		return new self(
			content:            $text,
			model:              $this->model,
			prompt_tokens:      $this->prompt_tokens,
			completion_tokens:  $this->completion_tokens,
			raw:                $this->raw,
			tool_call:          null,
			cache_read_tokens:  $this->cache_read_tokens,
			cache_write_tokens: $this->cache_write_tokens,
			credits_charged:    $this->credits_charged,
			partial:            $this->partial,
		);
	}

	/**
	 * Return a copy marked as partial (or not).
	 *
	 * Used when the caller stopped a stream: the response holds what arrived before the stop.
	 *
	 * @since 2.4.0
	 * @param bool $partial Whether the response is partial.
	 * @return self
	 */
	public function with_partial( bool $partial = true ): self {
		return new self(
			content:            $this->content,
			model:              $this->model,
			prompt_tokens:      $this->prompt_tokens,
			completion_tokens:  $this->completion_tokens,
			raw:                $this->raw,
			tool_call:          $this->tool_call,
			cache_read_tokens:  $this->cache_read_tokens,
			cache_write_tokens: $this->cache_write_tokens,
			credits_charged:    $this->credits_charged,
			partial:            $partial,
		);
	}
}
