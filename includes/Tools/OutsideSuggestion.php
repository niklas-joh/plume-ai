<?php
/**
 * A suggestion another AI app has made, and what became of it.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tools;

use Plume\DB\ConversationStore;
use Plume\Modules\Chat\ChatPostActions;
use Plume\Modules\Chat\TurnPersister;
use Plume\PageEdit\ChatChange;
use Plume\PageEdit\EditCard;
use Plume\PageEdit\ElementorChange;
use Plume\PageEdit\ElementorCopy;
use Plume\PageEdit\ElementorPage;
use Plume\PageEdit\KeptChange;
use Plume\PageEdit\PageParts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A suggestion is a chat of its own, known to the app by the chat's number. Each version of it
 * is a reply in that chat whose meta says which plan or kept change it holds.
 *
 * Nothing is kept beyond what the chat and the waiting plan or change already hold.
 *
 * @since NEXT_VERSION
 */
final class OutsideSuggestion {

	/**
	 * Name of the tool that says what became of a suggestion.
	 *
	 * @since NEXT_VERSION
	 */
	public const CHECK = 'check_suggestion';

	/**
	 * Meta key of the reply that holds one version of a suggestion.
	 *
	 * @since NEXT_VERSION
	 */
	public const META_KEY = 'outside';

	/**
	 * The newest version of one of a person's suggestions.
	 *
	 * @since NEXT_VERSION
	 * @param int $number  The suggestion's number, which is its chat's.
	 * @param int $user_id Who asks.
	 * @return array{number: int, version: string, kind: string, post: int, until: int, app: string, replies: array, approved?: bool, opened?: array{page: string[], parts: string[]}}|null
	 *         `kind` is `create` or `update` for a post and `page` for changes to a page's parts. `replies`
	 *         holds the chat from that version on. `approved` and `opened` are as note_saved() and
	 *         note_opened() left them. Null when the chat is gone, someone else's, or was not made by
	 *         another app.
	 */
	public static function find( int $number, int $user_id ): ?array {
		$chats = new ConversationStore();
		$chat  = $chats->get_conversation( $number );
		if ( ! $chat || (int) $chat['user_id'] !== $user_id ) {
			return null;
		}

		$messages = $chats->get_messages( $number );
		for ( $index = \count( $messages ) - 1; $index >= 0; $index-- ) {
			$meta = \json_decode( (string) ( $messages[ $index ]['meta'] ?? '' ), true );
			if ( isset( $meta[ self::META_KEY ] ) ) {
				return $meta[ self::META_KEY ] + [
					'number'  => $number,
					'replies' => \array_slice( $messages, $index ),
				];
			}
		}

		return null;
	}

