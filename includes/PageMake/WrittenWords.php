<?php
/**
 * What a page written for an add-on may hold.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

use Plume\PageEdit\InlineText;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A page that nobody wrote by hand must not send visitors to an address or number the model made
 * up. Every text, button and picture description of a raw section list is read:
 *
 * - A link or button may go to `/plume-page-<name>/` for a name in the list of pages, or to an
 *   `https:`, `mailto:` or `tel:` address the person typed, matched as a whole.
 * - A web address, email address or phone number written in words must also be one they typed.
 *
 * Prices, years and hours are left to the rule against inventing, because no pattern can tell
 * them apart from other figures. Nothing is saved or sent.
 *
 * @since NEXT_VERSION
 */
final class WrittenWords {

	/**
	 * How a link to another page of the set is written, before it has an address.
	 *
	 * @since NEXT_VERSION
	 */
	private const PAGE = '/plume-page-';

	/**
	 * Fields that hold a fixed value, never words.
	 */
	private const FIXED = [ 'type', 'tone', 'layout', 'variant' ];

	/**
	 * Letters of scripts written without spaces between words. They end an address as a space does,
	 * or the words around one would be read as part of it.
	 */
	private const SPACELESS = '[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Thai}\x{30FC}\x{FF70}]';

	/**
	 * A letter or digit that can be part of a word in an address.
	 */
	private const CHAR = '(?:(?!' . self::SPACELESS . ')[\p{L}\p{M}\p{N}])';

	/**
	 * One part of a domain, between its dots.
	 */
	private const LABEL = '(?:' . self::CHAR . '|\-)+';

	/**
	 * What may follow the start of a web address. Punctuation beyond ASCII ends it.
	 */
	private const REST = '(?:(?!' . self::SPACELESS . '|(?![\x00-\x7F])\p{P})[^\s<>"\'\[\]])';

	private const EMAIL = '(?:' . self::CHAR . '|[._%+\-])+@' . self::LABEL . '(?:\.' . self::LABEL . ')+';

	/**
	 * A domain with no scheme. Its ending is all one case, so that "open.We" is not one, but
	 * the three best known may be capitalised.
	 */
	private const DOMAIN = '(?<!' . self::CHAR . ')(?<![_@.\-/])(?:(?i:www)\.' . self::SPACELESS . '*' . self::REST . '+'
		. '|(?:' . self::LABEL . '\.)*(?=[\p{N}\-]*\p{L})' . self::LABEL . '\.(?:(?i:com|net|org)|\p{Ll}{2,24}|\p{Lu}{2,24})'
		. '(?!' . self::CHAR . '|[_@\-])(?:[/?#]' . self::REST . '*)?)';

	/**
	 * With a scheme or "www.", a domain may begin in one of those scripts and still be an address.
	 */
	private const WEB = '(?i:https?://)' . self::SPACELESS . '*' . self::REST . '+|' . self::DOMAIN;

	private const DASH = '[\-\x{2010}-\x{2015}]';

	private const GAP = '[\p{Zs}\-\x{2010}-\x{2015}./()]{0,2}';

	private const FIRST_DIGIT = '(?:\+|\(\+?)?\p{Nd}';

	private const TIME = '(?:(?:[01]?\d|2[0-4])[.:h][0-5]\d|(?:[01]\d|2[0-4])(?:00|15|30|45))';

	/**
	 * From one time to another. Passed over before numbers are looked for, so that one is not read
	 * as running into the figures after the hours, nor a number after them as part of them. A time
	 * with no mark in it must be on a quarter, which keeps most numbers to dial out.
	 */
	private const HOURS = '(?<![\p{Nd}.:])' . self::TIME . '\p{Zs}?' . self::DASH . '\p{Zs}?' . self::TIME . '(?![.:]?\p{Nd})';

