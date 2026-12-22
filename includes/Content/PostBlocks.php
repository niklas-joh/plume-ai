<?php
/**
 * Splits post content into its top-level blocks without rewriting them.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Content;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The top-level parts of a post, each as the post's own bytes.
 *
 * A part that an edit keeps is copied from here rather than parsed and serialised again,
 * and it is not passed through wp_kses_post(). Saving an edit must not strip an iframe or
 * re-encode a setting in a block nobody asked to change. Only bytes already stored in the
 * same post are ever treated that way.
 *
 * @since NEXT_VERSION
 */
final class PostBlocks {

	/**
	 * Split content into top-level blocks and the loose text between them.
	 *
	 * Joining the `html` of every part gives the content back byte for byte. Content the
	 * two core parsers would cut differently (an unclosed block, for example) comes back
	 * as one part, so it is never cut apart.
	 *
	 * @since NEXT_VERSION
	 * @param string $content Post content.
	 * @return array<int, array{name: string|null, html: string}> `name` is null for loose text.
	 */
	public function segments( string $content ): array {
		if ( '' === $content ) {
			return [];
		}

		$whole = [
			[
				'name' => null,
				'html' => $content,
			],
		];

		// Without an HTML comment there is no block delimiter.
		if ( ! str_contains( $content, '<!--' ) ) {
			return $whole;
		}

		$processor = new \WP_Block_Processor( $content );
		$slices    = [];
		$opened_at = null;

		while ( $processor->next_token() ) {
			$span  = $processor->get_span();
			$depth = $processor->get_depth();

			if ( $processor->is_html() ) {
				if ( 1 === $depth ) {
					$slices[] = substr( $content, $span->start, $span->length );
				}
				continue;
			}

			$type = $processor->get_delimiter_type();
			if ( \WP_Block_Processor::OPENER === $type && 1 === $depth ) {
				$opened_at = $span->start;
			} elseif ( \WP_Block_Processor::VOID === $type && 1 === $depth ) {
				$slices[] = substr( $content, $span->start, $span->length );
			} elseif ( \WP_Block_Processor::CLOSER === $type && 0 === $depth && null !== $opened_at ) {
				$slices[]  = substr( $content, $opened_at, $span->start + $span->length - $opened_at );
				$opened_at = null;
			}
		}

		$parsed = \parse_blocks( $content );
		if ( implode( '', $slices ) !== $content || count( $parsed ) !== count( $slices ) ) {
			return $whole;
		}

		$segments = [];
		foreach ( $slices as $index => $slice ) {
			$segments[] = [
				'name' => $parsed[ $index ]['blockName'],
				'html' => $slice,
			];
		}

		return $segments;
	}
}
