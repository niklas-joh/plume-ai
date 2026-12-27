<?php
/**
 * Which sentences with an old address should change, and how.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteWords;

use Plume\Extension\Content;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One question to the AI about a batch of sentences, and the checks its answer passes before any
 * of it is shown. The answer can tick, untick or rewrite a sentence already found. It can never add
 * a place, a link, a tag or a number.
 *
 * @since NEXT_VERSION
 */
final class Judge {

	/**
	 * Most sentences in one question.
	 *
	 * @since NEXT_VERSION
	 */
	public const PLACES = 25;

	/**
	 * Longest answer the question allows for, in tokens.
	 */
	private const ANSWER_ROOM = 2300;

	/**
	 * Tokens in the request that are not the sentences: task, schema, change JSON.
	 */
	private const REQUEST_BASE = 2300;

	/**
	 * Tokens of an answer beside the sentence written again.
	 */
	private const ANSWER_ROW = 40;

	/**
	 * Fixed tokens per place for page, date and key fields in the request JSON.
	 */
	private const BYTES_PER_PLACE = 80;

	/**
	 * Why the AI left a sentence or passed it to the person.
	 */
	private const REASONS = [ 'history', 'other_place', 'directions', 'not_sure' ];

	/**
	 * Instructions.
	 */
	private const TASK = 'A business on this website has moved. `change` gives its old and new address. Each item in `places` is one sentence found on the site that mentions the old address or street, with the sentence before and after it, the page it is on and the date. Decide for each one, by its number `n`:
- "change": the sentence says where the business is now, so the new address goes in. Use this for contact details, footers, opening times and invitations to visit.
- "rewrite": as "change", but swapping the address alone would leave the sentence wrong, for example it says something about the old street that is not true of the new one. Give the whole sentence again in `rewrite`, changed as little as possible. Keep every HTML tag exactly as it is and in the same order. Add no link, number, address or claim that is not in `change`.
- "leave": the old address is right as it stands. `reason` is "history" for something that happened there, or "other_place" for somewhere that is not this business.
- "person": only the business can write it. `reason` is "directions" for directions, parking or landmarks, or "not_sure".
Answer for every number.';

	/**
	 * The next places to ask about.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, array<string, mixed>> $places Places of a review.
	 * @return string[] Place keys.
	 */
	public static function batch( array $places ): array {
		$batch = [];
		$room  = self::ANSWER_ROOM;
		foreach ( $places as $key => $place ) {
			if ( 'unjudged' !== $place['verdict'] ) {
				continue;
			}
			// Room for every sentence written again, half as long again.
			$needs = self::ANSWER_ROW + (int) ceil( min( Finder::MAX_SENTENCE, strlen( $place['judge']['sentence'] ) ) / 2 );
			if ( [] !== $batch && ( $needs > $room || count( $batch ) >= self::PLACES ) ) {
				break;
			}
			$room   -= $needs;
			$batch[] = (string) $key;
		}

		return $batch;
	}

