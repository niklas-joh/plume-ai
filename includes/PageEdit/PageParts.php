<?php
/**
 * A page as numbered parts, and what may be done to each.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Numbers every block of a page in the order it appears.
 *
 * A part has editable fields (`text`, `link`, `picture`, `table`) only for the blocks listed here.
 * A top-level part is also a section, which can be moved or removed.
 *
 * @since 2.7.0
 */
final class PageParts {

	/**
	 * Blocks whose words may be changed.
	 *
	 * @since 2.7.0
	 */
	private const TEXT_BLOCKS = [ 'core/paragraph', 'core/heading', 'core/list-item' ];

	/**
	 * Blocks whose picture may be changed.
	 *
	 * @since 2.7.0
	 */
	private const PICTURE_BLOCKS = [ 'core/image', 'core/cover', 'core/media-text' ];

	/**
	 * Maximum characters of a preview.
	 *
	 * @since 2.7.0
	 */
	private const PREVIEW_MAX_LENGTH = 120;

	/**
	 * Core blocks that are understood but have nothing to change themselves.
	 *
	 * Any block in none of the three lists is locked: it may be built from settings or by
	 * code this class knows nothing about. Blocks inside it are judged on their own.
	 *
	 * @since 2.7.0
	 */
	private const OTHER_BLOCKS = [
		'core/group',
		'core/columns',
		'core/column',
		'core/buttons',
		'core/list',
		'core/quote',
		'core/gallery',
		'core/separator',
		'core/spacer',
		'core/video',
		'core/audio',
		'core/table',
		'core/code',
		'core/preformatted',
		'core/verse',
		'core/pullquote',
		'core/details',
		'core/file',
		'core/embed',
		'core/social-links',
	];

	/**
	 * The parts of a page, keyed by number from 1.
	 *
	 * @since 2.7.0
	 * @param string $content Page content.
	 * @param array  $tree    BlockTree::parse() of it.
	 * @param bool   $locked  Whether the post type locks its whole template.
	 * @return array<int, array<string, mixed>>
	 */
	public static function of( string $content, array $tree, bool $locked = false ): array {
		$parts = [];
		foreach ( $tree as $section => $node ) {
			self::add( $content, $node, 0, $section, $locked, $parts );
		}
		return $parts;
	}

	/**
	 * A part without the positions, ready to show.
	 *
	 * @since 2.7.0
	 * @param array $part One entry of of().
	 * @return array<string, mixed>
	 */
	public static function describe( array $part ): array {
		$shown = [
			'part'    => $part['part'],
			'type'    => $part['type'],
			'depth'   => $part['depth'],
			'section' => null !== $part['section'],
		];
		foreach ( [ 'text', 'link', 'picture', 'table', 'preview' ] as $field ) {
			if ( isset( $part[ $field ] ) ) {
				$shown[ $field ] = $part[ $field ];
			}
		}
		foreach ( [ 'locked', 'text_locked', 'picture_locked', 'table_locked' ] as $key ) {
			if ( isset( $part[ $key ] ) ) {
				$shown[ $key ] = self::reason( $part[ $key ] );
			}
		}
		return $shown;
	}

	/**
	 * One fingerprint per part, in page order, of what the part is and holds but not where it
	 * sits. The same words give the same fingerprint however the block was written out.
	 *
	 * @since NEXT_VERSION
	 * @param string $content Page content.
	 * @return string[] Empty when the content cannot be read into parts.
	 */
	public static function fingerprints( string $content ): array {
		$tree = BlockTree::parse( $content );
		if ( null === $tree ) {
			return [];
		}

		return array_values(
			array_map(
				static function ( array $part ): string {
					$shown = self::describe( $part );
					// The number is a position, and a lock's reason is in the reader's language.
					unset( $shown['part'], $shown['locked'], $shown['text_locked'], $shown['picture_locked'], $shown['table_locked'] );

					return md5( (string) \wp_json_encode( $shown + [ 'rest' => $part['rest'] ?? '' ] ) );
				},
				self::of( $content, $tree )
			)
		);
	}

	/**
	 * Why a part is locked, for the person.
	 *
	 * @since 2.7.0
	 * @param string $code Lock code.
	 * @return string
	 */
	public static function reason( string $code ): string {
		return match ( $code ) {
			'classic'       => \__( 'It is classic editor text outside any block.', 'plume' ),
			'synced'        => \__( 'It is a synced pattern, which is shared with other pages.', 'plume' ),
			'lock'          => \__( 'It is locked in the block editor.', 'plume' ),
			'template_lock' => \__( 'It sits inside a locked layout.', 'plume' ),
			'bindings'      => \__( 'Its content comes from somewhere else on the site.', 'plume' ),
			'formatting'    => \__( 'Its words carry formatting that could not be kept.', 'plume' ),
			'shortcode'     => \__( 'It holds a shortcode.', 'plume' ),
			'table'         => \__( 'Its table has merged cells, more rows than can be taken or something else that could not be kept.', 'plume' ),
			'background'    => \__( 'Its picture is a video, a fixed or repeated background, or the featured image.', 'plume' ),
			default         => \__( 'It is a kind of block that cannot be changed here.', 'plume' ),
		};
	}

