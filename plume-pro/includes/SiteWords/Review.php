<?php
/**
 * The steps of a change: find, judge, change, put back.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteWords;

use Plume\Extension\Pages;
use Plume\Pro\SiteSetup\SiteSetup;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What the screen's buttons and the chat tool do. The caller has checked who is asking.
 *
 * A review is `{id, version, user, created, step, kind, from, to, items, places, read, hidden,
 * ask, record, claim, claimed_at, stopped}` with `step` one of `ask`, `review`, `changing`
 * and `done`. `version` goes up when the person changes something.
 *
 * @since NEXT_VERSION
 */
final class Review {

	/**
	 * Seconds after which a question to the AI counts as left behind.
	 *
	 * @since NEXT_VERSION
	 */
	public const CLAIM_LIFE = 600;

	/**
	 * Look for a detail and keep what is found. The same search again keeps what the AI has already
	 * said, so that nothing is paid for twice.
	 *
	 * @since NEXT_VERSION
	 * @param string $kind  One of Fact::KINDS.
	 * @param string $from  The old detail, '' when not known.
	 * @param string $to    The new one, '' when not known.
	 * @param bool   $confirmed Whether the person has seen the question and gave these anyway.
	 * @return array<string, mixed>|WP_Error The review.
	 */
	public static function start( string $kind, string $from, string $to, bool $confirmed = false ): array|WP_Error {
		if ( ! in_array( $kind, Fact::KINDS, true ) ) {
			return new WP_Error( 'plume_words_kind', \__( 'Say whether it is your address, phone number or email address.', 'plume-pro' ), [ 'status' => 400 ] );
		}
		$from = Fact::clean( $from );
		$to   = Fact::clean( $to );

		return WordsStore::locked(
			static function () use ( $kind, $from, $to, $confirmed ): array|WP_Error {
				$refused = self::may_begin();
				if ( null !== $refused ) {
					return $refused;
				}
				$previous = WordsStore::review();
				// Asked again with a detail left out: the open one stands.
				if ( null !== $previous && self::already_open( $previous, $kind, $from, $to ) ) {
					return $previous;
				}
				$review = self::search( $kind, $from, $to, $confirmed );
				if ( null !== $previous && self::repeats( $review, $previous ) ) {
					if ( self::is_judging( $previous ) ) {
						return $previous;
					}
					$review = self::keep_verdicts( $review, $previous );
				}

				$review['version'] = (int) ( $previous['version'] ?? 0 ) + 1;
				WordsStore::save_review( $review );

				return $review;
			}
		);
	}

	/**
	 * Whether a request that lacks a detail is about what the person already has open.
	 *
	 * @param array<string, mixed> $previous The stored review.
	 * @param string               $kind     Kind.
	 * @param string               $from     Old, '' when left out.
	 * @param string               $to       New, '' when left out.
	 * @return bool
	 */
	private static function already_open( array $previous, string $kind, string $from, string $to ): bool {
		return ( '' === $from || '' === $to )
			&& 'review' === $previous['step']
			&& \get_current_user_id() === (int) $previous['user']
			&& $kind === $previous['kind']
			&& in_array( $from, [ '', $previous['from'] ], true )
			&& in_array( $to, [ '', $previous['to'] ], true );
	}

	/**
	 * Whether a search is the one the person already has open.
	 *
	 * @param array<string, mixed> $review   The new one.
	 * @param array<string, mixed> $previous The stored one.
	 * @return bool
	 */
	private static function repeats( array $review, array $previous ): bool {
		$of = static fn( array $one ): array => [ (int) $one['user'], $one['step'], $one['kind'], $one['from'], $one['to'] ];

		return 'review' === $review['step'] && $of( $review ) === $of( $previous );
	}

