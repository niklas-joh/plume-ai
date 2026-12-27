<?php
/**
 * Says whether a draft is plain writing, which a theme can show without hiding any of it.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A theme draws whatever the markup says, so styles, classes and raw HTML can keep words off the
 * screen that saving would keep. This is a list of what is allowed: anything not on it means the
 * draft is not drawn in the theme.
 *
 * Judge the content as it would be saved, not as the model wrote it.
 *
 * Internal to Plume.
 *
 * @since NEXT_VERSION
 */
final class PlainWriting {

	private const HEADINGS = [ 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ];

	/**
	 * Tags that carry words or pictures inside any block. `small` is left out: nested, it
	 * shrinks words to nothing.
	 */
	private const INLINE = [ 'a', 'strong', 'em', 'b', 'i', 'u', 's', 'del', 'ins', 'mark', 'kbd', 'q', 'cite', 'code', 'sup', 'sub', 'br', 'img' ];

	/**
	 * Tags that may sit inside their own kind, and the only ones that may wrap an inner block. Any
	 * other, such as a heading inside a heading, can shrink words a little more at each level.
	 */
	private const NESTABLE = [ 'ul', 'ol', 'li', 'blockquote' ];

	/**
	 * Tags that hold nothing and are never closed.
	 */
	private const VOID_TAGS = [ 'br', 'img', 'hr' ];

	/**
	 * Each block: its own tags, the attributes of its comment, and the class core writes on a tag.
	 */
	private const BLOCKS = [
		'core/paragraph'    => [ 'tags' => [ 'p' ] ],
		'core/heading'      => [
			'tags'    => self::HEADINGS,
			'attrs'   => [ 'level' ],
			'classes' => [
				'h1' => [ 'wp-block-heading' ],
				'h2' => [ 'wp-block-heading' ],
				'h3' => [ 'wp-block-heading' ],
				'h4' => [ 'wp-block-heading' ],
				'h5' => [ 'wp-block-heading' ],
				'h6' => [ 'wp-block-heading' ],
			],
		],
		'core/list'         => [
			'tags'    => [ 'ul', 'ol', 'li', 'p' ],
			'attrs'   => [ 'ordered', 'start' ],
			'classes' => [
				'ul' => [ 'wp-block-list' ],
				'ol' => [ 'wp-block-list' ],
			],
			'inner'   => [ 'core/list-item' ],
		],
		'core/list-item'    => [
			'tags'  => [ 'li' ],
			'inner' => [ 'core/list' ],
		],
		'core/quote'        => [
			// A quote written in Markdown keeps what is inside it as plain tags.
			'tags'    => [ 'blockquote', 'p', 'ul', 'ol', 'li', 'pre', 'hr', ...self::HEADINGS ],
			'classes' => [ 'blockquote' => [ 'wp-block-quote' ] ],
			'inner'   => [ 'core/paragraph', 'core/heading', 'core/list', 'core/quote', 'core/code' ],
		],
		'core/table'        => [
			'tags'    => [ 'figure', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'figcaption' ],
			'attrs'   => [ 'hasFixedLayout' ],
			'classes' => [
				'figure'     => [ 'wp-block-table' ],
				'table'      => [ 'has-fixed-layout' ],
				'figcaption' => [ 'wp-element-caption' ],
			],
		],
		'core/code'         => [
			'tags'    => [ 'pre' ],
			'classes' => [ 'pre' => [ 'wp-block-code' ] ],
		],
		'core/preformatted' => [
			'tags'    => [ 'pre' ],
			'classes' => [ 'pre' => [ 'wp-block-preformatted' ] ],
		],
		'core/separator'    => [
			'tags'    => [ 'hr' ],
			'classes' => [ 'hr' => [ 'wp-block-separator', 'has-alpha-channel-opacity' ] ],
		],
		'core/image'        => [
			'tags'    => [ 'figure', 'figcaption' ],
			'attrs'   => [ 'id', 'sizeSlug', 'linkDestination' ],
			'classes' => [
				'figure'     => [ 'wp-block-image', 'size-thumbnail', 'size-medium', 'size-large', 'size-full' ],
				'figcaption' => [ 'wp-element-caption' ],
			],
		],
	];

	/**
	 * Attributes a tag may carry, apart from `class`.
	 */
	private const ATTRIBUTES = [
		'a'   => [ 'href' ],
		'img' => [ 'src', 'alt' ],
		'ol'  => [ 'start' ],
		'th'  => [ 'align' ],
		'td'  => [ 'align' ],
	];

