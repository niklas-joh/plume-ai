<?php
/**
 * REST routes behind the page card.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

use Plume\Core\RestApi;
use Plume\Tiers\CreditStatus;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reading a card never makes or changes anything. Making a page and changing its design are POSTs
 * from the person's own click, which carry only the list's ID and the design they picked.
 *
 * @since NEXT_VERSION
 */
final class PagesRestController {

	/**
	 * Register the routes.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function register_routes(): void {
		$look = [
			'type' => 'string',
			'enum' => PageLooks::ids(),
		];

		RestApi::register(
			'/pages/(?P<id>[a-z0-9]{24})',
			RestApi::require_cap( 'edit_pages' ),
			[
				[
					'methods'  => \WP_REST_Server::READABLE,
					'callback' => [ $this, 'show' ],
					'args'     => [ 'look' => $look ],
				],
				[
					'methods'  => \WP_REST_Server::CREATABLE,
					'callback' => [ $this, 'make' ],
					'args'     => [ 'look' => $look ],
				],
			]
		);
		RestApi::register(
			'/pages/(?P<id>[a-z0-9]{24})/look',
			RestApi::require_cap( 'edit_pages' ),
			[
				'methods'  => \WP_REST_Server::CREATABLE,
				'callback' => [ $this, 'redraw' ],
				'args'     => [ 'look' => [ 'required' => true ] + $look ],
			]
		);
	}

	/**
	 * What the card shows.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function show( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id   = (string) $request['id'];
		$list = PageList::get( $id );
		if ( null === $list || \get_current_user_id() !== (int) $list['user'] ) {
			$gone = PageMaker::gone();
			$gone->add_data(
				[
					'status'       => 404,
					// The card only mentions credits where asking again would use them.
					'uses_credits' => CreditStatus::is_metered(),
				]
			);
			return $gone;
		}

		if ( $list['made'] ) {
			return $this->made_card( $id, $list );
		}

		$card    = self::card( $id, $list );
		$refusal = PageCreation::refusal( \get_current_user_id() );
		$look    = PageLooks::choose( $request['look'] ?? $list['look'] ?? null );
		$preview = null === $refusal ? PagePreview::document( $list, $look ) : null;

		return new \WP_REST_Response(
			$card + ( null === $preview
				? [
					'state'   => 'unavailable',
					'message' => null === $refusal ? \__( 'This page can no longer be built. Ask for it again in chat.', 'plume' ) : PageCreation::message( $refusal ),
				]
				: [
					'state'   => 'ready',
					'preview' => $preview,
				] + ( PageLooks::enabled() ? self::design( $look ) : [] ) )
		);
	}

	/**
	 * Make the page.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function make( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$made = ( new PageMaker() )->make( (string) $request['id'], \get_current_user_id(), $request['look'] );

		return \is_wp_error( $made ) ? $made : new \WP_REST_Response( $made );
	}

	/**
	 * Draw a made page in another design.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function redraw( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( ! PageLooks::enabled() ) {
			return new \WP_Error( 'rest_no_route', \__( 'Choosing a design is switched off on this site.', 'plume' ), [ 'status' => 404 ] );
		}
		$id    = (string) $request['id'];
		$drawn = ( new PageRedraw() )->redraw( $id, \get_current_user_id(), (string) $request['look'] );

		return \is_wp_error( $drawn ) ? $drawn : $this->made_card( $id, (array) PageList::get( $id ) );
	}

	/**
	 * What the card's design button shows.
	 *
	 * @since NEXT_VERSION
	 * @param string $look The page's design.
	 * @return array{look: string, swatch: string}
	 */
	private static function design( string $look ): array {
		return [
			'look'   => $look,
			'swatch' => PageLooks::swatch(),
		];
	}

	/**
	 * What every answer about a kept page starts with.
	 *
	 * @since NEXT_VERSION
	 * @param string               $id     List ID.
	 * @param array<string, mixed> $lookup The list.
	 * @return array{id: string, title: string, sections: int}
	 */
	private static function card( string $id, array $lookup ): array {
		return [
			'id'       => $id,
			'title'    => (string) $lookup['title'],
			'sections' => count( (array) $lookup['sections'] ),
		];
	}

	/**
	 * The card of a page already made, with its design while that can still be changed.
	 *
	 * @since NEXT_VERSION
	 * @param string               $id     List ID.
	 * @param array<string, mixed> $lookup The list.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function made_card( string $id, array $lookup ): \WP_REST_Response|\WP_Error {
		$state = PageMaker::state_of( (int) $lookup['post_id'] );
		if ( \is_wp_error( $state ) ) {
			return $state;
		}

		$card  = self::card( $id, $lookup ) + $state;
		$found = 'made' === $state['state'] && PageLooks::enabled() ? PageRedraw::check( $id, \get_current_user_id() ) : null;
		if ( \is_array( $found ) ) {
			$card['can_change'] = true;
			$card              += self::design( $found['meta']['look'] );
			$card['preview']    = PagePreview::of_content( $found['post']->post_content, (bool) $found['meta']['shows_title'], $found['post']->post_title );
		}

		return new \WP_REST_Response( $card );
	}
}
