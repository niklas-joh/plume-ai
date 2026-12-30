<?php
/**
 * Post actions a Chat turn completed, which the client turns into next steps.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Content\ChangeRevisions;
use Plume\Content\PostState;
use Plume\DB\ConversationStore;

/**
 * Records which post a Chat reply changed, and how, so the reply can offer next steps.
 *
 * Only `{ action, post_id }`, plus the two revision ids of an update, is stored with the
 * assistant message (messages.meta). Everything shown to the user (title, post type,
 * editor link, link to the change) is rebuilt by
 * hydrate() on every read, after a fresh `edit_post` check, so a renamed post shows
 * its current title and a post the user can no longer edit, or that was deleted,
 * drops out.
 *
 * @since 2.3.0
 */
final class ChatPostActions {

	/**
	 * Action recorded when generate_seo_meta wrote SEO fields to a post.
	 *
	 * @since 2.3.0
	 */
	public const SEO_APPLIED = 'seo_applied';

	/**
	 * Action recorded when a "New post" plan was executed.
	 *
	 * @since 2.3.0
	 */
	public const POST_CREATED = 'post_created';

	/**
	 * Action recorded when an update plan was applied.
	 *
	 * @since 2.3.0
	 */
	public const POST_UPDATED = 'post_updated';

	/**
	 * Action recorded when a turn read one post and changed nothing.
	 *
	 * @since NEXT_VERSION
	 */
	public const POST_READ = 'post_read';

	/**
	 * Every action the client knows how to offer next steps for.
	 *
	 * @since 2.3.0
	 */
	public const ACTIONS = [ self::SEO_APPLIED, self::POST_CREATED, self::POST_UPDATED, self::POST_READ ];

	/**
	 * Most actions kept per message; one turn can call generate_seo_meta several times.
	 *
	 * @since 2.3.0
	 */
	public const MAX_PER_MESSAGE = 3;

	/**
	 * Key of the action list inside a message's meta.
	 *
	 * @since 2.3.0
	 */
	public const META_KEY = 'post_actions';

	/**
	 * Map a finished tool call to the post action it completed, if any.
	 *
	 * The SEO tool (generate_seo_meta) changes a post inside the chat loop. Plan tools normally only stage
	 * a plan, whose own card or drawer is the next step, but when the site's permission
	 * list lets the assistant apply the change itself the result has status 'applied' and
	 * counts as a created or updated post. The `edit_post` check happens in hydrate(),
	 * which every response goes through.
	 *
	 * @since 2.3.0
	 * @since 2.5.0 Maps an applied plan to post_created or post_updated.
	 * @since NEXT_VERSION Keeps the revisions of an update, and that it swapped a contact detail.
	 * @param string              $tool   Tool name.
	 * @param array<string,mixed> $result The tool's result as returned by ToolExecutor::execute().
	 * @return array{action:string,post_id:int,revisions?:array{before:int,after:int},contact?:true}|null The action, or null when the call changed no post.
	 */
	public static function from_tool_result( string $tool, array $result ): ?array {
		if ( \in_array( $tool, \Plume\Tools\ToolRegistry::SINGLE_USE_TOOLS, true ) && 'applied' === ( $result['status'] ?? '' ) && ! isset( $result['error'] ) ) {
			$post_id = \absint( $result['post_id'] ?? 0 );
			if ( 0 === $post_id ) {
				return null;
			}
			return self::entry( 'update' === ( $result['plan_type'] ?? '' ) ? self::POST_UPDATED : self::POST_CREATED, $post_id, $result['revisions'] ?? null, ! empty( $result['contact_changed'] ) );
		}

		if ( 'generate_seo_meta' !== $tool || isset( $result['error'] ) ) {
			return null;
		}
		$post_id = \absint( $result['post_id'] ?? 0 );
		if ( 0 === $post_id || empty( $result['applied'] ) || ! is_array( $result['applied'] ) ) {
			return null;
		}
		return [
			'action'  => self::SEO_APPLIED,
			'post_id' => $post_id,
		];
	}

	/**
	 * The post a tool call read, if any.
	 *
	 * Kept apart from from_tool_result(), whose actions mean that something was saved.
	 *
	 * @since NEXT_VERSION
	 * @param string              $tool   Tool name.
	 * @param array<string,mixed> $result The tool's result as returned by ToolExecutor::execute().
	 * @return array{action:string,post_id:int}|null
	 */
	public static function read_from_tool_result( string $tool, array $result ): ?array {
		if ( 'get_post_content' !== $tool || isset( $result['error'] ) || 0 === \absint( $result['id'] ?? 0 ) ) {
			return null;
		}
		return [
			'action'  => self::POST_READ,
			'post_id' => \absint( $result['id'] ),
		];
	}

