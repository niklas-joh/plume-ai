<?php
/**
 * Draws the sections of a made page in another design, keeping what was typed into them.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

use Plume\PageEdit\BlockTree;
use Plume\PageEdit\PageEditor;
use Plume\PageEdit\SectionChange;
use Plume\PageKit\Blocks;
use Plume\PageKit\DesignSettings;
use Plume\PageKit\SectionKit;
use Plume\PageKit\SectionList;
use Plume\PageKit\ThemeColours;
use Plume\Tools\ToolRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Each section Plume made is matched against what it was drawn from: the kept section is drawn
 * again with a marker in every place for words or a link, and those places are read from the
 * section as it is now. The same words are then put into the new design.
 *
 * The match is strict. A section that differs anywhere else, such as one with a card added or a
 * colour picked by hand, is left as it is, so nothing of the person's is lost. Nothing is saved
 * here and no AI is called.
 *
 * Matching draws with the kit as it is today, so a change to the markup the kit writes stops
 * pages made before it from matching.
 *
 * @since NEXT_VERSION
 */
final class PageRedesign {

	/**
	 * Most sections of one page that are matched. Kit pages have about a dozen, and matching
	 * one takes many drawings, so any further ones are left as they are.
	 */
	private const MAX_MATCHED = 60;

	/**
	 * A marker, as a regular expression with the marker captured. A link's marker is a whole address.
	 */
	private const MARKER = '~(?:https://)?(zq\d+qx*)(?:\.example/)?~';

	/**
	 * Markup that cannot stand where a line of words does.
	 */
	private const NOT_INLINE = '~<!--|</?(?:address|article|aside|blockquote|details|dialog|div|dl|dt|dd|embed|fieldset|figure|figcaption|footer|form|h[1-6]|header|hr|iframe|li|main|nav|object|ol|p|pre|script|section|style|summary|table|tbody|td|tfoot|th|thead|tr|ul|video|audio)\b~i';

	/**
	 * Whether the current user may change this page's design, and the page when so.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Page.
	 * @return \WP_Post|\WP_Error
	 */
	public static function access( int $post_id ): \WP_Post|\WP_Error {
		if ( ! PageLooks::enabled() ) {
			return new \WP_Error( 'plume_page_looks_off', \__( 'Choosing a design is switched off on this site.', 'plume' ), [ 'status' => 403 ] );
		}
		$allowed = DesignRestController::may_choose();
		if ( true !== $allowed ) {
			return $allowed;
		}

		return ( new PageEditor( new ToolRegistry() ) )->access( $post_id );
	}

	/**
	 * What the editor needs to offer another design for the page that is open.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Page open in the editor, or 0.
	 * @return array{postId: int, kept: bool, design?: string, name?: string, swatch?: string}|null
	 *         Null where nothing about designs is shown. `kept` is false for a page Plume made
	 *         without keeping what it was built from.
	 */
	public static function editor_data( int $post_id ): ?array {
		if ( $post_id <= 0 ) {
			return null;
		}
		$record = PageSource::of( $post_id );
		$made   = \get_post_meta( $post_id, PageMaker::META, true );
		// A page in its own design takes no other one here.
		if ( \is_array( $made ) && PageDesigner::LOOK === ( $made['look'] ?? '' ) ) {
			return null;
		}
		if ( null === $record && ( ! \is_array( $made ) || ! isset( $made['built'] ) ) ) {
			return null;
		}
		$post = self::access( $post_id );
		if ( \is_wp_error( $post ) ) {
			return null;
		}
		if ( null === $record ) {
			return [
				'postId' => $post_id,
				'kept'   => false,
			];
		}
		$drawn  = PageSource::designs( $record );
		$design = self::design_of( (string) $post->post_content, $record ) ?? end( $drawn )['design'];

		return [
			'postId' => $post_id,
			'kept'   => true,
		] + self::label( $design );
	}