	/**
	 * Where the newest version stands.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $found   As find() gave it.
	 * @param int                  $user_id Who asks, signed in.
	 * @return array{status: string, post: int} `status` is `waiting`, `approved` with the saved
	 *         post's ID, `changed` when the person has since changed it in Plume's chat, or `gone`.
	 */
	public static function state( array $found, int $user_id ): array {
		$post_id = (int) $found['post'];
		$is_page = 'page' === $found['kind'];
		$state   = static fn( string $status, int $post = 0 ): array => [
			'status' => $status,
			'post'   => $post,
		];

		if ( ! $is_page ) {
			$saved = 'create' === $found['kind'] ? ChatPostActions::POST_CREATED : ChatPostActions::POST_UPDATED;
			foreach ( $found['replies'] as $index => $reply ) {
				foreach ( ChatPostActions::from_meta( $reply['meta'] ?? null ) as $action ) {
					if ( $saved === $action['action'] && ( 'create' === $found['kind'] || (int) $action['post_id'] === $post_id ) ) {
						// Saved from a later reply, it was Plume's version and not the app's.
						return 0 === $index ? $state( 'approved', (int) $action['post_id'] ) : $state( 'changed' );
					}
				}
			}
		}

		// Saved from Plume's chat, which is on record. Nothing done later undoes that.
		if ( $is_page && ! empty( $found['approved'] ) ) {
			return $state( 'approved', $post_id );
		}

		$post = $post_id > 0 ? \get_post( $post_id ) : null;
		if ( $post_id > 0 && ( null === $post || 'trash' === $post->post_status ) ) {
			return $state( 'gone' );
		}

		if ( $is_page ) {
			// Saved in the editor, which is only seen on the page itself.
			if ( self::page_holds( $post, $found['opened'] ?? null ) ) {
				return $state( 'approved', $post_id );
			}
			// A later card of the same page is a change the person asked Plume's chat for.
			if ( \count( EditCard::changes( \array_slice( $found['replies'], 1 ), $post_id ) ) > 0 ) {
				return $state( 'changed' );
			}
			if ( ElementorPage::uses( $post ) ) {
				$now = ElementorChange::state( $post, $found['version'] )['state'];

				return 'published' === $now ? $state( 'approved', $post_id ) : $state( 'waiting' === $now ? 'waiting' : 'gone' );
			}
			$kept = KeptChange::find( $found['version'], $user_id, $post_id );

			return $state( null !== $kept && ChatChange::still_applies( $post_id, $kept ) ? 'waiting' : 'gone' );
		}

		$latest = (string) \get_transient( TurnPersister::conv_pending_plan_key( $user_id, $found['number'] ) );
		if ( '' !== $latest && $latest !== $found['version'] ) {
			$newer = \get_transient( ToolExecutor::plan_transient_key( $user_id, $latest ) );
			// A change to some other post, asked for in the same chat, replaces nothing.
			if ( \is_array( $newer ) && ( $newer['plan_type'] ?? '' ) === $found['kind'] && (int) ( $newer['post_id'] ?? 0 ) === $post_id ) {
				return $state( 'changed' );
			}
		}

		$plan = \get_transient( ToolExecutor::plan_transient_key( $user_id, $found['version'] ) );
		// Approving an update is refused once the post has been saved since.
		$applies = \is_array( $plan ) && ( null === $post || ToolExecutor::post_version( $post ) === ( $plan['base_hash'] ?? '' ) );

		return $state( $applies ? 'waiting' : 'gone' );
	}

	/**
	 * Tell another app what became of a suggestion of the person it is signed in as.
	 *
	 * @since NEXT_VERSION
	 * @param array{suggestion?: int, version?: string} $args    Arguments of the call.
	 * @param int                                       $user_id Who the app is signed in as.
	 * @return array<string, mixed>
	 */
	public static function check( array $args, int $user_id ): array {
		$found = self::find( (int) ( $args['suggestion'] ?? 0 ), $user_id );
		if ( null === $found ) {
			return [ 'error' => 'There is no suggestion of yours with that number. Its chat may have been deleted.' ];
		}

		$told    = [
			'suggestion' => $found['number'],
			'version'    => $found['version'],
		];
		$asked   = (string) ( $args['version'] ?? '' );
		$state   = self::state( $found, $user_id );
		$status  = $state['status'];
		$older   = '' !== $asked && $asked !== $found['version'];
		$changed = 'changed' === $status;

		if ( $older || $changed ) {
			return $told + [
				'status' => 'replaced',
				'note'   => $changed
					? 'The person has changed it in Plume since. They finish it there.'
					: 'A newer version replaced the one you asked about. Ask without a version to hear about the newest.',
			];
		}

		if ( 'approved' === $status ) {
			if ( 'approved' === OutsideCard::pressed( $found ) ) {
				$told['note'] = 'The person approved it on Plume\'s card.';
			}

			return $told + [ 'status' => 'approved' ] + self::saved( $state['post'] );
		}

		if ( 'waiting' === $status ) {
			$left = (int) $found['until'] - \time();

			return $told + [ 'status' => 'waiting' ] + ( $left > 0
				? [
					'waits_until'  => \wp_date( DATE_ATOM, (int) $found['until'] ),
					'minutes_left' => (int) \ceil( $left / MINUTE_IN_SECONDS ),
				]
				: [] );
		}

		$note = 'It was discarded, ran out of time, or the content changed. A suggested change to a WordPress page also stops waiting once the person saves the page without it.';
		if ( 'discarded' === OutsideCard::pressed( $found ) ) {
			$note = 'The person discarded it on Plume\'s card.';
		} elseif ( isset( $found['opened'] ) ) {
			$note = 'The person opened it in the editor. It reads as approved once the saved page holds it.';
		}

		return $told + [
			'status' => 'not_waiting',
			'note'   => $note,
		];
	}

