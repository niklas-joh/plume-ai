<?php
/**
 * REST routes behind the designer.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

use Plume\Core\RestApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the designs a person can choose from and keeps their choice. No AI is called and nothing
 * leaves the site.
 *
 * @since NEXT_VERSION
 */
final class DesignRestController {

	/**
	 * Register the routes.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function register_routes(): void {
		RestApi::register(
			'/design-choice',
			[ self::class, 'may_choose' ],
			[
				[
					'methods'  => \WP_REST_Server::READABLE,
					'callback' => [ $this, 'show' ],
				],
				[
					'methods'  => \WP_REST_Server::CREATABLE,
					'callback' => [ $this, 'save' ],
					'args'     => [
						'design' => [
							'required' => true,
							'type'     => 'string',
							'enum'     => PageLooks::ids(),
						],
						// The card the design was picked on, when it was picked on one.
						'page'   => [
							'type'    => 'string',
							'pattern' => '^[a-z0-9]{24}$',
						],
					],
				],
			]
		);
	}

	/**
	 * A design only matters to someone who may make pages.
	 *
	 * @since NEXT_VERSION
	 * @return true|\WP_Error
	 */
	public static function may_choose(): bool|\WP_Error {
		$user_id = \get_current_user_id();
		$refusal = PageCreation::refusal( $user_id );
		if ( null === $refusal && \current_user_can( 'edit_pages' ) ) {
			return true;
		}

		return new \WP_Error(
			'rest_forbidden',
			PageCreation::message( $refusal ?? PageCreation::NOT_PERMITTED ),
			[ 'status' => 403 ]
		);
	}

	/**
	 * The person's design and the previews of each.
	 *
	 * @since NEXT_VERSION
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function show(): \WP_REST_Response|\WP_Error {
		if ( ! PageLooks::enabled() ) {
			return self::switched_off();
		}

		return new \WP_REST_Response(
			[
				'design'   => PageLooks::choose(),
				'swatch'   => PageLooks::swatch(),
				// An object even when empty, which is where previews cannot be drawn.
				'previews' => (object) SamplePage::addresses(),
			]
		);
	}

	/**
	 * Keep the design picked.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( ! PageLooks::enabled() ) {
			return self::switched_off();
		}
		$design = (string) $request['design'];
		PageLooks::remember( $design );
		if ( null !== $request['page'] ) {
			PageList::keep_look( (string) $request['page'], \get_current_user_id(), $design );
		}

		return new \WP_REST_Response( [ 'design' => $design ] );
	}

	/**
	 * The answer while the choice of designs is switched off.
	 *
	 * @return \WP_Error
	 */
	private static function switched_off(): \WP_Error {
		return new \WP_Error( 'rest_no_route', \__( 'Choosing a design is switched off on this site.', 'plume' ), [ 'status' => 404 ] );
	}
}
