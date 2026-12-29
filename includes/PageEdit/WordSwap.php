<?php
/**
 * Swapping pieces of text in block content.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns "find this, say that instead" into text changes for PageChanges, without asking a model.
 *
 * It only answers when there is no doubt which words are meant: each `find` is seen exactly
 * once in the whole content and sits in one part whose words may be changed. All or nothing.
 *
 * @since NEXT_VERSION
 */
final class WordSwap {

	/**
	 * Characters matched as their plain form. One character for one, so that positions hold.
	 *
	 * @since NEXT_VERSION
	 */
	private const PLAIN = [
		'‘'        => "'",
		'’'        => "'",
		'‚'        => "'",
		'‛'        => "'",
		'“'        => '"',
		'”'        => '"',
		'„'        => '"',
		'‟'        => '"',
		'‐'        => '-',
		'‑'        => '-',
		'‒'        => '-',
		'–'        => '-',
		'—'        => '-',
		'―'        => '-',
		'−'        => '-',
		"\u{00A0}" => ' ',
		"\u{202F}" => ' ',
	];

	/**
	 * The text changes that swap each piece of text.
	 *
	 * Neither side may hold a new line, a mark character or an invisible one, so no link,
	 * shortcode or formatting can be added or cut, and nothing goes in that cannot be seen.
	 * The result still has to pass the checks every change passes.
	 *
	 * @since NEXT_VERSION
	 * @param string $content Block content of a page or post.
	 * @param array  $words   Pairs of `find` and `replace`, as a model sent them.
	 * @param bool   $locked  Whether the post type locks its whole template.
	 * @return array<int, array{op: string, part: int, text: string}>|null Null when any pair cannot be placed safely.
	 */
	public static function operations( string $content, array $words, bool $locked = false ): ?array {
		$tree = BlockTree::parse( $content );
		if ( [] === $words || \count( $words ) > PageChanges::MAX_CHANGES || null === $tree || [] === $tree ) {
			return null;
		}
		$whole = strtr(
			PageChanges::words(
				$content,
				[
					'start' => 0,
					'end'   => \strlen( $content ),
				],
				0
			),
			self::PLAIN
		);
		$texts = array_column( PageParts::of( $content, $tree, $locked ), 'text', 'part' );
		$plain = array_map( static fn( string $text ): string => strtr( $text, self::PLAIN ), $texts );

		$swaps = [];
		foreach ( $words as $pair ) {
			$find    = self::side( $pair, 'find' );
			$replace = self::side( $pair, 'replace' );
			if ( null === $find || null === $replace || '' === trim( $find ) ) {
				return null;
			}
			$needle = strtr( $find, self::PLAIN );
			$in     = [];
			foreach ( $plain as $part => $text ) {
				foreach ( self::positions( $text, $needle ) as $at ) {
					$in[] = [ $part, $at ];
				}
			}
			if ( 1 !== \count( $in ) || 1 !== \count( self::positions( $whole, $needle ) ) ) {
				return null;
			}
			[ $part, $at ] = $in[0];
			// The same words asked for twice leave it open which answer is wanted.
			if ( isset( $swaps[ $part ][ $at ] ) ) {
				return null;
			}
			$swaps[ $part ][ $at ] = [ mb_strlen( $needle ), $replace ];
		}

		$operations = [];
		foreach ( $swaps as $part => $in_part ) {
			// From the end, so that the positions before each swap still hold.
			krsort( $in_part );
			$text  = $texts[ $part ];
			$limit = mb_strlen( $text );
			foreach ( $in_part as $at => [ $length, $replace ] ) {
				if ( $at + $length > $limit ) {
					return null;
				}
				$text  = mb_substr( $text, 0, $at ) . $replace . mb_substr( $text, $at + $length );
				$limit = $at;
			}
			$operations[] = [
				'op'   => 'text',
				'part' => $part,
				'text' => $text,
			];
		}

		return $operations;
	}

	/**
	 * One side of a pair, as plain words.
	 *
	 * @since NEXT_VERSION
	 * @param mixed  $pair Pair as sent.
	 * @param string $side `find` or `replace`.
	 * @return string|null Null when it is not text that may be swapped.
	 */
	private static function side( mixed $pair, string $side ): ?string {
		if ( ! \is_array( $pair ) || ! \is_string( $pair[ $side ] ?? null ) ) {
			return null;
		}
		// A page read for the model keeps entities such as &#8217;.
		$text = html_entity_decode( $pair[ $side ], ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		// A very long pattern does not compile. \p{C}, \p{Zl} and \p{Zp} cover new lines, zero-width and
		// direction characters. Text that is not UTF-8 fails too.
		if ( mb_strlen( $text ) > PageChanges::MAX_TEXT_LENGTH ) {
			return null;
		}

		return false === strpbrk( $text, '\\*[]`' ) && 0 === preg_match( '/[\p{C}\p{Zl}\p{Zp}]/u', $text ) ? $text : null;
	}

	/**
	 * Where text is found as whole words and whole numbers.
	 *
	 * @since NEXT_VERSION
	 * @param string $haystack Where to look.
	 * @param string $needle   What to find.
	 * @return int[] Positions, in characters.
	 */
	private static function positions( string $haystack, string $needle ): array {
		$before = preg_match( '/^[\p{L}\p{N}]/u', $needle ) ? '(?<![\p{L}\p{N}])' : '';
		$after  = preg_match( '/[\p{L}\p{N}]$/u', $needle ) ? '(?![\p{L}\p{N}])' : '';
		// So that 5 is not found in 1.5 or 5:30.
		$before .= preg_match( '/^\p{N}/u', $needle ) ? '(?<!\p{N}[.,:])' : '';
		$after  .= preg_match( '/\p{N}$/u', $needle ) ? '(?![.,:]\p{N})' : '';

		// Looked ahead, so that occurrences which overlap are all counted.
		preg_match_all( '/' . $before . '(?=' . preg_quote( $needle, '/' ) . $after . ')/u', $haystack, $found, PREG_OFFSET_CAPTURE );

		return array_map(
			static fn( array $one ): int => mb_strlen( substr( $haystack, 0, $one[1] ) ),
			$found[0]
		);
	}
}