	/**
	 * Where the words sit in a block's own HTML.
	 *
	 * @since 2.7.0
	 * @param string $name     Block name.
	 * @param string $html     The first piece of the block's own HTML.
	 * @param bool   $is_alone Whether that is its only piece, so the closing tag is in it.
	 * @return array{0: int, 1: int}|null Position and length, or null when the markup is not as expected.
	 */
	public static function text_region( string $name, string $html, bool $is_alone ): ?array {
		$attributes = '(?:\s(?:[^>"\']|"[^"]*"|\'[^\']*\')*)?';
		$pattern    = match ( $name ) {
			'core/paragraph' => "/^(\s*<p{$attributes}>)(.*)<\/p>\s*$/s",
			'core/heading'   => "/^(\s*<h[1-6]{$attributes}>)(.*)<\/h[1-6]>\s*$/s",
			'core/list-item' => $is_alone ? "/^(\s*<li{$attributes}>)(.*)<\/li>\s*$/s" : "/^(\s*<li{$attributes}>)(.*)$/s",
			'core/button'    => "/^(\s*<div{$attributes}>\s*<(?:a|button){$attributes}>)(.*)<\/(?:a|button)>\s*<\/div>\s*$/s",
			// The question of a question and answer. What follows it is the answer's own blocks.
			'core/details'   => "/^(\s*<details{$attributes}>\s*<summary{$attributes}>)(.*?)<\/summary>/s",
			default          => null,
		};
		if ( null === $pattern || ! preg_match( $pattern, $html, $found ) ) {
			return null;
		}

		$words = rtrim( $found[2] );

		return [ strlen( $found[1] ), strlen( $words ) ];
	}

	/**
	 * Add one block and everything inside it.
	 *
	 * @since 2.7.0
	 * @param string   $content Page content.
	 * @param array    $node    Block.
	 * @param int      $depth   How deep it sits.
	 * @param int|null $section Its position among the top-level blocks, or null when it is inside one.
	 * @param bool     $locked  Whether a layout above it is locked.
	 * @param array    $parts   Parts so far.
	 * @return bool Whether this block or one inside it is locked.
	 */
	private static function add( string $content, array $node, int $depth, ?int $section, bool $locked, array &$parts ): bool {
		$number = count( $parts ) + 1;
		$name   = $node['name'];
		$part   = [
			'part'    => $number,
			'type'    => null === $name ? 'classic' : preg_replace( '#^core/#', '', $name ),
			'depth'   => $depth,
			'section' => $section,
			'node'    => $node,
		];

		$lock = self::lock( $node, $locked );
		if ( null !== $lock ) {
			$part['locked'] = $lock;
		}

		$own = implode( '', array_map( static fn( array $chunk ): string => substr( $content, $chunk[0], $chunk[1] ), $node['chunks'] ) );
		if ( null === $lock ) {
			$part += self::fields( $content, $node, $own );
		}
		if ( ! isset( $part['text'] ) && ! isset( $part['table'] ) ) {
			$preview = trim( preg_replace( '/\s+/', ' ', \wp_strip_all_tags( $own ) ) );
			if ( '' !== $preview ) {
				$part['preview'] = mb_substr( $preview, 0, self::PREVIEW_MAX_LENGTH );
				$part['rest']    = md5( $preview );
			}
		}

		$parts[ $number ] = $part;

		// What sits inside a locked layout stays as it is, and so does a shop's cart, checkout and account.
		$lock_inside = $locked || false !== ( $node['attrs']['templateLock'] ?? false ) || str_starts_with( (string) $name, 'woocommerce/' );
		// Markup that is not as expected locks a part too, so it is not removed along with its section.
		$holds_locked = isset( $part['locked'] );
		foreach ( $node['children'] as $child ) {
			$holds_locked = self::add( $content, $child, $depth + 1, null, $lock_inside, $parts ) || $holds_locked;
		}
		$parts[ $number ]['holds_locked'] = $holds_locked;

		return $holds_locked;
	}

