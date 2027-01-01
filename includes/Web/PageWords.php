<?php
/**
 * The words of a web page.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Web;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads a page from another site as headings, paragraphs, lists and rows. Menus, footers, form
 * controls, scripts and text marked as hidden are left out, and no link address is taken, except
 * that an email or phone link adds what it leads to. Tags are read one by one, so that markup
 * WordPress's full HTML reader does not support does not stop it.
 *
 * @since NEXT_VERSION
 */
final class PageWords {

	/**
	 * Elements whose words are not the page's.
	 */
	private const LEFT_OUT = [ 'ASIDE', 'BUTTON', 'CANVAS', 'DIALOG', 'FOOTER', 'LABEL', 'NAV', 'NOSCRIPT', 'OBJECT', 'SELECT', 'SVG', 'TEMPLATE' ];

	/**
	 * Elements that start a new line.
	 */
	private const BLOCKS = [ 'ADDRESS', 'ARTICLE', 'BLOCKQUOTE', 'BR', 'DD', 'DIV', 'DL', 'DT', 'FIGCAPTION', 'FIGURE', 'HEADER', 'HR', 'MAIN', 'OL', 'P', 'SECTION', 'TABLE', 'TR', 'UL' ];

	/**
	 * Elements with no closing tag.
	 */
	private const VOID = [ 'AREA', 'BASE', 'BR', 'COL', 'EMBED', 'HR', 'IMG', 'INPUT', 'LINK', 'META', 'SOURCE', 'TRACK', 'WBR' ];

	/**
	 * Stand for the end of a table cell and of a row until the whole page is read.
	 */
	private const CELL = "\x1F";
	private const ROW  = "\x1E";

	/**
	 * The words of a page.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param string $html The page, as UTF-8.
	 * @return string One line for each block, list item or row.
	 */
	public static function from_html( string $html ): string {
		$tags    = new \WP_HTML_Tag_Processor( $html );
		$text    = '';
		$skipped = '';
		$depth   = 0;
		$inside  = 0;
		$contact = '';

		while ( $tags->next_token() ) {
			$type = $tags->get_token_type();
			if ( '#text' === $type ) {
				if ( '' === $skipped ) {
					$text .= preg_replace( '/\s+/u', ' ', $tags->get_modifiable_text() );
				}
				continue;
			}
			if ( '#tag' !== $type ) {
				continue;
			}
			$tag    = (string) $tags->get_tag();
			$closer = $tags->is_tag_closer();

			// A paragraph needs no closing tag: the next block ends it, and with it what was left out.
			if ( 'P' === $skipped && ! $closer && in_array( $tag, self::BLOCKS, true ) ) {
				$skipped = '';
			}
			if ( '' !== $skipped ) {
				if ( $tag === $skipped ) {
					$depth += $closer ? -1 : 1;
					if ( 0 === $depth ) {
						$skipped = '';
					}
				}
				continue;
			}
			if ( 'MAIN' === $tag || 'ARTICLE' === $tag ) {
				$inside = max( 0, $inside + ( $closer ? -1 : 1 ) );
			}
			if ( ! $closer && self::is_left_out( $tags, $tag, $inside ) ) {
				$skipped = $tag;
				$depth   = 1;
				continue;
			}

			if ( 'A' === $tag ) {
				if ( ! $closer ) {
					if ( '' !== $contact ) {
						$text .= self::ends_with_contact( $text, $contact ) ? '' : " ({$contact})";
					}
					$contact = self::contact( (string) $tags->get_attribute( 'href' ) );
				} elseif ( '' !== $contact ) {
					// Not said twice where the link's words are the address itself.
					$text   .= self::ends_with_contact( $text, $contact ) ? '' : " ({$contact})";
					$contact = '';
				}
			} elseif ( 1 === preg_match( '/^H[1-6]$/', $tag ) ) {
				$text .= $closer ? "\n" : "\n## ";
			} elseif ( 'LI' === $tag ) {
				$text .= $closer ? "\n" : "\n- ";
			} elseif ( 'TD' === $tag || 'TH' === $tag ) {
				$text .= $closer ? self::CELL : '';
			} elseif ( 'TR' === $tag || 'TABLE' === $tag ) {
				$text .= self::ROW;
			} elseif ( in_array( $tag, self::BLOCKS, true ) ) {
				$text .= "\n";
			}
		}

		$text = (string) preg_replace( '/[^\S\n]+/u', ' ', $text );
		$text = (string) preg_replace( '/ ?\n[ \n]*/u', "\n", $text );
		// The marks of cells and rows, each run of them in one pass so that a huge table cannot slow it down.
		$text = (string) preg_replace_callback( '/[ \n]*+(?:[\x1E\x1F][ \n]*+)++/', [ self::class, 'between' ], $text );
		$text = (string) preg_replace( '/ ?\n[ \n]*/', "\n", $text );
		// The marks between cells, where no cell follows.
		$text = (string) preg_replace( '/(?<![ |])(?: \|)++ ?$/m', '', $text );
		// List items and headings with nothing left in them.
		$text = (string) preg_replace( '/^(?:-|##) ?(?:\n|$)/m', '', $text );

		return trim( $text );
	}

