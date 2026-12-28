<?php
/**
 * What the screen and the cards are told about a change.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteWords;

use Plume\Extension\Content;
use Plume\Extension\Pages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns a stored review and its record into rows: what will change, what the person has to change
 * and what is left as it is. Another person's review shows only that there is one.
 *
 * A row is `{key, item, title, note, url, view, parts, group, reason, rewritten, done, tickable}`
 * with `group` one of `change`, `you`, `left` and `changed`.
 *
 * @since NEXT_VERSION
 */
final class WordsState {

	/**
	 * The view for the signed-in person.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, mixed>
	 */
	public static function view(): array {
		$review  = WordsStore::review();
		$record  = WordsStore::last_record();
		$balance = Pages::uses_credits() ? Pages::credits_left() : null;
		$view    = [
			'step'    => 'none',
			'blocked' => SiteWords::blocked(),
			'record'  => null,
			'chat'    => \admin_url( 'admin.php?page=plume' ),
		];
		if ( null !== $record && Review::may_undo( $record ) ) {
			$kept = [];
			$held = [];
			foreach ( $record['entries'] as $entry ) {
				if ( 'edited' === $entry['status'] ) {
					$kept[] = $entry['title'];
				} elseif ( 'held' === $entry['status'] ) {
					$held[] = [
						'title'  => $entry['title'],
						'reason' => self::reason( $entry['reason'], $record ),
					];
				}
			}
			$view['record'] = [
				'id'         => $record['id'],
				'kind'       => $record['kind'],
				'from'       => $record['from'],
				'to'         => $record['to'],
				'back'       => (bool) $record['back'],
				'unfinished' => Changes::half_done( $record ),
				'canUndo'    => [] !== array_intersect( array_column( $record['entries'], 'status' ), [ 'done', 'trying', 'held' ] ),
				// Items left as they are because somebody has worked on them since.
				'kept'       => $kept,
				// Items that could not be saved just now, to try again.
				'held'       => $held,
			];
		}
		if ( null === $review ) {
			return $view;
		}
		if ( \get_current_user_id() !== (int) $review['user'] ) {
			$user = \get_userdata( (int) $review['user'] );

			return [
				'step' => 'other',
				'who'  => $user ? $user->display_name : '',
				'done' => 'done' === $review['step'],
			] + $view;
		}

		$rows = self::rows( $review, Review::record_of( $review ) );

		return [
			'step'     => $review['step'],
			'version'  => $review['version'],
			'kind'     => $review['kind'],
			'from'     => $review['from'],
			'to'       => $review['to'],
			'ask'      => $review['ask'],
			'rows'     => $rows,
			'notes'    => self::notes( $review ),
			'judging'  => Review::is_judging( $review ),
			'unjudged' => count( array_filter( $review['places'], static fn( array $place ): bool => 'unjudged' === $place['verdict'] ) ),
			'estimate' => Pages::uses_credits() ? Judge::estimate( $review['places'] ) : 0,
			'balance'  => $balance,
			'stopped'  => $review['stopped'],
			'preview'  => WordsPreview::url( $review['id'] ),
		] + $view;
	}

