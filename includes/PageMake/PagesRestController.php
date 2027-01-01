<?php
/**
 * REST routes behind the page card.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

use Plume\Admin\ProLine;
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
		RestApi::register(
			'/pages/hint',
			RestApi::require_cap( 'manage_options' ),
			[
				'methods'  => \WP_REST_Server::CREATABLE,
				'callback' => [ $this, 'close_hint' ],
			]
		);
		$look = [
			'type'    => 'string',
			'pattern' => PageLooks::ID_PATTERN,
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
			'/pages/(?P<id>[a-z0-9]{24})/design',
			RestApi::require_cap( 'edit_pages' ),
			[
				'methods'  => \WP_REST_Server::CREATABLE,
				'callback' => [ $this, 'design' ],
				'args'     => [
					'style'        => [
						'required' => true,
						'type'     => 'string',
						'enum'     => PageDesigner::styles(),
					],
					'feel'         => [
						'type'    => 'string',
						'enum'    => DesignFeels::ids(),
						'default' => DesignFeels::THEME,
					],
					// The designer modal always sends an explicit keep_colours value, so this conservative default
					// is never the deciding value in practice. The ability path derives its default from the feel
					// (false for a look that brings its own colours), but a static REST default cannot do the same.
					'keep_colours' => [
						'type'    => 'boolean',
						'default' => true,
					],
					'keep_fonts'   => [
						'type'    => 'boolean',
						'default' => true,
					],
					'keep_header'  => [
						'type'    => 'boolean',
						'default' => true,
					],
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
	 * User meta saying that this person has closed the line about Plume Pro under a page's card.
	 */
	private const HINT_CLOSED = 'plume_chat_pages_hint';

	/**
	 * Close the line about Plume Pro under a page's card, for good.
	 *
	 * @since NEXT_VERSION
	 * @return \WP_REST_Response
	 */
	public function close_hint(): \WP_REST_Response {
		return ProLine::close( self::HINT_CLOSED );
	}

	/**
	 * Where the line about Plume Pro under a finished page leads. It is shown to somebody who may
	 * manage the site, without Plume Pro, who has two pages made by Plume and has not closed it.
	 *
	 * @return string '' when the line is not shown.
	 */
	private static function hint_url(): string {
		$user = \get_current_user_id();
		$url  = ProLine::url( self::HINT_CLOSED );
		if ( '' === $url ) {
			return '';
		}
		$pages = \get_posts(
			[
				'post_type'   => 'page',
				'post_status' => 'any',
				'author'      => $user,
				'meta_key'    => PageMaker::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- two rows at most, when a card is opened.
				'numberposts' => 2,
				'fields'      => 'ids',
			]
		);

		return \count( $pages ) < 2 ? '' : $url;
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
		$made    = PageDesigner::of( $list, $request['look'] );
		$look    = null === $made ? PageLooks::choose( $request['look'] ?? $list['look'] ?? null ) : PageDesigner::LOOK;
		$preview = null === $refusal ? PagePreview::document( $list, $look ) : null;
		$label   = null === $made ? PageLooks::label( $look ) : PageDesigner::label( $made );

		return new \WP_REST_Response(
			$card + ( null === $preview
				? [
					'state'   => 'unavailable',
					'message' => null === $refusal ? \__( 'This page can no longer be built. Ask for it again in chat.', 'plume' ) : PageCreation::message( $refusal ),
				]
				: [
					'state'   => 'ready',
					'preview' => $preview,
				] + ( PageLooks::enabled() ? [ 'look' => $look ] + $label + self::designing( $list ) : [] ) )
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
	 * What the design window needs to offer a design of the page's own.
	 *
	 * @param array<string, mixed> $lookup The list.
	 * @return array<string, mixed> `own_design` when the list keeps one, and `design_for_me` when one can be asked for.
	 */
	private static function designing( array $lookup ): array {
		$made   = PageDesigner::of( $lookup, PageDesigner::LOOK );
		$answer = null === $made ? [] : [ 'own_design' => PageDesigner::label( $made ) ];
		if ( PageDesigner::offered( \get_current_user_id() ) ) {
			$answer['design_for_me'] = [
				'uses_credits' => CreditStatus::is_metered(),
				'examples'     => PageDesigner::examples(),
				'feels'        => DesignFeels::choices(),
				// What the person may leave to the design, besides the colours.
				'fonts'        => DesignFonts::available( \get_current_user_id() ),
				'header'       => ThemePages::can_drop_header( \get_current_user_id() ) && '' !== PageDesigner::first_title( (array) $lookup['sections'] ),
				// The look to mark, where the page's writer named one.
				'suggested'    => (string) ( $lookup['suggested_feel'] ?? '' ),
			];
		}

		return $answer;
	}

	/**
	 * Have the AI design a kept page, and answer with its card.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function design( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id       = (string) $request['id'];
		$designed = ( new PageDesigner() )->run( $id, \get_current_user_id(), (string) $request['style'], (bool) $request['keep_colours'], (bool) $request['keep_fonts'], (bool) $request['keep_header'], (string) $request['feel'] );
		if ( \is_wp_error( $designed ) ) {
			return $designed;
		}
		$list = (array) PageList::get( $id );
		if ( ! empty( $list['made'] ) ) {
			$card = $this->made_card( $id, $list );
		} else {
			$request->set_param( 'look', PageDesigner::LOOK );
			$card = $this->show( $request );
		}
		if ( ! \is_wp_error( $card ) ) {
			$card->set_data(
				$card->get_data() + $designed + [ 'credit_status' => CreditStatus::for_user() ]
			);
		}

		return $card;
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

		$card = self::card( $id, $lookup ) + $state;
		$hint = 'made' === $state['state'] ? self::hint_url() : '';
		if ( '' !== $hint ) {
			$card['pro_hint'] = $hint;
		}
		$found = 'made' === $state['state'] && PageLooks::enabled() ? PageRedraw::check( $id, \get_current_user_id() ) : null;
		if ( \is_array( $found ) ) {
			$card['can_change'] = true;
			$made               = PageDesigner::of( $lookup, $found['meta']['look'] );
			// The colour the page was drawn with, which its saved design may no longer have.
			$card           += [ 'look' => $found['meta']['look'] ]
				+ ( null === $made ? PageLooks::label( $found['meta']['look'], $found['meta']['design']['colour'] ?? null ) : PageDesigner::label( $made ) )
				+ self::designing( $lookup );
			$card['preview'] = PagePreview::of_content( $found['post']->post_content, (bool) $found['meta']['shows_title'], $found['post']->post_title, PageSource::light( $found['post']->ID ) );
		}

		return new \WP_REST_Response( $card );
	}
}