	/**
	 * Keep only well-formed actions, the last one per action and post, at most MAX_PER_MESSAGE.
	 *
	 * A read is kept only when it is all that happened: no change, and one post. A reply
	 * that compared several posts is about none of them in particular.
	 *
	 * @since 2.3.0
	 * @since NEXT_VERSION Drops reads beside changes or other reads, and keeps an update's revisions.
	 * @param mixed $actions Candidate list, e.g. decoded from a message's meta.
	 * @return array<int, array{action:string,post_id:int,revisions?:array{before:int,after:int},contact?:true}> Oldest first.
	 */
	public static function dedupe( mixed $actions ): array {
		if ( ! is_array( $actions ) ) {
			return [];
		}
		$kept = [];
		foreach ( $actions as $item ) {
			if ( ! is_array( $item ) || ! in_array( $item['action'] ?? null, self::ACTIONS, true ) ) {
				continue;
			}
			$post_id = \absint( $item['post_id'] ?? 0 );
			if ( 0 === $post_id ) {
				continue;
			}
			$key = $item['action'] . ':' . $post_id;
			// A later change of the same post does not put the old detail back.
			$contact = ! empty( $item['contact'] ) || ! empty( $kept[ $key ]['contact'] );
			// Unset first so a repeat moves to the end: the newest stays last.
			unset( $kept[ $key ] );
			$kept[ $key ] = self::entry( (string) $item['action'], $post_id, $item['revisions'] ?? null, $contact );
		}
		$kept    = array_values( $kept );
		$changes = array_values( array_filter( $kept, static fn( array $item ): bool => self::POST_READ !== $item['action'] ) );
		if ( [] === $changes ) {
			return 1 === count( $kept ) ? $kept : [];
		}
		return array_slice( $changes, -self::MAX_PER_MESSAGE );
	}

	/**
	 * One action as it is stored.
	 *
	 * @since NEXT_VERSION
	 * @param string $action    One of ACTIONS.
	 * @param int    $post_id   The post.
	 * @param mixed  $revisions Candidate revision pair; kept for an update only.
	 * @param bool   $contact   Whether the change swapped a contact detail; kept for an update only.
	 * @return array{action:string,post_id:int,revisions?:array{before:int,after:int},contact?:true}
	 */
	private static function entry( string $action, int $post_id, mixed $revisions, bool $contact = false ): array {
		$entry = [
			'action'  => $action,
			'post_id' => $post_id,
		];
		if ( $contact && self::POST_UPDATED === $action ) {
			$entry['contact'] = true;
		}
		$pair = self::POST_UPDATED === $action ? ChangeRevisions::clean( $revisions ) : null;
		return null === $pair ? $entry : $entry + [ 'revisions' => $pair ];
	}