	/**
	 * A design as the button names it.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, string> $design Its settings.
	 * @return array{design: string, name: string, swatch: string} `design` is '' for settings no
	 *         design has any more, such as those of a saved design changed since.
	 */
	public static function label( array $design ): array {
		$design = DesignSettings::clean( $design );
		// A light page is still the design it was drawn in.
		unset( $design['background'] );
		foreach ( PageLooks::ids() as $id ) {
			if ( PageLooks::settings( $id ) === $design ) {
				return [ 'design' => $id ] + PageLooks::label( $id );
			}
		}

		return [
			'design' => '',
			'name'   => PageLooks::name( $design['style'] ),
			'swatch' => PageLooks::swatch( $design['colour'] ),
		];
	}

	/**
	 * A page's sections in another design.
	 *
	 * @since NEXT_VERSION
	 * @param string[]              $sections Each top-level block of the page, as the editor writes it.
	 * @param array<string, mixed>  $record   From PageSource::of().
	 * @param array<string, string> $design   The new design's settings.
	 * @return array{sections: array<int, array{from: int, markup: string|null}>, changed: int, left: int[], plume: int}
	 *         `markup` is null for a section that stays. `left` lists the sections Plume made
	 *         that could not be drawn again, and `plume` counts all it made.
	 */
	public static function apply( array $sections, array $record, array $design ): array {
		$design   = DesignSettings::clean( $design );
		$surfaces = ThemeColours::surfaces( $design['colour'], DesignSettings::light( $design ) );
		$drawn    = PageSource::designs( $record );
		$matches  = [];
		$tones    = [];
		$left     = [];
		$plume    = 0;
		$drawings = [];

		foreach ( $sections as $index => $markup ) {
			$block = self::single_block( $markup );
			$type  = null === $block ? null : self::type_of( $block );
			if ( null !== $type ) {
				++$plume;
				$match = $plume > self::MAX_MATCHED ? null : self::match( $block, $type, (array) $record['sections'], $drawn, $drawings );
				if ( null === $match ) {
					$left[] = $index;
				} else {
					$matches[ $index ] = $match;
					$tones[ $index ]   = $match['tone'];
					continue;
				}
			}
			$node            = BlockTree::parse( $markup )[0] ?? null;
			$tones[ $index ] = null === $node ? null : SectionChange::tone( $node, $surfaces );
		}

		$kit     = SectionKit::for_look( $design['style'], $design );
		$out     = [];
		$changed = 0;
		foreach ( array_keys( $sections ) as $index ) {
			$new   = null;
			$match = $matches[ $index ] ?? null;
			if ( null !== $match ) {
				$new = self::redraw( $match, $kit, $tones[ $index - 1 ] ?? null, $tones[ $index + 1 ] ?? null );
				if ( null === $new ) {
					$left[] = $index;
				} elseif ( self::same( $new, $match['markup'] ) ) {
					$new = null;
				} else {
					++$changed;
				}
			}
			$out[] = [
				'from'   => $index,
				'markup' => $new,
			];
		}
		sort( $left );

		return [
			'sections' => $out,
			'changed'  => $changed,
			'left'     => $left,
			'plume'    => $plume,
		];
	}

	/**
	 * The design a page is drawn in now, going by what its sections match.
	 *
	 * @since NEXT_VERSION
	 * @param string               $content Page content.
	 * @param array<string, mixed> $record  From PageSource::of().
	 * @return array<string, string>|null Null when no section matches any design it was drawn in.
	 */
	public static function design_of( string $content, array $record ): ?array {
		$drawn = PageSource::designs( $record );
		// Drawn in one design only, so there is nothing to tell apart.
		if ( 1 === \count( $drawn ) ) {
			return $drawn[0]['design'];
		}
		$counts   = [];
		$drawings = [];
		$plume    = 0;
		foreach ( \parse_blocks( $content ) as $block ) {
			$type = self::type_of( $block );
			if ( null === $type || ++$plume > self::MAX_MATCHED ) {
				continue;
			}
			// A section can look the same in two designs, so it counts for each one it fits.
			foreach ( $drawn as $number => $entry ) {
				if ( null !== self::match( $block, $type, (array) $record['sections'], [ $number => $entry ], $drawings ) ) {
					$counts[ $number ] = ( $counts[ $number ] ?? 0 ) + 1;
				}
			}
		}
		if ( [] === $counts ) {
			return null;
		}
		// Where two fit equally well, the newest: arsort() keeps the order among equals.
		krsort( $counts );
		arsort( $counts );

		return $drawn[ array_key_first( $counts ) ]['design'];
	}

