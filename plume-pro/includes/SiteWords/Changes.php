<?php
/**
 * Making the ticked changes, and putting them back.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteWords;

use Plume\Extension\Content;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Changes items one at a time, writing down each one before it is saved, so that a request cut off
 * half way can be carried on or put back. Each save goes through Plume's own checks.
 *
 * A record is `{id, review, user, created, kind, from, to, back, entries}`. An entry is one item:
 * `{key, kind, id, title, note, url, places, edits, hash, status, reason, before, after, found}`,
 * with `status` one of `waiting`, `trying`, `done`, `skipped`, `back` and `edited`, and `edits` the
 * `[at, old, new]` of each field.
 *
 * Every method changes the record it is given and stores it; call them inside WordsStore::locked().
 *
 * @since NEXT_VERSION
 */
final class Changes {

	/**
	 * Most items in one request.
	 *
	 * @since NEXT_VERSION
	 */
	public const ITEMS = 10;

	/**
	 * A record of what was ticked, with nothing changed yet.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $review Review.
	 * @param string[]             $ticks  Place keys.
	 * @return array<string, mixed>|null Null when nothing that can be changed was ticked.
	 */
	public static function record( array $review, array $ticks ): ?array {
		$entries = [];
		foreach ( $review['places'] as $key => $place ) {
			if ( [] === $place['edits'] || ! in_array( (string) $key, $ticks, true ) ) {
				continue;
			}
			$item = $review['items'][ $place['item'] ];

			$entries[ $item['key'] ] ??= array_intersect_key( $item, array_flip( [ 'key', 'kind', 'id', 'title', 'note', 'url', 'hash' ] ) ) + [
				'places' => [],
				'edits'  => [],
				'status' => 'waiting',
				'reason' => '',
				'before' => null,
				'after'  => null,
				'found'  => null,
			];

			$entries[ $item['key'] ]['places'][] = (string) $key;
			foreach ( $place['edits'] as $edit ) {
				$entries[ $item['key'] ]['edits'][ $place['field'] ][] = $edit;
			}
		}

		return [] === $entries ? null : [
			'id'      => \wp_generate_uuid4(),
			'review'  => $review['id'],
			'user'    => \get_current_user_id(),
			'created' => time(),
			'kind'    => $review['kind'],
			'from'    => $review['from'],
			'to'      => $review['to'],
			'back'    => false,
			'entries' => array_values( $entries ),
		];
	}

	/**
	 * Whether a record has work left to carry on with.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed>|null $record Record.
	 * @return bool
	 */
	public static function half_done( ?array $record ): bool {
		if ( null === $record ) {
			return false;
		}
		$open = $record['back'] ? [ 'done', 'trying' ] : [ 'waiting', 'trying' ];

		return [] !== array_intersect( array_column( $record['entries'], 'status' ), $open );
	}

