<?php
/**
 * Which Elementor pages Plume may change, and what they hold.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Content\LayoutGuard;
use Plume\Core\Access;
use Plume\Tools\ToolRegistry;

/**
 * Pages only: headers, footers and pop-ups show on many pages and are left alone.
 *
 * @since NEXT_VERSION
 */
final class ElementorPage {

	/**
	 * Oldest Elementor supported.
	 *
	 * @since NEXT_VERSION
	 */
	public const MIN_VERSION = '3.31';

	/**
	 * Whether changing Elementor pages is switched on. Turning page editing off turns this off too.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function is_on(): bool {
		/**
		 * Filters whether Plume may change pages made with Elementor.
		 *
		 * On by default. Return false to leave those pages to Elementor alone.
		 *
		 * @since NEXT_VERSION
		 * @param bool $on Whether it is on. Default true.
		 */
		return PageEditing::is_on() && (bool) \apply_filters( 'plume_elementor_editing_enabled', true );
	}

	/**
	 * Whether a post is a page made with Elementor.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	public static function uses( \WP_Post $post ): bool {
		return 'page' === $post->post_type && 'Elementor' === LayoutGuard::page_builder( $post );
	}

	/**
	 * Whether chat may offer to change this page.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Page.
	 * @return bool
	 */
	public static function offers( int $post_id ): bool {
		return ! \is_wp_error( self::access( $post_id ) ) && PageEditing::can_ask();
	}

	/**
	 * The page, when the current user may have Plume change it.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Page.
	 * @return \WP_Post|\WP_Error
	 */
	public static function access( int $post_id ): \WP_Post|\WP_Error {
		$post = $post_id > 0 ? \get_post( $post_id ) : null;
		if ( ! Access::allows() || ! \current_user_can( 'edit_post', $post_id ) ) {
			return self::refuse( 'plume_page_forbidden', \__( 'You are not allowed to edit this page.', 'plume' ), 403 );
		}
		if ( null === $post || 'trash' === $post->post_status || ! self::uses( $post )
			|| ! \in_array( $post->post_type, ( new ToolRegistry() )->allowed_post_types(), true ) ) {
			return self::refuse( 'plume_page_type', \__( 'This page cannot be changed from here.', 'plume' ) );
		}
		if ( ! self::is_on() ) {
			return self::refuse( 'plume_page_editing_off', \__( 'Changing Elementor pages is switched off on this site.', 'plume' ), 403 );
		}
		if ( ! \defined( 'ELEMENTOR_VERSION' ) || \version_compare( ELEMENTOR_VERSION, self::MIN_VERSION, '<' ) || ! \class_exists( '\Elementor\Plugin' ) ) {
			return self::refuse( 'plume_elementor_old', \__( 'Update Elementor to let Plume change this page.', 'plume' ) );
		}
		$document = \Elementor\Plugin::$instance->documents->get( $post_id, false );
		// An older Elementor than the signatures describe may not have them.
		if ( ! $document || ! \method_exists( $document, 'get_autosave' ) || ! \method_exists( $document, 'get_wp_preview_url' ) ) {
			return self::refuse( 'plume_elementor_old', \__( 'Update Elementor to let Plume change this page.', 'plume' ) );
		}
		// Elementor's own role settings, and the pages it will not open.
		if ( ! $document->is_editable_by_current_user() ) {
			return self::refuse( 'plume_page_forbidden', \__( 'Elementor does not let your account edit this page.', 'plume' ), 403 );
		}

		return PageWrites::may_change( $post ) ?? PageWrites::locked_by_someone( $post ) ?? $post;
	}

	/**
	 * Whether what visitors see can be changed by this person, not only a draft.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $post Page.
	 * @return bool
	 */
	public static function may_save( \WP_Post $post ): bool {
		return ! \in_array( $post->post_status, [ 'publish', 'private', 'future' ], true ) || \current_user_can( 'publish_post', $post->ID );
	}

	/**
	 * The page's elements as stored.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Page or copy.
	 * @return array<mixed>
	 */
	public static function elements( int $post_id ): array {
		$data = \json_decode( (string) \get_metadata( 'post', $post_id, '_elementor_data', true ), true );

		return \is_array( $data ) ? $data : [];
	}

	/**
	 * A hash of what a change is worked out from, to tell whether the page has moved on.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Page or copy.
	 * @return string
	 */
	public static function fingerprint( int $post_id ): string {
		$post = \get_post( $post_id );

		return \md5(
			(string) \wp_json_encode(
				[
					(string) \get_metadata( 'post', $post_id, '_elementor_data', true ),
					\get_metadata( 'post', $post_id, '_elementor_page_settings', true ),
					(string) ( $post->post_title ?? '' ),
					(string) ( $post->post_excerpt ?? '' ),
				]
			)
		);
	}

	/**
	 * Build a refusal.
	 *
	 * @since NEXT_VERSION
	 * @param string $code    Stable code.
	 * @param string $message Message for the person.
	 * @param int    $status  HTTP status.
	 * @return \WP_Error
	 */
	public static function refuse( string $code, string $message, int $status = 409 ): \WP_Error {
		return new \WP_Error( $code, $message, [ 'status' => $status ] );
	}
}
