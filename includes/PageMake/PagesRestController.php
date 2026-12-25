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
 * Reading a card never makes anything. Making the page is a POST from the person's own click,
 * which carries only the list's ID.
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
		RestApi::register(
			'/pages/(?P<id>[a-z0-9]{24})',
			RestApi::require_cap( 'edit_pages' ),
			[
				[
					'methods'  => \WP_REST_Server::READABLE,
					'callback' => [ $this, 'show' ],
				],
				[
					'methods'  => \WP_REST_Server::CREATABLE,
					'callback' => [ $this, 'make' ],
				],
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

		$card = [
			'id'       => $id,
			'title'    => (string) $list['title'],
			'sections' => count( (array) $list['sections'] ),
		];
		if ( $list['made'] ) {
			$state = PageMaker::state_of( (int) $list['post_id'] );
			return \is_wp_error( $state ) ? $state : new \WP_REST_Response( $card + $state );
		}

		$refusal = PageCreation::refusal( \get_current_user_id() );
		$preview = null === $refusal ? PagePreview::document( $list ) : null;

		return new \WP_REST_Response(
			$card + ( null === $preview
				? [
					'state'   => 'unavailable',
					'message' => null === $refusal ? \__( 'This page can no longer be built. Ask for it again in chat.', 'plume' ) : PageCreation::message( $refusal ),
				]
				: [
					'state'   => 'ready',
					'preview' => $preview,
				] )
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
		$made = ( new PageMaker() )->make( (string) $request['id'], \get_current_user_id() );

		return \is_wp_error( $made ) ? $made : new \WP_REST_Response( $made );
	}
}
