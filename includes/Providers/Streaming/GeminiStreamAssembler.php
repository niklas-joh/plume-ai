<?php
/**
 * Rebuilds a Gemini GenerateContentResponse from its SSE stream.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Providers\Streaming;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Providers\StreamEvent;

/**
 * Assembles `streamGenerateContent?alt=sse` chunks into one GenerateContentResponse.
 *
 * Parts are kept verbatim and in order (not merged), so thought signatures and
 * functionCall parts survive for the next turn.
 *
 * @since NEXT_VERSION
 */
final class GeminiStreamAssembler implements StreamAssembler {

	/**
	 * Every part received, in order.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $parts = [];

	/**
	 * Candidate fields other than content (finishReason, index, …), last value wins.
	 *
	 * @var array<string, mixed>
	 */
	private array $candidate = [];

	/**
	 * Top-level fields other than candidates (usageMetadata, modelVersion, responseId, …).
	 *
	 * @var array<string, mixed>
	 */
	private array $top = [];

	/**
	 * Number of functionCall parts seen.
	 *
	 * @var int
	 */
	private int $calls = 0;

	/**
	 * Error payload.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $error = null;

	/**
	 * Whether a chunk has been accepted.
	 *
	 * @var bool
	 */
	private bool $committed = false;

	/**
	 * Apply one SSE event.
	 *
	 * @since NEXT_VERSION
	 * @param array    $frame SSE event (`event`, `data`, `id`).
	 * @param callable $emit  Receives each StreamEvent.
	 * @return void
	 */
	public function consume( array $frame, callable $emit ): void {
		$data = json_decode( (string) ( $frame['data'] ?? '' ), true );
		if ( ! is_array( $data ) ) {
			return;
		}
		if ( isset( $data['error'] ) ) {
			$this->error = $data;
			return;
		}
		if ( ! isset( $data['candidates'] ) && ! isset( $data['usageMetadata'] ) ) {
			return;
		}
		$this->committed = true;
		if ( is_array( $data['usageMetadata'] ?? null ) ) {
			$emit( StreamEvent::usage( $data['usageMetadata'] ) );
		}

		$candidate = is_array( $data['candidates'][0] ?? null ) ? $data['candidates'][0] : [];
		foreach ( (array) ( $candidate['content']['parts'] ?? [] ) as $part ) {
			if ( ! is_array( $part ) ) {
				continue;
			}
			$this->parts[] = $part;
			if ( is_string( $part['text'] ?? null ) && '' !== $part['text'] ) {
				$emit( StreamEvent::text_delta( $part['text'] ) );
			}
			if ( is_array( $part['functionCall'] ?? null ) ) {
				$call  = $part['functionCall'];
				$index = $this->calls++;
				$emit( StreamEvent::tool_start( $index, (string) ( $call['id'] ?? '' ), (string) ( $call['name'] ?? '' ) ) );
				$emit( StreamEvent::tool_args_delta( $index, (string) wp_json_encode( (object) ( $call['args'] ?? [] ) ) ) );
			}
		}
		foreach ( $candidate as $key => $value ) {
			if ( 'content' !== $key ) {
				$this->candidate[ $key ] = $value;
			}
		}
		foreach ( $data as $key => $value ) {
			if ( 'candidates' !== $key ) {
				$this->top[ $key ] = $value; // usageMetadata is cumulative, so the last one wins.
			}
		}
	}

	/**
	 * The GenerateContentResponse body.
	 *
	 * @since NEXT_VERSION
	 * @return array
	 */
	public function final_body(): array {
		$candidate = [
			'content' => [
				'parts' => $this->parts,
				'role'  => 'model',
			],
		] + $this->candidate;
		return [ 'candidates' => [ $candidate ] ] + $this->top;
	}

	/**
	 * The error payload, if one arrived.
	 *
	 * @since NEXT_VERSION
	 * @return array{message: string, status: int, raw: array}|null
	 */
	public function has_error(): ?array {
		if ( null === $this->error ) {
			return null;
		}
		$error = is_array( $this->error['error'] ) ? $this->error['error'] : [];
		return [
			'message' => (string) ( $error['message'] ?? '' ),
			// Gemini error objects carry the HTTP status as `code`.
			'status'  => is_int( $error['code'] ?? null ) ? $error['code'] : 0,
			'raw'     => $this->error,
		];
	}

	/**
	 * Whether a chunk has been accepted.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function committed(): bool {
		return $this->committed;
	}
}
