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
 * @since NEXT_VERSION
 */
final class ProseDraft {

	/**
	 * Fewest words a reply with a Markdown heading needs to count as a post.
	 *
	 * Provisional: to be set from the figures the baseline run in
	 * /mnt/project-files/wave-plans/tool-call-reliability/baseline-run.md produces, never from a guess.
	 *
	 * @since NEXT_VERSION
	 */
	public const MIN_WORDS_WITH_HEADING = 40;

	/**
	 * Fewest words a reply with no heading needs to count as a post.
	 *
	 * Provisional: to be set from the figures the baseline run in
	 * /mnt/project-files/wave-plans/tool-call-reliability/baseline-run.md produces, never from a guess.
	 *
	 * @since NEXT_VERSION
	 */
	public const MIN_WORDS_LONG = 150;

	/**
	 * Fewest paragraphs a reply with no heading needs to count as a post.
	 *
	 * Provisional: to be set from the figures the baseline run in
	 * /mnt/project-files/wave-plans/tool-call-reliability/baseline-run.md produces, never from a guess.
	 *
	 * @since NEXT_VERSION
	 */
	public const MIN_PARAGRAPHS = 3;

	/**
	 * Longest lead-in or trailing question that is dropped, in characters.
	 *
	 * @since NEXT_VERSION
	 */
	private const FRAME_MAX = 200;

	/**
	 * Longest line that can serve as a title, in characters.
	 *
	 * @since NEXT_VERSION
	 */
	private const TITLE_LINE_MAX = 100;

	/**
	 * Longest title cut from a first sentence, in characters.
	 *
	 * @since NEXT_VERSION
	 */
	private const TITLE_CUT = 60;

	/**
	 * Whether a reply is shaped like a post rather than a conversational answer.
	 *
	 * Either a Markdown heading and enough words, or enough words and enough paragraphs.
	 * Length alone never qualifies. A malformed (invalid UTF-8) reply counts as zero words,
	 * so nothing is staged.
	 *
	 * @since NEXT_VERSION
	 * @param string $text The reply text.
	 * @return bool
	 */
	public static function looks_like_article( string $text ): bool {
		// Bound the tag match so a very long reply full of unclosed '<' cannot make the scan quadratic.
		$plain = (string) preg_replace( '/<[^>]{0,500}>/u', ' ', $text );
		$words = self::count_words( $plain );
		if ( 0 === $words ) {
			return false;
		}

		if ( 1 === preg_match( '/^\s{0,3}#{1,6}\s+\S/mu', $plain ) && $words >= self::MIN_WORDS_WITH_HEADING ) {
			return true;
		}

		return $words >= self::MIN_WORDS_LONG && self::count_paragraphs( $plain ) >= self::MIN_PARAGRAPHS;
	}

	/**
	 * Split a reply into a post title and a Markdown body.
	 *
	 * Drops a short lead-in ending in a colon and a short trailing question, then takes the
	 * title from a Markdown heading, else from a short first line, else from the first sentence.
	 * The caller sanitises the title. The body stays Markdown.
	 *
	 * @since NEXT_VERSION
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
	 * @since NEXT_VERSION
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
	 * Count blank line separated blocks that hold at least one word.
	 *
	 * @since NEXT_VERSION
	 * @param string $text Text with inline HTML already removed.
	 * @return int
	 */
	private static function count_paragraphs( string $text ): int {
		$count = 0;
		foreach ( self::blocks( $text ) as $block ) {
			if ( self::count_words( $block ) > 0 ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Split a text into blocks separated by a blank line.
	 *
	 * @since NEXT_VERSION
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
	 * @since NEXT_VERSION
	 * @param string $block One block.
	 * @return bool
	 */
	private static function is_lead_in( string $block ): bool {
		return mb_strlen( $block ) <= self::FRAME_MAX && str_ends_with( $block, ':' );
	}

	/**
	 * Whether a block is a short closing question such as "Would you like me to adjust the tone?".
	 *
	 * @since NEXT_VERSION
	 * @param string $block One block.
	 * @return bool
	 */
	private static function is_trailing_question( string $block ): bool {
		return mb_strlen( $block ) <= self::FRAME_MAX && str_ends_with( $block, '?' );
	}

	/**
	 * Whether a line is short and unfinished enough to be a title.
	 *
	 * @since NEXT_VERSION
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
	 * @since NEXT_VERSION
	 * @param string[] $lines Every line of the body.
	 * @param int      $index Line to remove.
	 * @return string
	 */
	private static function without_line( array $lines, int $index ): string {
		unset( $lines[ $index ] );
		return trim( implode( "\n", $lines ) );
	}
}
