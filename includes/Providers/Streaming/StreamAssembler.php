<?php
/**
 * Contract shared by the per-provider stream assemblers.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Providers\Streaming;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns a provider's parsed stream frames into StreamEvents and rebuilds the
 * provider's native non-streaming response body, so the existing parse_response()
 * gives the same CompletionResponse as complete().
 *
 * @since NEXT_VERSION
 */
interface StreamAssembler {

	/**
	 * Apply one parsed frame (an SSE event, or an NDJSON object) and emit its events.
	 *
	 * @since NEXT_VERSION
	 * @param array    $frame Parsed frame.
	 * @param callable $emit  Receives each StreamEvent.
	 * @return void
	 * @throws \Plume\Providers\ProviderException When a completed tool call has invalid JSON input.
	 */
	public function consume( array $frame, callable $emit ): void;

	/**
	 * The provider's native non-streaming body for what has been received.
	 *
	 * @since NEXT_VERSION
	 * @return array
	 */
	public function final_body(): array;

	/**
	 * A provider error reported inside the stream, if any.
	 *
	 * @since NEXT_VERSION
	 * @return array{message: string, status: int, raw: array}|null
	 */
	public function has_error(): ?array;

	/**
	 * Whether the first protocol frame has been accepted (so a 2xx status has arrived).
	 *
	 * Error bodies are plain JSON, not protocol frames, so they never commit.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function committed(): bool;
}
