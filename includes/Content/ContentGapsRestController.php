<?php
/**
 * REST controller for the content gap counts.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Content;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Core\ModuleRegistry;
use Plume\Core\RestApi;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * GET /plume/v1/content-gaps: counts of posts that need SEO fields or a featured image.
 *
 * @since NEXT_VERSION
 */
final class ContentGapsRestController {

	/**
	 * Admin screen that fixes each gap type. The UI maps it to plumeData.urls.
	 *
	 * @since NEXT_VERSION
	 */
	public const SCREENS = [
		'seo_fields'       => 'seo',
		'meta_description' => 'seo',
		'seo_title'        => 'seo',
		'featured_image'   => 'images',
	];

	/**
	 * Register the content gaps route.
	 *
	 * The schema is a route-level sibling of the endpoint array, as in core
	 * controllers, so OPTIONS requests expose it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_routes(): void {
		register_rest_route(
			RestApi::API_NAMESPACE,
			'/content-gaps',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ self::class, 'handle' ],
					'permission_callback' => [ self::class, 'check_permission' ],
					'args'                => [],
				],
				'schema' => [ self::class, 'get_schema' ],
			]
		);
	}

	/**
	 * Allow users who can open the Dashboard, SEO and Images screens.
	 *
	 * @since NEXT_VERSION
	 * @return true|\WP_Error True when allowed; 401 when logged out, 403 otherwise.
	 */
	public static function check_permission(): bool|\WP_Error {
		if ( current_user_can( 'edit_posts' ) ) {
			return true;
		}

		return new \WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to view this.', 'plume' ),
			[ 'status' => rest_authorization_required_code() ]
		);
	}

	/**
	 * Return the gap counts for the current user.
	 *
	 * `first_post` is built per request because it depends on the user, and it
	 * is null when the count is 0, the post no longer exists, or the user cannot
	 * edit it. `first_post.title` is plain text: render it as text, never as HTML.
	 *
	 * Gaps whose screen belongs to a disabled module are omitted, since that
	 * screen is not registered. `total` still counts every post in scope.
	 *
	 * @since NEXT_VERSION
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public static function handle( WP_REST_Request $request ): WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by WP_REST_Server callback signature.
		$data  = ContentGaps::get_for_user( get_current_user_id() );
		$types = self::enabled_gap_types();

		$ids = [];
		foreach ( $types as $type ) {
			$gap = $data['gaps'][ $type ];
			if ( $gap['count'] > 0 && null !== $gap['first_post_id'] ) {
				$ids[] = $gap['first_post_id'];
			}
		}
		if ( [] !== $ids ) {
			// Posts only: get_the_title() and get_edit_post_link() need no terms or meta.
			_prime_post_caches( array_values( array_unique( $ids ) ), false, false );
		}

		$gaps = [];
		foreach ( $types as $type ) {
			// get_for_user() returns every GAP_TYPES key whatever the module toggles, so
			// the cache is shared; this response leaves out the gaps of disabled modules.
			$gap = $data['gaps'][ $type ];

			$gaps[ $type ] = [
				'count'      => (int) $gap['count'],
				'screen'     => self::SCREENS[ $type ],
				'first_post' => ( $gap['count'] > 0 && null !== $gap['first_post_id'] )
					? self::first_post( (int) $gap['first_post_id'] )
					: null,
			];
		}

		return new WP_REST_Response(
			[
				'scope'       => $data['scope'],
				'post_types'  => $data['post_types'],
				'total'       => (int) $data['total'],
				// stdClass when empty (SEO and Images both off) so JSON has `{}`, matching the object schema.
				'gaps'        => [] === $gaps ? new \stdClass() : $gaps,
				'computed_at' => gmdate( 'c', (int) $data['computed_at'] ),
			],
			200
		);
	}

	/**
	 * JSON Schema for the response.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, mixed>
	 */
	public static function get_schema(): array {
		$gap_properties = [];
		foreach ( self::enabled_gap_types() as $type ) {
			$gap_properties[ $type ] = self::gap_schema();
		}

		return [
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'plume-content-gaps',
			'type'       => 'object',
			'properties' => [
				'scope'       => [
					'description' => __( 'Whether the counts cover every post on the site or only the posts the current user may edit.', 'plume' ),
					'type'        => 'string',
					'enum'        => [ 'site', 'own' ],
					'readonly'    => true,
				],
				'post_types'  => [
					'description' => __( 'Post types included in the counts.', 'plume' ),
					'type'        => 'array',
					'items'       => [ 'type' => 'string' ],
					'readonly'    => true,
				],
				'total'       => [
					'description' => __( 'Number of posts included in the counts.', 'plume' ),
					'type'        => 'integer',
					'minimum'     => 0,
					'readonly'    => true,
				],
				'gaps'        => [
					'description' => __( 'Count and first post for each gap type.', 'plume' ),
					'type'        => 'object',
					// stdClass when empty (SEO and Images both off) so the schema's
					// `properties` serialises as `{}` rather than `[]`, matching the response.
					'properties'  => [] === $gap_properties ? new \stdClass() : $gap_properties,
					'readonly'    => true,
				],
				'computed_at' => [
					'description' => __( 'When the counts were computed (UTC).', 'plume' ),
					'type'        => 'string',
					'format'      => 'date-time',
					'readonly'    => true,
				],
			],
		];
	}

	/**
	 * Gap types whose fixing screen's module is enabled, in GAP_TYPES order.
	 *
	 * SCREENS values are module slugs ('seo', 'images').
	 *
	 * @since NEXT_VERSION
	 * @return string[]
	 */
	private static function enabled_gap_types(): array {
		$modules = new ModuleRegistry();

		return array_values(
			array_filter(
				ContentGaps::GAP_TYPES,
				static fn( string $type ): bool => $modules->is_enabled( self::SCREENS[ $type ] )
			)
		);
	}

	/**
	 * Schema for one gap entry.
	 *
	 * @return array<string, mixed>
	 */
	private static function gap_schema(): array {
		return [
			'type'       => 'object',
			'properties' => [
				'count'      => [
					'type'    => 'integer',
					'minimum' => 0,
				],
				'screen'     => [
					'type' => 'string',
					'enum' => array_values( array_unique( self::SCREENS ) ),
				],
				'first_post' => [
					'type'       => [ 'object', 'null' ],
					'properties' => [
						'id'       => [ 'type' => 'integer' ],
						'type'     => [ 'type' => 'string' ],
						'title'    => [ 'type' => 'string' ],
						'edit_url' => [
							'type'   => 'string',
							'format' => 'uri',
						],
					],
				],
			],
		];
	}

	/**
	 * Build the first-post summary, or null when it cannot be linked.
	 *
	 * @param int $post_id Post ID from the cached counts.
	 * @return array{id: int, type: string, title: string, edit_url: string}|null
	 */
	private static function first_post( int $post_id ): ?array {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			// Deleted since the counts were cached; the count stays as cached.
			return null;
		}

		// Null when the user cannot edit the post. Scoping should prevent this already.
		$edit_url = get_edit_post_link( $post_id, 'raw' );
		if ( null === $edit_url || '' === $edit_url ) {
			return null;
		}

		return [
			'id'       => $post_id,
			'type'     => $post->post_type,
			'title'    => html_entity_decode( wp_strip_all_tags( get_the_title( $post ) ), ENT_QUOTES, 'UTF-8' ),
			'edit_url' => $edit_url,
		];
	}
}
