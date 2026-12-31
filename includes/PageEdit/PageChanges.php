<?php
/**
 * Applies a short list of changes to a page's content.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Content\ContentNormaliser;
use Plume\Content\SaveCheck;
use Plume\Modules\Chat\PlainWriting;
use Plume\PageKit\DesignSettings;
use Plume\PageKit\SectionKit;
use Plume\PageKit\SectionList;
use Plume\PageKit\ThemeColours;

/**
 * Works out the new content for a list of changes, without saving anything.
 *
 * The changes are a fixed set: `text`, `link`, `picture` and `table` on a part, `move`,
 * `remove` and `swap_section` on a section, and `add_section` beside one. Only the bytes a
 * change needs are replaced, so every block nobody asked about stays exactly as it was. A new
 * section's markup is built by the section kit, never taken from the model.
 *
 * A post takes `add_text` in place of the section operations: plain writing in Markdown, `before`
 * or `after` a block (0 for the start), held to PlainWriting's list before it goes in.
 *
 * A change is an array with `op`, `part` (a number from PageParts) and, by operation:
 * `text`; `url`; `image_id` and optionally `alt`; `rows`; `before` or `after` (a section number);
 * `section` (one section as SectionList describes it). `add_section` has no `part`.
 *
 * @since 2.7.0
 */
final class PageChanges {

	/**
	 * Maximum characters of words shown for a section.
	 *
	 * @since 2.7.0
	 */
	private const WORDS_MAX_LENGTH = 200;

	/**
	 * Most changes taken in one go, so a person can still read through them.
	 *
	 * @since NEXT_VERSION
	 */
	public const MAX_CHANGES = 10;

	/**
	 * The most changes to a post in one go: each paragraph is a part, so "make it friendlier" takes many.
	 *
	 * @since NEXT_VERSION
	 */
	public const MAX_POST_CHANGES = 30;

	/**
	 * The refusal for new writing that holds what writing may not. It is not asked for again.
	 *
	 * @since NEXT_VERSION
	 */
	public const REFUSED_WRITING = 'plume_page_refused_writing';

	/**
	 * Longest new words and longest address, in characters.
	 *
	 * @since NEXT_VERSION
	 */
	public const MAX_TEXT_LENGTH = 5000;

	/**
	 * Longest new picture description, in characters.
	 *
	 * @since NEXT_VERSION
	 */
	public const MAX_ALT_LENGTH = 300;