	/**
	 * What stands between two cells: cells of one row share its line, also where each holds a
	 * paragraph of its own. The empty cells at the end of a row are dropped.
	 *
	 * @param array<int,string> $found The marks and the space around them.
	 */
	private static function between( array $found ): string {
		$row = strrpos( $found[0], self::ROW );

		return false === $row
			? str_repeat( ' |', substr_count( $found[0], self::CELL ) ) . ' '
			// Empty cells that start a row keep the next one under its own heading.
			: "\n" . str_repeat( '| ', substr_count( $found[0], self::CELL, $row ) );
	}

	/**
	 * Whether an element, with all that is in it, is left out.
	 *
	 * @param \WP_HTML_Tag_Processor $tags   At the element's opening tag.
	 * @param string                 $tag    Its name.
	 * @param int                    $inside How many `main` or `article` elements it is in.
	 */
	private static function is_left_out( \WP_HTML_Tag_Processor $tags, string $tag, int $inside ): bool {
		if ( in_array( $tag, self::VOID, true ) || ( 'SVG' === $tag && $tags->has_self_closing_flag() ) ) {
			return false;
		}
		// A page's own title often stands in a header inside the article.
		if ( in_array( $tag, self::LEFT_OUT, true ) || ( 'HEADER' === $tag && 0 === $inside ) ) {
			return true;
		}

		// Scripts, styles and the like hold their own text, which is never read: no closing tag follows to wait for.
		if ( in_array( $tag, [ 'SCRIPT', 'STYLE', 'TEXTAREA', 'TITLE', 'IFRAME', 'NOEMBED', 'NOFRAMES', 'XMP' ], true ) ) {
			return false;
		}

		return null !== $tags->get_attribute( 'hidden' )
			|| 'true' === $tags->get_attribute( 'aria-hidden' )
			|| 1 === preg_match( '/display\s*:\s*none/i', (string) $tags->get_attribute( 'style' ) )
			// A site builder's own advert is not the page's words.
			|| 'WIX_ADS' === $tags->get_attribute( 'id' )
			|| true === $tags->has_class( 'screen-reader-text' )
			|| true === $tags->has_class( 'visually-hidden' )
			|| true === $tags->has_class( 'sr-only' );
	}

	/**
	 * Whether the words end in an address or number already, however they space it.
	 *
	 * @param string $text    The words so far.
	 * @param string $contact From contact().
	 */
	private static function ends_with_contact( string $text, string $contact ): bool {
		// Only the end is looked at: a page can hold thousands of such links.
		$end = substr( $text, -( 4 * strlen( $contact ) + 64 ) );

		return str_ends_with( str_replace( ' ', '', rtrim( $end ) ), str_replace( ' ', '', $contact ) );
	}

	/**
	 * The email address or phone number a link leads to, or ''.
	 *
	 * @param string $href The link's address.
	 */
	private static function contact( string $href ): string {
		if ( 1 !== preg_match( '/^(?:mailto|tel):([^?]+)/i', $href, $found ) ) {
			return '';
		}

		return trim( rawurldecode( $found[1] ) );
	}
}
