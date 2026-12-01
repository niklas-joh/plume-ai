<?php
/**
 * Incremental Server-Sent Events parser.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Providers\Streaming;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns arbitrary byte chunks of a text/event-stream body into complete events.
 *
 * Network chunks can end anywhere: inside a line, between the CR and LF of a CRLF,
 * or inside a multi-byte UTF-8 character. Lines are only split on line terminators,
 * so all of these are reassembled before an event is returned.
 *
 * @since NEXT_VERSION
 */
final class SseParser {

	/**
	 * Bytes received but not yet ending in a line terminator.
	 *
	 * @var string
	 */
	private string $buffer = '';

	/**
	 * Whether the leading byte-order mark check has been done.
	 *
	 * @var bool
	 */
	private bool $bom_checked = false;

	/**
	 * Event type of the event being built ('' = default "message").
	 *
	 * @var string
	 */
	private string $event = '';

	/**
	 * Data lines of the event being built.
	 *
	 * @var string[]
	 */
	private array $data = [];

	/**
	 * Last event ID seen; it persists across events, as in the SSE specification.
	 *
	 * @var string
	 */
	private string $id = '';

	/**
	 * Feed a chunk of bytes and return the events it completed.
	 *
	 * @since NEXT_VERSION
	 * @param string $bytes Raw body bytes.
	 * @return array<int, array{event: string, data: string, id: string}>
	 */
	public function feed( string $bytes ): array {
		$this->buffer .= $bytes;
		if ( ! $this->bom_checked ) {
			if ( strlen( $this->buffer ) < 3 && str_starts_with( "\xEF\xBB\xBF", $this->buffer ) ) {
				return [];
			}
			if ( str_starts_with( $this->buffer, "\xEF\xBB\xBF" ) ) {
				$this->buffer = substr( $this->buffer, 3 );
			}
			$this->bom_checked = true;
		}
		return $this->drain( false );
	}

	/**
	 * Flush whatever is left at the end of the body.
	 *
	 * A last event that is not followed by a blank line is still returned.
	 *
	 * @since NEXT_VERSION
	 * @return array<int, array{event: string, data: string, id: string}>
	 */
	public function finish(): array {
		$events = $this->drain( true );
		if ( '' !== $this->buffer ) {
			$this->process_line( $this->buffer, $events );
			$this->buffer = '';
		}
		$this->dispatch( $events );
		return $events;
	}

	/**
	 * Process every complete line in the buffer.
	 *
	 * @param bool $at_end Whether no more bytes will arrive (a trailing CR is then a full terminator).
	 * @return array<int, array{event: string, data: string, id: string}>
	 */
	private function drain( bool $at_end ): array {
		$events = [];
		$offset = 0;
		$length = strlen( $this->buffer );
		while ( $offset < $length ) {
			$pos = strcspn( $this->buffer, "\r\n", $offset ) + $offset;
			if ( $pos >= $length ) {
				break;
			}
			$terminator = 1;
			if ( "\r" === $this->buffer[ $pos ] ) {
				if ( $pos + 1 >= $length && ! $at_end ) {
					// The LF of a CRLF may be the first byte of the next chunk.
					break;
				}
				if ( $pos + 1 < $length && "\n" === $this->buffer[ $pos + 1 ] ) {
					$terminator = 2;
				}
			}
			$this->process_line( substr( $this->buffer, $offset, $pos - $offset ), $events );
			$offset = $pos + $terminator;
		}
		$this->buffer = (string) substr( $this->buffer, $offset );
		return $events;
	}

	/**
	 * Apply one line to the event being built.
	 *
	 * @param string                                                     $line   Line without its terminator.
	 * @param array<int, array{event: string, data: string, id: string}> $events By reference: dispatched events.
	 * @return void
	 */
	private function process_line( string $line, array &$events ): void {
		if ( '' === $line ) {
			$this->dispatch( $events );
			return;
		}
		$colon = strpos( $line, ':' );
		if ( 0 === $colon || false === $colon ) {
			return;
		}
		$field = substr( $line, 0, $colon );
		$value = (string) substr( $line, $colon + 1 );
		if ( str_starts_with( $value, ' ' ) ) {
			$value = substr( $value, 1 );
		}
		if ( 'data' === $field ) {
			$this->data[] = $value;
		} elseif ( 'event' === $field ) {
			$this->event = $value;
		} elseif ( 'id' === $field ) {
			$this->id = $value;
		}
	}

	/**
	 * Emit the event being built, if it has any data, and reset it.
	 *
	 * @param array<int, array{event: string, data: string, id: string}> $events By reference: dispatched events.
	 * @return void
	 */
	private function dispatch( array &$events ): void {
		if ( [] !== $this->data ) {
			$events[] = [
				'event' => '' !== $this->event ? $this->event : 'message',
				'data'  => implode( "\n", $this->data ),
				'id'    => $this->id,
			];
		}
		$this->event = '';
		$this->data  = [];
	}
}
