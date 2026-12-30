<?php
/**
 * Finds what a waiting change does to a post's blocks, so the theme can show it marked.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Compares the saved blocks with the proposed ones, in order, each saved block matched once.
 *
 * A block that stays as saved is already on the site. Whatever the change adds must be plain
 * writing, as PlainWriting defines it: anything else could keep words off the screen. A change
 * with anything else in it is not drawn, but is still compared, so that the list can name it.
 *
 * Internal to Plume.
 *
 * @since NEXT_VERSION
 */
final class ChangedParts {

	/**
	 * Most blocks in one list that are compared, which bounds the work.
	 */
	private const MAX_BLOCKS = 600;

	/**
	 * Whether everything compared so far can be shown in the theme.
	 *
	 * @var bool
	 */
	private bool $drawable = true;

	/**
	 * What has been found so far.
	 *
	 * @var array{parts: int, formatting: int, moved: int, removed: int, addresses: bool}
	 */
	private array $found = [
		'parts'      => 0,
		'formatting' => 0,
		'moved'      => 0,
		'removed'    => 0,
		'addresses'  => false,
	];

	/**
	 * The proposed body with each changed part numbered on its first tag.
	 *
	 * @since NEXT_VERSION
	 * @param string $saved    The post's content as saved.
	 * @param string $proposed The content as the change would save it.
	 * @return array{content: ?string, parts: int, formatting: int, moved: int, removed: int, addresses: bool}
	 *         `content` is null when the change cannot be shown in the theme. Parts are numbered from 0 to parts - 1.
	 */
	public static function mark( string $saved, string $proposed ): array {
		$compare = new self();
		$blocks  = $compare->align( self::blocks( $saved ), self::blocks( $proposed ) );

		return [ 'content' => $compare->drawable ? \serialize_blocks( $blocks ) : null ] + $compare->found;
	}

	/**
	 * The blocks of a body, without the white space between them.
	 *
	 * @param string $content Block content.
	 * @return array<int, array<string, mixed>>
	 */
	private static function blocks( string $content ): array {
		return array_values(
			array_filter(
				\parse_blocks( $content ),
				static fn( array $block ): bool => null !== $block['blockName'] || '' !== trim( $block['innerHTML'] )
			)
		);
	}

	/**
	 * Match one list of blocks with the list that replaces it.
	 *
	 * @param array<int, array<string, mixed>> $old Saved blocks.
	 * @param array<int, array<string, mixed>> $fresh Proposed blocks.
	 * @return array<int, array<string, mixed>> The proposed blocks, marked.
	 */
	private function align( array $old, array $fresh ): array {
		// Too many to compare: not drawn, and the list says more than words may differ.
		if ( count( $old ) > self::MAX_BLOCKS || count( $fresh ) > self::MAX_BLOCKS ) {
			$this->drawable = false;
			++$this->found['formatting'];
			return $fresh;
		}

		$old_keys = array_map( [ self::class, 'key' ], $old );
		$new_keys = array_map( [ self::class, 'key' ], $fresh );
		$matches  = self::common( $old_keys, $new_keys );

		// Walk the gaps between matched blocks. What is left in a gap replaces what was there.
		$matches[] = [ count( $old ), count( $fresh ) ];
		$next_old  = 0;
		$next_new  = 0;
		foreach ( $matches as [ $at_old, $at_new ] ) {
			// A block that turns up elsewhere was moved, which is counted where it is now.
			$gone  = array_filter(
				array_slice( $old, $next_old, $at_old - $next_old, true ),
				static fn( array $block ): bool => ! in_array( self::key( $block ), $new_keys, true )
			);
			$added = array_slice( $fresh, $next_new, $at_new - $next_new );
			// Classic text turned into blocks with the same words still changes how it is written.
			$loose = array_values( array_filter( $gone, static fn( array $block ): bool => null === $block['blockName'] ) );
			$text  = static fn( array $blocks ): string => self::words( implode( "\n", array_map( '\serialize_block', $blocks ) ) );
			if ( $loose && $text( $loose ) === $text( $added ) ) {
				++$this->found['formatting'];
			}
			for ( $index = $next_new; $index < $at_new; $index++ ) {
				$fresh[ $index ] = in_array( $new_keys[ $index ], $old_keys, true )
					? $this->moved( $fresh[ $index ] )
					: $this->changed( $this->take_partner( $gone, $fresh[ $index ] ), $fresh[ $index ] );
			}
			// Classic editor text that is words only is rewritten, not removed: the word list shows what went.
			$this->found['removed'] += count(
				array_filter(
					$gone,
					static fn( array $block ): bool => null !== $block['blockName'] || '' !== self::tags( $block['innerHTML'] )
				)
			);
			$next_old                = $at_old + 1;
			$next_new                = $at_new + 1;
		}

		return $fresh;
	}

