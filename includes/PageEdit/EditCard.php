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

use Plume\Content\ContactDetails;
use Plume\Modules\Chat\ContactHint;
use Plume\Modules\Chat\DraftPage;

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
	 *         by this person, also `change`, its ID, and `preview`, what it would do, with
	 *         `page_view`, `{url, parts}`, when it can be shown beside the chat. `pro_hint`,
	 *         where ContactHint leads, is added when that change swaps a contact detail.
	 *         For an Elementor page `edit_url` is empty and `elementor` says where its
	 *         change stands, as ElementorChange::state() gives it. For the open post `post`
	 *         is true and there is nothing to link to.
	 */
	public static function for_reader( array $card ): ?array {
		$post_id = (int) ( $card['id'] ?? 0 );
		if ( $post_id <= 0 ) {
			return null;
		}

		// The open post: nothing is kept or linked, the editor beside the chat does the rest.
		if ( ! empty( $card['post'] ) ) {
			return [
				'id'       => $post_id,
				'title'    => (string) ( $card['title'] ?? '' ),
				'request'  => (string) ( $card['request'] ?? '' ),
				'edit_url' => '',
				'post'     => true,
			];
		}

		$post = \get_post( $post_id );
		if ( $post && ElementorPage::uses( $post ) ) {
			return self::for_elementor( $post, $card );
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
				'replaces'  => ! empty( $change['replaces'] ),
			];
			$view             = [] === $change['changes'] ? '' : DraftPage::page_url( $post_id, $card['change'] );
			if ( '' !== $view ) {
				$shown['page_view'] = [
					'url'   => $view,
					'parts' => (int) ( $change['parts'] ?? 0 ),
				];
			}
			$hint = self::swaps_contact( $post_id, $change['changes'] ) ? ContactHint::url() : '';
			if ( '' !== $hint ) {
				$shown['pro_hint'] = $hint;
			}
		}

		return $shown;
	}

	/**
	 * The card of an Elementor page, whose change is seen and published beside the chat.
	 *
	 * @param \WP_Post     $post Page.
	 * @param array<mixed> $card As stored.
	 * @return array<string, mixed>
	 */
	private static function for_elementor( \WP_Post $post, array $card ): array {
		$shown = [
			'id'       => $post->ID,
			'title'    => (string) ( $card['title'] ?? '' ),
			'request'  => (string) ( $card['request'] ?? '' ),
			'edit_url' => '',
		];
		if ( \is_wp_error( ElementorPage::access( $post->ID ) ) ) {
			return $shown;
		}
		$id                 = \is_string( $card['change'] ?? null ) ? $card['change'] : '';
		$shown['elementor'] = ElementorChange::state( $post, $id );
		if ( 'waiting' === $shown['elementor']['state'] ) {
			$shown['change']  = $id;
			$shown['preview'] = ElementorChange::preview( (array) KeptChange::find( $id, \get_current_user_id(), $post->ID ) );
		} elseif ( 'published' === $shown['elementor']['state'] ) {
			// Put back names the change it undoes.
			$shown['change'] = $id;
		}

		return $shown;
	}

	/**
	 * The changes a chat has worked out for one page.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, array<string, mixed>> $messages Stored messages of the chat, oldest first.
	 * @param int                              $post_id  Page.
	 * @return string[] Their IDs, newest first. One may have been applied or have run out since.
	 */
	public static function changes( array $messages, int $post_id ): array {
		$ids = [];
		foreach ( array_reverse( $messages ) as $message ) {
			$meta = \json_decode( (string) ( $message['meta'] ?? '' ), true );
			$card = \is_array( $meta ) ? ( $meta[ self::META_KEY ] ?? null ) : null;
			if ( \is_array( $card ) && (int) ( $card['id'] ?? 0 ) === $post_id && \is_string( $card['change'] ?? null ) ) {
				$ids[] = $card['change'];
			}
		}

		return $ids;
	}

	/**
	 * The pages and posts with a change from a chat that can still be applied.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, array<string, mixed>> $messages Stored messages of the chat, oldest first.
	 * @return int[] Their IDs.
	 */
	public static function waiting_pages( array $messages ): array {
		$ids = [];
		foreach ( $messages as $message ) {
			$meta = \json_decode( (string) ( $message['meta'] ?? '' ), true );
			$card = \is_array( $meta ) ? ( $meta[ self::META_KEY ] ?? null ) : null;
			if ( \is_array( $card ) && (int) ( $card['id'] ?? 0 ) > 0 && ! empty( $card['change'] ) ) {
				$ids[] = (int) $card['id'];
			}
		}

		return array_values(
			array_filter(
				array_unique( $ids ),
				static function ( int $post_id ) use ( $messages ): bool {
					[ , $kept ] = ChatChange::waiting( $post_id, self::changes( $messages, $post_id ) );

					return null !== $kept && ChatChange::still_applies( $post_id, $kept );
				}
			)
		);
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

	/**
	 * Whether the prepared change to a page or post swaps a phone number, email address or
	 * postcode. Only the words that are rewritten are compared: a section that is moved, taken
	 * out or added is not a swap.
	 *
	 * @param int          $post_id Page.
	 * @param array<mixed> $changes What PageChanges says would change.
	 * @return bool
	 */
	private static function swaps_contact( int $post_id, array $changes ): bool {
		if ( ! \in_array( \get_post_type( $post_id ), [ 'post', 'page' ], true ) ) {
			return false;
		}
		$words = [
			'before' => '',
			'after'  => '',
		];
		foreach ( $changes as $change ) {
			if ( ! \is_array( $change ) ) {
				continue;
			}
			$op = $change['op'] ?? '';
			if ( ! \in_array( $op, [ 'text', 'table', 'swap_section', 'picture' ], true ) ) {
				continue;
			}
			foreach ( array_keys( $words ) as $side ) {
				$value = 'picture' === $op ? ( $change[ $side ]['alt'] ?? '' ) : ( $change[ $side ] ?? '' );
				// A table is rows of cells.
				$cells = (array) $value;
				array_walk_recursive(
					$cells,
					static function ( mixed $cell ) use ( &$words, $side ): void {
						$words[ $side ] .= (string) $cell . "\n";
					}
				);
			}
		}

		return ContactDetails::swapped( $words['before'], $words['after'] );
	}
}
