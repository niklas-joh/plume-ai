<?php
/**
 * REST routes behind the designer.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

use Plume\Core\RestApi;
use Plume\PageKit\DesignSettings;
use Plume\PageKit\SectionKit;
use Plume\PageKit\ThemeColours;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the designs a person can choose from, keeps their choice, and saves, changes and deletes
 * the site's own designs. No AI is called and nothing leaves the site.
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
		$design = [
			'required' => true,
			'type'     => 'string',
			'pattern'  => PageLooks::ID_PATTERN,
		];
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
						'design' => $design,
						// The card the design was picked on, when it was picked on one.
						'page'   => [
							'type'    => 'string',
							'pattern' => '^[a-z0-9]{24}$',
						],
					],
				],
			]
		);

		$settings = [
			'name'   => [
				'required' => true,
				'type'     => 'string',
			],
			'style'  => [
				'required' => true,
				'type'     => 'string',
				'enum'     => SectionKit::LOOKS,
			],
			'colour' => [ 'type' => 'string' ],
		];
		foreach ( DesignSettings::CHOICES as $setting => $values ) {
			$settings[ $setting ] = [
				'type' => 'string',
				'enum' => array_merge( [ '' ], $values ),
			];
		}
		RestApi::register(
			'/page-designs',
			[ self::class, 'may_keep' ],
			[
				'methods'  => \WP_REST_Server::CREATABLE,
				'callback' => [ $this, 'create' ],
				'args'     => $settings,
			]
		);
		RestApi::register(
			'/page-designs/(?P<id>' . PageDesigns::ID_PATTERN . ')',
			[ self::class, 'may_keep' ],
			[
				[
					'methods'  => \WP_REST_Server::CREATABLE,
					'callback' => [ $this, 'update' ],
					'args'     => $settings,
				],
				[
					'methods'  => \WP_REST_Server::DELETABLE,
					'callback' => [ $this, 'delete' ],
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
	 * Saved designs are the whole site's, so changing them needs the right to publish pages.
	 *
	 * @since NEXT_VERSION
	 * @return true|\WP_Error
	 */
	public static function may_keep(): bool|\WP_Error {
		$allowed = self::may_choose();
		if ( true !== $allowed || \current_user_can( 'publish_pages' ) ) {
			return $allowed;
		}

		return new \WP_Error(
			'rest_forbidden',
			\__( 'Your account can choose a design, but not save or delete the site\'s designs.', 'plume' ),
			[ 'status' => 403 ]
		);
	}

	/**
	 * The person's design and everything the designer shows.
	 *
	 * @since NEXT_VERSION
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function show(): \WP_REST_Response|\WP_Error {
		if ( ! PageLooks::enabled() ) {
			return self::switched_off();
		}
		$chosen = PageLooks::choose();

		return new \WP_REST_Response(
			[ 'design' => $chosen ]
			+ PageLooks::label( $chosen )
			+ self::designs()
			+ ThemeColours::choices()
			+ [
				// What each look already does, so the designer can mark it.
				'styles'   => DesignSettings::OWN,
				'canSave'  => true === self::may_keep(),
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
		if ( ! \in_array( $design, PageLooks::ids(), true ) ) {
			return PageDesigns::gone();
		}
		PageLooks::remember( $design );
		if ( null !== $request['page'] ) {
			PageList::keep_look( (string) $request['page'], \get_current_user_id(), $design );
		}

		return new \WP_REST_Response( [ 'design' => $design ] + PageLooks::label( $design ) );
	}

	/**
	 * Save a new design.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( ! PageLooks::enabled() ) {
			return self::switched_off();
		}

		return self::saved( PageDesigns::create( (string) $request['name'], $request->get_params() ) );
	}

	/**
	 * Change a saved design.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( ! PageLooks::enabled() ) {
			return self::switched_off();
		}

		return self::saved( PageDesigns::update( (string) $request->get_url_params()['id'], (string) $request['name'], $request->get_params() ) );
	}

	/**
	 * Delete a saved design.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( ! PageLooks::enabled() ) {
			return self::switched_off();
		}

		return self::saved( PageDesigns::delete( (string) $request->get_url_params()['id'] ) );
	}

	/**
	 * The designs after a change, with the one that changed.
	 *
	 * @param string|\WP_Error $id The design's ID, or why nothing changed.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private static function saved( string|\WP_Error $id ): \WP_REST_Response|\WP_Error {
		return \is_wp_error( $id ) ? $id : new \WP_REST_Response( [ 'id' => $id ] + self::designs() );
	}

	/**
	 * Every design there is to choose from: the site's own first, then Plume's.
	 *
	 * @return array{designs: array<int, array<string, mixed>>}
	 */
	private static function designs(): array {
		$designs = [];
		// Working out a colour reads the theme's styles, so each is done once for the list.
		$swatches = [];
		foreach ( PageDesigns::all() as $id => $design ) {
			$swatches[ $design['colour'] ] ??= PageLooks::swatch( $design['colour'] );

			$designs[] = [
				'id'    => $id,
				'saved' => true,
			] + $design + [ 'swatch' => $swatches[ $design['colour'] ] ];
		}
		foreach ( PageLooks::built_in_names() as $id => $name ) {
			$designs[] = [
				'id'    => $id,
				'saved' => false,
				'name'  => $name,
			] + PageLooks::settings( $id ) + [ 'swatch' => $swatches[''] ??= PageLooks::swatch() ];
		}

		return [ 'designs' => $designs ];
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
