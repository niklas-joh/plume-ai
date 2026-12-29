<?php
/**
 * The record of a page as it was before a change.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps the last few versions of a page as it was before Plume was asked to change it.
 *
 * Each one is private post meta. Where the site keeps every revision, it only points at
 * the WordPress revision holding the page, so the content is stored once. Where revisions
 * are off or limited, or one could not hold the page byte for byte, the meta holds the
 * content itself. The meta is deleted with the page, is not offered over REST and is left
 * out of exports. Nothing here checks permissions: the caller does.
 *
 * @since 2.7.0
 */
final class BeforeCopies {

	/**
	 * Meta key. The leading underscore makes it protected.
	 *
	 * @since 2.7.0
	 */
	public const META_KEY = '_plume_page_before';

	/**
	 * How many are kept for each page. A storage limit, the same for everyone.
	 *
	 * @since 2.7.0
	 */
	public const KEEP = 5;

	/**
	 * Where Pages::replace() notes what it is changing. Private to the page, as the copies are.
	 *
	 * @since NEXT_VERSION
	 */
	public const REPLACED_KEY = '_plume_page_replaced';

	/**
	 * Keep the copies out of export files.
	 *
	 * @since 2.7.0
	 * @return void
	 */
	public static function register_hooks(): void {
		\add_filter( 'wxr_export_skip_postmeta', [ self::class, 'skip_export' ], 10, 2 );
		// The copies belong to one page. A translation must not start with them.
		\add_filter( 'pll_copy_post_metas', [ self::class, 'keep_off_translations' ] );
	}

	/**
	 * Filter callback: leave the copies out of what Polylang copies or keeps in step between languages.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $keys Meta keys Polylang means to copy.
	 * @return mixed The keys without Plume's.
	 */
	public static function keep_off_translations( mixed $keys ): mixed {
		return \is_array( $keys ) ? array_values( array_diff( $keys, self::private_keys() ) ) : $keys;
	}

	/**
	 * Filter callback: leave the copies out of an export.
	 *
	 * @since 2.7.0
	 * @param mixed  $skip     Whether the meta is already left out, as an earlier filter left it.
	 * @param string $meta_key Meta key.
	 * @return bool
	 */
	public static function skip_export( $skip, string $meta_key ): bool {
		return \in_array( $meta_key, self::private_keys(), true ) || (bool) $skip;
	}

	/**
	 * Meta that belongs to one page and never leaves it.
	 *
	 * @return string[]
	 */
	private static function private_keys(): array {
		return [ self::META_KEY, self::REPLACED_KEY, ElementorCopy::OWNER_META, ElementorCopy::BEFORE_META ];
	}

	/**
	 * Store the content a page is about to lose.
	 *
	 * @since 2.7.0
	 * @param int    $post_id Page.
	 * @param string $before  Content as it is now.
	 * @param bool   $in_full Keep the content itself, never only a pointer to a revision.
	 * @return array|null The stored copy, or null when it could not be stored.
	 */
	public static function add( int $post_id, string $before, bool $in_full = false ): ?array {
		$revision = $in_full ? 0 : self::revision_holding( $post_id, $before );
		$copy     = [
			'id'      => \wp_generate_uuid4(),
			'post_id' => $post_id,
			'user_id' => \get_current_user_id(),
			'created' => time(),
		] + (
			$revision
				? [
					'revision' => $revision,
					'hash'     => md5( $before ),
				]
				: [ 'before' => $before ]
		);
		if ( ! \add_post_meta( $post_id, self::META_KEY, \wp_slash( $copy ) ) ) {
			return null;
		}

		return $copy;
	}

	/**
	 * The page content a stored copy stands for.
	 *
	 * @since NEXT_VERSION
	 * @param array $copy Stored copy.
	 * @return string|null Null when the revision it points at is gone or no longer holds it.
	 */
	public static function content( array $copy ): ?string {
		if ( ! isset( $copy['revision'] ) ) {
			return isset( $copy['before'] ) ? (string) $copy['before'] : null;
		}

		$id = (int) $copy['revision'];
		if ( \wp_is_post_revision( $id ) !== (int) $copy['post_id'] ) {
			return null;
		}
		$content = (string) \get_post_field( 'post_content', $id, 'raw' );

		return md5( $content ) === ( $copy['hash'] ?? '' ) ? $content : null;
	}

	/**
	 * Drop the oldest copies beyond the limit, once a change has been saved.
	 *
	 * @since 2.7.0
	 * @param int $post_id Page.
	 * @return void
	 */
	public static function prune( int $post_id ): void {
		$copies = self::all( $post_id );
		foreach ( \array_slice( $copies, 0, max( 0, count( $copies ) - self::KEEP ) ) as $oldest ) {
			self::delete( $post_id, $oldest );
		}
	}

	/**
	 * The copies of a page, oldest first.
	 *
	 * @since 2.7.0
	 * @param int $post_id Page.
	 * @return array<int, array<string, mixed>>
	 */
	public static function all( int $post_id ): array {
		// A plugin that duplicates a page copies its meta, so a copy counts only for the page it was made from.
		return array_values(
			array_filter(
				(array) \get_post_meta( $post_id, self::META_KEY, false ),
				static fn( $copy ): bool => \is_array( $copy ) && ( $copy['post_id'] ?? 0 ) === $post_id
			)
		);
	}

	/**
	 * Remove one copy.
	 *
	 * @since 2.7.0
	 * @param int   $post_id Page.
	 * @param array $copy    Stored copy.
	 * @return void
	 */
	public static function delete( int $post_id, array $copy ): void {
		\delete_post_meta( $post_id, self::META_KEY, \wp_slash( $copy ) );
	}

	/**
	 * The revision that holds this content byte for byte, made now if there is none.
	 *
	 * @since NEXT_VERSION
	 * @param int    $post_id Page.
	 * @param string $content Content as it is now.
	 * @return int Revision ID, or 0 when the content has to be kept in full.
	 */
	private static function revision_holding( int $post_id, string $content ): int {
		$post = \get_post( $post_id );
		// Anything less than every revision and the one wanted can be trimmed away.
		if ( ! $post instanceof \WP_Post || -1 !== \wp_revisions_to_keep( $post ) ) {
			return 0;
		}

		foreach ( \wp_get_post_revisions( $post_id, [ 'posts_per_page' => self::KEEP ] ) as $revision ) {
			// An autosave is overwritten by the next one.
			if ( ! \wp_is_post_autosave( $revision ) && $revision->post_content === $content ) {
				return $revision->ID;
			}
		}

		$made = \wp_save_post_revision( $post_id );
		if ( ! \is_int( $made ) || $made <= 0 ) {
			return 0;
		}
		if ( \get_post_field( 'post_content', $made, 'raw' ) === $content ) {
			return $made;
		}
		// A filter altered it on the way in, so it is not the page and must not be left to restore.
		\wp_delete_post_revision( $made );

		return 0;
	}
}