	/**
	 * The new content and what each change does.
	 *
	 * `addresses` lists every link and picture address that a change takes away or brings in,
	 * worked out here so nothing is left to the description of the change. `sections` is the
	 * new order of the top-level blocks: where each came from (null for a new one) and, only
	 * for one that changed or is new, its markup. `drawn` lists what each new section was drawn
	 * from, so that it can be kept with a page Plume made.
	 *
	 * @since 2.7.0
	 * @param string $content Page content as stored.
	 * @param array  $changes List of changes. Pictures are looked up as the current user.
	 * @param bool   $locked  Whether the post type locks its whole template.
	 * @param string $look    The look new sections are drawn in, one of SectionKit::LOOKS or SectionKit::AS_PAGE.
	 * @param array  $design  The adjustments to that look, where the page was made in a design.
	 * @param bool   $post    Whether the content is a post, which takes plain writing and no sections.
	 * @return array{content: string, changes: array<int, array<string, mixed>>, addresses: array{added: string[], removed: string[]}, sections: array<int, array{from: int|null, markup: string|null}>, drawn: array<int, mixed>}|\WP_Error
	 */
	public static function apply( string $content, array $changes, bool $locked = false, string $look = 'clear', array $design = [], bool $post = false ): array|\WP_Error {
		$tree = BlockTree::parse( $content );
		if ( null === $tree ) {
			return new \WP_Error( 'plume_page_broken', \__( 'Some blocks here are not complete, so they cannot be changed safely. Open this in the block editor first.', 'plume' ) );
		}
		if ( [] === $changes ) {
			return self::nothing();
		}
		$too_much = self::too_much( $changes, $post ? self::MAX_POST_CHANGES : self::MAX_CHANGES );
		if ( null !== $too_much ) {
			return $too_much;
		}

		// Only an add-on may name a layout, and only when a new page's list is kept.
		foreach ( $changes as $index => $change ) {
			if ( \is_array( $change ) && \is_array( $change['section'] ?? null ) ) {
				unset( $changes[ $index ]['section']['variant'] );
			}
		}

		$parts      = PageParts::of( $content, $tree, $locked );
		$fields     = [];
		$structural = [];
		foreach ( $changes as $change ) {
			$op   = \is_array( $change ) ? ( $change['op'] ?? '' ) : '';
			$part = \is_array( $change ) ? ( $parts[ (int) ( $change['part'] ?? 0 ) ] ?? null ) : null;
			// A post takes plain writing and no designed sections, a page the other way round.
			if ( ( $post && ( 'add_section' === $op || 'swap_section' === $op ) ) || ( ! $post && 'add_text' === $op ) ) {
				return self::refuse( \__( 'That cannot be done to this kind of content.', 'plume' ) );
			}
			if ( 'add_text' === $op ) {
				// With no place named it goes at the end.
				if ( ! isset( $change['before'] ) && ! isset( $change['after'] ) ) {
					$whole           = array_filter( $parts, static fn( array $item ): bool => null !== $item['section'] );
					$change['after'] = [] === $whole ? 0 : max( array_column( $whole, 'part' ) );
				}
				$blocks = self::new_text( $change, $parts, $locked );
				if ( \is_wp_error( $blocks ) ) {
					return $blocks;
				}
				$structural[] = [ null, [ 'blocks' => $blocks ] + $change ];
				continue;
			}
			if ( 'add_section' === $op || 'swap_section' === $op ) {
				$refusal = self::new_section_refusal( $op, $change, $part, $parts, $locked );
				if ( null !== $refusal ) {
					return $refusal;
				}
				$structural[] = [ $part, $change ];
				continue;
			}
			if ( null === $part || ! \in_array( $op, [ 'text', 'link', 'picture', 'table', 'move', 'remove' ], true ) ) {
				return self::refuse( \__( 'A change does not name a part and something that can be done to it.', 'plume' ) );
			}

			if ( 'move' === $op || 'remove' === $op ) {
				$structural[] = [ $part, $change ];
				continue;
			}
			if ( isset( $fields[ $part['part'] ][ $op ] ) ) {
				return self::refuse( \__( 'The same part is changed twice in one go.', 'plume' ) );
			}
			$fields[ $part['part'] ][ $op ] = $change;
		}

		$swapped = [];
		foreach ( $structural as [ $part, $change ] ) {
			if ( 'swap_section' === $change['op'] ) {
				$swapped[] = $part['section'];
			}
		}
		if ( [] !== $swapped && self::touches( $swapped, $parts, array_keys( $fields ), $structural ) ) {
			return self::refuse( \__( 'A section that is swapped cannot be changed or moved in the same go.', 'plume' ) );
		}

		$done      = [];
		$drawn     = [];
		$edits     = [];
		$addresses = [
			'added'   => [],
			'removed' => [],
		];
		foreach ( $fields as $number => $wanted ) {
			$block = self::change_block( $content, $parts[ $number ], $wanted );
			if ( \is_wp_error( $block ) ) {
				return $block;
			}
			array_push( $edits, ...$block['edits'] );
			array_push( $done, ...$block['changes'] );
			self::compare_addresses( $block['before'], $block['after'], $addresses );
		}

		usort( $edits, static fn( array $a, array $b ): int => $b[0] <=> $a[0] );
		$result = $content;
		foreach ( $edits as [ $start, $length, $replacement ] ) {
			$result = substr_replace( $result, $replacement, $start, $length );
		}

		// A change to a block's own HTML or settings never adds or takes away a section.
		$edited = BlockTree::parse( $result );
		if ( null === $edited || \count( $edited ) !== \count( $tree ) ) {
			return self::refuse( \__( 'The changes would leave the blocks broken.', 'plume' ) );
		}
		$order  = array_keys( $tree );
		$bytes  = static fn( string $from, array $node ): string => substr( $from, $node['start'], $node['end'] - $node['start'] );
		$markup = [];
		foreach ( $tree as $index => $node ) {
			$now              = $bytes( $result, $edited[ $index ] );
			$markup[ $index ] = $now === $bytes( $content, $node ) ? null : $now;
		}

		if ( [] !== $structural ) {
			$arranged = self::arrange( $content, $result, $edited, $parts, $structural, array_keys( $fields ), $look, $design );
			if ( \is_wp_error( $arranged ) ) {
				return $arranged;
			}
			$result = $arranged['content'];
			$order  = $arranged['order'];
			$markup = $arranged['markup'] + $markup;
			$drawn  = $arranged['drawn'];
			array_push( $done, ...$arranged['changes'] );
			foreach ( array_diff( array_keys( $tree ), $order, $swapped ) as $gone ) {
				self::compare_addresses( self::addresses( $bytes( $content, $tree[ $gone ] ) ), [], $addresses );
			}
			array_push( $addresses['added'], ...$arranged['added'] );
			array_push( $addresses['removed'], ...$arranged['removed'] );
		}

		if ( $result === $content ) {
			return self::nothing();
		}

		return [
			'content'   => $result,
			'changes'   => $done,
			'addresses' => [
				'added'   => array_values( array_unique( $addresses['added'] ) ),
				'removed' => array_values( array_unique( $addresses['removed'] ) ),
			],
			'sections'  => array_map(
				// A new section has a number below 0, as it came from nowhere on the page.
				static fn( int $from ): array => [
					'from'   => $from < 0 ? null : $from,
					'markup' => $markup[ $from ],
				],
				$order
			),
			'drawn'     => $drawn,
		];
	}

	/**
	 * Why a new section cannot be added or swapped in, before any is built.
	 *
	 * @since NEXT_VERSION
	 * @param string     $op     `add_section` or `swap_section`.
	 * @param array      $change Change.
	 * @param array|null $part   The part it names, for a swap.
	 * @param array      $parts  Parts of the page.
	 * @param bool       $locked Whether the post type locks its whole template.
	 * @return \WP_Error|null
	 */
	private static function new_section_refusal( string $op, array $change, ?array $part, array $parts, bool $locked ): ?\WP_Error {
		if ( $locked ) {
			return self::refuse( \__( 'The layout of this page is locked, so sections cannot be added or swapped.', 'plume' ) );
		}
		if ( ! \is_array( $change['section'] ?? null ) ) {
			return self::refuse( \__( 'The new section is missing.', 'plume' ) );
		}
		if ( 'add_section' === $op ) {
			$sides  = array_values( array_intersect( [ 'before', 'after' ], array_keys( $change ) ) );
			$target = 1 === \count( $sides ) ? ( $parts[ (int) $change[ $sides[0] ] ] ?? null ) : null;

			return null === $target || null === $target['section']
				? self::refuse( \__( 'A new section goes before or after another section. Name one of them.', 'plume' ) )
				: null;
		}
		if ( null === $part || null === $part['section'] ) {
			return self::refuse( \__( 'Only a whole section can be swapped.', 'plume' ) );
		}

		return SectionChange::may_swap( $part, $parts )
			? null
			: new \WP_Error(
				'plume_page_locked',
				/* translators: %d: the number of a part of the page. */
				\sprintf( \__( 'Section %d holds something that cannot be carried into another layout, so it stays as it is.', 'plume' ), $part['part'] )
			);
	}