	/**
	 * Note that the person saved a suggested page change from Plume's chat.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $kept The change as KeptChange::find() gave it.
	 * @return void
	 */
	public static function note_saved( array $kept ): void {
		self::update_suggestion_meta( $kept, [ 'approved' => true ] );
	}

	/**
	 * Note what a suggested page change will leave on the page once saved, when it is put into
	 * the editor. Nothing is saved yet, so this is not an approval.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $kept   The change as KeptChange::find() gave it.
	 * @param string               $before Page content as the editor held it.
	 * @param string               $after  The same with the change in.
	 * @return void
	 */
	public static function note_opened( array $kept, string $before, string $after ): void {
		$was = PageParts::fingerprints( $before );
		$now = PageParts::fingerprints( $after );
		// A change the fingerprints cannot see would read as saved before anyone saved it.
		if ( $was === $now ) {
			return;
		}

		self::update_suggestion_meta(
			$kept,
			[
				'opened' => [
					'page'  => $now,
					'parts' => \array_values( \array_diff( $now, $was ) ),
				],
			]
		);
	}

	/**
	 * Keep something with the version of a suggestion that a kept change holds.
	 *
	 * @param array<string, mixed> $kept   The change. `outside` says where its reply is.
	 * @param array<string, mixed> $values What to keep.
	 * @return void
	 */
	private static function update_suggestion_meta( array $kept, array $values ): void {
		$at = $kept['outside'] ?? null;
		if ( ! \is_array( $at ) ) {
			return;
		}

		$chats   = new ConversationStore();
		$message = $chats->get_message( $at['chat'], $at['message'] );
		$meta    = \json_decode( (string) ( $message['meta'] ?? '' ), true );
		if ( isset( $meta[ self::META_KEY ] ) ) {
			$meta[ self::META_KEY ] = $values + $meta[ self::META_KEY ];
			$chats->update_message_meta( $at['chat'], $at['message'], $meta );
		}
	}

	/**
	 * Whether the saved page now holds a change that was put into the editor: the page as the
	 * change left it, or at least everything the change wrote, whatever else was edited.
	 *
	 * @param \WP_Post|null $post   The page.
	 * @param mixed         $opened As note_opened() kept it.
	 * @return bool
	 */
	private static function page_holds( ?\WP_Post $post, mixed $opened ): bool {
		if ( null === $post || ! \is_array( $opened ) ) {
			return false;
		}
		$saved = PageParts::fingerprints( $post->post_content );

		return $saved === $opened['page']
			|| ( [] !== $opened['parts'] && [] === \array_diff( $opened['parts'], $saved ) );
	}

	/**
	 * Where a suggestion is reviewed in Plume.
	 *
	 * @since NEXT_VERSION
	 * @param int $chat_id Its chat.
	 * @return string
	 */
	public static function review_url( int $chat_id ): string {
		return \admin_url( 'admin.php?page=plume&chat=' . $chat_id );
	}

	/**
	 * The status and address of a post a suggestion was saved as.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id The saved post.
	 * @return array{post_status: string, url: string}
	 */
	public static function saved( int $post_id ): array {
		$status = (string) \get_post_status( $post_id );

		return [
			'post_status' => $status,
			'url'         => 'publish' === $status
				? (string) \get_permalink( $post_id )
				: (string) \get_edit_post_link( $post_id, 'raw' ),
		];
	}

	/**
	 * Forget a version that a newer one has replaced, so that it can no longer be approved.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $found   As find() gave it.
	 * @param int                  $user_id Whose it is.
	 * @return void
	 */
	public static function forget( array $found, int $user_id ): void {
		if ( 'page' === $found['kind'] ) {
			KeptChange::forget( $found['version'] );
			// Plume's preview of it in Elementor, if the person had opened one.
			ElementorCopy::remove( (int) $found['post'], $user_id );
			return;
		}

		\delete_transient( ToolExecutor::plan_transient_key( $user_id, $found['version'] ) );
		ChatPostActions::forget_plan_message( $user_id, $found['version'] );
	}
}