	/**
	 * The one block some markup holds.
	 *
	 * @param string $markup Markup.
	 * @return array<string, mixed>|null Null when it holds none or several.
	 */
	private static function single_block( string $markup ): ?array {
		$blocks = array_values(
			array_filter(
				\parse_blocks( $markup ),
				static fn( array $block ): bool => null !== $block['blockName'] || '' !== trim( $block['innerHTML'] )
			)
		);

		return 1 === \count( $blocks ) ? $blocks[0] : null;
	}

	/**
	 * The type of a section Plume made, from the pattern name it carries.
	 *
	 * @param array<string, mixed> $block Parsed block.
	 * @return string|null Null for any other block.
	 */
	private static function type_of( array $block ): ?string {
		$name = $block['attrs']['metadata']['patternName'] ?? null;

		return \is_string( $name ) && str_starts_with( $name, 'plume/' ) ? str_replace( '-', '_', substr( $name, 6 ) ) : null;
	}

	/**
	 * Find what a section was drawn from, and read what stands in each of its places now.
	 *
	 * @param array<string, mixed>             $block Parsed section.
	 * @param string                           $type  Its type.
	 * @param array<int, mixed>                $kept  Kept sections.
	 * @param array<int, array<string, mixed>> $drawn    Designs the page has been drawn in.
	 * @param array<string, array|false>       $drawings Drawings made so far, so that sections
	 *                                                   alike do not each draw them again.
	 * @return array<string, mixed>|null
	 */
	private static function match( array $block, string $type, array $kept, array $drawn, array &$drawings ): ?array {
		$pictures = self::pictures( $block );
		$markup   = \serialize_block( $block );
		$parts    = self::parts( [ $block ] );

		// A design may draw several of the kept sections alike, and what it leaves out, such as their
		// tone, is needed for the next one. So the section with these headings goes first, then the
		// newest design, as the page is most likely in it.
		$kept  = array_filter( array_reverse( $kept ), 'is_array' );
		$words = html_entity_decode( \wp_strip_all_tags( $markup ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		usort( $kept, static fn( array $one, array $other ): int => self::headings_in( $other, $words ) <=> self::headings_in( $one, $words ) );

		foreach ( $kept as $section ) {
			if ( ( $section['type'] ?? '' ) !== $type ) {
				continue;
			}
			$section = self::with_pictures( $section, array_column( $pictures, 'id' ) );
			if ( null === $section ) {
				continue;
			}
			$marked = self::marked( $section );
			// Kept sections hold the tone asked for, which is not always the one drawn.
			$tone   = 'picture_behind' === ( $section['layout'] ?? '' ) ? null : SectionList::drawn_tone( $type, $section['tone'] ?? null );
			$around = array_unique( [ $tone, null ] );
			foreach ( array_reverse( $drawn, true ) as $number => $entry ) {
				$kit = SectionKit::for_look( $entry['design']['style'], $entry['design'] );
				if ( isset( $entry['surfaces'] ) ) {
					$kit = $kit->with_surfaces( $entry['surfaces'] );
				}
				foreach ( [ 2, 1 ] as $level ) {
					// Space above and below depends on the neighbours the section had when it was last drawn.
					foreach ( $around as $before ) {
						foreach ( $around as $after ) {
							$key = (string) \wp_json_encode( [ $marked, $number, $level, $before, $after ] );
							if ( ! isset( $drawings[ $key ] ) ) {
								$template         = $kit->section(
									$marked,
									[
										'level'  => $level,
										'before' => $before,
										'after'  => $after,
									]
								);
								$drawings[ $key ] = \is_wp_error( $template ) ? false : self::parts( \parse_blocks( $template ) );
							}
							if ( false === $drawings[ $key ] ) {
								continue 3;
							}
							$values = self::read( $parts, $drawings[ $key ] );
							if ( null !== $values ) {
								return [
									'markup'   => $markup,
									'name'     => $block['attrs']['metadata']['name'] ?? null,
									'marked'   => $marked,
									'values'   => $values,
									'pictures' => $pictures,
									'level'    => $level,
									'tone'     => $tone,
								];
							}
						}
					}
				}
			}
		}

		return null;
	}

	/**
	 * How many headings of a kept section stand in some words.
	 *
	 * @param array<string, mixed> $section Kept section.
	 * @param string               $words   Words on the page.
	 * @return int
	 */
	private static function headings_in( array $section, string $words ): int {
		$headings = array_merge( [ $section['title'] ?? '' ], array_column( (array) ( $section['items'] ?? [] ), 'title' ) );

		return \count( array_filter( $headings, static fn( mixed $heading ): bool => \is_string( $heading ) && '' !== $heading && str_contains( $words, $heading ) ) );
	}

	/**
	 * A matched section in the new design.
	 *
	 * @param array<string, mixed> $from   From match().
	 * @param SectionKit           $kit    The new design's kit.
	 * @param string|null          $before Tone of the section above.
	 * @param string|null          $after  Tone of the section below.
	 * @return string|null Null when the new design has no place for something the section holds.
	 */
	private static function redraw( array $from, SectionKit $kit, ?string $before, ?string $after ): ?string {
		$template = $kit->section(
			$from['marked'],
			[
				'level'  => $from['level'],
				'before' => $before,
				'after'  => $after,
			]
		);
		if ( \is_wp_error( $template ) ) {
			return null;
		}
		$markup = self::fill( $template, $from['values'] );
		if ( null === $markup ) {
			return null;
		}
		$blocks = \parse_blocks( $markup );
		// The section's name in the editor is the page's, as translated or renamed there.
		$renamed = ( $blocks[0]['attrs']['metadata']['name'] ?? null ) !== $from['name'];
		if ( [] === $from['pictures'] && ! $renamed ) {
			return $markup;
		}
		if ( null === $from['name'] ) {
			unset( $blocks[0]['attrs']['metadata']['name'] );
		} else {
			$blocks[0]['attrs']['metadata']['name'] = $from['name'];
		}
		$queue = [];
		foreach ( $from['pictures'] as $picture ) {
			$queue[ $picture['id'] ][] = $picture;
		}
		$blocks = self::restore_pictures( $blocks, $queue );

		return [] === array_filter( $queue ) ? \serialize_blocks( $blocks ) : null;
	}

	/**
	 * A kept section with the pictures the section holds now.
	 *
	 * @param array<string, mixed> $section Kept section.
	 * @param int[]                $ids     Pictures on the page, in order.
	 * @return array<string, mixed>|null Null when it has another number of pictures.
	 */
	private static function with_pictures( array $section, array $ids ): ?array {
		$used = 0;
		if ( ! empty( $section['picture']['id'] ) ) {
			$section['picture']['id'] = $ids[ $used++ ] ?? 0;
		}
		foreach ( (array) ( $section['items'] ?? [] ) as $key => $item ) {
			if ( ! empty( $item['picture']['id'] ) ) {
				$section['items'][ $key ]['picture']['id'] = $ids[ $used++ ] ?? 0;
			}
		}

		return \count( $ids ) === $used ? $section : null;
	}

	/**
	 * A kept section with a marker in every place for words or a link. A marker is as long as the
	 * longest word it stands for, so that the section is laid out the same way.
	 *
	 * @param array<string, mixed> $section Kept section.
	 * @return array<string, mixed>
	 */
	private static function marked( array $section ): array {
		$count  = 0;
		$marker = static function ( string $words ) use ( &$count ): string {
			$plain   = (string) preg_replace( [ '/\]\([^)]*\)/', '/[*\[`]/' ], '', \wp_strip_all_tags( $words ) );
			$longest = max( array_map( 'mb_strlen', (array) preg_split( '/[\s-]+/u', $plain ) ) );
			$name    = 'zq' . ( $count++ ) . 'q';

			return $name . str_repeat( 'x', max( 0, $longest - \strlen( $name ) ) );
		};
		$fields = static function ( array $holder, bool $split ) use ( $marker ): array {
			foreach ( [ 'title', 'detail', 'text' ] as $key ) {
				if ( ! empty( $holder[ $key ] ) && \is_string( $holder[ $key ] ) ) {
					// Only a text section keeps its paragraphs apart.
					$pieces         = $split && 'text' === $key ? preg_split( '/\n\s*\n/', trim( $holder[ $key ] ) ) : [ $holder[ $key ] ];
					$holder[ $key ] = implode( "\n\n", array_map( $marker, (array) $pieces ) );
				}
			}
			foreach ( (array) ( $holder['points'] ?? [] ) as $key => $point ) {
				$holder['points'][ $key ] = $marker( (string) $point );
			}
			foreach ( (array) ( $holder['buttons'] ?? [] ) as $key => $button ) {
				$holder['buttons'][ $key ] = [
					'label' => $marker( (string) ( $button['label'] ?? '' ) ),
					'link'  => 'https://' . $marker( '' ) . '.example/',
				];
			}

			return $holder;
		};

		// The one kind of section whose words hold several paragraphs.
		$paragraphs = 'text' === ( $section['type'] ?? '' );
		$section    = $fields( $section, $paragraphs );
		foreach ( (array) ( $section['items'] ?? [] ) as $key => $item ) {
			$item = (array) $item;
			// A quote's name and detail are drawn as one line, so a comma does not tell them apart.
			if ( 'quotes' === ( $section['type'] ?? '' ) && ! empty( $item['title'] ) && ! empty( $item['detail'] ) ) {
				$item['title'] = "{$item['title']}, {$item['detail']}";
				unset( $item['detail'] );
			}
			$section['items'][ $key ] = $fields( $item, false );
		}

		return $section;
	}

	/**
	 * Blocks as a flat list, without what the editor writes its own way: the order of settings
	 * and attributes, the slash of an empty tag, and a section's editor name, which is translated
	 * or changed by the person and is carried over. Words typed behind a quote's name count as part
	 * of it. Which file and size a picture uses is kept apart, see pictures().
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @param string                           $path   Where they sit.
	 * @return array<string, array{0: string|null, 1: array, 2: string}>
	 */
	private static function parts( array $blocks, string $path = '' ): array {
		$out = [];
		$at  = 0;
		foreach ( $blocks as $block ) {
			if ( null === $block['blockName'] && '' === trim( $block['innerHTML'] ) ) {
				continue;
			}
			$name  = $block['blockName'];
			$attrs = $block['attrs'];
			// Only a section itself is named by the kit, so a name given to a block inside counts.
			if ( '' === $path ) {
				unset( $attrs['metadata']['name'] );
			}
			$html = implode( "\0", array_map( 'strval', $block['innerContent'] ) );
			if ( 'core/table' === $name ) {
				// Whether the columns are of equal width follows from the length of the words.
				unset( $attrs['hasFixedLayout'] );
				$html = str_replace( ' class="has-fixed-layout"', '', $html );
			}
			if ( 'core/quote' === $name ) {
				// What is typed after the name lands behind the coloured text, where the words belong.
				$html = (string) preg_replace( '~</mark>([^<]+)</cite>~', '$1</mark></cite>', $html );
			}
			if ( 'core/image' === $name || 'core/cover' === $name ) {
				unset( $attrs['url'], $attrs['alt'], $attrs['sizeSlug'] );
				if ( 'none' === ( $attrs['linkDestination'] ?? '' ) ) {
					unset( $attrs['linkDestination'] );
				}
				$html = (string) preg_replace( [ '/(<img\b[^>]*?)\ssrc="[^"]*"/', '/(<img\b[^>]*?)\salt="[^"]*"/', '/\ssize-[a-z0-9_-]+(?=[\s"])/' ], [ '$1', '$1', '' ], $html );
			}
			self::sort_keys( $attrs );
			$key         = "{$path}/{$at}";
			$out[ $key ] = [ $name, $attrs, self::tidy_tags( $html ) ];
			$out        += self::parts( $block['innerBlocks'], $key );
			++$at;
		}

		return $out;
	}

	/**
	 * Sort an array's keys, at every depth.
	 *
	 * @param array<mixed> $value Array.
	 * @return void
	 */
	private static function sort_keys( array &$value ): void {
		ksort( $value );
		foreach ( $value as &$inner ) {
			if ( \is_array( $inner ) ) {
				self::sort_keys( $inner );
			}
		}
	}

	/**
	 * Markup with each tag's attributes and class names in one order and no slash before the closing
	 * bracket. The editor writes its own order when a page is saved.
	 *
	 * @param string $html Markup.
	 * @return string
	 */
	private static function tidy_tags( string $html ): string {
		return (string) preg_replace_callback(
			'/<([a-z0-9]+)((?:\s+[a-zA-Z0-9_:-]+(?:="[^"]*")?)*)\s*\/?>/',
			static function ( array $tag ): string {
				preg_match_all( '/[a-zA-Z0-9_:-]+(?:="[^"]*")?/', $tag[2], $attributes );
				foreach ( $attributes[0] as &$attribute ) {
					if ( str_starts_with( $attribute, 'class="' ) ) {
						$names = explode( ' ', substr( $attribute, 7, -1 ) );
						sort( $names );
						$attribute = 'class="' . implode( ' ', $names ) . '"';
					}
				}
				unset( $attribute );
				sort( $attributes[0] );

				return '<' . $tag[1] . ( $attributes[0] ? ' ' . implode( ' ', $attributes[0] ) : '' ) . '>';
			},
			$html
		);
	}

	/**
	 * Whether two sections differ only in how they are written.
	 *
	 * @param string $first  Markup.
	 * @param string $second Markup.
	 * @return bool
	 */
	private static function same( string $first, string $second ): bool {
		return self::parts( \parse_blocks( $first ) ) === self::parts( \parse_blocks( $second ) );
	}

	/**
	 * What stands in each marked place of a section.
	 *
	 * @param array<string, array{0: string|null, 1: array, 2: string}> $page     From parts() of the section.
	 * @param array<string, array{0: string|null, 1: array, 2: string}> $template From parts() of the marked drawing.
	 * @return array<string, string>|null Marker to what is there, or null when the two differ anywhere else.
	 */
	private static function read( array $page, array $template ): ?array {
		if ( array_keys( $page ) !== array_keys( $template ) ) {
			return null;
		}
		$values = [];
		foreach ( $template as $key => [ $name, $attrs, $html ] ) {
			[ $found_name, $found_attrs, $found ] = $page[ $key ];
			if ( $name !== $found_name || $attrs !== $found_attrs ) {
				return null;
			}
			$pieces = (array) preg_split( self::MARKER, $html, -1, PREG_SPLIT_DELIM_CAPTURE );
			if ( 1 === \count( $pieces ) ) {
				if ( $html !== $found ) {
					return null;
				}
				continue;
			}
			$markers = [];
			$pattern = '';
			$before  = '';
			foreach ( $pieces as $index => $piece ) {
				if ( $index % 2 ) {
					$markers[] = [ $piece, self::in_tag( $before ) ];
					$pattern  .= '(.*?)';
				} else {
					$pattern .= preg_quote( $piece, '~' );
					$before  .= $piece;
				}
			}
			// Where the reluctant and the greedy reading differ, the words could belong to either place.
			if ( 1 !== preg_match( "~^{$pattern}\\z~su", $found, $short )
				|| 1 !== preg_match( '~^' . str_replace( '(.*?)', '(.*)', $pattern ) . '\z~su', $found, $long )
				|| $short !== $long
			) {
				return null;
			}
			foreach ( $markers as $index => [ $marker, $in_tag ] ) {
				$value = $short[ $index + 1 ];
				if ( ! self::fits( $value, $in_tag ) || ( isset( $values[ $marker ] ) && $values[ $marker ] !== $value ) ) {
					return null;
				}
				$values[ $marker ] = $value;
			}
		}

		return $values;
	}

	/**
	 * Whether the end of some markup is inside a tag.
	 *
	 * @param string $before Markup so far.
	 * @return bool
	 */
	private static function in_tag( string $before ): bool {
		return (int) strrpos( $before, '<' ) > (int) strrpos( $before, '>' );
	}

	/**
	 * Whether what was read can stand in a place of its kind.
	 *
	 * @param string $value  What was read.
	 * @param bool   $in_tag Whether the place is an attribute's value.
	 * @return bool
	 */
	private static function fits( string $value, bool $in_tag ): bool {
		return $in_tag ? false === strpbrk( $value, '"<>' ) : 1 !== preg_match( self::NOT_INLINE, $value );
	}

	/**
	 * A marked drawing with each marker replaced by what was read.
	 *
	 * @param string                $template Marked drawing.
	 * @param array<string, string> $values   Marker to words.
	 * @return string|null Null when it marks other places than were read, so words would be lost or made up.
	 */
	private static function fill( string $template, array $values ): ?string {
		if ( ! preg_match_all( self::MARKER, $template, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return [] === $values ? $template : null;
		}
		$out  = '';
		$end  = 0;
		$used = [];
		foreach ( $found as [ [ $match, $at ], [ $marker ] ] ) {
			$before = substr( $template, 0, $at );
			// Never inside a block's settings, and only where the value can stand.
			if ( ! isset( $values[ $marker ] )
				|| (int) strrpos( $before, '<!--' ) > (int) strrpos( $before, '-->' )
				|| ! self::fits( $values[ $marker ], self::in_tag( $before ) )
			) {
				return null;
			}
			$out            .= substr( $template, $end, $at - $end ) . $values[ $marker ];
			$end             = $at + \strlen( $match );
			$used[ $marker ] = true;
		}

		return [] === array_diff_key( $values, $used ) ? $out . substr( $template, $end ) : null;
	}

	/**
	 * The pictures a section holds, in order, with the file, size and description each uses.
	 *
	 * @param array<string, mixed> $block Parsed block.
	 * @return array<int, array<string, mixed>>
	 */
	private static function pictures( array $block ): array {
		$found = [];
		if ( 'core/image' === $block['blockName'] || 'core/cover' === $block['blockName'] ) {
			$html  = implode( '', array_map( 'strval', $block['innerContent'] ) );
			$attrs = $block['attrs'];
			preg_match( '/<img\b[^>]*>/', $html, $img );
			preg_match( '/\ssrc="([^"]*)"/', $img[0] ?? '', $src );
			preg_match( '/\salt="([^"]*)"/', $img[0] ?? '', $alt );
			preg_match( '/\ssize-[a-z0-9_-]+(?=[\s"])/', $html, $size );
			$found[] = [
				'block'    => $block['blockName'],
				'id'       => (int) ( $attrs['id'] ?? 0 ),
				'src'      => $src[1] ?? '',
				'alt'      => $alt[1] ?? '',
				'size'     => $size[0] ?? '',
				'settings' => array_intersect_key( $attrs, array_flip( [ 'url', 'alt', 'sizeSlug', 'linkDestination' ] ) ),
			];
		}
		foreach ( $block['innerBlocks'] as $inner ) {
			$found = array_merge( $found, self::pictures( $inner ) );
		}

		return $found;
	}

	/**
	 * Give each picture of a new drawing the file, size and description the page had.
	 *
	 * @param array<int, array<string, mixed>>             $blocks Parsed blocks.
	 * @param array<int, array<int, array<string, mixed>>> $queue  Pictures by ID, each taken once.
	 * @return array<int, array<string, mixed>>
	 */
	private static function restore_pictures( array $blocks, array &$queue ): array {
		foreach ( $blocks as &$block ) {
			$name    = $block['blockName'];
			$id      = (int) ( $block['attrs']['id'] ?? 0 );
			$picture = ( 'core/image' === $name || 'core/cover' === $name ) && ! empty( $queue[ $id ] )
				? array_shift( $queue[ $id ] )
				: null;
			if ( null !== $picture ) {
				$picture = $picture['block'] === $name ? $picture : self::as_block( $picture, self::pictures( $block )[0] );
				$others  = array_diff_key( $block['attrs'], array_flip( [ 'url', 'alt', 'sizeSlug', 'linkDestination' ] ) );
				// In the order they were drawn in, so that a design changed and changed back is the same page.
				$block['attrs'] = array_intersect_key( array_replace( $block['attrs'], $picture['settings'] ), $others + $picture['settings'] );
				foreach ( $block['innerContent'] as &$chunk ) {
					if ( null !== $chunk ) {
						$chunk = self::picture_markup( $chunk, $name, $picture );
					}
				}
				unset( $chunk );
			}
			$block['innerBlocks'] = self::restore_pictures( $block['innerBlocks'], $queue );
		}

		return $blocks;
	}

	/**
	 * A picture that is another kind of block in the new design: the same file and description,
	 * and the size the kit draws there.
	 *
	 * @param array<string, mixed> $picture From pictures().
	 * @param array<string, mixed> $drawn   The new block's own, from pictures().
	 * @return array<string, mixed>
	 */
	private static function as_block( array $picture, array $drawn ): array {
		$decode = static fn( string $html ): string => html_entity_decode( $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$alt    = Blocks::tile_alt( $decode( $picture['alt'] ) );
		if ( 'core/image' === $drawn['block'] ) {
			return [
				// The description as it was written, unless it was changed on the page.
				'alt'      => Blocks::tile_alt( $decode( $drawn['alt'] ) ) === $alt ? $drawn['alt'] : $picture['alt'],
				'size'     => ' size-large',
				'settings' => [ 'sizeSlug' => 'large' ],
			] + $picture;
		}
		// A picture behind words has its address and description in its settings too.
		return [
			'alt'      => \esc_attr( $alt ),
			'size'     => '',
			'settings' => [
				'url' => $decode( $picture['src'] ),
				'alt' => $alt,
			],
		] + $picture;
	}

	/**
	 * One piece of a picture block's markup with the page's file, size and description.
	 *
	 * @param string               $html    Markup.
	 * @param string               $name    Block name.
	 * @param array<string, mixed> $picture From pictures().
	 * @return string
	 */
	private static function picture_markup( string $html, string $name, array $picture ): string {
		$html = (string) preg_replace( '/\ssize-[a-z0-9_-]+(?=[\s"])/', '', $html );
		if ( '' !== $picture['size'] ) {
			// The size's class sits on the figure of a picture and on the image of a full width one.
			$after = 'core/image' === $name ? '/class="wp-block-image/' : '/class="wp-block-cover__image-background wp-image-\d+/';
			$html  = (string) preg_replace_callback( $after, static fn( array $found ): string => $found[0] . $picture['size'], $html, 1 );
		}

		return (string) preg_replace_callback(
			'/<img\b[^>]*>/',
			static fn( array $img ): string => (string) preg_replace_callback(
				'/\s(src|alt)="[^"]*"/',
				static fn( array $attribute ): string => " {$attribute[1]}=\"{$picture[ $attribute[1] ]}\"",
				$img[0]
			),
			$html
		);
	}
}
