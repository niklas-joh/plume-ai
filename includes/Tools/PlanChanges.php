<?php
/**
 * Describes what applying a plan would change besides the post body.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tools;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Compares the title, status and meta a plan would write with what is stored now.
 *
 * Reads only. PlanApplier::preview() passes it values already resolved by PostWriter,
 * so the list shows what would really be saved.
 *
 * @since NEXT_VERSION
 */
final class PlanChanges {

	/**
	 * List the values a write would change, status first, then title, then meta.
	 *
	 * A value equal to the stored one is left out. A meta value the user may not read is
	 * listed with a null current value and `hidden` set, and is never left out, so its
	 * absence cannot be used to guess it.
	 *
	 * @since NEXT_VERSION
	 * @param object|null           $post    Post as it is now, or null for a plan that creates one.
	 * @param array                 $fields  From PostWriter::resolve_post_fields().
	 * @param array<string, string> $meta    Meta pairs that would be written.
	 * @param int                   $user_id WordPress user ID who is reviewing.
	 * @return array<int, array<string, mixed>> Each with field, key, label, current (string, or null for other stored data), proposed, visibility and, when unreadable, hidden.
	 */
	public static function describe( ?object $post, array $fields, array $meta, int $user_id ): array {
		$changes = [];

		if ( null !== $post && isset( $fields['post_status'] ) ) {
			$current  = (string) $post->post_status;
			$proposed = (string) $fields['post_status'];
			if ( $current !== $proposed ) {
				$changes[] = self::change( 'status', 'post_status', $current, $proposed, self::visibility( $current, $proposed ) );
			}
		}

		if ( null !== $post && isset( $fields['post_title'] ) ) {
			$current  = self::decode( (string) $post->post_title );
			$proposed = self::decode( (string) $fields['post_title'] );
			if ( $current !== $proposed ) {
				$changes[] = self::change( 'title', 'post_title', $current, $proposed );
			}
		}

		foreach ( $meta as $key => $proposed ) {
			$key    = (string) $key;
			$hidden = null !== $post && ! self::may_read( $post, $key, $user_id );

			if ( $hidden ) {
				$current = null;
			} else {
				// A new post has nothing stored yet.
				$current = null === $post ? '' : self::stored_value( (int) $post->ID, $key );
				if ( $current === $proposed ) {
					continue;
				}
			}

			$change = self::change( 'meta', $key, $current, $proposed );
			if ( $hidden ) {
				$change['hidden'] = true;
			}
			$changes[] = $change;
		}

		return $changes;
	}

	/**
	 * Name the keys a write would drop.
	 *
	 * @since NEXT_VERSION
	 * @param string[] $keys Meta keys that will not be saved.
	 * @return array<int, array{key: string, label: string}> Label is empty for a key with no known name.
	 */
	public static function skipped( array $keys ): array {
		$skipped = [];
		foreach ( $keys as $key ) {
			$skipped[] = [
				'key'   => $key,
				'label' => self::label( $key ),
			];
		}
		return $skipped;
	}

	/**
	 * One row of the list.
	 *
	 * @since NEXT_VERSION
	 * @param string      $field      status, title or meta.
	 * @param string      $key        Post field or meta key.
	 * @param string|null $current    Stored value, or null when it is not text or not shown.
	 * @param string      $proposed   Value that would be written.
	 * @param string      $visibility What the change means for visitors.
	 * @return array<string, mixed>
	 */
	private static function change( string $field, string $key, ?string $current, string $proposed, string $visibility = '' ): array {
		return [
			'field'      => $field,
			'key'        => $key,
			'label'      => 'meta' === $field ? self::label( $key ) : '',
			'current'    => $current,
			'proposed'   => $proposed,
			'visibility' => $visibility,
		];
	}

