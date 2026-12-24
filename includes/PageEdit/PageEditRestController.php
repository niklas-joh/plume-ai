<?php
/**
 * REST routes behind the page review screen.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Core\RestApi;
use Plume\DB\ConversationStore;
use Plume\Modules\Chat\ChatPostActions;
use Plume\Tools\ToolRegistry;

/**
 * Where a person's click approves, discards or undoes a page change.
 *
 * Each route needs the REST nonce (core checks it for a signed in browser), and the
 * engine checks `edit_post` for the page on every call. The model has no way here.
 *
 * Routes:
 *   GET    /plume/v1/page-edits/{id}                    — a waiting change
 *   POST   /plume/v1/page-edits/{id}/apply              — approve and save it
 *   DELETE /plume/v1/page-edits/{id}                    — discard it
 *   GET    /plume/v1/pages/{post}/page-copies           — the page and its earlier versions
 *   POST   /plume/v1/pages/{post}/page-copies/{copy}/undo — put one back
 *
 * @since NEXT_VERSION
 */
final class PageEditRestController {

	/**
	 * How long after its last sign of life an editor tab still counts as open, in seconds.
	 *
	 * @since NEXT_VERSION
	 */
	private const LOCK_WINDOW = 150;

	/**
	 * Register the routes.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_routes(): void {
		$permission = RestApi::require_cap( 'edit_posts' );

		RestApi::register(
			'/page-edits/(?P<id>[a-f0-9-]+)',
			$permission,
			[
				[
					'methods'  => \WP_REST_Server::READABLE,
					'callback' => [ self::class, 'show' ],
				],
				[
					'methods'  => \WP_REST_Server::DELETABLE,
					'callback' => [ self::class, 'discard' ],
				],
			]
		);
		RestApi::register(
			'/page-edits/(?P<id>[a-f0-9-]+)/apply',
			$permission,
			[
				'methods'  => \WP_REST_Server::CREATABLE,
				'callback' => [ self::class, 'apply' ],
			]
		);
		RestApi::register(
			'/pages/(?P<post>\d+)/page-copies',
			$permission,
			[
				'methods'  => \WP_REST_Server::READABLE,
				'callback' => [ self::class, 'copies' ],
			]
		);
		RestApi::register(
			'/pages/(?P<post>\d+)/page-copies/(?P<copy>[a-f0-9-]+)/undo',
			$permission,
			[
				'methods'  => \WP_REST_Server::CREATABLE,
				'callback' => [ self::class, 'undo' ],
			]
		);
	}

	/**
	 * A waiting change: what it does, both bodies for the editor check, and where to see it.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function show( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id   = (string) $request['id'];
		$view = self::editor()->view( $id );
		if ( \is_wp_error( $view ) ) {
			return $view;
		}
		$post = $view['post'];

		return new \WP_REST_Response(
			[
				'id'             => $id,
				'post_id'        => $post->ID,
				'changes'        => $view['changes'],
				'current'        => $post->post_content,
				'proposed'       => $view['content'],
				'preview_url'    => PagePreview::url( $post->ID, $id ),
				'open_in_editor' => self::has_open_editor( $post->ID ),
			]
		);
	}

	/**
	 * Approve: save exactly what was shown.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function apply( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id     = (string) $request['id'];
		$result = self::editor()->apply( $id );
		if ( \is_wp_error( $result ) ) {
			return $result;
		}
		// So the chat reply that proposed it shows the page as updated.
		ChatPostActions::record_plan_executed( new ConversationStore(), \get_current_user_id(), $id, ChatPostActions::POST_UPDATED, $result['post_id'] );

		return new \WP_REST_Response( $result );
	}

	/**
	 * Drop a change the person does not want.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function discard( \WP_REST_Request $request ): \WP_REST_Response {
		$id = (string) $request['id'];
		// Proposals are kept under the person who asked, so this only ever drops their own.
		self::editor()->discard( $id );
		ChatPostActions::forget_plan_message( \get_current_user_id(), $id );

		return new \WP_REST_Response( [ 'discarded' => true ] );
	}

	/**
	 * A page, and the versions it can be put back to.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function copies( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post_id = (int) $request['post'];
		$copies  = self::editor()->copies( $post_id );
		if ( \is_wp_error( $copies ) ) {
			return $copies;
		}
		$post = \get_post( $post_id );
		if ( null === $post ) {
			return new \WP_Error( 'plume_page_not_found', \__( 'That page no longer exists.', 'plume' ), [ 'status' => 404 ] );
		}

		foreach ( $copies as &$copy ) {
			$user            = \get_userdata( $copy['user_id'] );
			$copy['by']      = $user ? $user->display_name : '';
			$copy['created'] = \wp_date( \get_option( 'date_format' ) . ' ' . \get_option( 'time_format' ), $copy['created'] );
			unset( $copy['user_id'] );
		}
		unset( $copy );

		return new \WP_REST_Response(
			[
				'post_id'  => $post_id,
				'title'    => \html_entity_decode( $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'status'   => $post->post_status,
				'live'     => self::is_live( $post ),
				'view_url' => \add_query_arg( PagePreview::QUERY_FRAME, '1', (string) \get_permalink( $post_id ) ),
				'edit_url' => (string) \get_edit_post_link( $post_id, 'raw' ),
				'enabled'  => PageEditing::is_on(),
				'copies'   => $copies,
			]
		);
	}

	/**
	 * Put a page back as it was before a change.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function undo( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$result = self::editor()->undo( (int) $request['post'], (string) $request['copy'] );

		return \is_wp_error( $result ) ? $result : new \WP_REST_Response( $result );
	}

	/**
	 * Whether visitors, or anyone besides its editors, can see this page.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $post Page.
	 * @return bool
	 */
	private static function is_live( \WP_Post $post ): bool {
		return \in_array( $post->post_status, [ 'publish', 'future', 'private' ], true );
	}

	/**
	 * Whether the current user has had the page open in the editor in the last few minutes.
	 *
	 * Core's lock check passes over the person's own tab, which would save its old copy
	 * over an approved change.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Page.
	 * @return bool
	 */
	private static function has_open_editor( int $post_id ): bool {
		[ $time, $user ] = array_pad( explode( ':', (string) \get_post_meta( $post_id, '_edit_lock', true ) ), 2, '' );

		return \get_current_user_id() === (int) $user && (int) $time > time() - self::LOCK_WINDOW;
	}

	/**
	 * The engine.
	 *
	 * @since NEXT_VERSION
	 * @return PageEditor
	 */
	private static function editor(): PageEditor {
		return new PageEditor( new ToolRegistry() );
	}
}