	/**
	 * The rows of a review.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed>      $review Review.
	 * @param array<string, mixed>|null $record Record of its change.
	 * @return array<int, array<string, mixed>>
	 */
	public static function rows( array $review, ?array $record ): array {
		$status  = [];
		$changed = [];
		foreach ( (array) ( $record['entries'] ?? [] ) as $entry ) {
			foreach ( $entry['places'] as $key ) {
				$status[ $key ] = $entry;
			}
		}
		$after = in_array( $review['step'], [ 'changing', 'done' ], true );
		$rows  = [];
		foreach ( $review['places'] as $key => $place ) {
			$item  = $review['items'][ $place['item'] ];
			$entry = $status[ $key ] ?? null;
			$row   = [
				'key'       => (string) $key,
				'item'      => $item['key'],
				'title'     => $item['title'],
				'note'      => $item['note'],
				'url'       => $item['url'],
				'view'      => $item['view'],
				'spot'      => (string) ( $item['spot'] ?? '' ),
				'parts'     => $place['parts'],
				'rewritten' => ! empty( $place['rewritten'] ),
				'tickable'  => [] !== $place['edits'],
				'done'      => ! empty( $place['done'] ),
				'reason'    => '',
				'group'     => in_array( $place['verdict'], [ 'change', 'rewrite' ], true ) ? 'change' : ( 'person' === $place['verdict'] ? 'you' : 'left' ),
			];
			if ( 'person' === $place['verdict'] ) {
				$row['reason'] = self::reason( $place['reason'], $review, (string) ( $item['builder'] ?? '' ) );
			} elseif ( 'leave' === $place['verdict'] && 'unjudged' === $place['reason'] ) {
				// The person chose to tick them themselves: nothing was proposed or left.
				$row['group'] = 'tick';
			} elseif ( 'leave' === $place['verdict'] || 'unjudged' === $place['verdict'] ) {
				$row['reason'] = self::reason( 'unjudged' === $place['verdict'] ? 'unjudged' : $place['reason'], $review );
			}
			if ( $after ) {
				if ( null !== $entry && 'done' === $entry['status'] ) {
					$row['group']  = 'changed';
					$row['reason'] = '';
				} elseif ( null !== $entry && 'skipped' === $entry['status'] ) {
					$row['group']  = 'you';
					$row['reason'] = self::reason( $entry['reason'], $review );
				} elseif ( null !== $entry ) {
					continue;
				} elseif ( 'change' === $row['group'] || 'tick' === $row['group'] ) {
					// Found and unticked.
					$row['group'] = 'left';
				}
				// A map may be the old one still, whatever its address says, so only the person ticks it off.
				if ( 'changed' !== $row['group'] && ! $row['done'] && 'map' !== $place['reason'] ) {
					$row['done'] = self::gone( $review, $item );
				}
				$row['tickable'] = false;
				$changed[]       = $row;
				continue;
			}
			$rows[] = $row;
		}

		return $after ? $changed : $rows;
	}

	/**
	 * Whether the old detail has since gone from an item the person was to change.
	 *
	 * @param array<string, mixed> $review Review.
	 * @param array<string, mixed> $item   Item.
	 * @return bool
	 */
	private static function gone( array $review, array $item ): bool {
		if ( 'post' !== $item['kind'] ) {
			return false;
		}
		$post = \get_post( (int) $item['id'] );

		return null !== $post && ! ( new Finder( new Matcher( $review['kind'], $review['from'], $review['to'] ) ) )->still_holds( $post );
	}

	/**
	 * Lines about what was not looked at or not shown.
	 *
	 * @param array<string, mixed> $review Review.
	 * @return string[]
	 */
	private static function notes( array $review ): array {
		$notes = [];
		if ( 'texts' === $review['read']['stopped'] ) {
			/* translators: %s: a number. */
			$notes[] = sprintf( \__( 'Stopped at %s texts, the most recently changed.', 'plume-pro' ), \number_format_i18n( Finder::MAX_TEXTS ) );
		} elseif ( 'places' === $review['read']['stopped'] ) {
			/* translators: %s: a number. */
			$notes[] = sprintf( \__( 'Stopped at %s places. Make these changes, then look again.', 'plume-pro' ), \number_format_i18n( Finder::MAX_PLACES ) );
		}
		if ( $review['read']['unread'] > 0 ) {
			/* translators: %d: a number of texts. */
			$notes[] = sprintf( \_n( '%d text could not be read.', '%d texts could not be read.', $review['read']['unread'], 'plume-pro' ), $review['read']['unread'] );
		}
		if ( $review['hidden'] ) {
			$notes[] = \__( 'Some places need an administrator.', 'plume-pro' );
		}

		return $notes;
	}

