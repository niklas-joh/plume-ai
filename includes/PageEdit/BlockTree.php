<?php
/**
 * Page content as blocks, with the position of every byte.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads block content with core's own tokeniser and records where each piece sits.
 *
 * Core's parse_blocks() does not say where a block starts, and serialize_blocks() can rewrite
 * settings nobody touched, so a change is made by splicing the original string at the
 * positions found here.
 *
 * A node is `name` (null for classic content outside any block), `attrs`, `start` and
 * `end`, `open` (position and length of the opening comment), `chunks` (position and
 * length of each piece of the block's own HTML) and `children`.
 *
 * @since NEXT_VERSION
 */
final class BlockTree {

	/**
	 * Read content into its top-level nodes.
	 *
	 * @since NEXT_VERSION
	 * @param string $content Block content.
	 * @return array<int, array<string, mixed>>|null Null when the markup is broken, so nothing may be spliced into it.
	 */
	public static function parse( string $content ): ?array {
		$processor = new \WP_Block_Processor( $content );
		$top       = [];
		$stack     = [];
		$position  = 0;

		while ( $processor->next_delimiter() ) {
			$span = $processor->get_span();
			self::add_html( $content, $position, $span->start - $position, $stack, $top );
			$position = $span->start + $span->length;

			$type = $processor->get_delimiter_type();
			$name = $processor->get_block_type();

			if ( \WP_Block_Processor::CLOSER === $type ) {
				$node = array_pop( $stack );
				if ( null === $node || $node['name'] !== $name ) {
					return null;
				}
				$node['end'] = $position;
			} else {
				$attrs = $processor->allocate_and_return_parsed_attributes();
				if ( null === $attrs && JSON_ERROR_NONE !== $processor->get_last_json_error() ) {
					return null;
				}
				$node = [
					'name'     => $name,
					'attrs'    => $attrs ?? [],
					'start'    => $span->start,
					'end'      => $position,
					'open'     => [ $span->start, $span->length ],
					'chunks'   => [],
					'children' => [],
				];
				if ( \WP_Block_Processor::OPENER === $type ) {
					$stack[] = $node;
					continue;
				}
			}

			if ( [] === $stack ) {
				$top[] = $node;
			} else {
				$stack[ count( $stack ) - 1 ]['children'][] = $node;
			}
		}

		if ( null !== $processor->get_last_error() || [] !== $stack ) {
			return null;
		}
		self::add_html( $content, $position, strlen( $content ) - $position, $stack, $top );

		// The editor and the front end read the page with parse_blocks(), so both must see the same blocks.
		return self::names( $top ) === self::parsed_names( \parse_blocks( $content ) ) ? $top : null;
	}

	/**
	 * A block's settings as written in its opening comment.
	 *
	 * Decoded as objects, so an empty object stays one when the settings are written back.
	 *
	 * @since NEXT_VERSION
	 * @param string               $content Block content.
	 * @param array<string, mixed> $node    A node from parse().
	 * @return \stdClass
	 */
	public static function settings( string $content, array $node ): \stdClass {
		$delimiter = substr( $content, $node['open'][0], $node['open'][1] );
		$from      = strpos( $delimiter, '{' );
		if ( false === $from ) {
			return new \stdClass();
		}
		$decoded = json_decode( substr( $delimiter, $from, strrpos( $delimiter, '}' ) - $from + 1 ) );

		return $decoded instanceof \stdClass ? $decoded : new \stdClass();
	}

	/**
	 * An opening comment with its settings replaced.
	 *
	 * @since NEXT_VERSION
	 * @param string    $delimiter The opening comment as it stands.
	 * @param \stdClass $settings  New settings.
	 * @return string
	 */
	public static function with_settings( string $delimiter, \stdClass $settings ): string {
		$json = \serialize_block_attributes( (array) $settings );
		$from = strpos( $delimiter, '{' );
		if ( false !== $from ) {
			return substr_replace( $delimiter, $json, $from, strrpos( $delimiter, '}' ) - $from + 1 );
		}

		$end = str_ends_with( $delimiter, '/-->' ) ? 4 : 3;

		return substr_replace( $delimiter, $json . ' ', strlen( $delimiter ) - $end, 0 );
	}

	/**
	 * Attach a piece of HTML to the block it belongs to, or keep it as classic content.
	 *
	 * @since NEXT_VERSION
	 * @param string $content Block content.
	 * @param int    $start   Position of the piece.
	 * @param int    $length  Its length.
	 * @param array  $stack   Blocks that are still open.
	 * @param array  $top     Top-level nodes so far.
	 * @return void
	 */
	private static function add_html( string $content, int $start, int $length, array &$stack, array &$top ): void {
		if ( $length <= 0 ) {
			return;
		}
		if ( [] !== $stack ) {
			$stack[ count( $stack ) - 1 ]['chunks'][] = [ $start, $length ];
			return;
		}
		if ( '' === trim( substr( $content, $start, $length ) ) ) {
			return;
		}
		$top[] = [
			'name'     => null,
			'attrs'    => [],
			'start'    => $start,
			'end'      => $start + $length,
			'open'     => [ $start, 0 ],
			'chunks'   => [ [ $start, $length ] ],
			'children' => [],
		];
	}

	/**
	 * Block names in document order.
	 *
	 * @since NEXT_VERSION
	 * @param array $nodes Nodes.
	 * @return string[]
	 */
	private static function names( array $nodes ): array {
		$names = [];
		foreach ( $nodes as $node ) {
			if ( null !== $node['name'] ) {
				array_push( $names, $node['name'], ...self::names( $node['children'] ) );
			}
		}
		return $names;
	}

	/**
	 * Block names in document order, as parse_blocks() sees them.
	 *
	 * @since NEXT_VERSION
	 * @param array $blocks From parse_blocks().
	 * @return string[]
	 */
	private static function parsed_names( array $blocks ): array {
		$names = [];
		foreach ( $blocks as $block ) {
			if ( null !== $block['blockName'] ) {
				array_push( $names, $block['blockName'], ...self::parsed_names( $block['innerBlocks'] ) );
			}
		}
		return $names;
	}
}
