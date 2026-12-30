<?php
/**
 * Stores the reply of a chat turn and logs its usage.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\PageEdit\EditCard;
use Plume\PageMake\PageList;
use Plume\Providers\ModelLabels;
use Plume\Tiers\CreditStatus;
use Plume\Tools\ScheduleDate;
use Plume\Tools\ToolExecutor;

/**
 * What is written once a turn has a reply, and the body returned for it.
 *
 * Internal to Plume.
 *
 * @since 2.6.0
 */
final class TurnPersister {

	/**
	 * Key in a message's meta, and in the reply, for a turn that did not complete.
	 *
	 * @since NEXT_VERSION
	 */
	public const UNFINISHED_KEY = 'unfinished';

	/**
	 * Meta key of a stored reply whose chat has read someone else's writing by then.
	 *
	 * @since NEXT_VERSION
	 */
	public const READ_OTHERS_KEY = 'read_others';

	/**
	 * Whether any stored message of a chat carries READ_OTHERS_KEY.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, array<string, mixed>> $history Stored messages.
	 * @return bool
	 */
	public static function has_read_others( array $history ): bool {
		foreach ( $history as $message ) {
			$meta = json_decode( (string) ( $message['meta'] ?? '' ), true );
			if ( ! empty( $meta[ self::READ_OTHERS_KEY ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a stored reply was marked as stopped short.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $meta Raw column value (JSON string or null).
	 * @return bool
	 */
	public static function is_unfinished( mixed $meta ): bool {
		$decoded = is_string( $meta ) ? json_decode( $meta, true ) : null;
		return is_array( $decoded ) && ! empty( $decoded[ self::UNFINISHED_KEY ] );
	}

	/**
	 * Store the reply and report the turn's credits.
	 *
	 * The returned array is the JSON body of send_message() and, unchanged, the
	 * `done` payload of the streaming mode (spec §4), `post_actions` included.
	 *
	 * @since 2.4.0
	 * @since 2.6.0 Stores the turn's steps and returns them, with the stored reply's id.
	 * @param TurnContext $context What prepare_turn() resolved.
	 * @param TurnResult  $result  What run_turn() produced.
	 * @return array<string, mixed>
	 */
	public static function finish_turn( TurnContext $context, TurnResult $result ): array {
		$store                   = $context->store;
		$conv_id                 = $context->conv_id;
		$user_id                 = $context->user_id;
		$final_response          = $result->final_response;
		$pending_plan            = $result->pending_plan;
		$tools_called            = $result->tools_called;
		$post_actions            = $result->post_actions;
		$credits_accumulated     = $result->credits;
		$prompt_tokens_total     = $result->prompt_tokens;
		$completion_tokens_total = $result->completion_tokens;

		$post_actions = ChatPostActions::dedupe( $post_actions );
		// Summed over every provider call of the turn, the same basis as the tokens column.
		$usage = [
			'prompt_tokens'      => $prompt_tokens_total,
			'completion_tokens'  => $completion_tokens_total,
			'cache_read_tokens'  => $result->cache_read_tokens,
			'cache_write_tokens' => $result->cache_write_tokens,
			'credits_charged'    => $credits_accumulated,
		];
		// Capped once, in to_meta(), and the body below reads the same list, so a reload shows what was shown live.
		$step_meta = ChatSteps::to_meta( $result->steps );
		$page_meta = null === $result->page_card ? [] : [ 'page_card' => $result->page_card ];
		// A post's change is asked for once, by the answer to this send, so its card is not kept.
		$edit_meta = null === $result->edit_card || ! empty( $result->edit_card['post'] ) ? [] : [ EditCard::META_KEY => $result->edit_card ];
		$link_meta = null === $result->link_card ? [] : [ ChatCard::META_KEY => $result->link_card ];
		// A reply that stopped short is marked, so nothing is offered as if it were whole.
		$unfinished = TurnResult::COMPLETE === $result->turn_status ? [] : [ self::UNFINISHED_KEY => true ];
		$read_meta  = $result->read_others ? [ self::READ_OTHERS_KEY => true ] : [];
		$message_id = $store->add_message( $conv_id, 'assistant', $final_response->content, $final_response->model, $prompt_tokens_total + $completion_tokens_total, array_merge( ChatPostActions::to_meta( $post_actions ), $step_meta, $page_meta, $edit_meta, $link_meta, $unfinished, $read_meta ), $usage );
		// The chat belongs to the post in context, else to the first one this turn made or changed.
		$changed = array_values( array_filter( $post_actions, static fn( array $item ): bool => ChatPostActions::POST_READ !== $item['action'] ) );
		$store->note_activity( $conv_id, $user_id, $context->context_post_id ? $context->context_post_id : (int) ( $changed[0]['post_id'] ?? 0 ) );
		// The tool knows neither the chat nor the message, and the kept page is dropped with its chat.
		if ( null !== $result->page_card && $message_id > 0 ) {
			PageList::update(
				$result->page_card['id'],
				[
					'conversation' => $conv_id,
					'message'      => $message_id,
				]
			);
		}

		// Remember which plan this conversation is currently awaiting approval on
		// so a page reload (or another device) can re-open the review drawer. The
		// plan transient remains the source of truth; this pointer just records
		// its id and self-heals in get_pending_plan when the plan is gone.
		if ( null !== $pending_plan && ! empty( $pending_plan['id'] ) ) {
			$pending_plan = self::keep_draft( $context, $pending_plan );
			self::remember_plan( $user_id, $conv_id, $message_id, $pending_plan );
		}

		$body = [
			'content'           => $final_response->content,
			'model'             => $final_response->model,
			'model_label'       => ModelLabels::for_id( (string) $final_response->model ),
			'credits'           => $credits_accumulated,
			'prompt_tokens'     => $prompt_tokens_total,
			'completion_tokens' => $completion_tokens_total,
			'pending_plan'      => $pending_plan,
			'tools_called'      => \array_values( \array_unique( $tools_called ) ),
			// Same shape as a reloaded message's post_actions (see get_messages()).
			'post_actions'      => ChatPostActions::hydrate( $post_actions, $user_id ),
			// The Worker's latest total. A stopped stream shows in it from the next reply.
			'credit_status'     => CreditStatus::for_user(),
			// Same shape as a reloaded message's steps (see get_messages()).
			'steps'             => ChatSteps::hydrate( $step_meta[ ChatSteps::META_KEY ] ?? [] ),
		];
		$body = array_merge( $body, $unfinished );
		if ( null !== $result->page_card ) {
			$body['page_card'] = $result->page_card;
		}
		if ( null !== $result->edit_card ) {
			$body['edit_card'] = EditCard::for_reader( $result->edit_card );
		}
		if ( null !== $result->link_card ) {
			$body[ ChatCard::META_KEY ] = $result->link_card;
		}
		// The stored reply's id, so the browser can key it like a reloaded row; absent when the insert failed.
		if ( $message_id > 0 ) {
			$body['id'] = $message_id;
		}
		return $body;
	}

	/**
	 * Record which plan a chat is waiting on, and which reply carried it.
	 *
	 * @since NEXT_VERSION
	 * @param int   $user_id    WordPress user ID who owns the chat.
	 * @param int   $conv_id    Conversation record ID.
	 * @param int   $message_id The reply that proposed the plan.
	 * @param array $plan       The stored plan.
	 * @return void
	 */
	public static function remember_plan( int $user_id, int $conv_id, int $message_id, array $plan ): void {
		$lifetime = ToolExecutor::plan_lifetime( $plan );
		\set_transient( self::conv_pending_plan_key( $user_id, $conv_id ), $plan['id'], $lifetime );
		ChatPostActions::remember_plan_message( $user_id, (string) $plan['id'], $conv_id, $message_id, $lifetime );
	}

	/**
	 * Delete the waiting change to the same post that a newer one replaces.
	 *
	 * Or the older one could still be applied after the person asked for something else.
	 *
	 * @param TurnContext $context The turn.
	 * @param array       $plan    The change the reply proposes.
	 * @return void
	 */
	private static function drop_replaced_change( TurnContext $context, array $plan ): void {
		$previous = \get_transient( self::conv_pending_plan_key( $context->user_id, $context->conv_id ) );
		if ( ! is_string( $previous ) || '' === $previous || $previous === $plan['id'] ) {
			return;
		}

		$key = ToolExecutor::plan_transient_key( $context->user_id, $previous );
		$old = \get_transient( $key );
		if ( is_array( $old ) && 'update' === ( $old['plan_type'] ?? '' ) && (int) ( $old['post_id'] ?? 0 ) === (int) ( $plan['post_id'] ?? 0 ) ) {
			\delete_transient( $key );
			ChatPostActions::forget_plan_message( $context->user_id, $previous );
		}
	}

	/**
	 * Carry a new post draft over from the version it replaces.
	 *
	 * The replaced version is deleted, or it could still be saved for as long as drafts are
	 * kept. The day asked for on the Calendar is kept with the draft, so a reload and a later
	 * version still have it. It is only a suggestion: the person's own button schedules.
	 * Where drafts are not shown beside the chat, nothing changes.
	 *
	 * @param TurnContext $context The turn.
	 * @param array       $plan    The plan the reply proposes.
	 * @return array The plan as it is now stored.
	 */
	private static function keep_draft( TurnContext $context, array $plan ): array {
		if ( ! DraftPage::enabled() ) {
			return $plan;
		}
		if ( 'update' === ( $plan['plan_type'] ?? '' ) ) {
			self::drop_replaced_change( $context, $plan );
			return $plan;
		}
		if ( ! ToolExecutor::is_post_draft( $plan ) ) {
			return $plan;
		}

		$suggested = '';
		$previous  = \get_transient( self::conv_pending_plan_key( $context->user_id, $context->conv_id ) );
		if ( is_string( $previous ) && '' !== $previous && $previous !== $plan['id'] ) {
			$key = ToolExecutor::plan_transient_key( $context->user_id, $previous );
			$old = \get_transient( $key );
			if ( is_array( $old ) && ToolExecutor::is_post_draft( $old ) ) {
				$suggested = (string) ( $old['suggested_date'] ?? '' );
				\delete_transient( $key );
				ChatPostActions::forget_plan_message( $context->user_id, $previous );
			}
		}

		if ( '' !== $context->schedule_at && ! isset( ScheduleDate::parse( $context->schedule_at )['error'] ) ) {
			$suggested = $context->schedule_at;
		}

		if ( '' !== $suggested ) {
			$plan['suggested_date'] = $suggested;
			\set_transient( ToolExecutor::plan_transient_key( $context->user_id, $plan['id'] ), $plan, ToolExecutor::plan_lifetime( $plan ) );
		}

		return $plan;
	}

	/**
	 * Transient key recording the plan a conversation is awaiting approval on.
	 *
	 * @since 1.12.0
	 * @param int $user_id WordPress user ID who owns the conversation.
	 * @param int $conv_id Conversation record ID.
	 * @return string
	 */
	public static function conv_pending_plan_key( int $user_id, int $conv_id ): string {
		return "plume_conv_pending_plan_{$user_id}_{$conv_id}";
	}
}
