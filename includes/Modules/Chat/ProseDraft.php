<?php
/**
 * Recognises a post written as plain chat text and splits it into a title and a body.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure helper for case 1c of the terminal state guard.
 *
 * No WordPress function is called other than `__()`, so the plain PHP verifier can load it.
 * Inline HTML is removed with a regular expression rather than PHP's tag stripper, which the
 * coding standard would replace with a WordPress function.
 *
 * @since 2.5.0
 */
final class ProseDraft {

	/**
	 * Fewest prose words a reply needs to count as a post.
	 *
	 * Set from replies measured on Claude Sonnet 4.6 for #1604 (fixtures `measured-*.txt` in
	 * `tests/fixtures/chat-terminal-guard/`). Topic ideas and clarifying questions held 53 to 80
	 * prose words, real posts 313 to 382. Measured on one model, so a value for that model, not a proof.
	 *
	 * @since NEXT_VERSION
	 */
	public const MIN_PROSE_WORDS = 150;

	/**
	 * Fewest prose paragraphs a reply needs to count as a post.
	 *
	 * Set from the same measurements: real posts held 8 and 9, topic ideas 1 to 3 (which the
	 * word count already rejects).
	 *
	 * @since NEXT_VERSION
	 */
	public const MIN_PROSE_PARAGRAPHS = 3;

	/**
	 * Fewest words a run of prose lines needs to count as a paragraph.
	 *
	 * @since NEXT_VERSION
	 */
	public const MIN_PARAGRAPH_WORDS = 15;

	/**
	 * Longest reply read, in characters. A longer reply is judged on its first part, which keeps the work bounded.
	 *
	 * @since NEXT_VERSION
	 */
	private const MAX_INPUT_CHARS = 60000;

	/**
	 * Longest lead-in or trailing question that is dropped, in characters.
	 *
	 * @since 2.5.0
	 */
	private const FRAME_MAX = 200;

	/**
	 * Longest line that can serve as a title, in characters.
	 *
	 * @since 2.5.0
	 */
	private const TITLE_LINE_MAX = 100;

	/**
	 * Longest title cut from a first sentence, in characters.
	 *
	 * @since 2.5.0
	 */
	private const TITLE_CUT = 60;

	/**
	 * Whether a reply is shaped like a post rather than a conversational answer.
	 *
	 * Counts prose only: words on lines that are not a heading, list item (or its indented
	 * continuation, also after blank lines), table row, rule, blockquote, indented code or fenced
	 * code. A post needs enough prose words in enough prose paragraphs. Headings are not tested,
	 * because every post and every list of ideas measured had them. A lazy continuation line (an
	 * unindented line directly after a list item) is read as prose. A post made mostly of list
	 * items scores low and is not recognised, which is a miss, never a false draft. A malformed
	 * (invalid UTF-8) reply returns false, so nothing is staged.
	 *
	 * @since 2.5.0
	 * @param string $text The reply text.
	 * @return bool
	 */
	public static function looks_like_article( string $text ): bool {
		// mb_substr() quietly swaps invalid bytes for '?', so check the bytes first and fail closed.
		if ( 1 !== preg_match( '//u', $text ) ) {
			return false;
		}
		$capped = mb_substr( $text, 0, self::MAX_INPUT_CHARS );
		// Bound the tag match so a very long reply full of unclosed '<' cannot make the scan quadratic.
		$plain = preg_replace( '/<[^>]{0,500}>/u', ' ', $capped );
		if ( null === $plain ) {
			return false;
		}
		$lines = preg_split( '/\R/u', $plain );
		if ( false === $lines ) {
			return false;
		}

		$words      = 0;
		$paragraphs = 0;
		$run        = 0;
		$in_code    = false;
		$in_list    = false;

		foreach ( $lines as $line ) {
			if ( 1 === preg_match( '/^\s{0,3}(?:```|~~~)/u', $line ) ) {
				$in_code     = ! $in_code;
				$paragraphs += $run >= self::MIN_PARAGRAPH_WORDS ? 1 : 0;
				$run         = 0;
				continue;
			}
			if ( $in_code || '' === trim( $line ) ) {
				$paragraphs += $run >= self::MIN_PARAGRAPH_WORDS ? 1 : 0;
				$run         = 0;
				continue;
			}

			$is_list_item = 1 === preg_match( '/^\s*(?:[-*+]|\d{1,3}[.)])\s+\S/u', $line );
			$continues    = $in_list && ! $is_list_item && 1 === preg_match( '/^(?:\s{2,}|\t)/u', $line );
			if ( $is_list_item ) {
				$in_list = true;
			} elseif ( ! $continues ) {
				$in_list = false;
			}

			if ( $is_list_item || $continues || self::is_non_prose_line( $line ) ) {
				$paragraphs += $run >= self::MIN_PARAGRAPH_WORDS ? 1 : 0;
				$run         = 0;
				continue;
			}

			$line_words = self::count_words( $line );
			$words     += $line_words;
			$run       += $line_words;
		}
		$paragraphs += $run >= self::MIN_PARAGRAPH_WORDS ? 1 : 0;

		return $words >= self::MIN_PROSE_WORDS && $paragraphs >= self::MIN_PROSE_PARAGRAPHS;
	}

