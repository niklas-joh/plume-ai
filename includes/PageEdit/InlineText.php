<?php
/**
 * The words inside a block, to and from a small mark-up.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns stored rich text into marks a model can rewrite, and new marks back into HTML.
 *
 * The marks are `**bold**`, `*italic*`, a backtick around code, `[text](address)` and a
 * new line for a line break, with a backslash before a mark character that is meant
 * literally. The model never sends HTML: anything else it writes is escaped and shown as
 * typed. Text the marks cannot give back looking the same is read only, so formatting is
 * never lost or turned into stray mark characters.
 *
 * @since 2.7.0
 */
final class InlineText {

	/**
	 * Tags the marks can carry, apart from links and line breaks.
	 *
	 * @since 2.7.0
	 */
	private const TAG_MARKS = [
		'strong' => '**',
		'b'      => '**',
		'em'     => '*',
		'i'      => '*',
		'code'   => '`',
	];

	/**
	 * A link in the marks: its words and its address. Public so that what is checked before
	 * saving finds the same links that are drawn.
	 *
	 * @since NEXT_VERSION
	 */
	public const LINK_PATTERN = '\[((?:\\\\.|[^\[\]\\\\])+)\]\(((?:\\\\.|[^()\\\\\s]|\((?:\\\\.|[^()\\\\\s])*\))+)\)';

	/**
	 * A whole HTML tag or comment, with any ">" inside a quoted value left alone.
	 *
	 * @since 2.7.0
	 */
	private const TAG_PATTERN = '/(<!--.*?-->|<\/?[a-zA-Z](?:[^>"\']|"[^"]*"|\'[^\']*\')*>)/s';

