<?php
/**
 * Draws a made page again in another look.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

use Plume\Content\LayoutGuard;
use Plume\PageEdit\PageWrites;
use Plume\PageKit\SectionKit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A page is only drawn again while it is exactly as Plume built it, so nobody's own work is ever
 * written over. Nothing but the content changes, and no AI is called.
 *
 * @since NEXT_VERSION
 */
final class PageRedraw {

	/**
	 * What a redraw needs, or why this page's look stays as it is.
	 *
	 * @since NEXT_VERSION
	 * @param string $id      List ID.
	 * @param int    $user_id The person asking.
	 * @return array{post: \WP_Post, meta: array<string, mixed>, sections: array<int, mixed>}|\WP_Error
	 */
	public static function check( string $id, int $user_id ): array|\WP_Error {
		$list = PageList::get( $id );
		if ( null === $list || (int) $list['user'] !== $user_id || ! $list['made'] ) {
			return PageMaker::gone();
		}
		$post = \get_post( (int) $list['post_id'] );
		if ( null === $post || 'page' !== $post->post_type ) {
			return self::kept();
		}
		if ( ! \current_user_can( 'edit_post', $post->ID ) ) {
			return new \WP_Error( 'plume_page_refused', \__( 'Your account is not allowed to edit this page.', 'plume' ), [ 'status' => 403 ] );
		}
		$refusal = PageCreation::refusal( $user_id );
		if ( null !== $refusal ) {
			return new \WP_Error( 'plume_page_refused', PageCreation::message( $refusal ), [ 'status' => 403 ] );
		}
		$refusal = PageWrites::may_change( $post ) ?? PageWrites::locked_by_someone( $post );
		if ( null !== $refusal ) {
			return $refusal;
		}

		$meta = \get_post_meta( $post->ID, PageMaker::META, true );
		// Only a draft still holding what Plume last built. A page builder keeps its own copy elsewhere.
		if ( 'draft' !== $post->post_status
			|| null !== LayoutGuard::page_builder( $post )
			|| ! is_array( $meta )
			|| ! isset( $meta['built'], $meta['sections'], $meta['shows_title'] )
			|| md5( $post->post_content ) !== $meta['built']
			|| self::has_unsaved_work( $post )
		) {
			return self::kept();
		}

		// A picture or form lost since the page was made must not vanish from it unnoticed.
		[ $sections ] = PageMaker::still_usable( (array) $list['sections'] );
		if ( PageLooks::fingerprint( $sections ) !== $meta['sections'] ) {
			return self::kept();
		}

		// Nor may a layout be swapped for another because what drew it has gone.
		if ( ! SectionKit::can_draw( $sections ) ) {
			return new \WP_Error( 'plume_page_look_kept', \__( 'This page uses a layout that is no longer available, so its design stays as it is.', 'plume' ), [ 'status' => 409 ] );
		}

		return [
			'post'     => $post,
			'meta'     => $meta,
			'sections' => $sections,
		];
	}

	/**
	 * Draw the page in a look.
	 *
	 * @since NEXT_VERSION
	 * @param string $id      List ID.
	 * @param int    $user_id The person who clicked.
	 * @param string $look    One of PageLooks::ids().
	 * @return true|\WP_Error
	 */
	public function redraw( string $id, int $user_id, string $look ): bool|\WP_Error {
		// Asked before the lock too, so that nothing is written for a list that is not this person's.
		$found = self::check( $id, $user_id );
		if ( \is_wp_error( $found ) ) {
			return $found;
		}
		// A design deleted since the card was drawn must not quietly become another.
		if ( ! \in_array( $look, PageLooks::ids(), true ) ) {
			return PageDesigns::gone();
		}
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		// The same lock as making, so that two clicks never write at once.
		$lock = 'plume_make_' . $id;
		if ( ! \WP_Upgrader::create_lock( $lock, MINUTE_IN_SECONDS ) ) {
			return new \WP_Error( 'plume_page_busy', \__( 'This page is being changed. Give it a moment, then try again.', 'plume' ), [ 'status' => 409 ] );
		}
		// Read again under the lock: the page may have been saved since it was first asked about.
		\clean_post_cache( $found['post']->ID );
		try {
			return $this->redraw_locked( $id, $user_id, $look );
		} finally {
			\WP_Upgrader::release_lock( $lock );
		}
	}

	/**
	 * Draw the page while holding the lock.
	 *
	 * @since NEXT_VERSION
	 * @param string $id      List ID.
	 * @param int    $user_id The person who clicked.
	 * @param string $look    One of PageLooks::ids().
	 * @return true|\WP_Error
	 */
	private function redraw_locked( string $id, int $user_id, string $look ): bool|\WP_Error {
		$found = self::check( $id, $user_id );
		if ( \is_wp_error( $found ) ) {
			return $found;
		}
		[
			'post'     => $post,
			'meta'     => $meta,
			'sections' => $sections,
		] = $found;

		$design  = PageLooks::settings( $look );
		$content = SectionKit::for_look( $design['style'], $design )->page( [ 'sections' => $sections ], (bool) $meta['shows_title'] );
		if ( \is_wp_error( $content ) ) {
			return self::kept();
		}
		if ( $content !== $post->post_content ) {
			$refusal = PageWrites::would_alter( $post, $post->post_content ) ?? PageWrites::would_alter( $post, $content );
			if ( null !== $refusal ) {
				return $refusal;
			}
			$saved = PageWrites::save( $post, $content );
			if ( \is_wp_error( $saved ) ) {
				return $saved;
			}
		}

		\update_post_meta(
			$post->ID,
			PageMaker::META,
			\wp_slash(
				array_merge(
					$meta,
					[
						'look'   => $look,
						'design' => $design,
						'built'  => md5( $content ),
					]
				)
			)
		);
		PageSource::add( $post->ID, $design );
		PageLooks::remember( $look, $user_id );

		return true;
	}

	/**
	 * Whether someone has an autosave of this page that differs from what is saved.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $post Page.
	 * @return bool
	 */
	private static function has_unsaved_work( \WP_Post $post ): bool {
		$autosave = \wp_get_post_autosave( $post->ID );

		return false !== $autosave
			&& $autosave->post_modified_gmt > $post->post_modified_gmt
			&& $autosave->post_content !== $post->post_content;
	}

	/**
	 * The answer for a page whose look can no longer be changed.
	 *
	 * @since NEXT_VERSION
	 * @return \WP_Error
	 */
	private static function kept(): \WP_Error {
		return new \WP_Error( 'plume_page_look_kept', \__( 'This page has been changed since it was made, so its design stays as it is.', 'plume' ), [ 'status' => 409 ] );
	}
}