	/**
	 * What a status change does to who can see the post.
	 *
	 * @since NEXT_VERSION
	 * @param string $from Status now.
	 * @param string $to   Proposed status.
	 * @return string offline, unscheduled, live or an empty string.
	 */
	private static function visibility( string $from, string $to ): string {
		if ( 'publish' === $from ) {
			return 'offline';
		}
		if ( 'future' === $from && \in_array( $to, [ 'draft', 'pending' ], true ) ) {
			return 'unscheduled';
		}
		return 'publish' === $to ? 'live' : '';
	}

	/**
	 * Whether the current value of a meta key may be shown to this user.
	 *
	 * A protected key that reaches this point was allowed by the site. Core denies such a
	 * key when nothing has registered an access rule for it, so it is only checked when
	 * a rule exists. Every other key is always checked.
	 *
	 * @since NEXT_VERSION
	 * @param object $post    Post the key belongs to.
	 * @param string $key     Meta key.
	 * @param int    $user_id WordPress user ID who is reviewing.
	 * @return bool
	 */
	private static function may_read( object $post, string $key, int $user_id ): bool {
		if ( \is_protected_meta( $key, 'post' ) && ! self::has_access_rule( $key, (string) $post->post_type ) ) {
			// Core would deny everyone here, yet the site has allowed this key to be written.
			return true;
		}
		return \user_can( $user_id, 'edit_post_meta', (int) $post->ID, $key );
	}

	/**
	 * Whether anything has registered who may access a meta key.
	 *
	 * @since NEXT_VERSION
	 * @param string $key       Meta key.
	 * @param string $post_type Post type the key is read from.
	 * @return bool
	 */
	private static function has_access_rule( string $key, string $post_type ): bool {
		return false !== \has_filter( "auth_post_meta_{$key}" )
			|| false !== \has_filter( "auth_post_meta_{$key}_for_{$post_type}" )
			// Deprecated in WordPress 4.9.8, but map_meta_cap() still applies it.
			|| false !== \has_filter( "auth_post_{$post_type}_meta_{$key}" );
	}

	/**
	 * The stored value of a meta key as text.
	 *
	 * @since NEXT_VERSION
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @return string|null Empty when nothing is stored; null when it is not one plain value, which applying would overwrite.
	 */
	private static function stored_value( int $post_id, string $key ): ?string {
		$values = (array) \get_post_meta( $post_id, $key, false );
		if ( [] === $values ) {
			return '';
		}
		$first = reset( $values );
		return 1 === count( $values ) && \is_scalar( $first ) ? (string) $first : null;
	}

	/**
	 * A title as a person reads it.
	 *
	 * @since NEXT_VERSION
	 * @param string $title Title that may hold HTML entities.
	 * @return string
	 */
	private static function decode( string $title ): string {
		return \html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * A readable name for a well-known meta key.
	 *
	 * @since NEXT_VERSION
	 * @param string $key Meta key.
	 * @return string Empty when the key has no known name, so the key itself is shown.
	 */
	private static function label( string $key ): string {
		return match ( $key ) {
			'_yoast_wpseo_title'      => \__( 'SEO title (Yoast SEO)', 'plume' ),
			'_yoast_wpseo_metadesc'   => \__( 'SEO description (Yoast SEO)', 'plume' ),
			'_yoast_wpseo_focuskw'    => \__( 'Focus keyphrase (Yoast SEO)', 'plume' ),
			'rank_math_title'         => \__( 'SEO title (Rank Math)', 'plume' ),
			'rank_math_description'   => \__( 'SEO description (Rank Math)', 'plume' ),
			'rank_math_focus_keyword' => \__( 'Focus keyword (Rank Math)', 'plume' ),
			'_price'                  => \__( 'Price', 'plume' ),
			'_regular_price'          => \__( 'Regular price', 'plume' ),
			'_sale_price'             => \__( 'Sale price', 'plume' ),
			'_sku'                    => \__( 'SKU', 'plume' ),
			default                   => '',
		};
	}
}