	/**
	 * Something dialled, of 7 to 15 digits. Only one that starts like a number to dial may hold a
	 * dash with a space on each side, so that two prices or years are not read as one number.
	 */
	private const PHONE = '(?<!' . self::CHAR . ')(?:'
		. '(?=[+(]|0)(?<!\p{Nd}[\p{Zs}.,])' . self::FIRST_DIGIT . '(?:(?:\)?\p{Zs}' . self::DASH . '\p{Zs}|' . self::GAP . ')\p{Nd}){6,14}'
		. '|' . self::FIRST_DIGIT . '(?:' . self::GAP . '\p{Nd}){6,14}'
		. ')(?!' . self::CHAR . ')';

	private const ADDRESS = '~(?<email>' . self::EMAIL . ')|(?<web>' . self::WEB . ')|(?<hours>' . self::HOURS . ')|(?<phone>' . self::PHONE . ')~u';

	/**
	 * One word, or one letter of a script written without spaces. Punctuation between two digits is
	 * part of the word, so that "450" is not found in "4.50".
	 */
	private const WORD = '~' . self::SPACELESS . '|' . self::CHAR . '+(?:(?<=\p{N})[\p{P}\p{S}](?=\p{N})' . self::CHAR . '+)*~u';

	/**
	 * A figure, with any marks between its digits.
	 */
	private const FIGURE = '/\p{Nd}+(?:[.,:\'’]\p{Nd}+)*/u';

	/**
	 * Endings of file names, which dots make look like domains.
	 */
	private const FILE_ENDINGS = [ 'js', 'pdf', 'doc', 'docx', 'jpg', 'jpeg', 'png', 'webp', 'zip', 'html', 'php', 'txt' ];

	/**
	 * Addresses as short as a short form, which send a visitor to a chat.
	 */
	private const SHORT_SITES = [ 'wa.me', 't.me' ];

	/**
	 * What is wrong with a section list, said so that the model can correct it.
	 *
	 * @since NEXT_VERSION
	 * @param array<int|string, mixed> $sections Sections as the model sent them.
	 * @param array<string, mixed>     $links    Keyed by the names of the pages that may be linked.
	 * @param string                   $known    What the person typed.
	 * @param string                   $here     The words of the page being written again. An address or number in
	 *                                           them may stay as words, since every visitor reads it there today.
	 *                                           It makes no link allowed.
	 * @return string[] One sentence for each fault, in English. Empty when there is none.
	 */
	public static function problems( array $sections, array $links, string $known, string $here = '' ): array {
		return self::read( $sections, $links, $known, $here )['problems'];
	}

	/**
	 * Take out what may not be there. A button goes, linked words stay as plain words, and a
	 * contact detail becomes a placeholder for the person to fill in. A call to action left
	 * without a button becomes a text section, or is left out when it has only a title.
	 *
	 * @since NEXT_VERSION
	 * @param array<int|string, mixed> $sections Sections as the model sent them.
	 * @param array<string, mixed>     $links    Keyed by the names of the pages that may be linked.
	 * @param string|null              $known    What the person typed. Null when the words have been judged already
	 *                                           and only links to pages that are no longer wanted are to go.
	 * @param string                   $here     As for problems().
	 * @return array{sections: array<int, mixed>, to_check: array<int, array{label: string, text: string}>}
	 */
	public static function mend( array $sections, array $links, ?string $known, string $here = '' ): array {
		$read = self::read( $sections, $links, $known, $here );

		return [
			'sections' => $read['sections'],
			'to_check' => $read['to_check'],
		];
	}

	/**
	 * Words without the addresses and numbers to dial written in them. Hours, short forms, names
	 * such as "Node.js" and amounts stay, as in what a page may hold.
	 *
	 * @since NEXT_VERSION
	 * @param string $text Words.
	 * @return string
	 */
	public static function without_addresses( string $text ): string {
		return (string) preg_replace_callback(
			self::ADDRESS,
			static function ( array $found ) use ( $text ): string {
				[ $token, $at ]  = $found[0];
				[ $kind, $core ] = self::kind( $found );
				$stays           = 'hours' === $kind
					|| ( 'web' === $kind && self::is_word( $core ) )
					|| ( 'phone' === $kind && self::is_figure( $core, substr( $text, 0, $at ), substr( $text, $at + strlen( $token ) ) ) );

				// The punctuation that ends the sentence around an address stays.
				return $stays ? $token : substr( $token, strlen( $core ) );
			},
			$text,
			-1,
			$count,
			PREG_OFFSET_CAPTURE
		);
	}

