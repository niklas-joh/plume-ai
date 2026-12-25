<?php
/**
 * The card chat shows for a change that is made on the page itself.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Kept in the reply's meta, and opened from there with the person's words waiting in the box.
 *
 * It holds the page's number and title and what the person typed, and no page content.
 *
 * @since NEXT_VERSION
 */
final class EditCard {

	public const META_KEY = 'edit_card';

	/**
	 * As long as the change box takes.
	 */
	private const REQUEST_LENGTH = 2000;

	/**
	 * The card to keep.
	 *
	 * @since NEXT_VERSION
	 * @param int    $post_id Page.
	 * @param string $title   Its title.
	 * @param string $request What the person asked, as typed.
	 * @return array{id: int, title: string, request: string}
	 */
	public static function make( int $post_id, string $title, string $request ): array {
		return [
			'id'      => $post_id,
			'title'   => $title,
			'request' => \mb_substr( $request, 0, self::REQUEST_LENGTH ),
		];
	}

	/**
	 * The card as the current user gets it, with where it leads.
	 *
	 * @since NEXT_VERSION
	 * @param array<mixed> $card As stored.
	 * @return array{id: int, title: string, request: string, edit_url: string}|null
	 *         Null for a card that is not one. `edit_url` is empty once the person
	 *         can no longer change the page.
	 */
	public static function for_reader( array $card ): ?array {
		$post_id = (int) ( $card['id'] ?? 0 );
		if ( $post_id <= 0 ) {
			return null;
		}

		return [
			'id'       => $post_id,
			'title'    => (string) ( $card['title'] ?? '' ),
			'request'  => (string) ( $card['request'] ?? '' ),
			// Null for a page that has gone or that this reader may not edit.
			'edit_url' => 'trash' === \get_post_status( $post_id ) ? '' : (string) \get_edit_post_link( $post_id, 'raw' ),
		];
	}

	/**
	 * The card a stored reply holds.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $meta The message's meta column.
	 * @return array{id: int, title: string, request: string, edit_url: string}|null
	 */
	public static function from_meta( mixed $meta ): ?array {
		$meta = is_string( $meta ) ? \json_decode( $meta, true ) : $meta;
		$card = is_array( $meta ) ? ( $meta[ self::META_KEY ] ?? null ) : null;

		return is_array( $card ) ? self::for_reader( $card ) : null;
	}
}
