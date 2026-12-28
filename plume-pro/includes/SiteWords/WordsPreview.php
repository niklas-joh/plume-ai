<?php
/**
 * A page of the site as it would read after the ticked changes.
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
 * `?plume_pro_site_words=<item>&_wpnonce=...&plume_on=n1,n2` shows the page where an item of the
 * signed-in person's review stands, with every ticked change drawn and nothing saved. With
 * `plume_today=1` it shows the page as it is. The words come only from the stored review.
 *
 * @since NEXT_VERSION
 */
final class WordsPreview {

	/**
	 * Query argument naming the item.
	 *
	 * @since NEXT_VERSION
	 */
	public const QUERY = 'plume_pro_site_words';

	/**
	 * Address of the frame, without the item and the ticks.
	 *
	 * @since NEXT_VERSION
	 * @param string $review_id Review.
	 * @return string
	 */
	public static function url( string $review_id ): string {
		return \add_query_arg( '_wpnonce', \wp_create_nonce( self::action( $review_id ) ), \home_url( '/' ) );
	}

	/**
	 * Turn a request for a preview into the page. Any other request, and one from anyone else, is
	 * left alone.
	 *
	 * @since NEXT_VERSION
	 * @param \WP $wp The request.
	 * @return void
	 */
	public static function serve( \WP $wp ): void {
		if ( \is_admin() || ! isset( $_GET[ self::QUERY ] ) ) {
			return;
		}
		$review = WordsStore::review();
		$nonce  = isset( $_GET['_wpnonce'] ) ? \sanitize_key( \wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( null === $review || ! SiteWords::may_use() || \get_current_user_id() !== (int) $review['user']
			|| ! \wp_verify_nonce( $nonce, self::action( $review['id'] ) )
		) {
			return;
		}
		$item = $review['items'][ \sanitize_text_field( \wp_unslash( $_GET[ self::QUERY ] ) ) ] ?? null;
		if ( null === $item || ! $item['view'] ) {
			return;
		}
		$ticks = isset( $_GET['plume_on'] ) ? explode( ',', \sanitize_text_field( \wp_unslash( $_GET['plume_on'] ) ) ) : [];
		$today = isset( $_GET['plume_today'] );

		\add_filter( 'show_admin_bar', '__return_false' );
		Content::show( $wp, [ 'post_id' => $item['view'] ] + ( $today ? [] : self::changes( $review, $ticks ) ) );
	}

	/**
	 * What Content::show() is given for the ticked places.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $review Review.
	 * @param string[]             $ticks  Place keys.
	 * @return array<string, mixed> `items`, `site_title`, `tagline` and `widgets`, as far as any.
	 */
	public static function changes( array $review, array $ticks ): array {
		$edits = [];
		foreach ( $review['places'] as $key => $place ) {
			if ( in_array( (string) $key, $ticks, true ) && [] !== $place['edits'] ) {
				foreach ( $place['edits'] as $edit ) {
					$edits[ $place['item'] ][ $place['field'] ][] = $edit;
				}
			}
		}
		$changes = [];
		foreach ( $edits as $key => $fields ) {
			$item = $review['items'][ $key ];
			if ( 'post' === $item['kind'] ) {
				$state = Content::state( (int) $item['id'] );
				foreach ( $fields as $field => $list ) {
					$value = isset( $state[ $field ] ) ? Changes::replaced( $state[ $field ], $list ) : null;
					if ( null !== $value ) {
						$changes['items'][ $item['id'] ][ $field ] = $value;
					}
				}
			} elseif ( 'option' === $item['kind'] ) {
				$value = Changes::replaced( (string) \get_option( (string) $item['id'] ), $fields['value'] );
				if ( null !== $value ) {
					$changes[ Content::SITE_TITLE === $item['id'] ? 'site_title' : 'tagline' ] = $value;
				}
			} elseif ( 'widget' === $item['kind'] ) {
				$widgets = (array) \get_option( Content::WIDGETS, [] );
				$value   = Changes::replaced( (string) ( $widgets[ $item['id'] ]['content'] ?? '' ), $fields['content'] );
				if ( null !== $value ) {
					$changes['widgets'][ $item['id'] ] = $value;
				}
			}
		}

		return $changes;
	}

	/**
	 * The nonce's action, which holds the review's ID.
	 *
	 * @param string $review_id Review.
	 * @return string
	 */
	private static function action( string $review_id ): string {
		return self::QUERY . '_' . $review_id;
	}
}