	/**
	 * Whether an answer stands in a page's words: the same whole words in the same order, in any case.
	 * A list is taken apart at commas and line ends, and each part must stand there. An email address,
	 * phone number or web address in the answer must besides be one that is in the words as a whole.
	 *
	 * @since NEXT_VERSION
	 * @param string $answer What the AI says it found.
	 * @param string $words  The page's words.
	 * @return bool
	 */
	public static function stands_in( string $answer, string $words ): bool {
		// A link's address goes to the end, so that the words around the link still follow each other.
		preg_match_all( '/\]\(([^\s]*)\)/', $words, $targets );
		$page  = ' ' . self::spaced( (string) preg_replace( '/\]\([^\s]*\)/', ']', $words ) . "\n" . implode( "\n", $targets[1] ) ) . ' ';
		$parts = array_filter( array_map( [ self::class, 'spaced' ], (array) preg_split( '/(?<!\p{Nd}),|,(?!\p{Nd})|\R/u', $answer ) ), static fn( string $part ): bool => '' !== $part );
		foreach ( $parts as $part ) {
			if ( ! str_contains( $page, " {$part} " ) ) {
				return false;
			}
		}

		$known = self::known( $words );
		preg_match_all( self::ADDRESS, $answer, $matches, PREG_SET_ORDER );
		foreach ( $matches as $match ) {
			[ $kind, $core ] = self::kind( $match );
			if ( 'hours' !== $kind && ! ( 'web' === $kind && self::is_word( $core ) ) && ! isset( $known[ $kind ][ self::same_form( $kind, $core ) ] ) ) {
				return false;
			}
		}

		return [] !== $parts;
	}

	/**
	 * The figures in written sections that are neither on the old page nor typed, for the person to
	 * check. A link's address is not words.
	 *
	 * @since NEXT_VERSION
	 * @param array<int|string, mixed> $sections Sections.
	 * @param string                   $known    The old page's words and what the person typed.
	 * @return string[] Each figure once, as written.
	 */
	public static function figures( array $sections, string $known ): array {
		$written = [];
		array_walk_recursive(
			$sections,
			static function ( mixed $value, int|string $key ) use ( &$written ): void {
				if ( \is_string( $value ) && 'link' !== $key && ! \in_array( $key, self::FIXED, true ) ) {
					$written[] = $value;
				}
			}
		);
		$figures = static function ( string $text ): array {
			preg_match_all( self::FIGURE, (string) preg_replace( '/\]\([^\s]*\)/', ']', $text ), $found );

			return $found[0];
		};

		return array_values( array_unique( array_diff( $figures( implode( "\n", $written ) ), $figures( $known ) ) ) );
	}

	/**
	 * The words of a text, in one case, with one space between them.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function spaced( string $text ): string {
		preg_match_all( self::WORD, mb_strtolower( $text ), $found );

		return implode( ' ', $found[0] );
	}

	/**
	 * Read a whole list once, noting each fault and mending it.
	 *
	 * @param array<int|string, mixed> $sections Sections.
	 * @param array<string, mixed>     $links    Pages that may be linked.
	 * @param string|null              $known    What the person typed.
	 * @param string                   $here     As for problems().
	 * @return array{sections: array<int, mixed>, problems: string[], to_check: array<int, array{label: string, text: string}>}
	 */
	private static function read( array $sections, array $links, ?string $known, string $here ): array {
		$state = [
			'links'    => $links,
			'known'    => null === $known ? null : self::known( $known ),
			'here'     => '' === $here ? null : self::known( $here ),
			'problems' => [],
			'to_check' => [],
			'number'   => 0,
		];
		$kept  = [];
		foreach ( $sections as $section ) {
			++$state['number'];
			if ( ! \is_array( $section ) ) {
				$kept[] = $section;
				continue;
			}
			$had     = ! empty( $section['buttons'] );
			$section = self::node( $section, $state );
			if ( $had && [] === ( $section['buttons'] ?? null ) && 'call_to_action' === ( $section['type'] ?? '' ) ) {
				if ( '' === trim( \is_string( $section['text'] ?? null ) ? $section['text'] : '' ) ) {
					continue;
				}
				$section['type'] = 'text';
				unset( $section['buttons'] );
			}
			$kept[] = $section;
		}

		return [
			'sections' => $kept,
			'problems' => array_values( array_unique( $state['problems'] ) ),
			'to_check' => array_values( $state['to_check'] ),
		];
	}