	/**
	 * The marks for stored rich text.
	 *
	 * @since 2.7.0
	 * @param string $html Inner HTML of a paragraph, heading, list item or button.
	 * @return string|null Null when it holds formatting the marks cannot carry.
	 */
	public static function to_marks( string $html ): ?string {
		$marks  = '';
		$href   = null;
		$code   = false;
		$opened = [];

		foreach ( preg_split( self::TAG_PATTERN, $html, -1, PREG_SPLIT_DELIM_CAPTURE ) as $index => $piece ) {
			if ( 0 === $index % 2 ) {
				// A new line in the stored markup shows as a space, and a new line in the marks is a break.
				$text   = \html_entity_decode( preg_replace( '/[ \t]*[\r\n]\s*/', ' ', $piece ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$marks .= addcslashes( $text, $code ? '\\`' : '\\`*[]' );
				continue;
			}

			if ( ! preg_match( '/^<(\/?)([a-zA-Z0-9]+)(.*?)\/?>$/s', $piece, $tag ) ) {
				return null;
			}
			[ , $closing, $name, $rest ] = $tag;
			$name                        = strtolower( $name );

			if ( 'a' === $name ) {
				if ( '' === $closing ) {
					$href = self::href( $piece );
					if ( null === $href ) {
						return null;
					}
					$marks .= '[';
				} else {
					if ( null === $href ) {
						return null;
					}
					$marks .= '](' . addcslashes( $href, '\\()' ) . ')';
					$href   = null;
				}
				continue;
			}

			// Anything on the tag itself, such as a class or a colour, would be lost.
			if ( '' !== trim( $rest ) ) {
				return null;
			}
			if ( 'br' === $name ) {
				$marks .= "\n";
				continue;
			}
			if ( ! isset( self::TAG_MARKS[ $name ] ) ) {
				return null;
			}
			$mark = self::TAG_MARKS[ $name ];
			if ( 'code' === $name ) {
				$code   = '' === $closing;
				$marks .= $mark;
			} elseif ( '' === $closing ) {
				$opened[] = strlen( $marks );
				$marks   .= $mark;
			} elseif ( [] !== $opened ) {
				// Editors often leave a space inside bold text, where a mark cannot close.
				$at     = array_pop( $opened );
				$inside = substr( $marks, $at + strlen( $mark ) );
				$words  = trim( $inside, " \t\n" );
				$before = substr( $inside, 0, strspn( $inside, " \t\n" ) );
				$after  = substr( $inside, strlen( rtrim( $inside, " \t\n" ) ) );
				$marks  = substr( $marks, 0, $at ) . ( '' === $words ? $inside : $before . $mark . $words . $mark . $after );
			}
		}

		if ( null !== $href ) {
			return null;
		}
		$back = self::render( $marks, self::links( $html ) );

		return ! \is_wp_error( $back ) && self::seen( $back ) === self::seen( $html ) ? $marks : null;
	}

	/**
	 * Whether text holds the start of a shortcode.
	 *
	 * The closing bracket may come from somewhere else on the page, so the start is enough.
	 * What follows the name is judged as it will read after WordPress has tidied the text.
	 *
	 * @since 2.7.0
	 * @param string $text Text.
	 * @return bool
	 */
	public static function opens_shortcode( string $text ): bool {
		global $shortcode_tags;

		$names = array_map( static fn( $name ): string => preg_quote( (string) $name, '/' ), array_keys( (array) $shortcode_tags ) );

		return [] !== $names && 1 === preg_match( '/\[(?:' . implode( '|', $names ) . ')(?:(?<=\d)(?=x\d)|(?!\w|-(?!-)))/', $text );
	}

	/**
	 * What a reader sees: each character with the formatting on it.
	 *
	 * @since 2.7.0
	 * @param string $html Rich text.
	 * @return string[]
	 */
	private static function seen( string $html ): array {
		$seen = [];
		$open = [];
		foreach ( preg_split( self::TAG_PATTERN, $html, -1, PREG_SPLIT_DELIM_CAPTURE ) as $index => $piece ) {
			if ( 0 === $index % 2 ) {
				$text = \html_entity_decode( preg_replace( '/[ \t]*[\r\n]\s*/', ' ', $piece ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				// Text that is not valid UTF-8 is compared byte by byte.
				$chars = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
				foreach ( false === $chars ? str_split( $text ) : $chars as $char ) {
					// Bold and italic on a space cannot be seen. A link or code on one can.
					$on = array_unique( ' ' === $char ? array_diff( $open, [ 'strong', 'em' ] ) : $open );
					sort( $on );
					$seen[] = $char . implode( '', $on );
				}
				continue;
			}

			if ( ! preg_match( '/^<(\/?)([a-zA-Z0-9]+)/', $piece, $tag ) ) {
				continue;
			}
			$name = strtolower( $tag[2] );
			$name = [
				'b' => 'strong',
				'i' => 'em',
			][ $name ] ?? $name;
			if ( 'br' === $name ) {
				$seen[] = "\n";
			} elseif ( '' === $tag[1] ) {
				// A link counts as its whole tag, so two links to one address stay apart.
				$open[] = 'a' === $name ? $piece : $name;
			} else {
				array_pop( $open );
			}
		}

		return $seen;
	}

	/**
	 * The HTML for new marks.
	 *
	 * @since 2.7.0
	 * @param string $marks    New text in the marks.
	 * @param string $old_html The text it replaces, whose links keep their own tag when the address is unchanged.
	 * @return string|\WP_Error
	 */
	public static function to_html( string $marks, string $old_html = '' ): string|\WP_Error {
		$marks = str_replace( [ "\r\n", "\r" ], "\n", $marks );
		$marks = preg_replace( '/[\x00-\x08\x0B-\x1F\x7F]/', '', $marks );
		$html  = self::render( $marks, self::links( $old_html ) );
		if ( \is_wp_error( $html ) ) {
			return $html;
		}

		if ( '' === trim( str_replace( "\xC2\xA0", ' ', \wp_strip_all_tags( $html ) ) ) ) {
			return new \WP_Error( 'plume_page_empty_text', \__( 'The new text is empty. To take a section away, remove it instead.', 'plume' ) );
		}

		if ( self::opens_shortcode( $html ) ) {
			return new \WP_Error( 'plume_page_shortcode', \__( 'The new text holds a shortcode, which would run on the page. Please leave it out.', 'plume' ) );
		}

		// WordPress turns an address that stands alone on a line into an embed.
		foreach ( preg_split( '/<br>|\n/', $html ) as $line ) {
			// NBSP at the edges is normalised to space by the first match; NBSP inside the URL
			// slips through because PHP's \s is ASCII-only, so the second match catches it raw.
			if ( preg_match( '#^https?://[^\s<>"]+$#i', trim( str_replace( "\xC2\xA0", ' ', $line ) ) ) || preg_match( '#^\s*https?://[^\s<>"]+\s*$#i', $line ) ) {
				return new \WP_Error( 'plume_page_bare_address', \__( 'A web address on a line of its own would turn into an embed. Please put it behind some words as a link.', 'plume' ) );
			}
		}

		return $html;
	}

	/**
	 * Whether a new link address may be written.
	 *
	 * @since 2.7.0
	 * @param string $url Address.
	 * @return bool True for http, https, mailto, tel, and addresses on this site starting with /, # or ?.
	 */
	public static function is_allowed_link( string $url ): bool {
		if ( '' === $url || preg_match( '/[\x00-\x20\x7F"<>`\\\\\[\]{}^]/', $url ) ) {
			return false;
		}
		// Invisible characters can make an address read differently from where it goes.
		if ( 0 !== preg_match( '/\p{C}/u', $url ) ) {
			return false;
		}

		if ( preg_match( '/^([a-z][a-z0-9+.-]*):(.*)$/i', $url, $parts ) ) {
			$scheme = strtolower( $parts[1] );
			if ( \in_array( $scheme, [ 'mailto', 'tel' ], true ) ) {
				return '' !== $parts[2];
			}
			return \in_array( $scheme, [ 'http', 'https' ], true ) && preg_match( '#^//[^/]#', $parts[2] );
		}

		// "//example.com" is another site, not a page on this one.
		return \in_array( $url[0], [ '/', '#', '?' ], true ) && ! str_starts_with( $url, '//' );
	}

	/**
	 * What the old text had and the new one no longer has, for the person to see.
	 *
	 * @since 2.7.0
	 * @param string $old_html Old text.
	 * @param string $new_html New text.
	 * @return string[] Each a link address, or "bold", "italic" or "code".
	 */
	public static function dropped( string $old_html, string $new_html ): array {
		$dropped = array_keys( array_diff_key( self::links( $old_html ), self::links( $new_html ) ) );

		$kinds = [
			'bold'   => '/<(strong|b)>/i',
			'italic' => '/<(em|i)>/i',
			'code'   => '/<code>/i',
		];
		foreach ( $kinds as $kind => $pattern ) {
			if ( preg_match_all( $pattern, $old_html ) > preg_match_all( $pattern, $new_html ) ) {
				$dropped[] = $kind;
			}
		}

		return array_map( 'strval', $dropped );
	}

	/**
	 * The opening tag of each link in a piece of HTML, keyed by address.
	 *
	 * @since 2.7.0
	 * @param string $html HTML.
	 * @return array<string, string>
	 */
	private static function links( string $html ): array {
		$links = [];
		preg_match_all( self::TAG_PATTERN, $html, $tags );
		foreach ( $tags[0] as $tag ) {
			$href = preg_match( '/^<a[\s>]/i', $tag ) ? self::href( $tag ) : null;
			if ( null !== $href ) {
				$links[ $href ] ??= $tag;
			}
		}
		return $links;
	}

	/**
	 * The address of one link tag.
	 *
	 * @since 2.7.0
	 * @param string $tag Opening tag.
	 * @return string|null
	 */
	private static function href( string $tag ): ?string {
		$processor = new \WP_HTML_Tag_Processor( $tag );
		$href      = $processor->next_tag( [ 'tag_name' => 'a' ] ) ? $processor->get_attribute( 'href' ) : null;

		return \is_string( $href ) ? $href : null;
	}

	/**
	 * Render marks, links first and then bold and italic within each stretch.
	 *
	 * @since 2.7.0
	 * @param string                $marks Marks.
	 * @param array<string, string> $links Opening tags to reuse, keyed by address.
	 * @return string|\WP_Error
	 */
	private static function render( string $marks, array $links ): string|\WP_Error {
		$tokens = [];
		$length = strlen( $marks );
		$text   = '';

		for ( $i = 0; $i < $length; $i++ ) {
			$char = $marks[ $i ];

			if ( '\\' === $char && $i + 1 < $length && str_contains( '\\`*[]()', $marks[ $i + 1 ] ) ) {
				$text .= $marks[ ++$i ];
				continue;
			}

			if ( '`' === $char && preg_match( '/\G`((?:\\\\.|[^`\\\\])+)`/s', $marks, $found, 0, $i ) ) {
				$inside   = preg_replace( '/\\\\([\\\\`])/', '$1', $found[1] );
				$tokens[] = [ 'html', self::escape( $text ) . '<code>' . self::escape( $inside ) . '</code>' ];
				$text     = '';
				$i       += strlen( $found[0] ) - 1;
				continue;
			}

			$link = '[' === $char ? self::link_at( $marks, $i ) : null;
			if ( null !== $link ) {
				[ $label, $url, $end ] = $link;
				if ( ! isset( $links[ $url ] ) && ! self::is_allowed_link( $url ) ) {
					return new \WP_Error(
						'plume_page_link',
						/* translators: %s: a link address. */
						\sprintf( \__( 'This link address cannot be used: %s', 'plume' ), $url )
					);
				}
				$inner = self::render( $label, $links );
				if ( \is_wp_error( $inner ) ) {
					return $inner;
				}
				$open     = $links[ $url ] ?? '<a href="' . htmlspecialchars( $url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . '">';
				$tokens[] = [ 'html', self::escape( $text ) . $open . $inner . '</a>' ];
				$text     = '';
				$i        = $end;
				continue;
			}

			if ( '*' === $char ) {
				$run      = strspn( $marks, '*', $i );
				$before   = 0 === $i ? ' ' : $marks[ $i - 1 ];
				$after    = $marks[ $i + $run ] ?? ' ';
				$tokens[] = [ 'html', self::escape( $text ) ];
				$tokens[] = [ 'stars', $run, ! ctype_space( $after ), ! ctype_space( $before ) ];
				$text     = '';
				$i       += $run - 1;
				continue;
			}

			if ( "\n" === $char ) {
				$tokens[] = [ 'html', self::escape( $text ) . '<br>' ];
				$text     = '';
				continue;
			}

			$text .= $char;
		}
		$tokens[] = [ 'html', self::escape( $text ) ];

		return self::pair_stars( $tokens );
	}

	/**
	 * A link starting at a position: its words, its address and where it ends.
	 *
	 * @since 2.7.0
	 * @param string $marks Marks.
	 * @param int    $at    Position of the opening square bracket.
	 * @return array{0: string, 1: string, 2: int}|null Null when this is just a bracket.
	 */
	private static function link_at( string $marks, int $at ): ?array {
		if ( ! preg_match( '/\G' . self::LINK_PATTERN . '/s', $marks, $found, 0, $at ) ) {
			return null;
		}

		return [ $found[1], preg_replace( '/\\\\([\\\\()])/', '$1', $found[2] ), $at + strlen( $found[0] ) - 1 ];
	}

	/**
	 * Turn runs of asterisks into bold and italic. A run with no partner stays as typed.
	 *
	 * @since 2.7.0
	 * @param array<int, array<int, mixed>> $tokens Rendered HTML and asterisk runs.
	 * @return string
	 */
	private static function pair_stars( array $tokens ): string {
		$out  = [];
		$open = [];

		foreach ( $tokens as $token ) {
			if ( 'html' === $token[0] ) {
				$out[] = $token[1];
				continue;
			}
			[ , $stars, $can_open, $can_close ] = $token;

			while ( $stars > 0 ) {
				$top = [] === $open ? null : $open[ count( $open ) - 1 ];
				if ( $can_close && null !== $top && $stars >= $top['size'] && ! ( 1 === $top['size'] && 2 === $stars ) ) {
					array_pop( $open );
					$tag                  = 2 === $top['size'] ? 'strong' : 'em';
					$out[ $top['index'] ] = "<{$tag}>";
					$out[]                = "</{$tag}>";
					$stars               -= $top['size'];
				} elseif ( $can_open ) {
					$size   = $stars >= 2 ? 2 : 1;
					$open[] = [
						'size'  => $size,
						'index' => count( $out ),
					];
					// Stays as typed unless a closing run turns up.
					$out[]  = str_repeat( '*', $size );
					$stars -= $size;
				} else {
					$out[] = str_repeat( '*', $stars );
					$stars = 0;
				}
			}
		}

		return implode( '', $out );
	}

	/**
	 * Escape text the way the block editor writes it.
	 *
	 * @since 2.7.0
	 * @param string $text Text.
	 * @return string
	 */
	private static function escape( string $text ): string {
		return htmlspecialchars( $text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}
