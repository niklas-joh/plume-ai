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
 * the page as it was before. Neither saves the page.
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

		RestApi::register(
			'/page-changes/(?P<post_id>\d+)',
			$permission,
			[
				'methods'  => \WP_REST_Server::CREATABLE,
				'callback' => [ self::class, 'change' ],
				'args'     => [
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
				],
			]
		);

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
		$result  = ( new PageChangeRequest( self::editor(), new ProviderFactory( new ProviderSettings() ), TierManager::get_user_tier() ) )->run(
			(int) $request['post_id'],
			[
				'sections' => array_map( 'strval', array_values( (array) $request->get_param( 'sections' ) ) ),
				'locked'   => array_map( 'intval', array_values( (array) $request->get_param( 'locked' ) ) ),
				'title'    => (string) $request->get_param( 'title' ),
				'excerpt'  => (string) $request->get_param( 'excerpt' ),
				'request'  => (string) $request->get_param( 'request' ),
				'section'  => null === $section ? null : (int) $section,
				'history'  => array_values( (array) $request->get_param( 'history' ) ),
			]
		);

		return \is_wp_error( $result ) ? $result : new \WP_REST_Response( $result );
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