	/**
	 * Carry over what the AI said about sentences that are just as they were.
	 *
	 * @param array<string, mixed> $review   The new search.
	 * @param array<string, mixed> $previous The same search from before.
	 * @return array<string, mixed>
	 */
	private static function keep_verdicts( array $review, array $previous ): array {
		$asked = static fn( array $one ): array => [ $one['item'], $one['field'], $one['judge'] ];
		foreach ( $review['places'] as $key => $place ) {
			if ( 'unjudged' !== $place['verdict'] ) {
				continue;
			}
			foreach ( $previous['places'] as $old ) {
				if ( $asked( $old ) !== $asked( $place )
					|| 'unjudged' === $old['verdict'] || 'unjudged' === $old['reason'] ) {
					continue;
				}
				$review['places'][ $key ] = array_merge(
					$place,
					array_intersect_key( $old, array_flip( empty( $old['rewritten'] ) ? [ 'verdict', 'reason' ] : [ 'verdict', 'reason', 'edits', 'parts', 'rewritten' ] ) ),
					'person' === $old['verdict'] ? [ 'edits' => [] ] : []
				);
				break;
			}
		}

		return $review;
	}

	/**
	 * Take from the AI's list any sentence whose page has been binned or given a password since it
	 * was found.
	 *
	 * @param array<string, mixed> $review Review.
	 * @return array<string, mixed>
	 */
	private static function withdrawn( array $review ): array {
		foreach ( $review['places'] as &$place ) {
			$item = $review['items'][ $place['item'] ];
			if ( 'unjudged' !== $place['verdict'] || ! in_array( $item['kind'], [ 'post', 'seo' ], true ) ) {
				continue;
			}
			$post = \get_post( (int) $item['id'] );
			if ( null !== $post && 'trash' !== $post->post_status && '' === $post->post_password ) {
				continue;
			}
			$place['verdict'] = 'person';
			$place['reason']  = null !== $post && '' !== $post->post_password ? 'protected' : 'changed';
			$place['edits']   = [];
			$place['judge']   = null;
		}
		unset( $place );

		return $review;
	}

	/**
	 * Why no new search can replace what is there.
	 *
	 * @since NEXT_VERSION
	 * @return WP_Error|null
	 */
	public static function may_begin(): ?WP_Error {
		$review = WordsStore::review();
		if ( null !== $review && \get_current_user_id() !== (int) $review['user'] && 'done' !== $review['step'] ) {
			return WordsStore::someone_else();
		}

		return Changes::half_done( WordsStore::last_record() )
			? new WP_Error( 'plume_words_half', \__( 'The last change is only half made. Carry it on or put it back first.', 'plume-pro' ), [ 'status' => 409 ] )
			: null;
	}

