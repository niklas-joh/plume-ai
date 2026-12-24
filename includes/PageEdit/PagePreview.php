<?php
/**
 * Shows a proposed change on the real page, to the person reviewing it only.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Tools\ToolRegistry;

/**
 * Swaps the page's content for the proposed content while the page is drawn.
 *
 * Nothing is written: no autosave, no revision. The swap happens on a copy of the post,
 * in the main query only, for the person who holds the proposal and a matching nonce.
 *
 * @since NEXT_VERSION
 */
final class PagePreview {

	/**
	 * Query argument naming the proposal to show.
	 *
	 * @since NEXT_VERSION
	 */
	public const QUERY_PROPOSAL = 'plume_page_preview';

	/**
	 * Query argument that marks a page drawn inside the review screen.
	 *
	 * @since NEXT_VERSION
	 */
	public const QUERY_FRAME = 'plume_page_frame';

	/**
	 * Hook in only for a request that asks for a preview.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_hooks(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only says whether to hook in; show() checks the nonce.
		if ( isset( $_GET[ self::QUERY_PROPOSAL ] ) || isset( $_GET[ self::QUERY_FRAME ] ) ) {
			\add_action( 'init', [ self::class, 'start' ] );
		}
	}

	/**
	 * The nonce action of one proposal's preview.
	 *
	 * @since NEXT_VERSION
	 * @param string $proposal_id Proposal.
	 * @return string
	 */
	public static function nonce_action( string $proposal_id ): string {
		return 'plume_page_preview_' . $proposal_id;
	}

	/**
	 * The address that draws a page with a proposed change, for the current user.
	 *
	 * @since NEXT_VERSION
	 * @param int    $post_id     Page.
	 * @param string $proposal_id Proposal.
	 * @return string
	 */
	public static function url( int $post_id, string $proposal_id ): string {
		return \add_query_arg(
			[
				self::QUERY_PROPOSAL => $proposal_id,
				self::QUERY_FRAME    => '1',
				'_wpnonce'           => \wp_create_nonce( self::nonce_action( $proposal_id ) ),
			],
			(string) \get_permalink( $post_id )
		);
	}

	/**
	 * Keep the request out of caches and search engines, and draw it as a visitor sees it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function start(): void {
		if ( \is_admin() || ! \is_user_logged_in() ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The name page caches look for.
		}
		\add_action( 'send_headers', 'nocache_headers' );
		\add_filter( 'wp_robots', 'wp_robots_no_robots' );
		\add_filter( 'show_admin_bar', '__return_false' );
		\add_filter( 'the_posts', [ self::class, 'show' ], 10, 2 );
	}

	/**
	 * Hand the main query the page with the proposed content.
	 *
	 * @since NEXT_VERSION
	 * @param mixed     $posts Posts the query found.
	 * @param \WP_Query $query The query.
	 * @return mixed
	 */
	public static function show( mixed $posts, \WP_Query $query ): mixed {
		if ( ! $query->is_main_query() || ! $query->is_singular() || ! \is_array( $posts ) || 1 !== \count( $posts ) ) {
			return $posts;
		}
		$id    = isset( $_GET[ self::QUERY_PROPOSAL ] ) ? \sanitize_key( \wp_unslash( $_GET[ self::QUERY_PROPOSAL ] ) ) : '';
		$nonce = isset( $_GET['_wpnonce'] ) ? \sanitize_key( \wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( '' === $id || ! \wp_verify_nonce( $nonce, self::nonce_action( $id ) ) ) {
			return $posts;
		}

		$view = ( new PageEditor( new ToolRegistry() ) )->view( $id );
		if ( \is_wp_error( $view ) || $view['post']->ID !== $posts[0]->ID ) {
			return $posts;
		}

		$shown               = clone $posts[0];
		$shown->post_content = $view['content'];
		// The reviewer can edit the page, so its password form would only hide the change.
		$shown->post_password = '';

		return [ $shown ];
	}
}
