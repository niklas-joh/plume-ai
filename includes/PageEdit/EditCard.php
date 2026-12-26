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
	 * @return array<string, mixed>|null Null for a card that is not one: otherwise `id`, `title`,
	 *         `request` and `edit_url`, which is empty while the change box would not be
	 *         offered on the page. While a change worked out from chat can still be applied
	 *         by this person, also `change`, its ID, and `preview`, what it would do.
	 */
	public static function for_reader( array $card ): ?array {
		$post_id = (int) ( $card['id'] ?? 0 );
		if ( $post_id <= 0 ) {
			return null;
		}

		$shown  = [
			'id'       => $post_id,
			'title'    => (string) ( $card['title'] ?? '' ),
			'request'  => (string) ( $card['request'] ?? '' ),
			// Without the box, the words waiting for it would be lost.
			'edit_url' => PageEditing::offers( $post_id ) ? (string) \get_edit_post_link( $post_id, 'raw' ) : '',
		];
		$change = '' === $shown['edit_url'] ? null : KeptChange::find( $card['change'] ?? null, \get_current_user_id(), $post_id );
		// The words of the change are read from where it is kept, never stored with the message.
		if ( null !== $change ) {
			$shown['change']  = $card['change'];
			$shown['preview'] = [
				'answer'    => $change['answer'],
				'changes'   => $change['changes'],
				'addresses' => $change['addresses'],
			];
		}

		return $shown;
	}

	/**
	 * The card a stored reply holds.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $meta The message's meta column.
	 * @return array<string, mixed>|null
	 */
	public static function from_meta( mixed $meta ): ?array {
		$meta = is_string( $meta ) ? \json_decode( $meta, true ) : $meta;
		$card = is_array( $meta ) ? ( $meta[ self::META_KEY ] ?? null ) : null;

		return is_array( $card ) ? self::for_reader( $card ) : null;
	}
}