	/**
	 * Why a place is the person's, or was left.
	 *
	 * @param string               $code    Reason.
	 * @param array<string, mixed> $review  Review.
	 * @param string               $builder Page builder's name.
	 * @return string
	 */
	private static function reason( string $code, array $review, string $builder = '' ): string {
		switch ( $code ) {
			case 'history':
				return \__( 'History, so it stays', 'plume-pro' );
			case 'other_place':
				return \__( 'Another place', 'plume-pro' );
			case 'directions':
				return \__( 'The directions need your words', 'plume-pro' );
			case 'unjudged':
				return \__( 'Not checked', 'plume-pro' );
			case 'builder':
				/* translators: %s: a page builder's name. */
				return '' === $builder ? \__( 'Made with a page builder', 'plume-pro' ) : sprintf( \__( 'Made with %s', 'plume-pro' ), $builder );
			case 'map':
				/* translators: %s: a street name. */
				return sprintf( \__( 'The map still shows %s', 'plume-pro' ), Fact::address( $review['from'] )['street'] );
			case 'formatting':
				return \__( 'Part of it is styled differently', 'plume-pro' );
			case 'block':
				return \__( 'In a block Plume does not change', 'plume-pro' );
			case 'shortcode':
				return \__( 'Inside a shortcode', 'plume-pro' );
			case 'code':
				return \__( 'Shown as code', 'plume-pro' );
			case 'link':
				return \__( 'Inside a web address', 'plume-pro' );
			case 'file':
				return \__( 'In your theme’s files', 'plume-pro' );
			case 'menu':
				return \__( 'In a classic menu', 'plume-pro' );
			case 'widget':
				return \__( 'In a widget Plume does not change', 'plume-pro' );
			case 'theme':
				return \__( 'In your theme’s settings', 'plume-pro' );
			case 'media':
				return \__( 'In your media library', 'plume-pro' );
			case 'protected':
				return \__( 'Password protected', 'plume-pro' );
			case 'writes_off':
				return \__( 'Changing this is switched off', 'plume-pro' );
			case 'would_alter':
				return \__( 'WordPress would not save it as written', 'plume-pro' );
			case 'not_allowed':
				return \__( 'Your account cannot change this', 'plume-pro' );
			case 'gone':
				return \__( 'In the bin or deleted', 'plume-pro' );
			case 'changed':
				return \__( 'Changed since it was found', 'plume-pro' );
			case 'locked':
				return \__( 'Somebody has it open', 'plume-pro' );
			case 'unsaved':
				return \__( 'It has unsaved changes', 'plume-pro' );
			case 'due':
				return \__( 'About to publish', 'plume-pro' );
			case 'altered':
			case 'save_failed':
				return \__( 'It could not be saved', 'plume-pro' );
			case 'not_restored':
				return \__( 'It could not be saved. Please check it', 'plume-pro' );
			default:
				return \__( 'Check this one yourself', 'plume-pro' );
		}
	}

	/**
	 * What to say about an open change where space is short.
	 *
	 * @since NEXT_VERSION
	 * @return array{title: string, text: string}|null Null when nothing is open for this person.
	 */
	public static function card(): ?array {
		$review = WordsStore::review();
		if ( null === $review || \get_current_user_id() !== (int) $review['user'] || 'ask' === $review['step'] ) {
			return null;
		}
		$rows  = self::rows( $review, Review::record_of( $review ) );
		$after = 'review' !== $review['step'];
		$open  = count( array_filter( $rows, static fn( array $row ): bool => $after ? 'you' === $row['group'] && ! $row['done'] : 'left' !== $row['group'] ) );
		if ( 0 === $open ) {
			return null;
		}

		return [
			'title' => match ( $review['kind'] ) {
				Fact::ADDRESS => \__( 'We’ve moved', 'plume-pro' ),
				Fact::PHONE   => \__( 'New phone number', 'plume-pro' ),
				default       => \__( 'New email address', 'plume-pro' ),
			},
			'text'  => $after
				/* translators: %d: a number of places. */
				? sprintf( \_n( '%d place for you to finish', '%d places for you to finish', $open, 'plume-pro' ), $open )
				/* translators: %d: a number of places. */
				: sprintf( \_n( '%d place to change', '%d places to change', $open, 'plume-pro' ), $open ),
		];
	}
}
