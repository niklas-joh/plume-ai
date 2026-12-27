<?php
/**
 * The two WordPress revisions either side of a change Plume saved.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Content;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps no copy of its own: a change is found again through the revisions WordPress keeps.
 *
 * WordPress shows a revision by comparing it with the next older entry, autosaves included.
 * So a pair is only worth keeping when the older one directly precedes the newer one.
 *
 * @since NEXT_VERSION
 */
final class ChangeRevisions {

	/**
	 * How far back to look for the newest saved revision past any autosaves (one per author).
	 *
	 * @since NEXT_VERSION
	 */
	private const LOOK_BACK = 10;

	/**
	 * The newest revision of a post that is not an autosave.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Post id.
	 * @return int Revision id, or 0 when there is none or revisions are off.
	 */
	public static function latest( int $post_id ): int {
		$revisions = self::newest_first( $post_id );
		$index     = self::latest_index( $revisions );
		return null === $index ? 0 : (int) $revisions[ $index ]->ID;
	}

	/**
	 * The pair for a save that has just happened.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Post that was saved.
	 * @param int $before  What latest() returned before the save.
	 * @return array{before:int,after:int}|null Null when the save made no revision (a change of
	 *                                          status alone), or one WordPress would compare with
	 *                                          something other than $before.
	 */
	public static function pair( int $post_id, int $before ): ?array {
		if ( 0 === $before ) {
			return null;
		}
		$revisions = self::newest_first( $post_id );
		$index     = self::latest_index( $revisions );
		if ( null === $index || (int) $revisions[ $index ]->ID === $before || (int) ( $revisions[ $index + 1 ]->ID ?? 0 ) !== $before ) {
			return null;
		}
		return [
			'before' => $before,
			'after'  => (int) $revisions[ $index ]->ID,
		];
	}

	/**
	 * A stored pair, or null when it is not two revision ids.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $pair Candidate, e.g. decoded from a message's meta.
	 * @return array{before:int,after:int}|null
	 */
	public static function clean( mixed $pair ): ?array {
		if ( ! is_array( $pair ) ) {
			return null;
		}
		$before = \absint( $pair['before'] ?? 0 );
		$after  = \absint( $pair['after'] ?? 0 );
		return 0 === $before || 0 === $after ? null : [
			'before' => $before,
			'after'  => $after,
		];
	}

	/**
	 * Where the current user can see what a saved change did.
	 *
	 * WordPress 7.1 and later shows a revision in the block editor, with the changes marked on
	 * the post. Otherwise its compare screen is used.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post                    $post     Post that was changed; the caller has checked
	 *                                              that the current user may edit it.
	 * @param array{before:int,after:int} $pair     Revisions either side of the change.
	 * @param string                      $edit_url The post's editor address, '' when it has none.
	 * @return string '' when the site no longer keeps revisions, or either of the two has gone.
	 */
	public static function url( \WP_Post $post, array $pair, string $edit_url ): string {
		if ( ! \wp_revisions_enabled( $post ) ) {
			return '';
		}
		foreach ( $pair as $id ) {
			$revision = \get_post( $id );
			if ( ! $revision instanceof \WP_Post || 'revision' !== $revision->post_type || $post->ID !== (int) $revision->post_parent ) {
				return '';
			}
		}
		if ( '' !== $edit_url && \is_wp_version_compatible( '7.1' ) ) {
			if ( ! function_exists( 'use_block_editor_for_post' ) ) {
				require_once ABSPATH . 'wp-admin/includes/post.php';
			}
			if ( \use_block_editor_for_post( $post ) ) {
				return \add_query_arg( 'revision', $pair['after'], $edit_url );
			}
		}
		return \add_query_arg( 'revision', $pair['after'], \admin_url( 'revision.php' ) );
	}

	/**
	 * A post's newest revisions, autosaves included, in the order WordPress compares them.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Post id.
	 * @return \WP_Post[] Newest first; empty when revisions are off.
	 */
	private static function newest_first( int $post_id ): array {
		return array_values( \wp_get_post_revisions( $post_id, [ 'posts_per_page' => self::LOOK_BACK ] ) );
	}

	/**
	 * Position of the newest entry that is not an autosave.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post[] $revisions Newest first.
	 * @return int|null
	 */
	private static function latest_index( array $revisions ): ?int {
		foreach ( $revisions as $index => $revision ) {
			if ( ! \wp_is_post_autosave( $revision ) ) {
				return $index;
			}
		}
		return null;
	}
}