	/**
	 * Why nothing in a block may be changed, or null when something may.
	 *
	 * @since 2.7.0
	 * @param array $node   Block.
	 * @param bool  $locked Whether a layout above it is locked.
	 * @return string|null
	 */
	private static function lock( array $node, bool $locked ): ?string {
		$name  = $node['name'];
		$attrs = $node['attrs'];

		return match ( true ) {
			null === $name => 'classic',
			'core/block' === $name => 'synced',
			! \in_array( $name, [ ...self::TEXT_BLOCKS, 'core/button', ...self::PICTURE_BLOCKS, ...self::OTHER_BLOCKS ], true ) => 'unknown',
			$locked => 'template_lock',
			! empty( array_filter( (array) ( $attrs['lock'] ?? [] ) ) ) => 'lock',
			! empty( $attrs['metadata']['bindings'] ) => 'bindings',
			default => null,
		};
	}

	/**
	 * The fields of a block that is not locked.
	 *
	 * @since 2.7.0
	 * @param string $content Page content.
	 * @param array  $node    Block.
	 * @param string $own     The block's own HTML.
	 * @return array<string, mixed>
	 */
	private static function fields( string $content, array $node, string $own ): array {
		$name = $node['name'];

		if ( \in_array( $name, self::TEXT_BLOCKS, true ) || 'core/button' === $name ) {
			return self::text_fields( $content, $node, $own );
		}
		if ( 'core/table' === $name ) {
			$rows = PageTable::rows( $own );
			return null === $rows ? [ 'table_locked' => 'table' ] : [ 'table' => $rows ];
		}
		if ( 'core/details' === $name ) {
			// An unusual question keeps only its words from changing: the section can still move.
			$fields = self::text_fields( $content, $node, $own );
			return isset( $fields['locked'] ) ? [ 'text_locked' => 'formatting' ] : $fields;
		}
		if ( ! \in_array( $name, self::PICTURE_BLOCKS, true ) ) {
			return [];
		}

		$attrs = $node['attrs'];
		$image = new \WP_HTML_Tag_Processor( $own );
		$fixed = ! empty( $attrs['useFeaturedImage'] )
			|| ( 'core/cover' === $name && ( ! empty( $attrs['hasParallax'] ) || ! empty( $attrs['isRepeated'] ) || 'video' === ( $attrs['backgroundType'] ?? '' ) ) )
			|| ( 'core/media-text' === $name && 'video' === ( $attrs['mediaType'] ?? '' ) );
		if ( $fixed ) {
			return [ 'picture_locked' => 'background' ];
		}
		if ( ! $image->next_tag( [ 'tag_name' => 'img' ] ) ) {
			return [];
		}

		$fields = [
			'picture' => [
				'id'  => (int) ( $attrs[ 'core/media-text' === $name ? 'mediaId' : 'id' ] ?? 0 ),
				'alt' => (string) $image->get_attribute( 'alt' ),
				'url' => (string) $image->get_attribute( 'src' ),
			],
		];

		// A picture that links to itself follows the picture; only a link the person chose is a field.
		if ( 'core/image' === $name && ! \in_array( $attrs['linkDestination'] ?? '', [ 'media', 'attachment' ], true ) ) {
			// The link around the picture comes before it. A link after it belongs to the caption.
			$link = new \WP_HTML_Tag_Processor( $own );
			while ( $link->next_tag() && 'IMG' !== $link->get_tag() ) {
				if ( 'A' === $link->get_tag() ) {
					$fields['link'] = (string) $link->get_attribute( 'href' );
				}
			}
		}

		return $fields;
	}

	/**
	 * The words of a paragraph, heading, list item, button or question, and a button's link.
	 *
	 * @since 2.7.0
	 * @param string $content Page content.
	 * @param array  $node    Block.
	 * @param string $own     The block's own HTML.
	 * @return array<string, mixed>
	 */
	private static function text_fields( string $content, array $node, string $own ): array {
		if ( [] === $node['chunks'] ) {
			return [ 'locked' => 'unknown' ];
		}

		$first    = substr( $content, $node['chunks'][0][0], $node['chunks'][0][1] );
		$is_alone = 1 === count( $node['chunks'] );
		$region   = self::text_region( $node['name'], $first, $is_alone );
		if ( null === $region ) {
			return [ 'locked' => 'unknown' ];
		}

		$fields = [];
		if ( 'core/button' === $node['name'] ) {
			$link = new \WP_HTML_Tag_Processor( $own );
			if ( $link->next_tag( [ 'tag_name' => 'a' ] ) ) {
				$fields['link'] = (string) $link->get_attribute( 'href' );
			}
		}

		$words = substr( $first, $region[0], $region[1] );
		$marks = InlineText::to_marks( $words );
		if ( InlineText::opens_shortcode( $words ) ) {
			$fields['text_locked'] = 'shortcode';
		} elseif ( null === $marks ) {
			$fields['text_locked'] = 'formatting';
		} else {
			$fields['text'] = $marks;
		}

		return $fields;
	}
}
