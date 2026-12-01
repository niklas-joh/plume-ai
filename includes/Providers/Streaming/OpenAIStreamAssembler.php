<?php
/**
 * Rebuilds an OpenAI Chat Completions response from its chunk stream.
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
 * Assembles `chat.completion.chunk` frames into the non-streaming `chat.completion` body.
 *
 * @since NEXT_VERSION
 */
final class OpenAIStreamAssembler implements StreamAssembler {

	/**
	 * Top-level fields from the first chunk (id, created, model, system_fingerprint, …).
	 *
	 * @var array<string, mixed>
	 */
	private array $base = [];

	/**
	 * Message role.
	 *
	 * @var string
	 */
	private string $role = 'assistant';

	/**
	 * Concatenated content.
	 *
	 * @var string
	 */
	private string $content = '';

	/**
	 * Concatenated refusal, or null when none arrived.
	 *
	 * @var string|null
	 */
	private ?string $refusal = null;

	/**
	 * Tool calls by index.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $tool_calls = [];

	/**
	 * Finish reason, once sent.
	 *
	 * @var string|null
	 */
	private ?string $finish_reason = null;

	/**
	 * Usage from the final chunk.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $usage = null;

	/**
	 * Error frame payload.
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
			return; // Includes the `[DONE]` sentinel.
		}
		if ( isset( $data['error'] ) ) {
			$this->error = $data;
			return;
		}
		if ( 'chat.completion.chunk' !== ( $data['object'] ?? '' ) ) {
			return;
		}
		$this->committed = true;
		foreach ( $data as $key => $value ) {
			if ( ! in_array( $key, [ 'choices', 'object', 'usage', 'obfuscation' ], true ) && ! array_key_exists( $key, $this->base ) ) {
				$this->base[ $key ] = $value;
			}
		}

		$choice = is_array( $data['choices'][0] ?? null ) ? $data['choices'][0] : null;
		if ( null !== $choice ) {
			$this->apply_delta( is_array( $choice['delta'] ?? null ) ? $choice['delta'] : [], $emit );
			if ( isset( $choice['finish_reason'] ) && is_string( $choice['finish_reason'] ) ) {
				$this->finish_reason = $choice['finish_reason'];
			}
		}
		if ( is_array( $data['usage'] ?? null ) ) {
			$this->usage = $data['usage'];
			$emit( StreamEvent::usage( $this->usage ) );
		}
	}

	/**
	 * The `chat.completion` body.
	 *
	 * @since NEXT_VERSION
	 * @return array
	 */
	public function final_body(): array {
		ksort( $this->tool_calls );
		$message = [
			'role'    => $this->role,
			'content' => '' === $this->content && [] !== $this->tool_calls ? null : $this->content,
			'refusal' => $this->refusal,
		];
		if ( [] !== $this->tool_calls ) {
			$message['tool_calls'] = array_values( $this->tool_calls );
		}
		$body            = $this->base;
		$body['object']  = 'chat.completion';
		$body['choices'] = [
			[
				'index'         => 0,
				'message'       => $message,
				'logprobs'      => null,
				'finish_reason' => $this->finish_reason,
			],
		];
		if ( null !== $this->usage ) {
			$body['usage'] = $this->usage;
		}
		return $body;
	}

	/**
	 * The error frame, if one arrived.
	 *
	 * @since NEXT_VERSION
	 * @return array{message: string, status: int, raw: array}|null
	 */
	public function has_error(): ?array {
		if ( null === $this->error ) {
			return null;
		}
		$error = is_array( $this->error['error'] ) ? $this->error['error'] : [ 'message' => (string) $this->error['error'] ];
		return [
			'message' => (string) ( $error['message'] ?? '' ),
			'status'  => 'server_error' === ( $error['type'] ?? '' ) ? 500 : 0,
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

	/**
	 * Apply a choice delta.
	 *
	 * @param array    $delta Delta object.
	 * @param callable $emit  Receives each StreamEvent.
	 * @return void
	 */
	private function apply_delta( array $delta, callable $emit ): void {
		if ( is_string( $delta['role'] ?? null ) ) {
			$this->role = $delta['role'];
		}
		if ( is_string( $delta['content'] ?? null ) && '' !== $delta['content'] ) {
			$this->content .= $delta['content'];
			$emit( StreamEvent::text_delta( $delta['content'] ) );
		}
		if ( is_string( $delta['refusal'] ?? null ) ) {
			$this->refusal = ( $this->refusal ?? '' ) . $delta['refusal'];
		}
		foreach ( (array) ( $delta['tool_calls'] ?? [] ) as $call ) {
			$index = (int) ( $call['index'] ?? 0 );
			if ( ! isset( $this->tool_calls[ $index ] ) ) {
				$this->tool_calls[ $index ] = [
					'id'       => (string) ( $call['id'] ?? '' ),
					'type'     => (string) ( $call['type'] ?? 'function' ),
					'function' => [
						'name'      => (string) ( $call['function']['name'] ?? '' ),
						'arguments' => '',
					],
				];
				$emit( StreamEvent::tool_start( $index, $this->tool_calls[ $index ]['id'], $this->tool_calls[ $index ]['function']['name'] ) );
			}
			$fragment = (string) ( $call['function']['arguments'] ?? '' );
			if ( '' !== $fragment ) {
				$this->tool_calls[ $index ]['function']['arguments'] .= $fragment;
				$emit( StreamEvent::tool_args_delta( $index, $fragment ) );
			}
		}
	}
}