	/**
	 * The first block left in a gap that has the same name as the new one, taken out of the gap.
	 *
	 * @param array<int, array<string, mixed>> $gone  Saved blocks not matched yet.
	 * @param array<string, mixed>             $block Proposed block.
	 * @return array<string, mixed>|null
	 */
	private function take_partner( array &$gone, array $block ): ?array {
		foreach ( $gone as $at => $old ) {
			if ( $old['blockName'] === $block['blockName'] ) {
				unset( $gone[ $at ] );
				return $old;
			}
		}

		return null;
	}

	/**
	 * A saved block now in another place, or written twice.
	 *
	 * @param array<string, mixed> $block The block, as saved.
	 * @return array<string, mixed>
	 */
	private function moved( array $block ): array {
		++$this->found['moved'];

		return $this->numbered( $block );
	}

	/**
	 * A block that is new or differs from the one it replaces.
	 *
	 * @param array<string, mixed>|null $old   The block it replaces, if any.
	 * @param array<string, mixed>      $block The proposed block.
	 * @return array<string, mixed> Marked, when it can be shown.
	 */
	private function changed( ?array $old, array $block ): array {
		// The same box around other blocks: look inside it, so only what differs is judged.
		if ( null !== $old && $old['innerBlocks'] && $block['innerBlocks'] && self::shell( $old ) === self::shell( $block ) ) {
			return self::with_inner( $block, $this->align( $old['innerBlocks'], $block['innerBlocks'] ) );
		}

		// Loose content from the classic editor has no parts to compare.
		$is_plain = null !== $block['blockName'] && (
			PlainWriting::accepts( \serialize_block( $block ) )
			|| ( null !== $old && PlainWriting::accepts( \serialize_block( self::without_saved_styling( $old, $block ) ) ) )
		);

		$before = null === $old ? '' : \serialize_block( $old );
		$after  = \serialize_block( $block );
		// What the list of words cannot say: same words written differently, or more than words
		// in something that is not drawn.
		if ( ( null !== $old && self::words( $before ) === self::words( $after ) )
			|| ( ! $is_plain && self::tags( $before ) !== self::tags( $after ) )
		) {
			++$this->found['formatting'];
		}
		if ( array_diff( self::addresses( $after ), self::addresses( $before ) ) ) {
			$this->found['addresses'] = true;
		}

		if ( ! $is_plain ) {
			$this->drawable = false;
			return $block;
		}

		return $this->numbered( $block );
	}

	/**
	 * The block less the styling its saved form already has, which the site shows today.
	 *
	 * Only the block's own settings and its outer tag count, and only while they are unaltered.
	 *
	 * @param array<string, mixed> $old   Saved block.
	 * @param array<string, mixed> $block Proposed block with the same name.
	 * @return array<string, mixed>
	 */
	private static function without_saved_styling( array $old, array $block ): array {
		if ( $block['innerBlocks'] || $old['attrs'] !== $block['attrs'] ) {
			return $block;
		}

		$saved = new \WP_HTML_Tag_Processor( (string) ( $old['innerContent'][0] ?? '' ) );
		$tags  = new \WP_HTML_Tag_Processor( (string) ( $block['innerContent'][0] ?? '' ) );
		if ( ! $saved->next_tag() || ! $tags->next_tag() || $saved->get_tag() !== $tags->get_tag() ) {
			return $block;
		}
		foreach ( (array) $tags->get_attribute_names_with_prefix( '' ) as $name ) {
			if ( $tags->get_attribute( $name ) === $saved->get_attribute( $name ) ) {
				$tags->remove_attribute( $name );
			}
		}

		$block['attrs']           = [];
		$block['innerContent'][0] = $tags->get_updated_html();

		return $block;
	}

	/**
	 * The block with the next number on its first tag, and no shortcodes.
	 *
	 * @param array<string, mixed> $block Changed block.
	 * @return array<string, mixed>
	 */
	private function numbered( array $block ): array {
		$tags = new \WP_HTML_Tag_Processor( (string) ( $block['innerContent'][0] ?? '' ) );
		// With no tag to mark, the change cannot be pointed at.
		if ( ! $tags->next_tag() ) {
			$this->drawable = false;
			return $block;
		}
		$tags->set_attribute( 'data-plume-part', (string) $this->found['parts'] );
		$block['innerContent'][0] = $tags->get_updated_html();
		++$this->found['parts'];

		// Nothing new should run for a look at it.
		return self::without_shortcodes( $block );
	}

