<?php
/**
 * What somebody chose to put right, as changes to make.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteCheck;

use Plume\Extension\Content;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns choices into a record for SiteWords\Changes, which checks rights again, saves, keeps what was
 * there before and can put it back. Each item is read again now, so a link is found where it is today
 * and nothing is changed by position from an old reading.
 *
 * @since NEXT_VERSION
 */
final class Fixes {

	public const MAX_ADDRESS = 2000;

	public const MAX_DESCRIPTION = 500;

	/**
	 * A new address as it may be saved, or null for one that may not.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param string $address What was typed or picked: a full web address, or a path on this site.
	 */
	public static function address( string $address ): ?string {
		$address = trim( $address );
		if ( '' === $address || strlen( $address ) > self::MAX_ADDRESS || preg_match( '/[\x00-\x20<>"\\\\]/', $address ) ) {
			return null;
		}
		$path = str_starts_with( $address, '/' ) && ! str_starts_with( $address, '//' );
		if ( ! $path && ! preg_match( '#^https?://[^/]+#i', $address ) ) {
			return null;
		}
		$clean = \esc_url_raw( $address, [ 'http', 'https' ] );

		return '' === $clean ? null : $clean;
	}

	/**
	 * The record for these choices.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param array<int,array<string,mixed>>    $rows         Findings the person may change.
	 * @param array<string,array<string,mixed>> $choices      `[ 'choice' => 'new'|'remove', 'address' => string ]` by finding key.
	 * @param array<int,string>                 $descriptions Text by page id, for pages the person may change.
	 * @param string                            $review       Which check they came from.
	 * @return array{record: array<string,mixed>|null, refused: array<string,string>} `refused` is a reason by
	 *                                       finding key, or by `d_` and a page id.
	 */
	public static function record( array $rows, array $choices, array $descriptions, string $review ): array {
		$entries = [];
		$refused = [];

		$items = [];
		foreach ( $rows as $row ) {
			$choice = $choices[ $row['key'] ] ?? null;
			if ( null === $choice || 'open' === $row['fix'] ) {
				continue;
			}
			$new = 'remove' === ( $choice['choice'] ?? '' ) ? '' : self::address( (string) ( $choice['address'] ?? '' ) );
			if ( null === $new ) {
				$refused[ $row['key'] ] = 'address';
				continue;
			}
			if ( '' === $new && 'full' !== $row['fix'] ) {
				$refused[ $row['key'] ] = 'not_removable';
				continue;
			}
			$items[ $row['item']['key'] ]['item']                   = $row['item'];
			$items[ $row['item']['key'] ]['choices'][ $row['key'] ] = [ $row['url'], $new ];
		}

		foreach ( $items as [ 'item' => $item, 'choices' => $wanted ] ) {
			$entry = self::links_entry( $item, $wanted, $refused );
			if ( null !== $entry ) {
				$entries[] = $entry;
			}
		}

		foreach ( $descriptions as $post_id => $text ) {
			$text = trim( \sanitize_textarea_field( $text ) );
			if ( '' === $text ) {
				continue;
			}
			if ( mb_strlen( $text ) > self::MAX_DESCRIPTION ) {
				$refused[ 'd_' . $post_id ] = 'long';
				continue;
			}
			$seo = Content::seo( (int) $post_id );
			// Somebody wrote one since the check looked.
			if ( isset( $seo['code'] ) || '' !== (string) $seo['og_description'] ) {
				$refused[ 'd_' . $post_id ] = 'changed';
				continue;
			}
			$entries[] = self::entry(
				[
					'key'   => 'd_' . $post_id,
					'title' => \wp_strip_all_tags( (string) \get_the_title( (int) $post_id ) ),
					'note'  => '',
					'url'   => (string) \get_permalink( (int) $post_id ),
				],
				'seo',
				(int) $post_id,
				$seo,
				[ 'd_' . $post_id ],
				[ 'og_description' => [ [ 0, '', $text ] ] ]
			);
		}

		return [
			'record'  => [] === $entries ? null : [
				'id'      => \wp_generate_uuid4(),
				'review'  => $review,
				'user'    => \get_current_user_id(),
				'created' => time(),
				'kind'    => 'site_check',
				'from'    => '',
				'to'      => '',
				'back'    => false,
				'entries' => $entries,
			],
			'refused' => $refused,
		];
	}