	private const LINK_SCHEMES = [ 'http', 'https', 'mailto' ];

	/**
	 * Characters that show nothing or change the order words are read in. The joiners and
	 * direction marks that emoji and right to left writing need are not among them.
	 */
	private const UNSEEN = '/[\x{00}-\x{08}\x{0B}\x{0E}-\x{1F}\x{7F}\x{115F}\x{1160}\x{200B}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{206F}\x{2800}\x{3164}\x{FEFF}\x{FFA0}\x{FFF9}-\x{FFFB}\x{E0000}-\x{E007F}]/u';

	/**
	 * Whether every part of a saved body is on the list.
	 *
	 * @since NEXT_VERSION
	 * @param string $content Block content, as it would be saved.
	 * @return bool
	 */
	public static function accepts( string $content ): bool {
		foreach ( \parse_blocks( $content ) as $block ) {
			if ( null === $block['blockName'] ) {
				if ( '' !== trim( $block['innerHTML'] ) ) {
					return false;
				}
				continue;
			}
			if ( ! self::accepts_block( $block ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a text holds no characters that a reader cannot see.
	 *
	 * @since NEXT_VERSION
	 * @param string $text Plain text.
	 * @return bool False also for text that is not UTF-8.
	 */
	public static function is_visible_text( string $text ): bool {
		return 0 === preg_match( self::UNSEEN, $text );
	}

	/**
	 * One block, and the blocks inside it.
	 *
	 * @param array<string, mixed> $block From parse_blocks().
	 * @return bool
	 */
	private static function accepts_block( array $block ): bool {
		$rules = self::BLOCKS[ $block['blockName'] ] ?? null;
		// Attributes are null when the block comment does not hold valid JSON.
		if ( null === $rules || ! is_array( $block['attrs'] ) ) {
			return false;
		}

		foreach ( $block['attrs'] as $name => $value ) {
			$plain = is_int( $value ) || is_bool( $value ) || ( is_string( $value ) && 1 === preg_match( '/^[a-z0-9_-]*$/i', $value ) );
			if ( ! in_array( $name, $rules['attrs'] ?? [], true ) || ! $plain ) {
				return false;
			}
		}

		foreach ( $block['innerBlocks'] as $inner ) {
			if ( ! in_array( $inner['blockName'], $rules['inner'] ?? [], true ) || ! self::accepts_block( $inner ) ) {
				return false;
			}
		}

		return self::accepts_html( $block['innerContent'], $rules );
	}

	/**
	 * The HTML of one block around its inner blocks.
	 *
	 * @param array<int, string|null> $chunks The block's own HTML in order, null where a block sits.
	 * @param array<string, mixed>    $rules  The block's entry in BLOCKS.
	 * @return bool
	 */
	private static function accepts_html( array $chunks, array $rules ): bool {
		$allowed = array_merge( $rules['tags'], self::INLINE );
		// Null outside a link; inside one, whether it has shown anything yet.
		$link = null;
		// The tags still open. Each must be closed in turn, so that none runs on into the page.
		$open = [];

		foreach ( $chunks as $html ) {
			// A tag left open here would wrap the inner block, which is checked without it.
			if ( null === $html ) {
				if ( array_diff( $open, self::NESTABLE ) ) {
					return false;
				}
				continue;
			}

			$tags = new \WP_HTML_Tag_Processor( $html );
			while ( $tags->next_token() ) {
				$type = $tags->get_token_type();

				if ( '#text' === $type ) {
					$text = $tags->get_modifiable_text();
					if ( ! self::is_visible_text( $text ) ) {
						return false;
					}
					// Spaces, joiners and direction marks alone are not something to see.
					if ( null !== $link && '' !== preg_replace( '/[\s\p{Z}\p{C}]+/u', '', $text ) ) {
						$link = true;
					}
					continue;
				}

				// A comment here is a block delimiter the parser did not take, or a page break.
				if ( '#tag' !== $type ) {
					return false;
				}

				$tag = strtolower( (string) $tags->get_tag() );
				if ( ! in_array( $tag, $allowed, true ) ) {
					return false;
				}

				if ( $tags->is_tag_closer() ) {
					if ( array_pop( $open ) !== $tag || ( 'a' === $tag && false === $link ) ) {
						return false;
					}
					$link = 'a' === $tag ? null : $link;
					continue;
				}

				// Words raised or lowered twice, or a tag inside itself, can shrink to nothing.
				$raised  = 'sup' === $tag || 'sub' === $tag;
				$heading = in_array( $tag, self::HEADINGS, true );
				if ( ( $raised && array_intersect( [ 'sup', 'sub' ], $open ) )
					|| ( $heading && array_intersect( self::HEADINGS, $open ) )
					|| ( in_array( $tag, $open, true ) && ! in_array( $tag, self::NESTABLE, true ) )
					|| ! self::accepts_attributes( $tags, $tag, $rules['classes'][ $tag ] ?? [] )
				) {
					return false;
				}

				if ( ! in_array( $tag, self::VOID_TAGS, true ) ) {
					$open[] = $tag;
				}
				$link = 'a' === $tag ? false : $link;

				if ( 'img' === $tag && null !== $link ) {
					$link = true;
				}
			}

			if ( $tags->paused_at_incomplete_token() ) {
				return false;
			}
		}

		return [] === $open;
	}

	/**
	 * The attributes of the opening tag the processor is on.
	 *
	 * @param \WP_HTML_Tag_Processor $tags    Processor.
	 * @param string                 $tag     Lower case tag name.
	 * @param array<int, string>     $classes Class names core writes on this tag in this block.
	 * @return bool
	 */
	private static function accepts_attributes( \WP_HTML_Tag_Processor $tags, string $tag, array $classes ): bool {
		foreach ( (array) $tags->get_attribute_names_with_prefix( '' ) as $name ) {
			$value = $tags->get_attribute( $name );
			if ( 'class' === $name ) {
				foreach ( preg_split( '/\s+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY ) as $class ) {
					// An image also names its file in the library.
					if ( ! in_array( $class, $classes, true ) && ! ( 'img' === $tag && 1 === preg_match( '/^wp-image-\d+$/', $class ) ) ) {
						return false;
					}
				}
				continue;
			}
			if ( ! in_array( $name, self::ATTRIBUTES[ $tag ] ?? [], true ) ) {
				return false;
			}
		}

		if ( 'a' === $tag ) {
			return self::is_plain_link( $tags->get_attribute( 'href' ) );
		}
		if ( 'img' === $tag ) {
			return self::is_library_picture( $tags->get_attribute( 'src' ) );
		}

		return true;
	}

	/**
	 * A web or email address, or one on this site.
	 *
	 * @param mixed $href The attribute, as the processor reads it.
	 * @return bool
	 */
	private static function is_plain_link( mixed $href ): bool {
		if ( ! is_string( $href ) ) {
			return false;
		}
		// Browsers skip white space and control characters inside a scheme.
		$address = (string) preg_replace( '/[\x00-\x20]+/', '', $href );
		if ( '' === $address ) {
			return false;
		}

		return 1 !== preg_match( '/^([a-z][a-z0-9+.\-]*):/i', $address, $found )
			|| in_array( strtolower( $found[1] ), self::LINK_SCHEMES, true );
	}

	/**
	 * A picture in this site's own library, in its full size or one WordPress made of it.
	 *
	 * @param mixed $src The attribute, as the processor reads it.
	 * @return bool
	 */
	private static function is_library_picture( mixed $src ): bool {
		$uploads = \set_url_scheme( \wp_get_upload_dir()['baseurl'], 'https' ) . '/';
		if ( ! is_string( $src ) || ! str_starts_with( \set_url_scheme( $src, 'https' ), $uploads ) ) {
			return false;
		}

		$id = \attachment_url_to_postid( $src );
		if ( 0 === $id && 1 === preg_match( '/-\d+x\d+(\.\w+)$/', $src, $size ) ) {
			// A very large or turned photo is stored under a marked name, its sizes under the plain one.
			$original = substr( $src, 0, -strlen( $size[0] ) );
			foreach ( [ '', '-scaled', '-rotated' ] as $mark ) {
				$id = \attachment_url_to_postid( $original . $mark . $size[1] );
				if ( 0 !== $id ) {
					break;
				}
			}
			$sizes = 0 === $id ? [] : (array) ( \wp_get_attachment_metadata( $id )['sizes'] ?? [] );
			if ( ! in_array( \wp_basename( $src ), array_column( $sizes, 'file' ), true ) ) {
				return false;
			}
		}

		return 0 !== $id && \wp_attachment_is_image( $id );
	}
}