	/**
	 * A section, an item, or anything inside one.
	 *
	 * @param array<int|string, mixed> $node  What to read.
	 * @param array<string, mixed>     $state Of read().
	 * @return array<int|string, mixed>
	 */
	private static function node( array $node, array &$state ): array {
		foreach ( $node as $key => $value ) {
			if ( \in_array( $key, self::FIXED, true ) ) {
				continue;
			}
			if ( \is_string( $value ) ) {
				$node[ $key ] = self::words( $value, $state );
			} elseif ( \is_array( $value ) ) {
				if ( 'buttons' === $key ) {
					$value = self::buttons( $value, $state );
				} elseif ( 'picture' === $key ) {
					$value = self::picture( $value, $state );
				}
				$node[ $key ] = self::node( $value, $state );
			}
		}

		return $node;
	}

	/**
	 * The buttons that go somewhere they may.
	 *
	 * @param array<int|string, mixed> $buttons Buttons.
	 * @param array<string, mixed>     $state   Of read().
	 * @return array<int|string, mixed>
	 */
	private static function buttons( array $buttons, array &$state ): array {
		$kept = array_filter(
			$buttons,
			static fn( mixed $button ): bool => ! \is_string( $button['link'] ?? null ) || self::may_link( $button['link'], $state )
		);
		if ( count( $kept ) === count( $buttons ) ) {
			return $buttons;
		}
		self::fault_link( $state );

		return array_values( $kept );
	}

	/**
	 * A picture with no description takes the library's, which is nobody's typing either.
	 *
	 * @param array<int|string, mixed> $picture Picture.
	 * @param array<string, mixed>     $state   Of read().
	 * @return array<int|string, mixed>
	 */
	private static function picture( array $picture, array &$state ): array {
		$alt = $picture['alt'] ?? '';
		// One of only spaces counts as none, as it does when the page is drawn.
		if ( null === $state['known'] || ! \is_int( $picture['id'] ?? null ) || ! \is_string( $alt ) || '' !== trim( $alt ) ) {
			return $picture;
		}
		$stored = \get_post_meta( $picture['id'], '_wp_attachment_image_alt', true );
		if ( \is_string( $stored ) && '' !== $stored ) {
			$mended = self::words( $stored, $state );
			if ( $mended !== $stored ) {
				$picture['alt'] = $mended;
			}
		}

		return $picture;
	}

	/**
	 * A text: its links first, then the addresses written in what is left.
	 *
	 * @param string               $text  Text.
	 * @param array<string, mixed> $state Of read().
	 * @return string
	 */
	private static function words( string $text, array &$state ): string {
		// An escaped bracket is only a bracket, so a link may start later inside what follows it.
		preg_match_all( '/(?<!\\\\)(?:\\\\\\\\)*\K' . InlineText::LINK_PATTERN . '/s', $text, $links, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );

		$out  = '';
		$from = 0;
		foreach ( $links as [ [ $whole, $at ], [ $label ], [ $url ] ] ) {
			$out  .= self::addresses( substr( $text, $from, $at - $from ), $state );
			$from  = $at + strlen( $whole );
			$may   = self::may_link( (string) preg_replace( '/\\\\([\\\\()])/', '$1', $url ), $state );
			$clean = self::addresses( $label, $state );
			if ( ! $may ) {
				self::fault_link( $state );
			}
			$out .= $may && $clean === $label ? $whole : $clean;
		}

		return $out . self::addresses( substr( $text, $from ), $state );
	}

