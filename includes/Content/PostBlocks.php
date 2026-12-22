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
 * The top-level parts of a post, each as the post's own bytes: split, numbered for the
 * model to read, and put back together from what it answers.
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
	 * Most bytes of numbered blocks one read for an edit returns.
	 *
	 * @since NEXT_VERSION
	 * @var int
	 */
	public const MAX_BYTES = 40000;

	/**
	 * Anything that looks meant as a keep line, however it was mistyped.
	 *
	 * A double bracket or brace and "keep", or a single bracket, "keep" and a number, so that
	 * text such as "[Keep reading]" is not one.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	private const LOOKS_LIKE_KEEP = '/(?:\\[\\[|\\{\\{)\\s*keep|[\\[{<]\\s*keep[\\s:_#-]*(?:blocks?[\\s:_#-]*)?\\d/i';

	/**
	 * Build the splitter.
	 *
	 * @since NEXT_VERSION
	 * @param ContentNormaliser $normaliser Converts new loose text in an answer to blocks.
	 */
	public function __construct(
		private ContentNormaliser $normaliser = new ContentNormaliser(),
	) {}

	/**
	 * A post as numbered blocks, for the model to edit.
	 *
	 * Only one window is returned, with no paging, so an edit cannot pull a whole long post
	 * into the conversation. What is not shown has to be kept, see rebuild().
	 *
	 * @since NEXT_VERSION
	 * @param string $post_content Stored content.
	 * @return array{content: string}|array{error: string} The error is given when not even the first block fits.
	 */
	public function numbered( string $post_content ): array {
		$blocks = $this->blocks( $post_content );
		$shown  = $this->window( $blocks );
		if ( $blocks && ! $shown ) {
			return [ 'error' => \__( 'This post is too long to edit in chat. Open it in the editor to change it.', 'plume' ) ];
		}

		$total = count( $blocks );
		$first = count( $shown ) + 1;
		if ( $first <= $total ) {
			$shown[] = "=== blocks {$first} to {$total} not shown: keep them with [[keep {$first}-{$total}]]; to change text there, use the editor ===";
		}

		return [ 'content' => implode( "\n\n", $shown ) ];
	}

	/**
	 * The new body of a post from the model's answer.
	 *
	 * `[[keep 3]]` or `[[keep 3-7]]` on a line of its own stands for those stored blocks, which
	 * are copied byte for byte. Everything else is new: it is converted to blocks where needed
	 * and passed through wp_kses_post(). A block neither kept nor written again is removed.
	 *
	 * An answer with no keep line, heading line or block comment is returned as before this
	 * existed: filtered, and converted when it is saved.
	 *
	 * @since NEXT_VERSION
	 * @param string $answer       What the model wrote.
	 * @param string $post_content The content it read.
	 * @return array{content: string}|array{error: string}
	 */
	public function rebuild( string $answer, string $post_content ): array {
		$blocks = $this->blocks( $post_content );
		$total  = count( $blocks );
		$items  = $this->read_answer( $answer );

		$kept = [];
		foreach ( $items as $item ) {
			if ( ! isset( $item['from'] ) ) {
				continue;
			}
			$from = $item['from'];
			$to   = $item['to'];
			if ( $from < 1 || $from > $total || $to < $from || $to > $total ) {
				return [
					'error' => \sprintf(
						/* translators: 1: block number asked for, 2: number of blocks in the post. */
						\__( 'There is no block %1$d. The post has blocks 1 to %2$d. Correct the keep lines.', 'plume' ),
						$this->first_missing( $from, $to, $total ),
						$total
					),
				];
			}
			for ( $number = $from; $number <= $to; $number++ ) {
				if ( isset( $kept[ $number ] ) ) {
					return [
						/* translators: %d: block number. */
						'error' => \sprintf( \__( 'Block %d is kept twice. Keep each block once.', 'plume' ), $number ),
					];
				}
				$kept[ $number ] = true;
			}
		}

		// First, so an answer with no keep line never replaces what the model was not shown.
		$first = count( $this->window( $blocks ) ) + 1;
		for ( $number = $first; $number <= $total; $number++ ) {
			if ( ! isset( $kept[ $number ] ) ) {
				return [
					'error' => \sprintf(
						/* translators: 1: first block number not shown, 2: last block number. */
						\__( 'Blocks %1$d to %2$d were not shown, so they must be kept. Add the line [[keep %1$d-%2$d]] where they belong.', 'plume' ),
						$first,
						$total
					),
				];
			}
		}

		// A marker that was not read would be stored as words while the blocks it stands for are lost.
		$keeps   = (bool) array_filter( $items, static fn( array $item ): bool => isset( $item['from'] ) );
		$already = (int) preg_match_all( self::LOOKS_LIKE_KEEP, $post_content );
		// A post that already holds such words may keep as many of them as it had.
		$texts = array_column( $items, 'text' );
		if ( preg_match_all( self::LOOKS_LIKE_KEEP, implode( "\n", $texts ) ) > $already ) {
			return [ 'error' => \__( 'A keep line was not understood. Write each one alone on its own line, such as [[keep 3]] or [[keep 3-7]].', 'plume' ) ];
		}
		foreach ( $texts as $text ) {
			if ( $keeps && ! $this->is_balanced( $text ) ) {
				return [ 'error' => \__( 'Keep lines go between blocks, not inside one. Keep the whole block, or write it out in full.', 'plume' ) ];
			}
		}

		if ( [ [ 'text' => $answer ] ] === $items && ! \has_blocks( $answer ) ) {
			return [ 'content' => \wp_kses_post( $answer ) ];
		}

		$stored = [];
		foreach ( $blocks as $html ) {
			$stored[ $this->key( $html ) ] = $html;
		}

		$parts = [];
		foreach ( $items as $item ) {
			if ( isset( $item['from'] ) ) {
				for ( $number = $item['from']; $number <= $item['to']; $number++ ) {
					$parts[] = trim( $blocks[ $number - 1 ] );
				}
				continue;
			}
			foreach ( $this->segments( trim( $item['text'] ) ) as $segment ) {
				$html = $segment['html'];
				if ( '' === trim( $html ) ) {
					continue;
				}
				if ( null !== $segment['name'] ) {
					// A block written out again unchanged is the stored one, so it is not filtered.
					$parts[] = $stored[ $this->key( $html ) ] ?? \wp_kses_post( $html );
					continue;
				}
				$parts[] = trim( \wp_kses_post( $this->normaliser->normalise( $html ) ) );
			}
		}

		return [ 'content' => implode( "\n\n", array_filter( $parts, static fn( string $part ): bool => '' !== $part ) ) ];
	}

	/**
	 * Whether text closes every block it opens. A void block needs no closer.
	 *
	 * @since NEXT_VERSION
	 * @param string $text Text between keep lines.
	 * @return bool
	 */
	private function is_balanced( string $text ): bool {
		$openers = preg_match_all( '#<!--\s+wp:[a-z][a-z0-9_/-]*\s+(?:\{(?:(?!-->).)*\}\s+)?-->#s', $text );
		$closers = preg_match_all( '#<!--\s+/wp:[a-z][a-z0-9_/-]*\s+-->#', $text );
		return $openers === $closers;
	}

	/**
	 * What makes two blocks the same: the way core would write them.
	 *
	 * @since NEXT_VERSION
	 * @param string $html One block.
	 * @return string
	 */
	public function key( string $html ): string {
		return \serialize_blocks( \parse_blocks( $html ) );
	}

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

	/**
	 * The parts that get a number: blank text between blocks does not.
	 *
	 * @since NEXT_VERSION
	 * @param string $content Post content.
	 * @return string[] Stored bytes of each, in order.
	 */
	private function blocks( string $content ): array {
		return array_values(
			array_filter(
				array_column( $this->segments( $content ), 'html' ),
				static fn( string $html ): bool => '' !== trim( $html )
			)
		);
	}

	/**
	 * The numbered blocks that fit in one read.
	 *
	 * @since NEXT_VERSION
	 * @param string[] $blocks Stored blocks.
	 * @return string[] Each with its heading line.
	 */
	private function window( array $blocks ): array {
		$shown = [];
		$bytes = 0;
		foreach ( $blocks as $index => $html ) {
			$piece  = '=== block ' . ( $index + 1 ) . " ===\n" . trim( $html );
			$bytes += strlen( $piece ) + ( $shown ? 2 : 0 );
			if ( $bytes > self::MAX_BYTES ) {
				break;
			}
			$shown[] = $piece;
		}
		return $shown;
	}

	/**
	 * Split an answer into the blocks it keeps and the text it wrote.
	 *
	 * A heading line copied from the reading is understood: with text under it, that text is
	 * the new block; with nothing under it, the block is kept.
	 *
	 * @since NEXT_VERSION
	 * @param string $answer What the model wrote.
	 * @return array<int, array{text: string}|array{from: int, to: int}>
	 */
	private function read_answer( string $answer ): array {
		$pattern = '/^[ \t]*(?:\[\[keep[ \t]+(\d+)(?:[ \t]*-[ \t]*(\d+))?\]\]|=== block (\d+) ===|=== blocks (\d+) to (\d+) not shown\b.*===)[ \t\r]*$/m';
		if ( ! preg_match_all( $pattern, $answer, $markers, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return [ [ 'text' => $answer ] ];
		}

		$items = [];
		$text  = substr( $answer, 0, $markers[0][0][1] );
		if ( '' !== trim( $text ) ) {
			$items[] = [ 'text' => $text ];
		}

		$heading = null;
		foreach ( $markers as $index => $marker ) {
			$start = $marker[0][1] + strlen( $marker[0][0] );
			$end   = $markers[ $index + 1 ][0][1] ?? strlen( $answer );
			$text  = substr( $answer, $start, $end - $start );
			// Unmatched groups are empty strings, or missing when they come last.
			$group = static fn( int $n ): string => (string) ( $marker[ $n ][0] ?? '' );

			if ( '' !== $group( 3 ) ) {
				$heading = (int) $group( 3 );
				if ( '' !== trim( $text ) ) {
					$items[] = [ 'text' => $text ];
					$heading = null;
				} else {
					$items[] = [
						'from' => $heading,
						'to'   => $heading,
					];
				}
				continue;
			}

			$from = (int) ( '' !== $group( 1 ) ? $group( 1 ) : $group( 4 ) );
			$to   = '' !== $group( 1 ) ? $group( 2 ) : $group( 5 );
			$to   = '' !== $to ? (int) $to : $from;
			// A bare heading followed by the keep line for the same block means it once.
			if ( null !== $heading && $from <= $heading && $heading <= $to ) {
				array_pop( $items );
			}
			$heading = null;
			$items[] = [
				'from' => $from,
				'to'   => $to,
			];
			if ( '' !== trim( $text ) ) {
				$items[] = [ 'text' => $text ];
			}
		}

		return $items;
	}

	/**
	 * The number to name when a keep line points outside the post.
	 *
	 * @since NEXT_VERSION
	 * @param int $from  First block asked for.
	 * @param int $to    Last block asked for.
	 * @param int $total Blocks in the post.
	 * @return int
	 */
	private function first_missing( int $from, int $to, int $total ): int {
		if ( $from < 1 || $from > $total ) {
			return $from;
		}
		return $to > $total ? $total + 1 : $to;
	}
}
