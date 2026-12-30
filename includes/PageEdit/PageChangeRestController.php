<?php
/**
 * The routes behind the block editor's change box.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Core\RestApi;
use Plume\Providers\ProviderFactory;
use Plume\Settings\ProviderSettings;
use Plume\Tiers\TierManager;
use Plume\Tools\ToolRegistry;

/**
 * `POST /page-changes/{id}` asks for a change, `GET /page-changes/{id}/earlier` gives back
 * the page as it was before. Neither saves the page. `POST /page-changes/{id}/save` saves a
 * change the person was shown beside the chat, and `/discard` forgets it.
 *
 * @since NEXT_VERSION
 */
final class PageChangeRestController {

	/**
	 * Longest request, and longest earlier request or answer, in characters.
	 *
	 * @since NEXT_VERSION
	 */
	public const MAX_REQUEST_LENGTH = 2000;

	/**
	 * Earlier requests sent along, so that "make it shorter" can be understood.
	 *
	 * @since NEXT_VERSION
	 */
	public const MAX_HISTORY = 2;

	/**
	 * Register the routes.
	 *
	 * The markup arguments have a type and no sanitiser, because a text sanitiser would
	 * change the page. PageChangeRequest checks what WordPress would do on saving it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_routes(): void {
		$permission = static fn( \WP_REST_Request $request ): bool => \current_user_can( 'edit_post', (int) $request['post_id'] );
		$text       = [
			'type'    => 'string',
			'default' => '',
		];

		$args = [
			'sections' => [
				'type'     => 'array',
				'required' => true,
				'maxItems' => 500,
				'items'    => [ 'type' => 'string' ],
			],
			'locked'   => [
				'type'    => 'array',
				'default' => [],
				'items'   => [
					'type'    => 'integer',
					'minimum' => 0,
				],
			],
			'title'    => $text,
			'excerpt'  => $text,
			'request'  => [
				'type'      => 'string',
				'required'  => true,
				'minLength' => 1,
				'maxLength' => self::MAX_REQUEST_LENGTH,
			],
			'section'  => [
				'type'    => 'integer',
				'minimum' => 0,
			],
			'history'  => [
				'type'     => 'array',
				'default'  => [],
				'maxItems' => self::MAX_HISTORY,
				'items'    => [
					'type'                 => 'object',
					'required'             => [ 'asked', 'answered' ],
					'additionalProperties' => false,
					'properties'           => [
						'asked'    => [
							'type'      => 'string',
							'maxLength' => self::MAX_REQUEST_LENGTH,
						],
						'answered' => [
							'type'      => 'string',
							'maxLength' => self::MAX_REQUEST_LENGTH,
						],
					],
				],
			],
		];

		RestApi::register(
			'/page-changes/(?P<post_id>\d+)',
			$permission,
			[
				'methods'  => \WP_REST_Server::CREATABLE,
				'callback' => [ self::class, 'change' ],
				'args'     => $args,
			]
		);

		RestApi::register(
			'/page-changes/(?P<post_id>\d+)/apply',
			$permission,
			[
				'methods'  => \WP_REST_Server::CREATABLE,
				'callback' => [ self::class, 'apply' ],
				'args'     => array_intersect_key( $args, array_flip( [ 'sections', 'locked', 'title', 'excerpt' ] ) ) + [
					'change' => [
						'type'     => 'string',
						'required' => true,
					],
				],
			]
		);

		foreach ( [ 'save', 'discard' ] as $name ) {
			RestApi::register(
				'/page-changes/(?P<post_id>\d+)/' . $name,
				$permission,
				[
					'methods'  => \WP_REST_Server::CREATABLE,
					'callback' => [ self::class, $name ],
					'args'     => [
						'change' => [
							'type'     => 'string',
							'required' => true,
						],
					],
				]
			);
		}

		RestApi::register(
			'/page-changes/(?P<post_id>\d+)/earlier',
			$permission,
			[
				'methods'  => \WP_REST_Server::READABLE,
				'callback' => [ self::class, 'earlier' ],
			]
		);
	}

	/**
	 * Ask for a change.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function change( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$section = $request->get_param( 'section' );
		$result  = self::requests()->run(
			(int) $request['post_id'],
			self::editor_input( $request ) + [
				'request' => (string) $request->get_param( 'request' ),
				'section' => null === $section ? null : (int) $section,
				'history' => array_values( (array) $request->get_param( 'history' ) ),
			]
		);

		return \is_wp_error( $result ) ? $result : new \WP_REST_Response( $result );
	}

	/**
	 * Apply a change that was worked out from chat, once.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function apply( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post_id = (int) $request['post_id'];
		$id      = (string) $request->get_param( 'change' );
		$result  = PageChangeRequest::alone(
			static function () use ( $request, $id, $post_id ): array|\WP_Error {
				// Read under the lock, so that it cannot be applied twice at once.
				$kept = KeptChange::find( $id, \get_current_user_id(), $post_id );
				if ( null === $kept ) {
					return PageChangeRequest::gone();
				}
				$result = self::requests()->apply_kept( $post_id, self::editor_input( $request ), $kept );
				if ( ! \is_wp_error( $result ) ) {
					KeptChange::forget( $id );
				}

				return $result;
			},
			// The same lock as saving from the chat, so that one change is not taken twice.
			'page_' . $post_id
		);

		return \is_wp_error( $result ) ? $result : new \WP_REST_Response( $result );
	}

	/**
	 * Apply a change that was worked out from chat to the saved page.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function save( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$result = self::requests()->save_kept( (int) $request['post_id'], (string) $request->get_param( 'change' ) );

		return \is_wp_error( $result ) ? $result : new \WP_REST_Response( $result );
	}

	/**
	 * Forget a change the person does not want.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function discard( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post_id = (int) $request['post_id'];
		$post    = self::editor()->access( $post_id );
		if ( \is_wp_error( $post ) ) {
			return $post;
		}
		$id      = (string) $request->get_param( 'change' );
		$discard = static function () use ( $id, $post_id ): array|\WP_Error {
			if ( null === KeptChange::find( $id, \get_current_user_id(), $post_id ) ) {
				return PageChangeRequest::gone();
			}
			KeptChange::forget( $id );

			return [ 'state' => 'discarded' ];
		};
		// The same locks as saving, so that the two cannot cross.
		$result = PageChangeRequest::reviewing( static fn(): array|\WP_Error => PageChangeRequest::alone( $discard, 'page_' . $post_id ) );

		return \is_wp_error( $result ) ? $result : new \WP_REST_Response( $result );
	}

	/**
	 * The page as the editor holds it.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request.
	 * @return array{sections: string[], locked: int[], title: string, excerpt: string}
	 */
	private static function editor_input( \WP_REST_Request $request ): array {
		return [
			'sections' => array_map( 'strval', array_values( (array) $request->get_param( 'sections' ) ) ),
			'locked'   => array_map( 'intval', array_values( (array) $request->get_param( 'locked' ) ) ),
			'title'    => (string) $request->get_param( 'title' ),
			'excerpt'  => (string) $request->get_param( 'excerpt' ),
		];
	}

	/**
	 * The request handler.
	 *
	 * @since NEXT_VERSION
	 * @return PageChangeRequest
	 */
	private static function requests(): PageChangeRequest {
		return new PageChangeRequest( self::editor(), new ProviderFactory( new ProviderSettings() ), TierManager::get_user_tier() );
	}

	/**
	 * The page as it was before Plume was last asked to change it.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error `content` is null when there is nothing to put back.
	 */
	public static function earlier( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( ! PageEditing::is_on() ) {
			return PageChangeRequest::switched_off();
		}
		$post = self::editor()->access( (int) $request['post_id'] );
		if ( \is_wp_error( $post ) ) {
			return $post;
		}

		return new \WP_REST_Response( [ 'content' => PageVersions::earlier( $post ) ] );
	}

	/**
	 * The page rules.
	 *
	 * @since NEXT_VERSION
	 * @return PageEditor
	 */
	private static function editor(): PageEditor {
		return new PageEditor( new ToolRegistry() );
	}
}