	/**
	 * About how many credits judging everything left would use.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, array<string, mixed>> $places Places of a review.
	 * @return int 0 when there is nothing to ask.
	 */
	public static function estimate( array $places ): int {
		$credits = 0.0;
		while ( [] !== ( $batch = self::batch( $places ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Each batch is taken off in turn.
			$bytes = 0;
			foreach ( $batch as $key ) {
				$judge  = $places[ $key ]['judge'];
				$bytes += strlen( $judge['sentence'] . $judge['before'] . $judge['after'] ) + self::BYTES_PER_PLACE;
				unset( $places[ $key ] );
			}
			// bytes/3 converts UTF-8 bytes to tokens; 2.1/2000 is the managed service's input credit rate.
			$credits += ( self::REQUEST_BASE + $bytes / 3 + self::ANSWER_ROW * count( $batch ) ) * 2.1 / 2000;
		}

		return (int) ceil( $credits );
	}

	/**
	 * Ask about a batch.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $review Review.
	 * @param string[]             $batch  Place keys.
	 * @return array<string, mixed> `answer`, rows by number, and `credits`; or a refusal with `code`.
	 */
	public static function ask( array $review, array $batch ): array {
		$sent    = [];
		$numbers = [];
		foreach ( $batch as $key ) {
			$place     = $review['places'][ $key ];
			$item      = $review['items'][ $place['item'] ];
			$number    = (int) substr( $key, 1 );
			$numbers[] = $number;
			$sent[]    = [
				'n'        => $number,
				'page'     => $item['title'],
				'date'     => (string) ( $item['date'] ?? '' ),
				'before'   => mb_strcut( $place['judge']['before'], 0, Finder::MAX_SENTENCE ),
				'sentence' => mb_strcut( $place['judge']['sentence'], 0, Finder::MAX_SENTENCE ),
				'after'    => mb_strcut( $place['judge']['after'], 0, Finder::MAX_SENTENCE ),
			];
		}

		return Content::ask(
			[
				'task'       => self::TASK,
				'data'       => [
					'change' => [
						'old' => $review['from'],
						'new' => $review['to'],
					],
					'places' => $sent,
				],
				'max_tokens' => 2500,
				'schema'     => [
					'type'       => 'object',
					'properties' => [
						'places' => [
							'type'  => 'array',
							'items' => [
								'type'       => 'object',
								'properties' => [
									'n'       => [ 'type' => 'integer' ],
									'verdict' => [
										'type' => 'string',
										'enum' => [ 'change', 'rewrite', 'leave', 'person' ],
									],
									'reason'  => [
										'type' => 'string',
										'enum' => self::REASONS,
									],
									'rewrite' => [ 'type' => 'string' ],
								],
								'required'   => [ 'n', 'verdict' ],
							],
						],
					],
					'required'   => [ 'places' ],
				],
				'check'      => static fn( array $input ) => self::rows( $input, $numbers ),
			]
		);
	}

	/**
	 * The rows of an answer that can be read. A bad row costs that sentence its answer, never the
	 * whole batch, which has been paid for.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $input   The answer.
	 * @param int[]                $numbers The numbers asked about.
	 * @return array<int, array<string, string>>|WP_Error An error only when no row can be read.
	 */
	public static function rows( array $input, array $numbers ): array|WP_Error {
		$rows  = [];
		$twice = [];
		foreach ( (array) ( $input['places'] ?? [] ) as $row ) {
			$number = is_array( $row ) && is_numeric( $row['n'] ?? null ) ? (int) $row['n'] : 0;
			if ( ! in_array( $number, $numbers, true ) || ! in_array( $row['verdict'] ?? '', [ 'change', 'rewrite', 'leave', 'person' ], true ) ) {
				continue;
			}
			if ( isset( $rows[ $number ] ) ) {
				$twice[] = $number;
				continue;
			}
			$rows[ $number ] = [
				'verdict' => (string) $row['verdict'],
				'reason'  => in_array( $row['reason'] ?? '', self::REASONS, true ) ? (string) $row['reason'] : 'not_sure',
				'rewrite' => is_string( $row['rewrite'] ?? null ) ? $row['rewrite'] : '',
			];
		}
		$rows = array_diff_key( $rows, array_flip( $twice ) );

		return [] === $rows ? new WP_Error( 'plume_words_answer', 'No place could be read from the answer.' ) : $rows;
	}

	/**
	 * Put the answer on the places asked about.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed>              $review Review.
	 * @param string[]                          $batch  Place keys asked about.
	 * @param array<int, array<string, string>> $rows   From rows(). Empty when no answer came.
	 * @return array<string, mixed> The review.
	 */
	public static function apply( array $review, array $batch, array $rows ): array {
		$matcher = new Matcher( $review['kind'], $review['from'], $review['to'] );
		foreach ( $batch as $key ) {
			if ( 'unjudged' !== ( $review['places'][ $key ]['verdict'] ?? '' ) ) {
				continue;
			}
			$place = $review['places'][ $key ];
			$row   = $rows[ (int) substr( $key, 1 ) ] ?? [
				'verdict' => 'person',
				'reason'  => 'not_sure',
				'rewrite' => '',
			];

			$place['verdict'] = $row['verdict'];
			$place['reason']  = in_array( $row['verdict'], [ 'leave', 'person' ], true ) ? $row['reason'] : '';
			if ( 'rewrite' === $row['verdict'] ) {
				$sentence = $place['judge']['sentence'];
				$rewrite  = $place['judge']['rewrite'] ? self::guard( $sentence, $row['rewrite'], $review, $matcher ) : null;
				if ( null === $rewrite ) {
					$place['verdict'] = 'person';
					$place['reason']  = 'not_sure';
				} else {
					$place['edits']     = [ [ $place['judge']['at'], $sentence, $rewrite ] ];
					$place['parts']     = [
						[
							'o' => self::words( $sentence ),
							'n' => self::words( $rewrite ),
						],
					];
					$place['rewritten'] = true;
				}
			}
			if ( 'person' === $place['verdict'] ) {
				$place['edits'] = [];
			}
			$review['places'][ $key ] = $place;
		}

		return $review;
	}

	/**
	 * A sentence written again, when it holds nothing the old one and the new address do not.
	 *
	 * @since NEXT_VERSION
	 * @param string               $sentence As stored.
	 * @param string               $rewrite  From the AI.
	 * @param array<string, mixed> $review   Review.
	 * @param Matcher              $matcher  For its old address.
	 * @return string|null As it would be stored, or null when it may not be used.
	 */
	public static function guard( string $sentence, string $rewrite, array $review, Matcher $matcher ): ?string {
		$tags    = static function ( string $html ): array {
			preg_match_all( '~<[^>]*>~', $html, $found );

			return $found[0];
		};
		$rewrite = trim( $rewrite );
		if ( '' === $rewrite || 1 !== preg_match( '//u', $rewrite ) || $tags( $sentence ) !== $tags( $rewrite ) ) {
			return null;
		}
		$between = implode( ' ', (array) preg_split( '~<[^>]*>~', $rewrite ) );
		if ( 1 === preg_match( '/[<>\[\]{}]|--|[\x00-\x08\x0B\x0C\x0E-\x1F]/', $between ) ) {
			return null;
		}
		$old   = self::words( $sentence );
		$new   = self::words( $rewrite );
		$known = $old . ' ' . $review['to'];
		foreach ( [ '/[0-9]+/', '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+/', '~(?:https?://|www\.)\S+|[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)*\.\p{L}{2,}~iu' ] as $pattern ) {
			preg_match_all( $pattern, $new, $in_new );
			preg_match_all( $pattern, $known, $in_known );
			if ( [] !== array_udiff( $in_new[0], $in_known[0], 'strcasecmp' ) ) {
				return null;
			}
		}
		$street = Fact::address( $review['to'] )['street'];
		if ( mb_strlen( $new ) > 1.5 * mb_strlen( $old ) || false === mb_stripos( $new, $street )
			|| [] !== array_filter( $matcher->find( $new ), static fn( array $hit ): bool => 'line' === $hit['what'] ) ) {
			return null;
		}

		// A bare `&` would be read as the start of an entity.
		return (string) preg_replace( '/&(?!#?[A-Za-z0-9]+;)/', '&amp;', $rewrite );
	}

	/**
	 * The readable words of a piece of HTML.
	 *
	 * @param string $html Piece.
	 * @return string
	 */
	private static function words( string $html ): string {
		return trim( html_entity_decode( \wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}
}