	/**
	 * Change the next items.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $record Record, not being put back.
	 * @param callable|null        $save   Keeps the record, for a caller with its own list of them.
	 * @return bool False when the record could not be stored, and nothing further was changed.
	 */
	public static function step( array &$record, ?callable $save = null ): bool {
		$save ??= [ WordsStore::class, 'save_record' ];
		$left   = self::ITEMS;
		foreach ( array_keys( $record['entries'] ) as $index ) {
			if ( ! in_array( $record['entries'][ $index ]['status'], [ 'waiting', 'trying' ], true ) ) {
				continue;
			}
			if ( 0 === $left-- ) {
				break;
			}
			if ( ! self::change( $record, $index, $save ) || ! $save( $record ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Put the next items back as they were. One that cannot be saved just now is `held`: it is not
	 * asked again until the person presses once more.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $record Record.
	 * @param callable|null        $save   Keeps the record, for a caller with its own list of them.
	 * @return bool False when the record could not be stored.
	 */
	public static function step_back( array &$record, ?callable $save = null ): bool {
		$save         ??= [ WordsStore::class, 'save_record' ];
		$record['back'] = true;
		$left           = self::ITEMS;
		// A new press, with nothing else left to try: what could not be put back before is tried again.
		$again = ! self::half_done( $record );
		foreach ( $record['entries'] as &$entry ) {
			if ( $again && 'held' === $entry['status'] ) {
				$entry['status'] = 'done';
			}
			if ( 'waiting' === $entry['status'] ) {
				$entry['status'] = 'back';
				continue;
			}
			if ( ! in_array( $entry['status'], [ 'done', 'trying' ], true ) || 0 === $left ) {
				continue;
			}
			--$left;
			[ $entry['status'], $entry['reason'] ] = self::restore( $entry );
		}
		unset( $entry );

		return $save( $record );
	}

	/**
	 * Change one item.
	 *
	 * @param array<string, mixed> $record Record.
	 * @param int                  $index  Entry.
	 * @param callable             $save   Keeps the record.
	 * @return bool False when the entry could not be written down first.
	 */
	private static function change( array &$record, int $index, callable $save ): bool {
		$entry = $record['entries'][ $index ];
		$skip  = static function ( string $reason ) use ( &$record, $index ): bool {
			$record['entries'][ $index ]['status'] = 'skipped';
			$record['entries'][ $index ]['reason'] = $reason;

			return true;
		};

		// Cut off after the save: it is done, whatever may be said about the item now.
		if ( 'trying' === $entry['status'] && self::read( $entry ) === $entry['after'] ) {
			$record['entries'][ $index ]['status'] = 'done';
			return true;
		}
		// A widget's id is its number, not a post's: write() checks settings and widgets.
		if ( 'post' === $entry['kind'] ) {
			$refusal = Content::refusal( (int) $entry['id'] );
			if ( null !== $refusal ) {
				return $skip( (string) $refusal['code'] );
			}
		}
		$now = self::read( $entry );
		if ( null === $now ) {
			return $skip( 'not_allowed' );
		}
		if ( self::fingerprint( $entry, $now ) !== $entry['hash'] ) {
			return $skip( 'changed' );
		}

		$after = $now;
		foreach ( $entry['edits'] as $field => $edits ) {
			$value = self::replaced( (string) ( $now[ $field ] ?? '' ), $edits );
			if ( null === $value || ( 'content' === $field && self::shape( $value ) !== self::shape( (string) $now[ $field ] ) ) ) {
				return $skip( 'changed' );
			}
			$after[ $field ] = $value;
		}

		$record['entries'][ $index ]['status'] = 'trying';
		$record['entries'][ $index ]['before'] = $now;
		$record['entries'][ $index ]['after']  = $after;
		// Nothing is changed that could not be put back.
		if ( ! $save( $record ) ) {
			return false;
		}

		$refused = self::write( $entry, $now, $after );
		if ( null !== $refused ) {
			return $skip( $refused );
		}
		$record['entries'][ $index ]['status'] = 'done';
		$record['entries'][ $index ]['found']  = self::read( $entry );

		return true;
	}

	/**
	 * Put one item back.
	 *
	 * @param array<string, mixed> $entry Entry.
	 * @return array{string, string} Status and reason.
	 */
	private static function restore( array $entry ): array {
		$now = self::read( $entry );
		if ( null === $now || null === $entry['before'] ) {
			return [ 'held', self::unreadable( $entry ) ];
		}
		if ( $now === $entry['before'] ) {
			return [ 'back', '' ];
		}
		// Anything else means somebody has worked on it since, and their words stay.
		if ( $now !== $entry['after'] && $now !== $entry['found'] ) {
			return [ 'edited', 'edited' ];
		}
		$refused = self::write( $entry, $now, $entry['before'] );

		return null === $refused ? [ 'back', '' ] : [ 'held', $refused ];
	}

	/**
	 * Why an item cannot be read any more.
	 *
	 * @param array<string, mixed> $entry Entry.
	 * @return string
	 */
	private static function unreadable( array $entry ): string {
		$status = in_array( $entry['kind'], [ 'post', 'seo' ], true ) ? \get_post_status( (int) $entry['id'] ) : false;

		return false === $status || 'trash' === $status ? 'gone' : 'not_allowed';
	}

	/**
	 * An item's words as they are now.
	 *
	 * @param array<string, mixed> $entry Entry.
	 * @return array<string, string>|null Field => value. Null when it cannot be read.
	 */
	private static function read( array $entry ): ?array {
		switch ( $entry['kind'] ) {
			case 'post':
				$state = Content::state( (int) $entry['id'] );

				return isset( $state['code'] ) ? null : array_intersect_key( $state, array_flip( [ 'title', 'content', 'excerpt' ] ) );
			case 'seo':
				$seo = Content::seo( (int) $entry['id'] );

				return isset( $seo['code'] ) ? null : $seo;
			case 'option':
				\wp_cache_delete( 'alloptions', 'options' );

				return [ 'value' => (string) \get_option( (string) $entry['id'] ) ];
			case 'widget':
				$widgets = (array) \get_option( Content::WIDGETS, [] );

				return isset( $widgets[ $entry['id'] ]['content'] ) ? [ 'content' => (string) $widgets[ $entry['id'] ]['content'] ] : null;
			default:
				return null;
		}
	}

	/**
	 * What an item's hash in a review is made from.
	 *
	 * @param array<string, mixed>  $entry Entry.
	 * @param array<string, string> $now   From read().
	 * @return mixed
	 */
	private static function fingerprint( array $entry, array $now ): mixed {
		return match ( $entry['kind'] ) {
			'post'   => Content::hash( $now['title'], $now['content'], $now['excerpt'] ),
			'seo'    => $now,
			'option' => md5( $now['value'] ),
			default  => md5( $now['content'] ),
		};
	}

	/**
	 * Save an item's words.
	 *
	 * @param array<string, mixed>  $entry Entry.
	 * @param array<string, string> $now   Its words now.
	 * @param array<string, string> $to    The words to save.
	 * @return string|null Why it was not saved, null when it was.
	 */
	private static function write( array $entry, array $now, array $to ): ?string {
		if ( 'post' === $entry['kind'] ) {
			$saved = Content::save( (int) $entry['id'], array_diff_assoc( $to, $now ), Content::hash( $now['title'], $now['content'], $now['excerpt'] ) );

			return isset( $saved['code'] ) ? (string) $saved['code'] : null;
		}
		if ( 'seo' === $entry['kind'] ) {
			$saved = Content::save_seo( (int) $entry['id'], array_diff_assoc( $to, $now ), $now );

			return isset( $saved['code'] ) ? (string) $saved['code'] : null;
		}

		$refusal = Content::refusal( 'widget' === $entry['kind'] ? Content::WIDGETS : (string) $entry['id'] );
		if ( null !== $refusal ) {
			return (string) $refusal['code'];
		}
		$option = 'widget' === $entry['kind'] ? Content::WIDGETS : (string) $entry['id'];
		$before = \get_option( $option );
		$value  = $to['value'] ?? '';
		if ( 'widget' === $entry['kind'] ) {
			$value                            = (array) $before;
			$value[ $entry['id'] ]['content'] = $to['content'];
		}
		\update_option( $option, $value );
		if ( self::read( $entry ) === $to ) {
			return null;
		}
		\update_option( $option, $before );

		return self::read( $entry ) === $now ? 'altered' : 'not_restored';
	}

	/**
	 * A string with each old piece replaced, when every one is where it was.
	 *
	 * @since NEXT_VERSION
	 * @param string                                 $value Stored string.
	 * @param array<int, array{int, string, string}> $edits `[at, old, new]`.
	 * @return string|null
	 */
	public static function replaced( string $value, array $edits ): ?string {
		usort( $edits, static fn( array $a, array $b ): int => $b[0] <=> $a[0] );
		$limit = strlen( $value );
		foreach ( $edits as [ $at, $old, $new ] ) {
			if ( $at + strlen( $old ) > $limit || substr( $value, $at, strlen( $old ) ) !== $old ) {
				return null;
			}
			$value = substr_replace( $value, $new, $at, strlen( $old ) );
			$limit = $at;
		}

		return $value;
	}

	/**
	 * The names and nesting of the blocks in some content.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	private static function shape( string $content ): string {
		$names = static function ( array $blocks ) use ( &$names ): array {
			return array_map( static fn( array $block ): array => [ $block['blockName'], $names( $block['innerBlocks'] ) ], $blocks );
		};

		return (string) \wp_json_encode( $names( \parse_blocks( $content ) ) );
	}
}