	/**
	 * Split a reply into a post title and a Markdown body.
	 *
	 * Drops a short lead-in ending in a colon and a short trailing question, then takes the
	 * title from a Markdown heading, else from a short first line, else from the first sentence.
	 * The caller sanitises the title. The body stays Markdown.
	 *
	 * @since 2.5.0
	 * @param string $text The reply text.
	 * @return array{title: string, body: string}
	 */
	public static function split( string $text ): array {
		$blocks = self::blocks( $text );

		if ( count( $blocks ) > 1 && self::is_lead_in( $blocks[0] ) ) {
			array_shift( $blocks );
		}
		if ( count( $blocks ) > 1 && self::is_trailing_question( $blocks[ count( $blocks ) - 1 ] ) ) {
			array_pop( $blocks );
		}

		$body  = trim( implode( "\n\n", $blocks ) );
		$lines = preg_split( '/\R/u', $body );
		$lines = false === $lines ? [ $body ] : $lines;
		$title = '';

		// The first non blank line decides the title.
		$first = '';
		$i     = 0; // Defined before the loop so $i is available if the loop body never executes.
		foreach ( $lines as $i => $line ) {
			if ( '' !== trim( $line ) ) {
				$first = trim( $line );
				break;
			}
		}

		if ( '' !== $first ) {
			if ( 1 === preg_match( '/^#{1,6}\s+(\S.*)$/u', $first, $m ) ) {
				$title = trim( str_replace( '**', '', trim( $m[1], "# \t" ) ) );
				$body  = self::without_line( $lines, $i );
			} elseif ( self::is_title_line( $first ) ) {
				$title = $first;
				$body  = self::without_line( $lines, $i );
			} else {
				$sentences = preg_split( '/(?<=[.!?])\s+/u', $first, 2 );
				$title     = trim( false === $sentences ? $first : $sentences[0] );
				if ( mb_strlen( $title ) > self::TITLE_CUT ) {
					$title = rtrim( mb_substr( $title, 0, self::TITLE_CUT ) ) . '…';
				}
			}
		}

		if ( '' === trim( $title ) ) {
			$title = \__( 'Untitled post', 'plume' );
		}

		return [
			'title' => $title,
			'body'  => $body,
		];
	}

	/**
	 * Count the words of a text: tokens that hold at least one letter or digit.
	 *
	 * @since 2.5.0
	 * @param string $text Text with inline HTML already removed.
	 * @return int
	 */
	private static function count_words( string $text ): int {
		$tokens = preg_split( '/\s+/u', trim( $text ), -1, PREG_SPLIT_NO_EMPTY );
		if ( false === $tokens ) {
			return 0;
		}
		$count = 0;
		foreach ( $tokens as $token ) {
			if ( 1 === preg_match( '/[\p{L}\p{N}]/u', $token ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Whether a line is a heading, rule, table row, blockquote or indented code.
	 *
	 * @since NEXT_VERSION
	 * @param string $line One line.
	 * @return bool
	 */
	private static function is_non_prose_line( string $line ): bool {
		return 1 === preg_match( '/^(?:\s{0,3}#{1,6}\s|\s{0,3}([-*_])(?:\s*\1){2,}\s*$|\s*\||\s{0,3}>|(?: {4}|\t))/u', $line );
	}

	/**
	 * Split a text into blocks separated by a blank line.
	 *
	 * @since 2.5.0
	 * @param string $text Text to split.
	 * @return string[]
	 */
	private static function blocks( string $text ): array {
		$blocks = preg_split( '/\R\s*\R/u', trim( $text ) );
		if ( false === $blocks ) {
			return [];
		}
		return array_values(
			array_filter(
				array_map( 'trim', $blocks ),
				static fn( string $block ): bool => '' !== $block
			)
		);
	}

	/**
	 * Whether a block is a short introduction such as "Here is your post:".
	 *
	 * @since 2.5.0
	 * @param string $block One block.
	 * @return bool
	 */
	private static function is_lead_in( string $block ): bool {
		return mb_strlen( $block ) <= self::FRAME_MAX && str_ends_with( $block, ':' );
	}

	/**
	 * Whether a block is a short closing question such as "Would you like me to adjust the tone?".
	 *
	 * @since 2.5.0
	 * @param string $block One block.
	 * @return bool
	 */
	private static function is_trailing_question( string $block ): bool {
		return mb_strlen( $block ) <= self::FRAME_MAX && str_ends_with( $block, '?' );
	}

	/**
	 * Whether a line is short and unfinished enough to be a title.
	 *
	 * @since 2.5.0
	 * @param string $line A trimmed line.
	 * @return bool
	 */
	private static function is_title_line( string $line ): bool {
		return mb_strlen( $line ) <= self::TITLE_LINE_MAX
			&& 1 !== preg_match( '/[.!?:]$/u', $line );
	}

	/**
	 * Rebuild the body without one line.
	 *
	 * @since 2.5.0
	 * @param string[] $lines Every line of the body.
	 * @param int      $index Line to remove.
	 * @return string
	 */
	private static function without_line( array $lines, int $index ): string {
		unset( $lines[ $index ] );
		return trim( implode( "\n", $lines ) );
	}
}
