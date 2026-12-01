<?php
/**
 * Reads the managed Worker's streamed `/v1/chat` events.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Proxy;

use Plume\Providers\StreamEvent;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns the Worker's server-sent events into StreamEvents and remembers how the stream ended.
 *
 * The Worker sends `start`, `text`, `tool_start`, `tool_delta` and `credits` events while a
 * reply is generated, then exactly one terminal event: `done` (the same body a JSON request
 * gets, and the only authoritative result) or `error`. The events before it are a live
 * preview: for Gemini and OpenAI a reply with text and a tool call streams the text, yet
 * `done.content` is empty. So only the `done` body may become the final result.
 *
 * A stopped stream has no `done` (the Worker never sends one after a disconnect), so
 * partial_body() assembles a best-effort body from the preview, for that case alone.
 *
 * Unknown events are ignored, so the Worker can add events without breaking this client.
 *
 * @since NEXT_VERSION
 */
final class ProxyStreamReader {

	/**
	 * Receives each StreamEvent.
	 *
	 * @var callable
	 */
	private $on_event;

	/**
	 * Called once, before the first Worker event is processed.
	 *
	 * @var callable|null
	 */
	private $on_commit;

	/**
	 * Whether a first event has been accepted.
	 *
	 * @var bool
	 */
	private bool $committed = false;

	/**
	 * The `done` body, once received.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $done = null;

	/**
	 * The `error` event, once received.
	 *
	 * @var array{code: string}|null
	 */
	private ?array $error = null;

	/**
	 * Whether a frame could not be decoded.
	 *
	 * @var bool
	 */
	private bool $protocol_error = false;

	/**
	 * Streamed text so far.
	 *
	 * @var string
	 */
	private string $text = '';

	/**
	 * Streamed tool calls by index: id, name and the argument JSON received so far.
	 *
	 * @var array<int, array{id: string, name: string, json: string}>
	 */
	private array $tools = [];

	/**
	 * Usage from the `start` event (Claude only).
	 *
	 * @var array<string, mixed>
	 */
	private array $usage = [];

	/**
	 * Model from the `start` event.
	 *
	 * @var string
	 */
	private string $model = '';

	/**
	 * Last `credits.so_far` estimate.
	 *
	 * @var int
	 */
	private int $credits = 0;

	/**
	 * Constructor.
	 *
	 * @since NEXT_VERSION
	 * @param callable      $on_event  Receives each StreamEvent.
	 * @param callable|null $on_commit Called once, before the first event is processed.
	 */
	public function __construct( callable $on_event, ?callable $on_commit = null ) {
		$this->on_event  = $on_event;
		$this->on_commit = $on_commit;
	}

	/**
	 * Process one parsed SSE frame.
	 *
	 * @since NEXT_VERSION
	 * @param array{event: string, data: string, id?: string} $frame Frame from SseParser.
	 * @return void
	 */
	public function consume( array $frame ): void {
		if ( null !== $this->done || null !== $this->error ) {
			return; // Nothing follows a terminal event.
		}
		$data = json_decode( $frame['data'], true );
		if ( ! is_array( $data ) ) {
			$this->protocol_error = true;
			return;
		}
		if ( ! $this->committed ) {
			$this->committed = true;
			if ( null !== $this->on_commit ) {
				( $this->on_commit )();
			}
		}

		switch ( $frame['event'] ) {
			case 'start':
				$this->model = is_string( $data['model'] ?? null ) ? $data['model'] : '';
				if ( is_array( $data['usage'] ?? null ) && [] !== $data['usage'] ) {
					$this->usage = $data['usage'];
					( $this->on_event )( StreamEvent::usage( $this->usage ) );
				}
				break;
			case 'text':
				$delta = is_string( $data['delta'] ?? null ) ? $data['delta'] : '';
				if ( '' !== $delta ) {
					$this->text .= $delta;
					( $this->on_event )( StreamEvent::text_delta( $delta ) );
				}
				break;
			case 'tool_start':
				$index                 = (int) ( $data['index'] ?? 0 );
				$this->tools[ $index ] = [
					'id'   => (string) ( $data['id'] ?? '' ),
					'name' => (string) ( $data['name'] ?? '' ),
					'json' => '',
				];
				( $this->on_event )( StreamEvent::tool_start( $index, $this->tools[ $index ]['id'], $this->tools[ $index ]['name'] ) );
				break;
			case 'tool_delta':
				$index    = (int) ( $data['index'] ?? 0 );
				$fragment = is_string( $data['partial_json'] ?? null ) ? $data['partial_json'] : '';
				if ( isset( $this->tools[ $index ] ) ) {
					$this->tools[ $index ]['json'] .= $fragment;
					( $this->on_event )( StreamEvent::tool_args_delta( $index, $fragment ) );
				}
				break;
			case 'credits':
				if ( is_numeric( $data['so_far'] ?? null ) ) {
					$this->credits = max( 0, (int) $data['so_far'] );
				}
				break;
			case 'done':
				$this->done = $data;
				break;
			case 'error':
				$this->error = [ 'code' => is_string( $data['code'] ?? null ) ? $data['code'] : '' ];
				break;
			default:
				break; // Forward compatibility: ignore events this client does not know.
		}
	}

	/**
	 * The `done` body, or null when the stream did not finish.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, mixed>|null
	 */
	public function done(): ?array {
		return $this->done;
	}

	/**
	 * The `error` event, or null.
	 *
	 * @since NEXT_VERSION
	 * @return array{code: string}|null
	 */
	public function error(): ?array {
		return $this->error;
	}

	/**
	 * Whether any frame could not be decoded.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function has_protocol_error(): bool {
		return $this->protocol_error;
	}

	/**
	 * Whether any Worker event has been accepted.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function has_events(): bool {
		return $this->committed;
	}

	/**
	 * A best-effort result body for a stream that was stopped before `done`.
	 *
	 * Text is what streamed. A tool call is kept only when its arguments are a complete JSON
	 * object; a cut-off call is dropped, never repaired, so it cannot be run. Tokens come from
	 * the `start` event (Claude) or are zero, and `credits_charged` is the last `credits`
	 * estimate. All of these are estimates; the Worker bills the real figure itself.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, mixed> A body shaped like `done`, with `partial` true.
	 */
	public function partial_body(): array {
		$calls = [];
		foreach ( $this->tools as $tool ) {
			$arguments = json_decode( $tool['json'], true );
			if ( '' === $tool['name'] || ! is_array( $arguments ) || ! str_starts_with( ltrim( $tool['json'] ), '{' ) ) {
				continue;
			}
			$calls[] = [
				'id'        => $tool['id'],
				'name'      => $tool['name'],
				'arguments' => $arguments,
			];
		}

		$body = [
			'content'         => $this->text,
			'usage'           => array_merge(
				[
					'input_tokens'  => 0,
					'output_tokens' => 0,
				],
				$this->usage
			),
			'credits_charged' => $this->credits,
			'model'           => $this->model,
			'partial'         => true,
		];
		if ( [] !== $calls ) {
			$body['tool_calls'] = $calls;
		}
		return $body;
	}
}