	/**
	 * Escape every opening bracket in the block's own HTML and in the blocks inside it.
	 *
	 * @param array<string, mixed> $block Block.
	 * @return array<string, mixed>
	 */
	private static function without_shortcodes( array $block ): array {
		$block['innerContent'] = array_map( static fn( ?string $chunk ): ?string => null === $chunk ? null : str_replace( '[', '&#91;', $chunk ), $block['innerContent'] );
		$block['innerBlocks']  = array_map( [ self::class, 'without_shortcodes' ], $block['innerBlocks'] );

		return $block;
	}

	/**
	 * A block around other inner blocks, however many there are now.
	 *
	 * @param array<string, mixed>             $block Block.
	 * @param array<int, array<string, mixed>> $inner Its inner blocks.
	 * @return array<string, mixed>
	 */
	private static function with_inner( array $block, array $inner ): array {
		$chunks = $block['innerContent'];
		$slots  = array_keys( $chunks, null, true );
		$first  = (int) reset( $slots );
		$last   = (int) end( $slots );

		$between = [];
		foreach ( array_keys( $inner ) as $number ) {
			if ( $number > 0 ) {
				$between[] = "\n\n";
			}
			$between[] = null;
		}

		$block['innerBlocks']  = $inner;
		$block['innerContent'] = array_merge( array_slice( $chunks, 0, $first ), $between, array_slice( $chunks, $last + 1 ) );

		return $block;
	}

	/**
	 * Everything about a block except the blocks inside it.
	 *
	 * @param array<string, mixed> $block Block with inner blocks.
	 * @return string
	 */
	private static function shell( array $block ): string {
		$html = implode( '', array_map( static fn( ?string $chunk ): string => null === $chunk ? "\0" : $chunk, $block['innerContent'] ) );

		// How many blocks it holds and the space between them may differ.
		return $block['blockName'] . \wp_json_encode( $block['attrs'] ) . preg_replace( '/\x00(?:\s*\x00)*/', "\0", $html );
	}

	/**
	 * What makes two blocks the same: the way core would write them.
	 *
	 * @param array<string, mixed> $block Block.
	 * @return string
	 */
	private static function key( array $block ): string {
		return trim( \serialize_block( $block ) );
	}

	/**
	 * The longest run of blocks both lists have in the same order.
	 *
	 * @param string[] $old Saved keys.
	 * @param string[] $fresh Proposed keys.
	 * @return array<int, array{int, int}> Positions in each list.
	 */
	private static function common( array $old, array $fresh ): array {
		$rows = count( $old );
		$cols = count( $fresh );
		$best = array_fill( 0, $rows + 1, array_fill( 0, $cols + 1, 0 ) );
		for ( $i = $rows - 1; $i >= 0; $i-- ) {
			for ( $j = $cols - 1; $j >= 0; $j-- ) {
				$best[ $i ][ $j ] = $old[ $i ] === $fresh[ $j ] ? $best[ $i + 1 ][ $j + 1 ] + 1 : max( $best[ $i + 1 ][ $j ], $best[ $i ][ $j + 1 ] );
			}
		}

		$matches = [];
		for ( $i = 0, $j = 0; $i < $rows && $j < $cols; ) {
			if ( $old[ $i ] === $fresh[ $j ] ) {
				$matches[] = [ $i++, $j++ ];
			} elseif ( $best[ $i + 1 ][ $j ] >= $best[ $i ][ $j + 1 ] ) {
				++$i;
			} else {
				++$j;
			}
		}

		return $matches;
	}

	/**
	 * The markup without the words between it, block settings included.
	 *
	 * @param string $html Block markup.
	 * @return string
	 */
	private static function tags( string $html ): string {
		preg_match_all( '/<[^>]*>/', $html, $found );

		return implode( '', $found[0] );
	}

	/**
	 * The words a reader sees.
	 *
	 * @param string $html Block markup.
	 * @return string
	 */
	private static function words( string $html ): string {
		return trim( (string) preg_replace( '/\s+/', ' ', \wp_strip_all_tags( $html ) ) );
	}

	/**
	 * Every address a block points at.
	 *
	 * @param string $html Block markup.
	 * @return string[]
	 */
	private static function addresses( string $html ): array {
		$found = [];
		$tags  = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag() ) {
			foreach ( [ 'href', 'src' ] as $name ) {
				$value = $tags->get_attribute( $name );
				if ( is_string( $value ) ) {
					$found[] = $value;
				}
			}
		}

		return $found;
	}
}