	/**
	 * Whether another change falls inside a section that is being swapped.
	 *
	 * @since NEXT_VERSION
	 * @param int[] $swapped    Sections being swapped.
	 * @param array $parts      Parts of the page.
	 * @param int[] $changed    Numbers of the parts whose fields change.
	 * @param array $structural Pairs of part and change.
	 * @return bool
	 */
	private static function touches( array $swapped, array $parts, array $changed, array $structural ): bool {
		foreach ( $structural as [ $part, $change ] ) {
			if ( 'move' === $change['op'] || 'remove' === $change['op'] ) {
				$changed[] = $part['part'];
			}
		}
		$section = null;
		foreach ( $parts as $number => $part ) {
			$section = $part['section'] ?? $section;
			if ( \in_array( $number, $changed, true ) && \in_array( $section, $swapped, true ) ) {
				return true;
			}
		}

		return \count( array_unique( $swapped ) ) !== \count( $swapped );
	}

	/**
	 * New plain writing as blocks, or why it may not go in.
	 *
	 * The words come from the model, so they are held to the list chat drafts are held to, with
	 * no picture, comment, shortcode or address that would turn into an embed.
	 *
	 * @since NEXT_VERSION
	 * @param array $change Change, with `text` in Markdown.
	 * @param array $parts  Parts of the post.
	 * @param bool  $locked Whether the post type locks its layout.
	 * @return string[]|\WP_Error One block each.
	 */
	private static function new_text( array $change, array $parts, bool $locked ): array|\WP_Error {
		if ( $locked ) {
			return self::refuse( \__( 'The layout of this content is locked, so nothing can be added.', 'plume' ) );
		}
		$beside = (int) ( $change['before'] ?? $change['after'] ?? 0 );
		if ( 0 !== $beside && ! isset( $parts[ $beside ]['section'] ) ) {
			return self::refuse( \__( 'New writing can only go before or after a whole block.', 'plume' ) );
		}
		$text    = \is_string( $change['text'] ?? null ) ? trim( $change['text'] ) : '';
		$refused = new \WP_Error( self::REFUSED_WRITING, \__( 'The new writing holds something that cannot be added this way. Only paragraphs, headings, lists, quotes, tables and code can.', 'plume' ) );
		// A block comment would be taken as it is, and an address alone on a line turns into an embed.
		if ( '' === $text || str_contains( $text, '<!--' ) || preg_match( '#^[ \t>*+-]*https?://\S+[ \t]*$#mi', $text ) ) {
			return $refused;
		}
		// A bare return is a new line once the editor has read it, so it is one here too.
		$markup = str_replace( [ "\r\n", "\r" ], "\n", ( new ContentNormaliser() )->normalise( $text ) );
		$seen   = html_entity_decode( $markup, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		// Looked for again in what comes out, as WordPress looks for an embed, since the writing
		// can spell an address in ways the line above does not read.
		if ( preg_match( '#^\s*https?://[^\s<>"]+\s*$#im', $markup ) || preg_match( '#<p(?: [^>]*)?>\s*https?://[^\s<>"]+\s*</p>#i', $markup ) ) {
			return $refused;
		}
		if ( ! PlainWriting::accepts( $markup ) || false !== stripos( $markup, '<img' )
			|| InlineText::opens_shortcode( $seen ) || InlineText::opens_shortcode( \wp_strip_all_tags( $seen ) ) ) {
			return $refused;
		}
		foreach ( self::addresses( $markup ) as $address ) {
			if ( ! InlineText::is_allowed_link( $address ) ) {
				return $refused;
			}
		}
		$tree = BlockTree::parse( $markup );
		if ( null === $tree || [] === $tree ) {
			return $refused;
		}

		return array_map( static fn( array $node ): string => substr( $markup, $node['start'], $node['end'] - $node['start'] ), $tree );
	}

	/**
	 * The refusal for more changes, or longer words, than one go takes.
	 *
	 * @since NEXT_VERSION
	 * @param array $changes Changes.
	 * @param int   $most    Most changes in one go.
	 * @return \WP_Error|null Null when they are within the limits.
	 */
	private static function too_much( array $changes, int $most ): ?\WP_Error {
		if ( \count( $changes ) > $most ) {
			/* translators: %d: the most changes taken in one go. */
			return self::refuse( \sprintf( \__( 'That is more than %d changes in one go. Ask for the rest in a second change.', 'plume' ), $most ) );
		}

		$limits = [
			'text' => self::MAX_TEXT_LENGTH,
			'url'  => self::MAX_TEXT_LENGTH,
			'alt'  => self::MAX_ALT_LENGTH,
		];
		foreach ( $changes as $change ) {
			foreach ( $limits as $field => $limit ) {
				if ( \is_string( $change[ $field ] ?? null ) && mb_strlen( $change[ $field ] ) > $limit ) {
					/* translators: %d: a number of characters. */
					return self::refuse( \sprintf( \__( 'That is too long for one change. The most is %d characters.', 'plume' ), $limit ) );
				}
			}
		}

		return null;
	}

	/**
	 * The link and picture addresses of a piece of HTML, in order.
	 *
	 * @since NEXT_VERSION
	 * @param string $html HTML.
	 * @return string[]
	 */
	private static function addresses( string $html ): array {
		$processor = new \WP_HTML_Tag_Processor( $html );
		$addresses = [];
		while ( $processor->next_tag() ) {
			$name    = $processor->get_tag();
			$address = 'A' === $name ? $processor->get_attribute( 'href' ) : ( 'IMG' === $name ? $processor->get_attribute( 'src' ) : null );
			if ( \is_string( $address ) ) {
				$addresses[] = $address;
			}
		}

		return $addresses;
	}

	/**
	 * Note the addresses one block loses and gains.
	 *
	 * Block by block, so pointing a button at an address already used elsewhere, or swapping
	 * two, still shows. With as many as before, each place that differs counts; otherwise what
	 * is outside the longest run the two have in common, so a new order shows too.
	 *
	 * @since NEXT_VERSION
	 * @param string[] $before    Addresses before.
	 * @param string[] $after     Addresses after.
	 * @param array    $addresses Lists so far, added to.
	 * @return void
	 */
	private static function compare_addresses( array $before, array $after, array &$addresses ): void {
		if ( \count( $before ) === \count( $after ) ) {
			foreach ( $before as $index => $address ) {
				if ( $address !== $after[ $index ] ) {
					$addresses['removed'][] = $address;
					$addresses['added'][]   = $after[ $index ];
				}
			}
			return;
		}

		$old = \count( $before );
		$new = \count( $after );
		// Lengths of the longest common run of every pair of endings.
		$common = array_fill( 0, $old + 1, array_fill( 0, $new + 1, 0 ) );
		for ( $i = $old - 1; $i >= 0; $i-- ) {
			for ( $j = $new - 1; $j >= 0; $j-- ) {
				$common[ $i ][ $j ] = $before[ $i ] === $after[ $j ] ? $common[ $i + 1 ][ $j + 1 ] + 1 : max( $common[ $i + 1 ][ $j ], $common[ $i ][ $j + 1 ] );
			}
		}
		$i = 0;
		$j = 0;
		while ( $i < $old || $j < $new ) {
			if ( $i < $old && $j < $new && $before[ $i ] === $after[ $j ] ) {
				++$i;
				++$j;
			} elseif ( $j >= $new || ( $i < $old && $common[ $i + 1 ][ $j ] >= $common[ $i ][ $j + 1 ] ) ) {
				$addresses['removed'][] = $before[ $i++ ];
			} else {
				$addresses['added'][] = $after[ $j++ ];
			}
		}
	}

	/**
	 * The edits one block needs for the changes to its fields.
	 *
	 * @since 2.7.0
	 * @param string $content Page content.
	 * @param array  $part    Part from PageParts.
	 * @param array  $wanted  Changes keyed by operation.
	 * @return array{edits: array, changes: array, before: string[], after: string[]}|\WP_Error `before` and `after` are the block's addresses.
	 */
	private static function change_block( string $content, array $part, array $wanted ): array|\WP_Error {
		$node     = $part['node'];
		$original = array_map( static fn( array $chunk ): string => substr( $content, $chunk[0], $chunk[1] ), $node['chunks'] );
		$chunks   = $original;
		$settings = BlockTree::settings( $content, $node );
		$before   = \wp_json_encode( $settings );
		$done     = [];

		// Text comes last, because a new picture or link can change the length of what sits around it.
		foreach ( [ 'table', 'picture', 'link', 'text' ] as $op ) {
			if ( ! isset( $wanted[ $op ] ) ) {
				continue;
			}
			if ( ! isset( $part[ $op ] ) ) {
				$reason = $part['locked'] ?? $part[ $op . '_locked' ] ?? null;
				return new \WP_Error(
					'plume_page_locked',
					null === $reason
						/* translators: %d: the number of a part of the page. */
						? \sprintf( \__( 'Part %d has nothing of that kind to change.', 'plume' ), $part['part'] )
						/* translators: 1: the number of a part of the page, 2: why it is locked. */
						: \sprintf( \__( 'Part %1$d cannot be changed. %2$s', 'plume' ), $part['part'], PageParts::reason( $reason ) )
				);
			}

			$result = match ( $op ) {
				'table'   => self::change_table( $chunks, $wanted[ $op ] ),
				'picture' => self::change_picture( $node, $chunks, $settings, $wanted[ $op ] ),
				'link'    => self::change_link( $chunks, (string) $part['link'], $wanted[ $op ] ),
				'text'    => self::change_text( $node, $chunks, $wanted[ $op ] ),
			};
			if ( \is_wp_error( $result ) ) {
				return $result;
			}
			// A table change says which rows differ; the others replace their whole field.
			$done[] = $result + [
				'op'     => $op,
				'part'   => $part['part'],
				'type'   => $part['type'],
				'before' => $part[ $op ],
			];
		}

		$edits = [];
		foreach ( $node['chunks'] as $index => [ $start, $length ] ) {
			if ( $chunks[ $index ] === $original[ $index ] ) {
				continue;
			}
			$chunk = $chunks[ $index ];
			if ( ! \current_user_can( 'unfiltered_html' ) ) {
				// For people who may not post any HTML, WordPress writes a new tag its own way.
				// Anything more than spelling, such as an address cut at a colon, is left to be refused.
				$filtered = \wp_kses_post( $chunk );
				if ( SaveCheck::meaning( $filtered ) === SaveCheck::meaning( $chunk ) ) {
					$chunk = $filtered;
				}
			}
			$edits[] = [ $start, $length, $chunk ];
		}
		if ( \wp_json_encode( $settings ) !== $before ) {
			$delimiter = substr( $content, $node['open'][0], $node['open'][1] );
			$edits[]   = [ $node['open'][0], $node['open'][1], BlockTree::with_settings( $delimiter, $settings ) ];
		}

		return [
			'edits'   => $edits,
			'changes' => $done,
			'before'  => self::addresses( implode( '', $original ) ),
			'after'   => self::addresses( implode( '', $chunks ) ),
		];
	}

	/**
	 * Replace the rows of a table.
	 *
	 * @since NEXT_VERSION
	 * @param array $chunks The block's own HTML, changed in place.
	 * @param array $change Change.
	 * @return array|\WP_Error The rows that differ.
	 */
	private static function change_table( array &$chunks, array $change ): array|\WP_Error {
		$written = PageTable::write( $chunks[0], $change['rows'] ?? null );
		if ( \is_wp_error( $written ) ) {
			return $written;
		}
		$chunks[0] = $written['html'];

		return [
			'before' => $written['before'],
			'after'  => $written['after'],
		];
	}

	/**
	 * Replace the words of a part.
	 *
	 * @since 2.7.0
	 * @param array $node   Block.
	 * @param array $chunks The block's own HTML, changed in place.
	 * @param array $change Change.
	 * @return array|\WP_Error What is new, for the list of changes.
	 */
	private static function change_text( array $node, array &$chunks, array $change ): array|\WP_Error {
		$is_alone = 1 === count( $chunks );
		$region   = PageParts::text_region( $node['name'], $chunks[0], $is_alone );
		if ( null === $region || ! \is_string( $change['text'] ?? null ) ) {
			return self::refuse( \__( 'The new text is missing.', 'plume' ) );
		}

		$old  = substr( $chunks[0], $region[0], $region[1] );
		$html = InlineText::to_html( $change['text'], $old );
		if ( \is_wp_error( $html ) ) {
			return $html;
		}
		// A link inside a question would be followed by the click that opens the answer.
		if ( 'core/details' === $node['name'] && false !== stripos( $html, '<a ' ) ) {
			return self::refuse( \__( 'A question cannot hold a link. Put it in the answer instead.', 'plume' ) );
		}
		$chunks[0] = substr_replace( $chunks[0], $html, $region[0], $region[1] );

		$result  = [ 'after' => InlineText::to_marks( $html ) ?? $change['text'] ];
		$dropped = InlineText::dropped( $old, $html );
		if ( [] !== $dropped ) {
			$result['dropped'] = $dropped;
		}

		return $result;
	}

	/**
	 * Replace the address a button or picture links to.
	 *
	 * @since 2.7.0
	 * @param array  $chunks  The block's own HTML, changed in place.
	 * @param string $current The address it links to now.
	 * @param array  $change  Change.
	 * @return array|\WP_Error
	 */
	private static function change_link( array &$chunks, string $current, array $change ): array|\WP_Error {
		$url = \is_string( $change['url'] ?? null ) ? trim( $change['url'] ) : '';
		if ( '' === $url || ( $url !== $current && ! InlineText::is_allowed_link( $url ) ) ) {
			return new \WP_Error(
				'plume_page_link',
				/* translators: %s: a link address. */
				\sprintf( \__( 'This link address cannot be used: %s', 'plume' ), $url )
			);
		}

		foreach ( $chunks as $index => $chunk ) {
			$processor = new \WP_HTML_Tag_Processor( $chunk );
			if ( ! $processor->next_tag( [ 'tag_name' => 'a' ] ) ) {
				continue;
			}
			// WordPress escapes the address and can drop characters from it, so read it back.
			if ( ! $processor->set_attribute( 'href', $url ) ) {
				break;
			}
			$written = $processor->get_updated_html();
			$check   = new \WP_HTML_Tag_Processor( $written );
			if ( ! $check->next_tag( [ 'tag_name' => 'a' ] ) || $check->get_attribute( 'href' ) !== $url ) {
				break;
			}
			$chunks[ $index ] = $written;

			return [ 'after' => $url ];
		}

		return new \WP_Error(
			'plume_page_link',
			/* translators: %s: a link address. */
			\sprintf( \__( 'This link address cannot be used: %s', 'plume' ), $url )
		);
	}

	// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- The editor names block settings.

	/**
	 * Replace a picture, in the block's settings and its HTML together.
	 *
	 * @since 2.7.0
	 * @param array     $node     Block.
	 * @param array     $chunks   The block's own HTML, changed in place.
	 * @param \stdClass $settings The block's settings, changed in place.
	 * @param array     $change   Change.
	 * @return array|\WP_Error
	 */
	private static function change_picture( array $node, array &$chunks, \stdClass $settings, array $change ): array|\WP_Error {
		$id = \absint( $change['image_id'] ?? 0 );
		if ( 0 === $id || ! \wp_attachment_is_image( $id ) || ! \current_user_can( 'read_post', $id ) ) {
			return self::refuse( \__( 'That picture is not in the media library, or you may not use it.', 'plume' ) );
		}

		$is_media = 'core/media-text' === $node['name'];
		$size     = $is_media ? $settings->mediaSizeSlug ?? null : $settings->sizeSlug ?? null;
		$image    = \wp_get_attachment_image_src( $id, \is_string( $size ) ? $size : 'full' );
		if ( ! $image ) {
			return self::refuse( \__( 'That picture has no file to show.', 'plume' ) );
		}
		$url = (string) $image[0];
		$alt = \is_string( $change['alt'] ?? null )
			? \sanitize_text_field( $change['alt'] )
			: (string) \get_post_meta( $id, '_wp_attachment_image_alt', true );
		// WordPress runs a shortcode in a picture's description too.
		if ( InlineText::opens_shortcode( $alt ) ) {
			return new \WP_Error( 'plume_page_shortcode', \__( 'The picture\'s description holds a shortcode, which would run on the page. Please give it another one.', 'plume' ) );
		}

		// A picture that links to its own file or page has to link to the new one.
		$destination = $settings->linkDestination ?? '';
		$href        = match ( $destination ) {
			'media'      => (string) \wp_get_attachment_url( $id ),
			'attachment' => (string) \get_attachment_link( $id ),
			default      => null,
		};

		$old_url = '';
		foreach ( $chunks as $index => $chunk ) {
			$processor = new \WP_HTML_Tag_Processor( $chunk );
			if ( ! $processor->next_tag( [ 'tag_name' => 'img' ] ) ) {
				continue;
			}
			$old_url = (string) $processor->get_attribute( 'src' );
			if ( ! $processor->set_attribute( 'src', $url ) ) {
				return self::refuse( \__( 'That picture has no file to show.', 'plume' ) );
			}
			$processor->set_attribute( 'alt', $alt );
			foreach ( preg_split( '/\s+/', (string) $processor->get_attribute( 'class' ), -1, PREG_SPLIT_NO_EMPTY ) as $class_name ) {
				if ( preg_match( '/^wp-image-\d+$/', $class_name ) ) {
					$processor->remove_class( $class_name );
				}
			}
			$processor->add_class( 'wp-image-' . $id );
			if ( null !== $processor->get_attribute( 'data-id' ) ) {
				$processor->set_attribute( 'data-id', (string) $id );
			}
			$processor->remove_attribute( 'srcset' );
			$processor->remove_attribute( 'sizes' );
			// A tooltip written for the old picture does not describe the new one.
			$processor->remove_attribute( 'title' );
			$chunk = $processor->get_updated_html();

			$around = new \WP_HTML_Tag_Processor( $chunk );
			$passed = false;
			while ( $around->next_tag() ) {
				$passed = $passed || 'IMG' === $around->get_tag();
				// Only the link around the picture follows it. A link after it belongs to the caption.
				if ( ! $passed && 'A' === $around->get_tag() && null !== $href ) {
					$around->set_attribute( 'href', $href );
				}
				// Media and text can show its picture as the background of the figure too.
				$style = $around->get_attribute( 'style' );
				if ( $is_media && \is_string( $style ) && '' !== $old_url && str_contains( $style, $old_url ) ) {
					$around->set_attribute( 'style', str_replace( $old_url, $url, $style ) );
				}
			}
			$chunks[ $index ] = $around->get_updated_html();
			break;
		}

		if ( $is_media ) {
			$settings->mediaId   = $id;
			$settings->mediaType = 'image';
			if ( isset( $settings->mediaLink ) ) {
				$settings->mediaLink = (string) \get_attachment_link( $id );
			}
		} else {
			$settings->id = $id;
		}
		if ( 'core/cover' === $node['name'] ) {
			$settings->url = $url;
			if ( '' === $alt ) {
				unset( $settings->alt );
			} else {
				$settings->alt = $alt;
			}
		}

		$result = [
			'after' => [
				'id'  => $id,
				'alt' => $alt,
				'url' => $url,
			],
		];
		if ( preg_match( '/<figcaption[^>]*>(.+?)<\/figcaption>/s', implode( '', $chunks ), $caption ) ) {
			$result['caption_kept'] = trim( \wp_strip_all_tags( $caption[1] ) );
		}

		return $result;
	}

	// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

	/**
	 * Move, remove, add and swap sections of the content that already has the field changes.
	 *
	 * The space between sections stays where it was, so only the sections change places.
	 *
	 * @since 2.7.0
	 * @param string $original Content before any change, for the words to show.
	 * @param string $content  Content with the field changes made.
	 * @param array  $tree     BlockTree::parse() of that content.
	 * @param array  $parts    Parts of the original.
	 * @param array  $wanted   Pairs of part and change, in order.
	 * @param int[]  $changed  Numbers of the parts whose fields changed.
	 * @param string $look     The look new sections are drawn in.
	 * @param array  $design   Its adjustments.
	 * @return array{content: string, changes: array, order: int[], markup: array<int, string>, drawn: array<int, mixed>, added: string[], removed: string[]}|\WP_Error
	 *         `order` is the sections of the page, by their first position, a new one below 0.
	 *         `markup` is that of the new ones, and `added` and `removed` their addresses.
	 */
	private static function arrange( string $original, string $content, array $tree, array $parts, array $wanted, array $changed, string $look, array $design ): array|\WP_Error {
		$order   = array_keys( $tree );
		$removed = [];
		$done    = [];
		// New sections by their number below 0, and the ones swapped out by theirs.
		$fresh    = [];
		$replaced = [];
		foreach ( $wanted as [ $part, $change ] ) {
			$op = $change['op'];
			if ( 'add_section' === $op || 'add_text' === $op ) {
				$side = isset( $change['before'] ) ? 'before' : 'after';
				// No part is the start of the content: all there is when a post is still empty.
				$target = $parts[ (int) ( $change[ $side ] ?? 0 ) ] ?? null;
				$to     = null === $target ? -1 : array_search( $replaced[ $target['section'] ] ?? $target['section'], $order, true );
				if ( false === $to ) {
					return self::refuse( \__( 'A new section cannot go beside one that is being removed.', 'plume' ) );
				}
				$beside = $target['section'] ?? 'start';
				$at     = 'before' === $side && null !== $target ? $to : $to + 1;
				// What is added after the same place keeps the order it was asked in.
				while ( ( 'after' === $side || null === $target ) && isset( $order[ $at ] ) && ( $fresh[ $order[ $at ] ]['after'] ?? null ) === $beside ) {
					++$at;
				}
				// Plain writing is one entry for each block, as the editor takes them in one by one.
				foreach ( $change['blocks'] ?? [ null ] as $offset => $block ) {
					$key = -1 - \count( $fresh );
					array_splice( $order, $at + $offset, 0, [ $key ] );
					$fresh[ $key ] = [
						'after'   => 'after' === $side || null === $target ? $beside : null,
						'change'  => $change,
						'done'    => \count( $done ),
						'swapped' => null,
						'block'   => $block,
					];
				}
				$done[] = [
					'op'           => $op,
					'part'         => $target['part'] ?? 0,
					'side'         => $side,
					'target'       => $target['part'] ?? 0,
					'target_words' => null === $target ? '' : self::words( $original, $target['node'] ),
				];
				continue;
			}

			$section = $part['section'];
			if ( 'swap_section' === $op ) {
				$from = array_search( $section, $order, true );
				if ( false === $from ) {
					return self::refuse( \__( 'A section cannot be changed after it has been removed.', 'plume' ) );
				}
				$key                  = -1 - \count( $fresh );
				$order[ $from ]       = $key;
				$replaced[ $section ] = $key;
				$fresh[ $key ]        = [
					'change'  => $change,
					'done'    => \count( $done ),
					'swapped' => $part,
				];
				$done[]               = [
					'op'     => $op,
					'part'   => $part['part'],
					'type'   => $part['type'],
					'before' => self::words( $original, $part['node'], 0 ),
				];
				continue;
			}
			if ( null === $section ) {
				return self::refuse( \__( 'Only a whole section can be moved or removed.', 'plume' ) );
			}
			$locked = 'remove' === $op ? $part['holds_locked'] : isset( $part['locked'] );
			if ( $locked ) {
				return new \WP_Error(
					'plume_page_locked',
					/* translators: %d: the number of a part of the page. */
					\sprintf( \__( 'Section %d is locked, or holds something that is, so it stays where it is.', 'plume' ), $part['part'] )
				);
			}
			$from = array_search( $section, $order, true );
			if ( false === $from ) {
				return self::refuse( \__( 'A section cannot be changed after it has been removed.', 'plume' ) );
			}

			$entry = [
				'op'     => $op,
				'part'   => $part['part'],
				'type'   => $part['type'],
				'before' => self::words( $original, $part['node'] ),
			];
			array_splice( $order, $from, 1 );

			if ( 'remove' === $op ) {
				$removed[] = $section;
				$done[]    = $entry;
				continue;
			}

			$side   = isset( $change['before'] ) ? 'before' : 'after';
			$target = $parts[ (int) ( $change[ $side ] ?? 0 ) ] ?? null;
			$to     = null === $target || null === $target['section'] ? false : array_search( $replaced[ $target['section'] ] ?? $target['section'], $order, true );
			if ( false === $to ) {
				return self::refuse( \__( 'A section can only be moved before or after another section.', 'plume' ) );
			}
			array_splice( $order, 'before' === $side ? $to : $to + 1, 0, [ $section ] );
			// Kept apart from `before`, which holds the words of the section that moves.
			$done[] = $entry + [
				'side'         => $side,
				'target'       => $target['part'],
				'target_words' => self::words( $original, $target['node'] ),
			];
		}

		if ( [] === $order ) {
			return self::refuse( \__( 'That would leave nothing there.', 'plume' ) );
		}

		// A change inside a section that goes away would be shown and then lost.
		$section = null;
		foreach ( $parts as $number => $part ) {
			$section = $part['section'] ?? $section;
			if ( \in_array( $number, $changed, true ) && \in_array( $section, $removed, true ) ) {
				return self::refuse( \__( 'One change is inside a section that is being removed.', 'plume' ) );
			}
		}

		$built = self::build_sections( $original, $content, $tree, $order, $fresh, $done, $look, $design );
		if ( \is_wp_error( $built ) ) {
			return $built;
		}

		$sections = $built['markup'];
		$gaps     = [];
		foreach ( $tree as $index => $node ) {
			$sections[ $index ] = substr( $content, $node['start'], $node['end'] - $node['start'] );
			if ( isset( $tree[ $index + 1 ] ) ) {
				$gaps[] = substr( $content, $node['end'], $tree[ $index + 1 ]['start'] - $node['end'] );
			}
		}

		$result = [] === $tree ? '' : substr( $content, 0, $tree[0]['start'] );
		foreach ( $order as $position => $index ) {
			// A page that grew has more spaces between sections than it had before.
			$result .= ( 0 === $position ? '' : $gaps[ $position - 1 ] ?? "\n\n" ) . $sections[ $index ];
		}
		$result .= [] === $tree ? '' : substr( $content, $tree[ count( $tree ) - 1 ]['end'] );

		return [
			'content' => $result,
			'changes' => $built['done'],
			'order'   => $order,
			'markup'  => array_intersect_key( $built['markup'], $fresh ),
			'drawn'   => $built['drawn'],
			'added'   => $built['added'],
			'removed' => $built['removed'],
		];
	}

	/**
	 * Build the new sections, now that their neighbours are known.
	 *
	 * @since NEXT_VERSION
	 * @param string $original Content before any change.
	 * @param string $content  Content with the field changes made.
	 * @param array  $tree     BlockTree::parse() of that content.
	 * @param int[]  $order    Sections of the page, a new one below 0.
	 * @param array  $fresh    New sections by their number: change, place in `$done`, and the part swapped out.
	 * @param array  $done     Changes so far.
	 * @param string $look     The look to draw them in.
	 * @param array  $design   Its adjustments.
	 * @return array{drawn: array<int, mixed>, markup: array<int, string>, done: array, added: string[], removed: string[]}|\WP_Error
	 */
	private static function build_sections( string $original, string $content, array $tree, array $order, array $fresh, array $done, string $look, array $design ): array|\WP_Error {
		$markup = [];
		$added  = [];
		$lost   = [];
		$drawn  = [];
		if ( [] === $fresh ) {
			return [
				'drawn'   => $drawn,
				'markup'  => $markup,
				'done'    => $done,
				'added'   => $added,
				'removed' => $lost,
			];
		}

		$surfaces = ThemeColours::surfaces( $design['colour'] ?? '', DesignSettings::light( (array) $design ) );
		$kit      = SectionKit::for_look( $look, $design );
		$tone     = static function ( ?int $key ) use ( &$fresh, $tree, $surfaces ): ?string {
			if ( null === $key ) {
				return null;
			}
			if ( $key >= 0 ) {
				return SectionChange::tone( $tree[ $key ], $surfaces );
			}
			if ( isset( $fresh[ $key ]['block'] ) ) {
				return null;
			}
			$section = $fresh[ $key ]['change']['section'];

			// A new section may not have been checked yet, so its tone may be anything.
			$tone = SectionList::drawn_tone( (string) ( $section['type'] ?? '' ), $section['tone'] ?? null );

			return 'picture_behind' === ( $section['layout'] ?? '' ) || ! \is_string( $tone ) ? null : $tone;
		};

		// Added sections get their tones first, so that each is drawn knowing its neighbours'.
		// A swap keeps the tone asked for, as it may be what the person wanted changed.
		foreach ( $order as $position => $key ) {
			if ( $key >= 0 || null !== $fresh[ $key ]['swapped'] || isset( $fresh[ $key ]['block'] ) ) {
				continue;
			}
			$below   = $order[ $position + 1 ] ?? null;
			$settled = null === $below || $below >= 0 || null !== $fresh[ $below ]['swapped'];

			$fresh[ $key ]['change']['section'] = SectionChange::set_apart(
				$fresh[ $key ]['change']['section'],
				$tone( $order[ $position - 1 ] ?? null ),
				$settled ? $tone( $below ) : null
			);
		}

		foreach ( $order as $position => $key ) {
			if ( $key >= 0 ) {
				continue;
			}
			[ 'change' => $change, 'done' => $at, 'swapped' => $swapped ] = $fresh[ $key ];
			// Plain writing is already blocks, checked when it was made.
			$block = $fresh[ $key ]['block'] ?? null;
			if ( null !== $block ) {
				$markup[ $key ]       = $block;
				$words                = self::words(
					$block,
					[
						'start' => 0,
						'end'   => \strlen( $block ),
					],
					0
				);
				$done[ $at ]['after'] = trim( ( $done[ $at ]['after'] ?? '' ) . "\n" . $words );
				array_push( $added, ...self::addresses( $block ) );
				continue;
			}

			$level = null !== $swapped && SectionChange::holds_main_heading( $swapped['node'] ) ? 1 : 2;
			$built = $kit->section(
				$change['section'],
				[
					'level'  => $level,
					'before' => $tone( $order[ $position - 1 ] ?? null ),
					'after'  => $tone( $order[ $position + 1 ] ?? null ),
				]
			);
			if ( \is_wp_error( $built ) ) {
				return self::refuse( $built->get_error_message() );
			}
			$markup[ $key ] = $built;
			$drawn[]        = $change['section'];

			$node                 = [
				'start' => 0,
				'end'   => \strlen( $built ),
			];
			$done[ $at ]['after'] = self::words( $built, $node, 0 );
			$addresses            = self::addresses( $built );
			if ( null === $swapped ) {
				$done[ $at ]['type'] = (string) $change['section']['type'];
				array_push( $added, ...$addresses );
				continue;
			}
			$old = self::addresses( substr( $original, $swapped['node']['start'], $swapped['node']['end'] - $swapped['node']['start'] ) );
			array_push( $added, ...array_diff( $addresses, $old ) );
			array_push( $lost, ...array_diff( $old, $addresses ) );
			$done[ $at ]['gone'] = SectionChange::gone( $done[ $at ]['before'], $done[ $at ]['after'], $addresses );
		}

		// Sections that stay are what is already in the content.
		foreach ( $tree as $index => $node ) {
			$markup[ $index ] = substr( $content, $node['start'], $node['end'] - $node['start'] );
		}

		return [
			'drawn'   => $drawn,
			'markup'  => $markup,
			'done'    => $done,
			'added'   => $added,
			'removed' => $lost,
		];
	}

	/**
	 * The words of a whole section, to show which one is meant. Each heading, paragraph,
	 * list item, table row and button is on its own line, the heading first.
	 *
	 * @since 2.7.0
	 * @since NEXT_VERSION Public, so that WordSwap counts words the same way.
	 * @param string $content Page content.
	 * @param array  $node    Block.
	 * @param int    $limit   Most characters, or 0 for all of them.
	 * @return string
	 */
	public static function words( string $content, array $node, int $limit = self::WORDS_MAX_LENGTH ): string {
		$html = substr( $content, $node['start'], $node['end'] - $node['start'] );
		// Only the breaks added here are kept, not those of the saved markup.
		$html = (string) preg_replace( '/\s+/', ' ', $html );
		$html = (string) preg_replace( '#</(?:h[1-6]|p|li|tr|figcaption|summary|cite|div)>|<br\b[^>]*>#i', "$0\n", $html );
		// So that table cells and links do not run into each other.
		$html = (string) preg_replace( '#</(?:td|th|a)>#i', '$0 ', $html );
		$text = html_entity_decode( \wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = trim( (string) preg_replace( [ '/[^\S\n]+/', '/ ?\n[ \n]*/' ], [ ' ', "\n" ], $text ) );

		return 0 === $limit ? $text : mb_substr( $text, 0, $limit );
	}

	/**
	 * The refusal for a change that does not fit.
	 *
	 * @since 2.7.0
	 * @param string $message Message.
	 * @return \WP_Error
	 */
	private static function refuse( string $message ): \WP_Error {
		return new \WP_Error( 'plume_page_bad_change', $message );
	}

	/**
	 * The refusal for a list that changes nothing.
	 *
	 * @since 2.7.0
	 * @return \WP_Error
	 */
	private static function nothing(): \WP_Error {
		return new \WP_Error( 'plume_page_no_change', \__( 'Nothing on the page would change.', 'plume' ) );
	}
}