	/**
	 * The change to one post or block widget.
	 *
	 * @param array<string,mixed>                 $item    The item.
	 * @param array<string,array{string, string}> $wanted  `[ address, new address or '' to take the link off ]` by finding key.
	 * @param array<string,string>                $refused Reasons, added to.
	 * @return array<string,mixed>|null
	 */
	private static function links_entry( array $item, array $wanted, array &$refused ): ?array {
		$id = (int) $item['id'];
		if ( 'widget' === $item['kind'] ) {
			$widgets = (array) \get_option( Content::WIDGETS, [] );
			$content = (string) ( $widgets[ $id ]['content'] ?? '' );
			$hash    = md5( $content );
			$base    = \home_url( '/' );
		} else {
			$state = Content::state( $id );
			if ( isset( $state['code'] ) ) {
				$refused += array_fill_keys( array_keys( $wanted ), (string) $state['code'] );
				return null;
			}
			$content = (string) $state['content'];
			$hash    = (string) $state['hash'];
			$base    = (string) $item['url'];
		}

		$links = LinkReader::links( $content, $base );
		$held  = LinkReader::settings_holding( $content, $base );
		$edits = [];
		$done  = [];
		foreach ( $wanted as $key => [ $url, $new ] ) {
			$mine = self::edits( $links, $held, $url, $new );
			if ( [] === $mine ) {
				$refused[ $key ] = 'changed';
				continue;
			}
			array_push( $edits, ...$mine );
			$done[] = $key;
		}

		return [] === $done ? null : self::entry( $item, 'widget' === $item['kind'] ? 'widget' : 'post', $id, $hash, $done, [ 'content' => $edits ] );
	}

	/**
	 * The edits that change or take off every link to one address, or none when any of them cannot be.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param array<int,array<string,mixed>>      $links Links of the item, as LinkReader::links() gives them.
	 * @param array<int,array{int,string,string}> $held As LinkReader::settings_holding() gives them.
	 * @param string                              $url   The dead address.
	 * @param string                              $replacement   The new one, or '' to take the link off.
	 * @return array<int,array{int,string,string}> `[ at, old, new ]`.
	 */
	public static function edits( array $links, array $held, string $url, string $replacement ): array {
		$edits = [];
		foreach ( $links as $link ) {
			if ( $link['url'] !== $url || null === $link['edit'] ) {
				continue;
			}
			$edit = $link['edit'];
			if ( '' !== $replacement ) {
				$edits[] = [ $edit['at'], $edit['old'], \esc_attr( $replacement ) ];
				continue;
			}
			if ( 'full' !== $link['fix'] ) {
				return [];
			}
			$edits[] = [ $edit['open'][0], $edit['open'][1], '' ];
			$edits[] = [ $edit['close'][0], $edit['close'][1], '' ];
		}
		if ( '' !== $replacement ) {
			// A block's settings are written the way the editor writes them.
			$written = substr( \serialize_block_attributes( [ $replacement ] ), 1, -1 );
			foreach ( $held as [ $at, $old, $address ] ) {
				if ( $address === $url ) {
					$edits[] = [ $at, $old, $written ];
				}
			}
		}

		return $edits;
	}

	/**
	 * One entry of a record, in the shape SiteWords\Changes keeps.
	 *
	 * @param array<string,mixed>                               $item  The item.
	 * @param string                                            $kind  `post`, `widget` or `seo`.
	 * @param int                                               $id    Its number.
	 * @param mixed                                             $hash  What it looked like when the edits were worked out.
	 * @param string[]                                          $keys  The findings these edits put right.
	 * @param array<string,array<int,array{int,string,string}>> $edits By field.
	 * @return array<string,mixed>
	 */
	private static function entry( array $item, string $kind, int $id, $hash, array $keys, array $edits ): array {
		return [
			'key'    => $item['key'],
			'kind'   => $kind,
			'id'     => $id,
			'title'  => $item['title'],
			'note'   => $item['note'],
			'url'    => $item['url'],
			'hash'   => $hash,
			'places' => $keys,
			'edits'  => $edits,
			'status' => 'waiting',
			'reason' => '',
			'before' => null,
			'after'  => null,
			'found'  => null,
		];
	}
}
