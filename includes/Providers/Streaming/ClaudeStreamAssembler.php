<?php
/**
 * Rebuilds an Anthropic Messages response from its event stream.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Providers\Streaming;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Providers\ProviderException;
use Plume\Providers\StreamEvent;

/**
 * Assembles Claude `message_*` / `content_block_*` events into the non-streaming Message body.
 *
 * @since NEXT_VERSION
 */
final class ClaudeStreamAssembler implements StreamAssembler {

	private const PROVIDER_SLUG = 'claude';

	/**
	 * HTTP status the same error type would carry outside a stream (kept for logs).
	 */
	private const ERROR_STATUS = [
		'overloaded_error' => 529,
		'api_error'        => 500,
		'rate_limit_error' => 429,
	];

	/**
	 * Message object from message_start, updated by message_delta.
	 *
	 * @var array<string, mixed>
	 */
	private array $message = [];

	/**
	 * Content blocks by index.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $blocks = [];

	/**
	 * Raw JSON input of tool_use blocks by index.
	 *
	 * @var array<int, string>
	 */
	private array $json = [];

	/**
	 * Indexes of blocks that received content_block_stop.
	 *
	 * @var array<int, bool>
	 */
	private array $closed = [];

	/**
	 * Error event payload.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $error = null;

	/**
	 * Whether a typed event has been accepted.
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
	 * @throws ProviderException When a completed tool_use block has invalid JSON input.
	 */
	public function consume( array $frame, callable $emit ): void {
		$data = json_decode( (string) ( $frame['data'] ?? '' ), true );
		if ( ! is_array( $data ) || ! is_string( $data['type'] ?? null ) ) {
			return;
		}
		$this->committed = true;
		$index           = (int) ( $data['index'] ?? 0 );

		switch ( $data['type'] ) {
			case 'message_start':
				$this->message            = is_array( $data['message'] ?? null ) ? $data['message'] : [];
				$this->message['content'] = [];
				$emit( StreamEvent::usage( (array) ( $this->message['usage'] ?? [] ) ) );
				break;

			case 'content_block_start':
				$block                  = is_array( $data['content_block'] ?? null ) ? $data['content_block'] : [];
				$this->blocks[ $index ] = $block;
				if ( 'tool_use' === ( $block['type'] ?? '' ) ) {
					$this->json[ $index ] = '';
					$emit( StreamEvent::tool_start( $index, (string) ( $block['id'] ?? '' ), (string) ( $block['name'] ?? '' ) ) );
				}
				break;

			case 'content_block_delta':
				$this->apply_delta( $index, is_array( $data['delta'] ?? null ) ? $data['delta'] : [], $emit );
				break;

			case 'content_block_stop':
				$this->close_block( $index );
				break;

			case 'message_delta':
				foreach ( [ 'stop_reason', 'stop_sequence' ] as $key ) {
					if ( array_key_exists( $key, (array) ( $data['delta'] ?? [] ) ) ) {
						$this->message[ $key ] = $data['delta'][ $key ];
					}
				}
				if ( is_array( $data['usage'] ?? null ) ) {
					$this->message['usage'] = array_merge( (array) ( $this->message['usage'] ?? [] ), $data['usage'] );
					$emit( StreamEvent::usage( $this->message['usage'] ) );
				}
				break;

			case 'error':
				$this->error = $data;
				break;
		}
	}

	/**
	 * The Message body, content blocks in index order.
	 *
	 * On a stopped stream an open tool_use block is kept only when its JSON so far decodes.
	 *
	 * @since NEXT_VERSION
	 * @return array
	 */
	public function final_body(): array {
		ksort( $this->blocks );
		$content = [];
		foreach ( $this->blocks as $index => $block ) {
			if ( 'tool_use' === ( $block['type'] ?? '' ) && empty( $this->closed[ $index ] ) ) {
				$input = $this->decode( $this->json[ $index ] ?? '' );
				if ( null === $input ) {
					continue;
				}
				$block['input'] = $input;
			}
			$content[] = $block;
		}
		$body            = $this->message;
		$body['content'] = $content;
		return $body;
	}

	/**
	 * The `error` event, if one arrived.
	 *
	 * @since NEXT_VERSION
	 * @return array{message: string, status: int, raw: array}|null
	 */
	public function has_error(): ?array {
		if ( null === $this->error ) {
			return null;
		}
		$type = (string) ( $this->error['error']['type'] ?? '' );
		return [
			'message' => (string) ( $this->error['error']['message'] ?? $type ),
			'status'  => self::ERROR_STATUS[ $type ] ?? 0,
			'raw'     => $this->error,
		];
	}

	/**
	 * Whether a typed event has been accepted.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function committed(): bool {
		return $this->committed;
	}

	/**
	 * Apply a content_block_delta.
	 *
	 * @param int      $index Block index.
	 * @param array    $delta Delta object.
	 * @param callable $emit  Receives each StreamEvent.
	 * @return void
	 */
	private function apply_delta( int $index, array $delta, callable $emit ): void {
		switch ( $delta['type'] ?? '' ) {
			case 'text_delta':
				$text                           = (string) ( $delta['text'] ?? '' );
				$this->blocks[ $index ]['text'] = ( $this->blocks[ $index ]['text'] ?? '' ) . $text;
				if ( '' !== $text ) {
					$emit( StreamEvent::text_delta( $text ) );
				}
				break;
			case 'input_json_delta':
				$fragment             = (string) ( $delta['partial_json'] ?? '' );
				$this->json[ $index ] = ( $this->json[ $index ] ?? '' ) . $fragment;
				if ( '' !== $fragment ) {
					$emit( StreamEvent::tool_args_delta( $index, $fragment ) );
				}
				break;
			case 'thinking_delta':
				$this->blocks[ $index ]['thinking'] = ( $this->blocks[ $index ]['thinking'] ?? '' ) . ( $delta['thinking'] ?? '' );
				break;
			case 'signature_delta':
				$this->blocks[ $index ]['signature'] = $delta['signature'] ?? '';
				break;
			case 'citations_delta':
				$this->blocks[ $index ]['citations'][] = $delta['citation'] ?? [];
				break;
		}
	}

	/**
	 * Close a block, decoding a tool_use block's input.
	 *
	 * @param int $index Block index.
	 * @return void
	 * @throws ProviderException When the tool input is not valid JSON.
	 */
	private function close_block( int $index ): void {
		$this->closed[ $index ] = true;
		$block                  = $this->blocks[ $index ] ?? [];
		if ( 'tool_use' !== ( $block['type'] ?? '' ) ) {
			return;
		}
		$input = $this->decode( $this->json[ $index ] ?? '' );
		if ( null === $input ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data, not output.
			throw new ProviderException(
				__( 'The AI model sent tool input that is not valid JSON.', 'plume' ),
				self::PROVIDER_SLUG,
				0,
				[
					'tool_use_id' => (string) ( $block['id'] ?? '' ),
					'name'        => (string) ( $block['name'] ?? '' ),
				],
				null,
				'tool_input_invalid'
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		$this->blocks[ $index ]['input'] = $input;
	}

	/**
	 * Decode tool input JSON ('' means no input).
	 *
	 * @param string $json Accumulated JSON.
	 * @return array|null Null when invalid.
	 */
	private function decode( string $json ): ?array {
		$decoded = json_decode( '' === $json ? '{}' : $json, true );
		return is_array( $decoded ) ? $decoded : null;
	}
}
