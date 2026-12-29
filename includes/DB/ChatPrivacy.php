<?php
/**
 * Chats as personal data: WordPress's export and erase tools, and account deletion.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\DB;

use Plume\Modules\Chat\SelectedPart;
use Plume\PageMake\PageList;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exports and erases a person's chats, and deletes them with their account.
 *
 * Only chats the person held themselves. On a network, a site the person was removed from before
 * their account was deleted is not visited.
 *
 * @since NEXT_VERSION
 */
final class ChatPrivacy {

	/**
	 * Chats an exporter or eraser page handles.
	 */
	private const PER_PAGE = 20;

	/**
	 * Hook the exporter, the eraser and account deletion.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register(): void {
		\add_filter( 'wp_privacy_personal_data_exporters', [ self::class, 'add_exporter' ] );
		\add_filter( 'wp_privacy_personal_data_erasers', [ self::class, 'add_eraser' ] );
		\add_action( 'delete_user', [ self::class, 'delete_for_user' ] );
		\add_action( 'wpmu_delete_user', [ self::class, 'delete_across_network' ] );
	}

	/**
	 * Add the exporter.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $exporters Registered exporters.
	 * @return array<string,mixed>
	 */
	public static function add_exporter( $exporters ): array {
		$exporters                = (array) $exporters;
		$exporters['plume-chats'] = [
			'exporter_friendly_name' => \__( 'Plume chats', 'plume' ),
			'callback'               => [ self::class, 'export' ],
		];
		return $exporters;
	}

	/**
	 * Add the eraser.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $erasers Registered erasers.
	 * @return array<string,mixed>
	 */
	public static function add_eraser( $erasers ): array {
		$erasers                = (array) $erasers;
		$erasers['plume-chats'] = [
			'eraser_friendly_name' => \__( 'Plume chats', 'plume' ),
			'callback'             => [ self::class, 'erase' ],
		];
		return $erasers;
	}

	/**
	 * Export one page of a person's chats.
	 *
	 * @since NEXT_VERSION
	 * @param string $email Email address of the account.
	 * @param int    $page  Page, from 1.
	 * @return array{data: array<int,array<string,mixed>>, done: bool}
	 */
	public static function export( string $email, int $page = 1 ): array {
		$store = new ConversationStore();
		$ids   = self::ids( $store, self::account_id( $email ), max( 0, $page - 1 ) * self::PER_PAGE );

		$data = [];
		foreach ( $ids as $id ) {
			$chat = $store->get_conversation( $id );
			if ( null === $chat ) {
				continue;
			}
			$fields = [
				[
					'name'  => \__( 'Title', 'plume' ),
					'value' => \esc_html( (string) $chat['title'] ),
				],
				[
					'name'  => \__( 'Started', 'plume' ),
					'value' => (string) $chat['created_at'],
				],
			];
			foreach ( $store->get_messages( $id ) as $message ) {
				$fields[] = [
					'name'  => \sprintf(
						/* translators: 1: who wrote the message, "You" or "Plume". 2: date and time. */
						\__( '%1$s, %2$s', 'plume' ),
						'user' === $message['role'] ? \__( 'You', 'plume' ) : 'Plume',
						(string) $message['created_at']
					),
					// Messages are plain text, so anything that looks like HTML is shown as typed.
					'value' => \esc_html( (string) $message['content'] ),
				];
				$quote    = SelectedPart::of( $message );
				if ( '' === $quote ) {
					continue;
				}
				$fields[] = [
					'name'  => \__( 'Part of the post sent with it', 'plume' ),
					'value' => \esc_html( $quote ),
				];
			}
			$data[] = [
				'group_id'    => 'plume-chats',
				'group_label' => \__( 'Plume chats', 'plume' ),
				'item_id'     => 'plume-chat-' . $id,
				'data'        => $fields,
			];
		}

		return [
			'data' => $data,
			'done' => count( $ids ) < self::PER_PAGE,
		];
	}

	/**
	 * Erase one page of a person's chats.
	 *
	 * Always reads the first page, because what was erased on the last page is gone.
	 *
	 * @since NEXT_VERSION
	 * @param string $email Email address of the account.
	 * @param int    $page  Page, from 1 (unused: see above).
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase( string $email, int $page = 1 ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Fixed signature of an eraser callback.
		$store   = new ConversationStore();
		$user_id = self::account_id( $email );
		$ids     = self::ids( $store, $user_id, 0 );
		$removed = self::delete_chats( $store, $user_id, $ids );

		return [
			'items_removed'  => $removed > 0,
			'items_retained' => $removed < count( $ids ),
			'messages'       => [],
			// Stops when a page removes nothing, so a chat that cannot be deleted does not loop for ever.
			'done'           => 0 === $removed || count( $ids ) < self::PER_PAGE,
		];
	}

	/**
	 * Delete every chat a person held on this site.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id Person.
	 * @return void
	 */
	public static function delete_for_user( $user_id ): void {
		$store = new ConversationStore();
		do {
			$removed = self::delete_chats( $store, (int) $user_id, self::ids( $store, (int) $user_id, 0 ) );
			// Stop as soon as a pass removes nothing: either all done, or a row cannot be deleted.
		} while ( $removed > 0 );
	}

	/**
	 * Delete every chat a person held on each site of a network they belong to.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id Person.
	 * @return void
	 */
	public static function delete_across_network( $user_id ): void {
		foreach ( \get_blogs_of_user( (int) $user_id, true ) as $site ) {
			\switch_to_blog( (int) $site->userblog_id );
			self::delete_for_user( $user_id );
			\restore_current_blog();
		}
	}

	/**
	 * Delete some of a person's chats, with what belongs to each.
	 *
	 * @param ConversationStore $store   Chat store.
	 * @param int               $user_id Their owner.
	 * @param int[]             $ids     Chats.
	 * @return int How many were deleted.
	 */
	private static function delete_chats( ConversationStore $store, int $user_id, array $ids ): int {
		$removed = 0;
		foreach ( $ids as $id ) {
			if ( $store->delete( $id ) ) {
				PageList::drop_conversation( $user_id, $id );
				++$removed;
			}
		}
		return $removed;
	}

	/**
	 * One page of a person's chat ids; none where this site never had Plume's tables.
	 *
	 * @param ConversationStore $store   Chat store.
	 * @param int               $user_id Person, or 0 for nobody.
	 * @param int               $offset  Rows to skip.
	 * @return int[]
	 */
	private static function ids( ConversationStore $store, int $user_id, int $offset ): array {
		if ( $user_id <= 0 || ! \get_option( Schema::VERSION_OPTION ) ) {
			return [];
		}
		return $store->ids_for_user( $user_id, self::PER_PAGE, $offset );
	}

	/**
	 * The id of the account that has an email address, or 0 when there is none.
	 *
	 * @param string $email Email address.
	 * @return int
	 */
	private static function account_id( string $email ): int {
		$user = \get_user_by( 'email', \sanitize_email( $email ) );
		return false === $user ? 0 : (int) $user->ID;
	}
}