	/**
	 * A review of one search, or the question to put first.
	 *
	 * @param string $kind  Kind.
	 * @param string $from  Old, cleaned.
	 * @param string $to    New, cleaned.
	 * @param bool   $confirmed As for start().
	 * @return array<string, mixed>
	 */
	private static function search( string $kind, string $from, string $to, bool $confirmed ): array {
		$review  = [
			'id'         => \wp_generate_uuid4(),
			'version'    => 0,
			'user'       => \get_current_user_id(),
			'created'    => time(),
			'step'       => 'ask',
			'kind'       => $kind,
			'from'       => $from,
			'to'         => $to,
			'items'      => [],
			'places'     => [],
			'read'       => [
				'texts'   => 0,
				'stopped' => '',
				'unread'  => 0,
			],
			'hidden'     => false,
			'ask'        => [
				'problem'    => '',
				'field'      => '',
				'candidates' => [],
			],
			'record'     => '',
			'claim'      => '',
			'claimed_at' => 0,
			'stopped'    => '',
		];
		$problem = '' === $from ? null : Fact::problem( $kind, $from );
		if ( '' === $from || null !== $problem ) {
			$review['ask'] = [
				'field'      => 'from',
				'problem'    => (string) $problem,
				'candidates' => Finder::candidates( $kind ),
			];

			return $review;
		}
		$problem = '' === $to ? '' : Fact::problem( $kind, $to );
		if ( '' === $to || null !== $problem ) {
			$review['ask'] = [
				'field'      => 'to',
				'problem'    => (string) $problem,
				'candidates' => [],
			];

			return $review;
		}
		if ( Fact::key( $kind, $from ) === Fact::key( $kind, $to ) ) {
			$review['ask']['field']   = 'to';
			$review['ask']['problem'] = \__( 'The old and the new one are the same.', 'plume-pro' );

			return $review;
		}

		if ( Fact::ADDRESS === $kind ) {
			$old = Fact::address( $from );
			$new = Fact::address( $to );
			// Typed without its postcode: the site usually writes it beside the line.
			if ( '' === $old['postcode'] && '' !== $new['postcode'] ) {
				$from = self::with_postcode( $from, $old );
				$old  = Fact::address( $from );
			}
			if ( ! $confirmed && '' !== $old['postcode'] && '' === $new['postcode'] ) {
				$review['from']           = $from;
				$review['ask']['field']   = 'to';
				$review['ask']['problem'] = \__( 'Is there a postcode for the new address?', 'plume-pro' );

				return $review;
			}
		}

		$found = ( new Finder( new Matcher( $kind, $from, $to ) ) )->run();

		$review         = array_merge( $review, $found );
		$review['from'] = $from;
		if ( [] === $found['places'] && ! $found['hidden'] ) {
			$review['ask'] = [
				'field'      => 'from',
				'problem'    => \__( 'That was not found on your site.', 'plume-pro' ),
				'candidates' => array_values( array_filter( Finder::candidates( $kind ), static fn( string $value ): bool => Fact::key( $kind, $value ) !== Fact::key( $kind, $from ) ) ),
			];

			return $review;
		}
		$review['step'] = 'review';

		return $review;
	}

	/**
	 * The old address with the postcode the site writes after it.
	 *
	 * @param string               $from  Old address.
	 * @param array<string, mixed> $parts Its parts.
	 * @return string
	 */
	private static function with_postcode( string $from, array $parts ): string {
		$line     = Fact::key( Fact::ADDRESS, $parts['number'] . ' ' . $parts['street'] );
		$matching = [];
		foreach ( Finder::candidates( Fact::ADDRESS ) as $value ) {
			$other = Fact::address( $value );
			if ( '' !== $other['postcode'] && Fact::key( Fact::ADDRESS, $other['number'] . ' ' . $other['street'] ) === $line ) {
				$matching[ strtoupper( str_replace( ' ', '', $other['postcode'] ) ) ] = $other['postcode'];
			}
		}

		return 1 === count( $matching ) ? $from . ', ' . reset( $matching ) : $from;
	}