	/**
	 * Addresses and numbers written in words that the person did not type.
	 *
	 * @param string               $text  Words with no link in them.
	 * @param array<string, mixed> $state Of read().
	 * @return string
	 */
	private static function addresses( string $text, array &$state ): string {
		if ( null === $state['known'] ) {
			return $text;
		}
		$made = [];
		$out  = preg_replace_callback(
			self::ADDRESS,
			static function ( array $found ) use ( $text, &$state, &$made ): string {
				[ $token, $at ]  = $found[0];
				[ $kind, $core ] = self::kind( $found );
				if ( 'hours' === $kind || ( 'web' === $kind && self::is_word( $core ) ) ) {
					return $token;
				}
				if ( 'phone' === $kind && self::is_figure( $core, substr( $text, 0, $at ), substr( $text, $at + strlen( $token ) ) ) ) {
					return $token;
				}
				$form = self::same_form( $kind, $core );
				if ( isset( $state['known'][ $kind ][ $form ] ) || isset( $state['here'][ $kind ][ $form ] ) ) {
					return $token;
				}
				[ $label, $placeholder ]           = self::placeholder( $kind );
				$made[]                            = $placeholder;
				$state['to_check'][ $placeholder ] = [
					'label' => $label,
					'text'  => $placeholder,
				];
				$state['problems'][]               = \sprintf( 'Section %1$d: the words hold a phone number, email address or web address that the person did not type%2$s. Leave out the sentence that needs it.', $state['number'], null === $state['here'] ? '' : ' and that page_today does not hold' );

				return $placeholder . substr( $token, strlen( $core ) );
			},
			$text,
			-1,
			$count,
			PREG_OFFSET_CAPTURE
		);
		// Text that is not UTF-8 is refused by the list's own check.
		$out ??= $text;
		// Square brackets before a round one would read as a link.
		foreach ( $made as $placeholder ) {
			$out = str_replace( $placeholder . '(', $placeholder . ' (', $out );
		}

		return $out;
	}

	/**
	 * What was found, without the punctuation that ends the sentence around it.
	 *
	 * @param array<int|string, mixed> $found A match of ADDRESS, with or without offsets.
	 * @return array{0: string, 1: string} Kind, which may be `hours`, and what was found.
	 */
	private static function kind( array $found ): array {
		foreach ( [ 'email', 'web', 'hours', 'phone' ] as $kind ) {
			$value = \is_array( $found[ $kind ] ?? null ) ? $found[ $kind ][0] : ( $found[ $kind ] ?? '' );
			if ( '' !== (string) $value ) {
				break;
			}
		}
		$core = rtrim( (string) $value, '.,;:!?*' );
		// A bracket closes the sentence unless the address opened one.
		while ( str_ends_with( $core, ')' ) && substr_count( $core, '(' ) < substr_count( $core, ')' ) ) {
			$core = rtrim( substr( $core, 0, -1 ), '.,;:!?*' );
		}

		return [ $kind, $core ];
	}

	/**
	 * How two writings of one address are compared.
	 *
	 * @param string $kind    email, web or phone.
	 * @param string $address The address.
	 * @return string
	 */
	private static function same_form( string $kind, string $address ): string {
		if ( 'email' === $kind ) {
			return mb_strtolower( $address );
		}
		if ( 'phone' === $kind ) {
			return (string) preg_replace( '/\P{Nd}+/u', '', $address );
		}
		// The host reads the same in any case; the rest of an address does not.
		preg_match( '~^(?:https?://)?([^/?#]*)(.*)$~is', $address, $parts );
		$rest = $parts[2] ?? '';

		return mb_strtolower( $parts[1] ?? '' ) . ( '/' === $rest ? '' : $rest );
	}

