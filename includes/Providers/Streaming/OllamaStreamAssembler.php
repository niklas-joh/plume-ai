<?php
/**
 * Rebuilds an Ollama chat response from its NDJSON stream.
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
 * Assembles `/api/chat` stream objects into the non-streaming response object.
 *
 * @since NEXT_VERSION
 */
final class OllamaStreamAssembler implements StreamAssembler {

	/**
	 * Concatenated message content.
	 *
	 * @var string
	 */
	private string $content = '';

	/**
	 * Model from the latest object.
	 *
	 * @var string
	 */
	private string $model = '';

	/**
	 * The final `done: true` object.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $done = null;

	/**
	 * Error object.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $error = null;

	/**
	 * Whether a stream object has been accepted.
	 *
	 * @var bool
	 */
	private bool $committed = false;

	/**
	 * Apply one NDJSON object.
	 *
	 * @since NEXT_VERSION
	 * @param array    $frame Decoded object.
	 * @param callable $emit  Receives each StreamEvent.
	 * @return void
	 */
	public function consume( array $frame, callable $emit ): void {
		if ( ! isset( $frame['message'] ) && ! isset( $frame['done'] ) ) {
			if ( isset( $frame['error'] ) ) {
				$this->error = $frame;
			}
			return;
		}
		$this->committed = true;
		if ( is_string( $frame['model'] ?? null ) ) {
			$this->model = $frame['model'];
		}
		$text = $frame['message']['content'] ?? '';
		if ( is_string( $text ) && '' !== $text ) {
			$this->content .= $text;
			$emit( StreamEvent::text_delta( $text ) );
		}
		if ( true === ( $frame['done'] ?? false ) ) {
			$this->done = $frame;
			$emit(
				StreamEvent::usage(
					[
						'prompt_eval_count' => (int) ( $frame['prompt_eval_count'] ?? 0 ),
						'eval_count'        => (int) ( $frame['eval_count'] ?? 0 ),
					]
				)
			);
		}
	}

	/**
	 * The non-streaming response object.
	 *
	 * Before `done` (a stopped stream) it carries the last model and zero counts.
	 *
	 * @since NEXT_VERSION
	 * @return array
	 */
	public function final_body(): array {
		$body            = $this->done ?? [
			'model'             => $this->model,
			'done'              => false,
			'prompt_eval_count' => 0,
			'eval_count'        => 0,
		];
		$body['message'] = [
			'role'    => 'assistant',
			'content' => $this->content,
		];
		return $body;
	}

	/**
	 * The error object, if one arrived.
	 *
	 * @since NEXT_VERSION
	 * @return array{message: string, status: int, raw: array}|null
	 */
	public function has_error(): ?array {
		if ( null === $this->error ) {
			return null;
		}
		return [
			'message' => is_string( $this->error['error'] ) ? $this->error['error'] : '',
			'status'  => 0,
			'raw'     => $this->error,
		];
	}

	/**
	 * Whether a stream object has been accepted.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function committed(): bool {
		return $this->committed;
	}
}