	/**
	 * Ask the AI about the next sentences, or leave them all for the person to tick.
	 *
	 * The request is claimed before it is sent, so that a second press never pays twice.
	 *
	 * @since NEXT_VERSION
	 * @param int  $version Version the person saw.
	 * @param bool $skip    Whether to check nothing and leave every sentence unticked.
	 * @return array<string, mixed>|WP_Error The review. `stopped` says why judging stopped.
	 */
	public static function judge( int $version, bool $skip = false ): array|WP_Error {
		$claim = \wp_generate_uuid4();
		$begun = WordsStore::locked(
			static function () use ( $version, $skip, $claim ): array|WP_Error {
				$review = WordsStore::review_for_change( $version );
				if ( $review instanceof WP_Error || 'review' !== $review['step'] ) {
					return $review instanceof WP_Error ? $review : WordsStore::stale();
				}
				if ( $skip ) {
					foreach ( $review['places'] as &$place ) {
						if ( 'unjudged' === $place['verdict'] ) {
							$place['verdict'] = 'leave';
							$place['reason']  = 'unjudged';
						}
					}
					unset( $place );
					++$review['version'];
					WordsStore::save_review( $review );

					return [ $review, [] ];
				}
				if ( self::is_judging( $review ) ) {
					return [ $review, [] ];
				}
				$checked = self::withdrawn( $review );
				$batch   = Judge::batch( $checked['places'] );
				if ( $checked !== $review ) {
					$review = $checked;
					WordsStore::save_review( $review );
				}
				if ( [] === $batch ) {
					return [ $review, [] ];
				}
				$review['claim']      = $claim;
				$review['claimed_at'] = time();
				$review['stopped']    = '';
				WordsStore::save_review( $review );

				return [ $review, $batch ];
			}
		);
		if ( $begun instanceof WP_Error ) {
			return $begun;
		}
		[ $review, $batch ] = $begun;
		if ( [] === $batch ) {
			return $review;
		}

		try {
			$answer = Judge::ask( $review, $batch );
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			\error_log( '[Plume Pro] Checking sentences failed: ' . $e->getMessage() );
			$answer = [
				'code'    => 'connection_failed',
				'message' => \__( 'The AI could not be reached. Please try again.', 'plume-pro' ),
			];
		}

		// The answer has been paid for, so it waits for the lock.
		return WordsStore::locked(
			static function () use ( $review, $batch, $claim, $answer ): array|WP_Error {
				$now = WordsStore::review();
				if ( null === $now || $now['id'] !== $review['id'] || $now['claim'] !== $claim ) {
					return $now ?? WordsStore::none();
				}
				$now['claim'] = '';
				if ( isset( $answer['answer'] ) ) {
					$now = Judge::apply( $now, $batch, (array) $answer['answer'] );
				} else {
					$now['stopped'] = (string) ( $answer['message'] ?? '' );
					if ( Pages::uses_credits() && SiteSetup::may_have_charged( $answer ) ) {
						$now['stopped'] .= ' ' . \__( 'It may still have used some credits.', 'plume-pro' );
					}
					// Paid for and unreadable: those are the person's, rather than paid for again.
					if ( 'no_answer' === ( $answer['code'] ?? '' ) && (int) ( $answer['credits'] ?? 0 ) > 0 ) {
						$now = Judge::apply( $now, $batch, [] );
					}
				}
				WordsStore::save_review( $now );

				return $now;
			},
			true
		);
	}

	/**
	 * Whether a question to the AI is under way.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $review Review.
	 * @return bool
	 */
	public static function is_judging( array $review ): bool {
		return '' !== $review['claim'] && (int) $review['claimed_at'] > time() - self::CLAIM_LIFE;
	}

	/**
	 * Change the ticked places, a few items at a time. Once begun, the ticks are kept and further
	 * calls carry on until all are done.
	 *
	 * @since NEXT_VERSION
	 * @param int      $version Version the person saw.
	 * @param string[] $ticks   Place keys.
	 * @return array<string, mixed>|WP_Error The review.
	 */
	public static function change( int $version, array $ticks ): array|WP_Error {
		return WordsStore::locked(
			static function () use ( $version, $ticks ): array|WP_Error {
				$review = WordsStore::review_for_change( $version );
				if ( $review instanceof WP_Error || ! in_array( $review['step'], [ 'review', 'changing' ], true ) ) {
					return $review instanceof WP_Error ? $review : WordsStore::stale();
				}
				$record = self::record_of( $review );
				if ( null === $record ) {
					if ( Changes::half_done( WordsStore::last_record() ) ) {
						return self::may_begin() ?? WordsStore::stale();
					}
					$record = Changes::record( $review, $ticks );
					if ( null === $record ) {
						return new WP_Error( 'plume_words_nothing', \__( 'Tick the places to change first.', 'plume-pro' ), [ 'status' => 400 ] );
					}
					if ( ! WordsStore::save_record( $record ) ) {
						return self::not_stored();
					}
					$review['record'] = $record['id'];
					$review['step']   = 'changing';
					WordsStore::save_review( $review );
				}
				if ( $record['back'] ) {
					return WordsStore::stale();
				}
				if ( ! Changes::step( $record ) ) {
					return self::not_stored();
				}
				$review['step'] = Changes::half_done( $record ) ? 'changing' : 'done';
				WordsStore::save_review( $review );

				return $review;
			}
		);
	}

