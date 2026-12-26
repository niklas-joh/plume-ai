<?php
/**
 * The private copy of a page as it was before a change.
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
 * They are private post meta, not revisions, which a site can switch off or trim. Meta
 * stores the bytes as they are, is deleted with the page, is not offered over REST and
 * is left out of exports. Nothing here checks permissions: the caller does.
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
		return \is_array( $keys ) ? array_values( array_diff( $keys, [ self::META_KEY ] ) ) : $keys;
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
		return self::META_KEY === $meta_key || (bool) $skip;
	}

	/**
	 * Store the content a page is about to lose.
	 *
	 * @since 2.7.0
	 * @param int    $post_id Page.
	 * @param string $before  Content as it is now.
	 * @return array|null The stored copy, or null when it could not be stored.
	 */
	public static function add( int $post_id, string $before ): ?array {
		$copy = [
			'id'      => \wp_generate_uuid4(),
			'post_id' => $post_id,
			'user_id' => \get_current_user_id(),
			'created' => time(),
			'before'  => $before,
		];
		if ( ! \add_post_meta( $post_id, self::META_KEY, \wp_slash( $copy ) ) ) {
			return null;
		}

		return $copy;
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
}
