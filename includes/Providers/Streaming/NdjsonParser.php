<?php
/**
 * Incremental newline-delimited JSON parser.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Providers\Streaming;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns byte chunks of an NDJSON body (Ollama's stream format) into decoded objects.
 *
 * @since NEXT_VERSION
 */
final class NdjsonParser {

	/**
	 * Bytes received but not yet ending in a newline.
	 *
	 * @var string
	 */
	private string $buffer = '';

	/**
	 * Feed a chunk of bytes and return the objects on the lines it completed.
	 *
	 * Blank lines and lines that are not a JSON object are skipped.
	 *
	 * @since NEXT_VERSION
	 * @param string $bytes Raw body bytes.
	 * @return array<int, array<mixed>>
	 */
	public function feed( string $bytes ): array {
		$this->buffer .= $bytes;
		$objects       = [];
		$pos           = strrpos( $this->buffer, "\n" );
		if ( false === $pos ) {
			return [];
		}
		$complete     = substr( $this->buffer, 0, $pos );
		$this->buffer = (string) substr( $this->buffer, $pos + 1 );
		foreach ( explode( "\n", $complete ) as $line ) {
			$this->decode_line( $line, $objects );
		}
		return $objects;
	}

	/**
	 * Decode a final line that has no trailing newline.
	 *
	 * @since NEXT_VERSION
	 * @return array<int, array<mixed>>
	 */
	public function finish(): array {
		$objects = [];
		$this->decode_line( $this->buffer, $objects );
		$this->buffer = '';
		return $objects;
	}

	/**
	 * Decode one line into $objects when it holds a JSON object.
	 *
	 * @param string                   $line    One line, possibly ending in CR.
	 * @param array<int, array<mixed>> $objects By reference: decoded objects.
	 * @return void
	 */
	private function decode_line( string $line, array &$objects ): void {
		$line = trim( $line );
		if ( ! str_starts_with( $line, '{' ) ) {
			return;
		}
		$decoded = json_decode( $line, true );
		if ( is_array( $decoded ) ) {
			$objects[] = $decoded;
		}
	}
}