	/**
	 * Put a change back, a few items at a time.
	 *
	 * @since NEXT_VERSION
	 * @param string $id Record.
	 * @return array<string, mixed>|WP_Error The record.
	 */
	public static function put_back( string $id ): array|WP_Error {
		return WordsStore::locked(
			static function () use ( $id ): array|WP_Error {
				$record = self::find_record( $id );
				if ( null === $record ) {
					return WordsStore::none();
				}
				if ( ! self::may_undo( $record ) ) {
					return WordsStore::someone_else();
				}
				if ( ! Changes::step_back( $record ) ) {
					return self::not_stored();
				}
				$review = WordsStore::review();
				if ( null !== $review && $review['record'] === $id && ! Changes::half_done( $record ) ) {
					WordsStore::delete_review();
				}

				return $record;
			}
		);
	}

	/**
	 * Tick or untick a place the person changes themselves.
	 *
	 * @since NEXT_VERSION
	 * @param int    $version Version the person saw.
	 * @param string $key     Place.
	 * @param bool   $done    Whether it is done.
	 * @return array<string, mixed>|WP_Error The review.
	 */
	public static function mark( int $version, string $key, bool $done ): array|WP_Error {
		return WordsStore::locked(
			static function () use ( $version, $key, $done ): array|WP_Error {
				$review = WordsStore::review_for_change( $version );
				if ( $review instanceof WP_Error || ! isset( $review['places'][ $key ] ) ) {
					return $review instanceof WP_Error ? $review : WordsStore::stale();
				}
				$review['places'][ $key ]['done'] = $done;
				WordsStore::save_review( $review );

				return $review;
			}
		);
	}

	/**
	 * Drop the open review. What was changed stays, and can still be put back.
	 *
	 * @since NEXT_VERSION
	 * @return true|WP_Error
	 */
	public static function forget(): bool|WP_Error {
		return WordsStore::locked(
			static function (): bool|WP_Error {
				$review = WordsStore::review();
				if ( null === $review ) {
					return true;
				}
				if ( \get_current_user_id() !== (int) $review['user'] && ! self::may_undo(
					[
						'user'    => 0,
						'entries' => array_values( $review['items'] ),
					]
				) ) {
					return WordsStore::someone_else();
				}
				if ( Changes::half_done( self::record_of( $review ) ) ) {
					return self::may_begin() ?? WordsStore::stale();
				}
				WordsStore::delete_review();

				return true;
			}
		);
	}

	/**
	 * Whether this person may undo somebody's change: their own, or one whose every item they could
	 * have changed.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $record Record.
	 * @return bool
	 */
	public static function may_undo( array $record ): bool {
		if ( \get_current_user_id() === (int) $record['user'] ) {
			return true;
		}
		foreach ( $record['entries'] as $entry ) {
			$may = match ( $entry['kind'] ) {
				'post', 'seo' => \current_user_can( 'edit_post', (int) $entry['id'] ),
				'option'      => \current_user_can( 'manage_options' ),
				'widget'      => \current_user_can( 'edit_theme_options' ),
				default       => true,
			};
			if ( ! $may ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The record of this review's change.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $review Review.
	 * @return array<string, mixed>|null
	 */
	public static function record_of( array $review ): ?array {
		return '' === $review['record'] ? null : self::find_record( $review['record'] );
	}

	/**
	 * One record.
	 *
	 * @param string $id Record.
	 * @return array<string, mixed>|null
	 */
	private static function find_record( string $id ): ?array {
		foreach ( WordsStore::records() as $record ) {
			if ( $record['id'] === $id ) {
				return $record;
			}
		}

		return null;
	}

	/**
	 * The error when the record cannot be kept, so nothing further was changed.
	 *
	 * @return WP_Error
	 */
	private static function not_stored(): WP_Error {
		return new WP_Error( 'plume_words_store', \__( 'Your site could not keep a note of the change, so nothing more was changed.', 'plume-pro' ), [ 'status' => 500 ] );
	}
}
