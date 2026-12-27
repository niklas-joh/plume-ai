<?php
/**
 * The chat tool that starts a change.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteWords;

use Plume\Extension\Content;
use Plume\Extension\Pages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Looks through the site for the old detail and answers with a card that opens the review. It
 * changes nothing on the site, and returns counts rather than any of the site's words.
 *
 * @since NEXT_VERSION
 */
final class ChatTool {

	/**
	 * Name the model uses.
	 *
	 * @since NEXT_VERSION
	 */
	public const TOOL = 'change_contact_detail';

	/**
	 * Offer the tool while the feature can be used.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register(): void {
		if ( ! SiteWords::enabled() || ! SiteWords::licensed() ) {
			return;
		}
		\wp_register_ability(
			'plume-pro/change-contact-detail',
			[
				'label'               => \__( 'Change an address, phone or email', 'plume-pro' ),
				'description'         => 'The business has moved, or has a new phone number or email address, and the person wants the site to say so. Finds the old detail across the site and shows a card that opens a screen where they check each change. Changes nothing itself. Use it only for the business\'s own contact details.',
				'category'            => 'plume-content',
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'kind' => [
							'type'        => 'string',
							'enum'        => Fact::KINDS,
							'description' => 'Which detail is changing.',
						],
						'old'  => [
							'type'        => 'string',
							'description' => 'The old detail, only if the person said it or it is known from the conversation. Leave out otherwise.',
						],
						'new'  => [
							'type'        => 'string',
							'description' => 'The new detail, exactly as the person typed it. Leave out if they did not.',
						],
					],
					'required'   => [ 'kind' ],
				],
				'execute_callback'    => [ self::class, 'run' ],
				'permission_callback' => [ SiteWords::class, 'may_use' ],
				'meta'                => [
					'annotations'  => [
						'readonly'    => false,
						'destructive' => false,
					],
					'show_in_rest' => false,
					'plume'        => [
						'tool'            => self::TOOL,
						'capability'      => 'edit_others_posts',
						'writes'          => true,
						'action'          => 'update_post',
						'reversible'      => true,
						'personal_data'   => true,
						'untrusted_input' => true,
					],
				],
			]
		);
	}

	/**
	 * Run the tool.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $input `kind`, `old` and `new`.
	 * @return array<string, mixed> A card for the chat, or `error`.
	 */
	public static function run( mixed $input = null ): array {
		$input   = (array) $input;
		$blocked = SiteWords::blocked();
		if ( null !== $blocked ) {
			return [ 'error' => $blocked['message'] ];
		}
		$kind = is_string( $input['kind'] ?? null ) ? $input['kind'] : '';
		$new  = Fact::clean( $input['new'] ?? '' );
		// Only what the person typed is put on the site. Anything else is asked for.
		if ( ! Fact::said( $kind, $new, Content::request() ) ) {
			$new = '';
		}
		$review = Review::start( $kind, Fact::clean( $input['old'] ?? '' ), $new );
		if ( \is_wp_error( $review ) ) {
			return [ 'error' => $review->get_error_message() ];
		}

		return [
			'status' => Content::CARD,
			'card'   => self::card( $review ),
			'places' => count( $review['places'] ),
		];
	}

	/**
	 * The card for a new review.
	 *
	 * @param array<string, mixed> $review Review.
	 * @return array<string, string>
	 */
	private static function card( array $review ): array {
		$kind  = $review['kind'];
		$count = count( $review['places'] );
		$card  = [
			'from'   => $review['from'],
			'to'     => $review['to'],
			'button' => \__( 'See the changes', 'plume-pro' ),
			'url'    => SiteWords::url(),
			'note'   => '',
		];
		if ( 'ask' === $review['step'] ) {
			$old = [
				Fact::ADDRESS => \__( 'Which address are you changing from?', 'plume-pro' ),
				Fact::PHONE   => \__( 'Which phone number are you changing from?', 'plume-pro' ),
				Fact::EMAIL   => \__( 'Which email address are you changing from?', 'plume-pro' ),
			];
			$new = [
				Fact::ADDRESS => \__( 'What is the new address?', 'plume-pro' ),
				Fact::PHONE   => \__( 'What is the new phone number?', 'plume-pro' ),
				Fact::EMAIL   => \__( 'What is the new email address?', 'plume-pro' ),
			];

			$card['title']  = '' !== $review['ask']['problem'] ? $review['ask']['problem'] : ( 'from' === $review['ask']['field'] ? $old[ $kind ] : $new[ $kind ] );
			$card['button'] = \__( 'Fill it in', 'plume-pro' );

			return $card;
		}
		$titles = [
			/* translators: %d: a number of places. */
			Fact::ADDRESS => \_n( 'Your old address is in %d place.', 'Your old address is in %d places.', $count, 'plume-pro' ),
			/* translators: %d: a number of places. */
			Fact::PHONE   => \_n( 'Your old phone number is in %d place.', 'Your old phone number is in %d places.', $count, 'plume-pro' ),
			/* translators: %d: a number of places. */
			Fact::EMAIL   => \_n( 'Your old email address is in %d place.', 'Your old email address is in %d places.', $count, 'plume-pro' ),
		];

		$card['title'] = sprintf( $titles[ $kind ], $count );
		$credits       = Pages::uses_credits() ? Judge::estimate( $review['places'] ) : 0;
		if ( $credits > 0 ) {
			/* translators: %d: a number of credits. */
			$card['note'] = sprintf( \_n( 'About %d credit to check the sentences', 'About %d credits to check the sentences', $credits, 'plume-pro' ), $credits );
		}

		return $card;
	}
}
