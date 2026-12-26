<?php
/**
 * The page as it was before Plume was asked to change it.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps a copy of the saved page before every request, and gives it back.
 *
 * Revisions would not do on their own: a site can switch them off, and WordPress counts
 * autosaves towards a revision limit, so the one wanted can be gone after two saves.
 * Nothing here checks permissions: the caller does.
 *
 * @since NEXT_VERSION
 */
final class PageVersions {

	/**
	 * Keep the saved page, unless the newest copy already holds it.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $post Page.
	 * @return array|null|false The copy made now; null when none was needed; false when it could not be kept.
	 */
	public static function keep( \WP_Post $post ): array|null|false {
		if ( '' === $post->post_content || self::newest( $post->ID ) === $post->post_content ) {
			return null;
		}

		$copy = BeforeCopies::add( $post->ID, $post->post_content );
		if ( null === $copy ) {
			return false;
		}
		// Read back, so no request goes out on the strength of a copy that was not stored as sent.
		\wp_cache_delete( $post->ID, 'post_meta' );
		if ( self::newest( $post->ID ) !== $post->post_content ) {
			BeforeCopies::delete( $post->ID, $copy );
			return false;
		}
		BeforeCopies::prune( $post->ID );

		return $copy;
	}

	/**
	 * What can be put back: the newest copy, when the saved page differs from it.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $post Page.
	 * @return string|null
	 */
	public static function earlier( \WP_Post $post ): ?string {
		$copy = self::newest( $post->ID );

		return null === $copy || $copy === $post->post_content ? null : $copy;
	}

	/**
	 * The content of the newest copy.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Page.
	 * @return string|null
	 */
	private static function newest( int $post_id ): ?string {
		$copies = BeforeCopies::all( $post_id );

		return [] === $copies ? null : (string) end( $copies )['before'];
	}
}