	/**
	 * Every revision id the stored actions of a conversation point at.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, array<string,mixed>> $messages Message rows with their raw meta column.
	 * @return int[] So a caller can load them in one query before hydrating.
	 */
	public static function revision_ids( array $messages ): array {
		$ids = [];
		foreach ( $messages as $message ) {
			foreach ( self::from_meta( $message['meta'] ?? null ) as $item ) {
				array_push( $ids, ...array_values( $item['revisions'] ?? [] ) );
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Message meta holding the given actions.
	 *
	 * @since 2.3.0
	 * @param array<int, array{action:string,post_id:int,revisions?:array{before:int,after:int},contact?:true}> $actions Actions to store.
	 * @return array<string,mixed> Empty when there is nothing to store.
	 */
	public static function to_meta( array $actions ): array {
		$actions = self::dedupe( $actions );
		return [] === $actions ? [] : [ self::META_KEY => $actions ];
	}

	/**
	 * Actions stored in a message row's meta column.
	 *
	 * @since 2.3.0
	 * @param mixed $meta Raw column value (JSON string or null).
	 * @return array<int, array{action:string,post_id:int,revisions?:array{before:int,after:int},contact?:true}>
	 */
	public static function from_meta( mixed $meta ): array {
		if ( ! is_string( $meta ) || '' === $meta ) {
			return [];
		}
		$decoded = json_decode( $meta, true );
		return is_array( $decoded ) ? self::dedupe( $decoded[ self::META_KEY ] ?? [] ) : [];
	}

	/**
	 * The reply for a turn the AI service cut short after changes were saved.
	 *
	 * The next turn's history holds reply text only, so the posts are named: otherwise
	 * "continue" could write, and charge for, the same change again.
	 *
	 * The reply is rendered as Markdown with autolinks, so when a title would be formatted
	 * or linked no post is named, rather than only some of them.
	 *
	 * @since 2.6.0
	 * @param array<int, array{action:string,post_id:int,revisions?:array{before:int,after:int},contact?:true}> $actions Changes saved this turn, of
	 *                                                              posts the tool has checked
	 *                                                              the user can edit.
	 * @return string
	 */
	public static function saved_line( array $actions ): string {
		$titles = [];
		foreach ( array_unique( array_column( $actions, 'post_id' ) ) as $post_id ) {
			// Kept on one line, so a title cannot start a heading, list or table.
			$title = trim( (string) preg_replace( '/\s+/u', ' ', self::title( $post_id ) ) );
			if (
				'' === $title
				|| false !== strpbrk( $title, '[]`*<@_~' )
				|| false !== strpos( $title, '://' )
				|| false !== stripos( $title, 'www.' )
			) {
				return __( 'I saved changes to your site, but the AI service stopped before I could finish. Those changes are kept, so ask me for the rest instead of sending the same request again.', 'plume' );
			}
			$titles[] = '“' . $title . '”';
		}

		return sprintf(
			/* translators: %s: titles of the posts whose SEO details were saved, each in quotation marks. */
			__( 'I saved the SEO details for %s, but the AI service stopped before I could finish. Those changes are kept, so ask me for the rest instead of sending the same request again.', 'plume' ),
			implode( \wp_get_list_item_separator(), $titles )
		);
	}

	/**
	 * A post's title as plain text.
	 *
	 * Decoded because get_the_title() runs wptexturize (an apostrophe arrives as `&#8217;`)
	 * and the title is shown as text.
	 *
	 * @since 2.6.0
	 * @param int|\WP_Post $post Post or post id.
	 * @return string
	 */
	private static function title( int|\WP_Post $post ): string {
		return html_entity_decode( \wp_strip_all_tags( \get_the_title( $post ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Add what the client shows for each action, dropping posts the user cannot edit.
	 *
	 * Deleted and trashed posts are dropped as well.
	 *
	 * @since 2.3.0
	 * @since NEXT_VERSION Adds post_status, needs and rewritable (see PostState), and changes_url
	 *                     for an update whose revisions are still kept (see ChangeRevisions).
	 * @param array<int, array{action:string,post_id:int,revisions?:array{before:int,after:int},contact?:true}> $actions Stored actions.
	 * @param int                                                                                               $user_id User the response is for; must be the
	 *                                                                                                                   current user, as edit_url below is built
	 *                                                                                                                   from get_edit_post_link(), which checks the
	 *                                                                                                                   current user rather than $user_id.
	 * @param PostState|null                                                                                    $state   Shared by callers that hydrate many
	 *                                                                                                                   messages, so each post is read once.
	 * @return array<int, array{action:string,post_id:int,post_type:string,title:string,edit_url:string,post_status:string,needs:string[],rewritable:bool,changes_url?:string,pro_hint?:string}>
	 */
	public static function hydrate( array $actions, int $user_id, ?PostState $state = null ): array {
		$out     = [];
		$actions = self::dedupe( $actions );
		if ( [] === $actions ) {
			return [];
		}
		// One query for every post instead of one get_post() each, with the meta their state reads.
		\_prime_post_caches( array_column( $actions, 'post_id' ), false, true );
		$state ??= new PostState( $user_id );
		foreach ( $actions as $item ) {
			$post = \get_post( $item['post_id'] );
			if ( ! $post instanceof \WP_Post || 'trash' === $post->post_status ) {
				continue;
			}
			if ( ! \user_can( $user_id, 'edit_post', $item['post_id'] ) ) {
				continue;
			}
			// null without edit_post for the current user; '' when the type has no edit screen.
			$edit_url = (string) ( \get_edit_post_link( $item['post_id'], 'raw' ) ?? '' );
			$shown    = [
				'action'    => $item['action'],
				'post_id'   => $item['post_id'],
				'post_type' => (string) $post->post_type,
				'title'     => self::title( $post ),
				'edit_url'  => $edit_url,
			] + $state->of( $post );

			$changes_url = isset( $item['revisions'] ) ? ChangeRevisions::url( $post, $item['revisions'], $edit_url ) : '';
			if ( '' !== $changes_url ) {
				$shown['changes_url'] = $changes_url;
			}
			// Asked on every read, so that buying Plume Pro or closing the line takes it away.
			$hint = empty( $item['contact'] ) ? '' : ContactHint::url();
			if ( '' !== $hint ) {
				$shown['pro_hint'] = $hint;
			}
			$out[] = $shown;
		}
		return $out;
	}

	/**
	 * Remember which assistant message carried a plan, so applying it can be recorded there.
	 *
	 * Lives as long as the plan transient itself.
	 *
	 * @since 2.3.0
	 * @since NEXT_VERSION Takes the plan's lifetime.
	 * @param int    $user_id    Owner of the plan and the conversation.
	 * @param string $plan_id    Plan id.
	 * @param int    $conv_id    Conversation id.
	 * @param int    $message_id Assistant message id; 0 (a failed insert) stores nothing.
	 * @param int    $lifetime   Seconds the plan is kept.
	 * @return void
	 */
	public static function remember_plan_message( int $user_id, string $plan_id, int $conv_id, int $message_id, int $lifetime = HOUR_IN_SECONDS ): void {
		if ( $message_id <= 0 || '' === $plan_id ) {
			return;
		}
		\set_transient(
			self::plan_message_key( $user_id, $plan_id ),
			[
				'conversation_id' => $conv_id,
				'message_id'      => $message_id,
			],
			$lifetime
		);
	}

	/**
	 * Keep the link to a plan's message for as long as the plan itself has been kept.
	 *
	 * @since NEXT_VERSION
	 * @param int    $user_id  Owner of the plan.
	 * @param string $plan_id  Plan id.
	 * @param int    $lifetime Seconds from now.
	 * @return void
	 */
	public static function extend_plan_message( int $user_id, string $plan_id, int $lifetime ): void {
		$link = \get_transient( self::plan_message_key( $user_id, $plan_id ) );
		if ( \is_array( $link ) ) {
			\set_transient( self::plan_message_key( $user_id, $plan_id ), $link, $lifetime );
		}
	}

	/**
	 * Record an executed plan on the assistant message that carried it.
	 *
	 * Best effort: a plan from before this feature, an expired link, or a conversation
	 * the user no longer owns records nothing; the plan has been applied either way.
	 *
	 * @since 2.3.0
	 * @param ConversationStore $store     Message store.
	 * @param int               $user_id   User who executed the plan.
	 * @param string            $plan_id   Plan id.
	 * @param string            $action    self::POST_CREATED or self::POST_UPDATED.
	 * @param int               $post_id   Post the plan created or updated.
	 * @param mixed             $revisions The update's revisions (see ChangeRevisions), if it made any.
	 * @param bool              $contact   Whether the update swapped a contact detail.
	 * @return void
	 */
	public static function record_plan_executed( ConversationStore $store, int $user_id, string $plan_id, string $action, int $post_id, mixed $revisions = null, bool $contact = false ): void {
		$link = \get_transient( self::plan_message_key( $user_id, $plan_id ) );
		if ( ! is_array( $link ) ) {
			return;
		}
		// The plan is gone once executed, so the link has no further use.
		self::forget_plan_message( $user_id, $plan_id );
		$conv_id    = \absint( $link['conversation_id'] ?? 0 );
		$message_id = \absint( $link['message_id'] ?? 0 );
		if ( 0 === $conv_id || 0 === $message_id ) {
			return;
		}
		$conv = $store->get_conversation( $conv_id );
		if ( ! $conv || $user_id !== (int) $conv['user_id'] ) {
			return;
		}
		$store->note_activity( $conv_id, $user_id, $post_id );
		$message = $store->get_message( $conv_id, $message_id );
		if ( ! $message ) {
			return;
		}
		$meta = json_decode( (string) ( $message['meta'] ?? '' ), true );
		$meta = is_array( $meta ) ? $meta : [];

		$stored                 = $meta[ self::META_KEY ] ?? [];
		$meta[ self::META_KEY ] = self::dedupe(
			array_merge(
				is_array( $stored ) ? $stored : [],
				[ self::entry( $action, $post_id, $revisions, $contact ) ]
			)
		);
		$store->update_message_meta( $conv_id, $message_id, $meta );
	}

	/**
	 * Drop the plan-to-message link, e.g. when the plan is dismissed.
	 *
	 * @since 2.3.0
	 * @param int    $user_id Owner of the plan.
	 * @param string $plan_id Plan id.
	 * @return void
	 */
	public static function forget_plan_message( int $user_id, string $plan_id ): void {
		\delete_transient( self::plan_message_key( $user_id, $plan_id ) );
	}

	/**
	 * Transient key linking a plan to the assistant message that carried it.
	 *
	 * @since 2.3.0
	 * @param int    $user_id Owner of the plan.
	 * @param string $plan_id Plan id.
	 * @return string
	 */
	private static function plan_message_key( int $user_id, string $plan_id ): string {
		return "plume_plan_message_{$user_id}_{$plan_id}";
	}
}