	/**
	 * The email addresses and phone numbers in some words, each in the form two writings of it share.
	 *
	 * A date, a price or opening hours is not a number to dial, and nor is a bare run of digits, so
	 * that a product code does not pass for one.
	 *
	 * @since NEXT_VERSION
	 * @param string $text Words as a visitor reads them.
	 * @return array{email: string[], phone: string[]}
	 */
	public static function contacts( string $text ): array {
		$found = [
			'email' => [],
			'phone' => [],
		];
		preg_match_all( self::ADDRESS, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		foreach ( $matches as $match ) {
			[ $token, $at ]  = $match[0];
			[ $kind, $core ] = self::kind( $match );
			if ( ! isset( $found[ $kind ] ) ) {
				continue;
			}
			// Only the words beside it say whether it is money, and a long text is not copied for each.
			// A cut through a letter leaves bytes at the start that are dropped, or the words are unreadable.
			// Brackets come off, or years in them would not read as years.
			if ( 'phone' === $kind
				&& ( 1 !== preg_match( '/^[+(0]|\p{Nd}[\p{Zs}\-\x{2010}-\x{2015}.\/()]+\p{Nd}/u', $core )
					|| self::is_figure( trim( $core, '()' ), (string) preg_replace( '/^[\x80-\xBF]+/', '', substr( $text, max( 0, $at - 16 ), min( 16, $at ) ) ), mb_strcut( $text, $at + strlen( $token ), 16 ) ) ) ) {
				continue;
			}
			$found[ $kind ][] = self::same_form( $kind, $core );
		}

		return $found;
	}

	/**
	 * Every address the person typed, by kind.
	 *
	 * @param string $known What they typed.
	 * @return array{email: array<string, true>, web: array<string, true>, phone: array<string, true>}
	 */
	private static function known( string $known ): array {
		$found = [
			'email' => [],
			'web'   => [],
			'phone' => [],
		];
		preg_match_all( self::ADDRESS, $known, $matches, PREG_SET_ORDER );
		foreach ( $matches as $match ) {
			[ $kind, $core ] = self::kind( $match );
			if ( 'hours' !== $kind ) {
				$found[ $kind ][ self::same_form( $kind, $core ) ] = true;
			}
		}

		return $found;
	}

	/**
	 * Whether a link or button may go to an address.
	 *
	 * @param string               $link  Address.
	 * @param array<string, mixed> $state Of read().
	 * @return bool
	 */
	private static function may_link( string $link, array $state ): bool {
		if ( str_starts_with( $link, self::PAGE ) ) {
			return str_ends_with( $link, '/' ) && isset( $state['links'][ substr( $link, strlen( self::PAGE ), -1 ) ] );
		}
		$known = $state['known'];
		if ( null === $known ) {
			return true;
		}
		if ( 1 !== preg_match( '/^(https|mailto|tel):(.+)$/is', $link, $parts ) ) {
			return false;
		}
		[ , $scheme, $rest ] = $parts;

		return match ( strtolower( $scheme ) ) {
			'https'  => str_starts_with( $rest, '//' ) && isset( $known['web'][ self::same_form( 'web', $link ) ] ),
			// A question mark would let a message be written in the person's name.
			'mailto' => ! str_contains( $rest, '?' ) && isset( $known['email'][ mb_strtolower( $rest ) ] ),
			default  => 1 === preg_match( '/^\+?[0-9 ().\-]+$/', $rest ) && isset( $known['phone'][ self::same_form( 'phone', $rest ) ] ),
		};
	}

	/**
	 * Whether what looks like a web address is a short form such as "t.ex." or a name such as
	 * "Node.js". Only a bare domain can be: not one with a scheme, "www." or a path.
	 *
	 * @param string $address What was found.
	 * @return bool
	 */
	private static function is_word( string $address ): bool {
		if ( 1 === preg_match( '~^(?:https?://|www\.)|[/?#]~i', $address ) || \in_array( strtolower( $address ), self::SHORT_SITES, true ) ) {
			return false;
		}
		$labels = explode( '.', $address );
		$ending = strtolower( (string) array_pop( $labels ) );

		if ( \in_array( $ending, self::FILE_ENDINGS, true ) ) {
			return true;
		}

		// Every name before the ending, or "evil.co.uk" would pass for its "co".
		return ! \in_array( $ending, [ 'com', 'net', 'org' ], true ) && [] === array_filter( $labels, static fn( string $label ): bool => mb_strlen( $label ) >= 3 );
	}

	/**
	 * Whether digits are a date, hours, years or an amount and not a number to dial.
	 *
	 * @param string $digits What was found.
	 * @param string $before The words before it.
	 * @param string $after  The words after it.
	 * @return bool
	 */
	private static function is_figure( string $digits, string $before, string $after ): bool {
		if ( str_starts_with( $digits, '+' ) ) {
			return false;
		}
		$dash = '\s?[\-\x{2010}-\x{2015}]\s?';
		$time = '(?:[01]?\d|2[0-4])[.:h]?[0-5]\d';
		$year = '(?:19|20)\d\d';
		$date = '\d{4}[\-./]\d{1,2}[\-./]\d{1,2}|\d{1,2}[\-./]\d{1,2}[\-./]\d{4}';
		// Day and month, with or without a year, from one to another.
		$day = '(?:0?[1-9]|[12]\d|3[01])[./](?:0?[1-9]|1[0-2])(?:[./](?:19|20)?\d\d)?';
		// Thousands: a short first group, or a round last one, which numbers to dial do not have.
		$amount = '[1-9]\d?(?:[\p{Zs}.]\d{3})+|[1-9]\d{2}(?:[\p{Zs}.]\d{3})*[\p{Zs}.]000';
		// From one amount to another, where either end may be a round hundred, as in "900-1 500".
		$end = "(?:{$amount}|[1-9]\d?00)";
		// A short count in brackets after the figure is caught up to its last digit: "1990-2020 (30".
		$figure = (string) preg_replace( '~\p{Zs}*\([1-9]\p{Nd}{0,3}$~u', '', $digits );
		if ( 1 === preg_match( "~^(?:{$time}{$dash}{$time}|{$year}{$dash}{$year}|{$date}|{$day}\.?{$dash}{$day}|{$amount}|{$end}{$dash}{$end})$~u", $figure ) ) {
			return true;
		}
		$money = '[£$€¥₹]|SEK|USD|EUR|GBP|NOK|DKK|CHF|kr';

		return 1 === preg_match( "/(?<![\p{L}])(?:{$money})\.?\s?$/iu", $before )
			|| 1 === preg_match( "/^\s?(?::-|(?:{$money})(?![\p{L}]))/iu", $after );
	}

	/**
	 * What stands where a detail was taken out, and what the person is asked for.
	 *
	 * @param string $kind email, web or phone.
	 * @return array{0: string, 1: string} Label and placeholder.
	 */
	private static function placeholder( string $kind ): array {
		[ $email, $web, $phone ]   = self::placeholders();
		[ $label, $words, $plain ] = match ( $kind ) {
			'email' => [ \__( 'Email address', 'plume' ), $email, \__( 'Your email address', 'plume' ) ],
			'web'   => [ \__( 'Web address', 'plume' ), $web, \__( 'Your web address', 'plume' ) ],
			default => [ \__( 'Phone number', 'plume' ), $phone, \__( 'Your phone number', 'plume' ) ],
		};

		// A plugin may have a shortcode of the same name, which would refuse the page.
		return [ $label, InlineText::opens_shortcode( $words ) ? $plain : $words ];
	}

	/**
	 * The words in brackets that mend() puts where it takes a detail out.
	 *
	 * @since NEXT_VERSION
	 * @return string[]
	 */
	public static function placeholders(): array {
		return [ \__( '[email address]', 'plume' ), \__( '[web address]', 'plume' ), \__( '[phone number]', 'plume' ) ];
	}

	/**
	 * Note a link that was taken out.
	 *
	 * @param array<string, mixed> $state Of read().
	 * @return void
	 */
	private static function fault_link( array &$state ): void {
		$state['problems'][] = \sprintf( 'Section %d: a link or button goes to an address that is not allowed. Link only to /plume-page-<name>/ for a page in the list, or to an address that the person typed.', $state['number'] );
	}
}
