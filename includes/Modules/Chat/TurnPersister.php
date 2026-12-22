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

use Plume\Providers\ModelLabels;
use Plume\Tiers\CreditStatus;
use Plume\Tiers\UsageTracker;

/**
 * What is written once a turn has a reply, and the body returned for it.
 *
 * Internal to Plume.
 *
 * @since NEXT_VERSION
 */
final class TurnPersister {

	/**
	 * Store the reply and log the turn's usage.
	 *
	 * The returned array is the JSON body of send_message() and, unchanged, the
	 * `done` payload of the streaming mode (spec §4), `post_actions` included.
	 *
	 * @since 2.4.0
	 * @since NEXT_VERSION Stores the turn's steps and returns them, with the stored reply's id.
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

		// Log the sum of the Worker's per-iteration charges exactly once per user message,
		// after all tool-call iterations are complete. Every iteration was already billed
		// individually by the Worker (see plume-proxy/src/index.ts::handleChatProxy); this
		// keeps WordPress's local dashboard-mirror counter (UsageTracker — purely cosmetic,
		// the Worker's KV ledger remains the sole authoritative source) in sync with the
		// real total. ProxyClient::chat() skips logging for 'chat' so this is the only
		// place that writes it. The starter's one call is the exception: it is already counted.
		if ( ! $result->usage_logged ) {
			UsageTracker::log_usage( $credits_accumulated, $user_id );
		}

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
		$step_meta  = ChatSteps::to_meta( $result->steps );
		$message_id = $store->add_message( $conv_id, 'assistant', $final_response->content, $final_response->model, $prompt_tokens_total + $completion_tokens_total, array_merge( ChatPostActions::to_meta( $post_actions ), $step_meta ), $usage );

		// Remember which plan this conversation is currently awaiting approval on
		// so a page reload (or another device) can re-open the review drawer. The
		// plan transient remains the source of truth; this pointer just records
		// its id and self-heals in get_pending_plan when the plan is gone.
		if ( null !== $pending_plan && ! empty( $pending_plan['id'] ) ) {
			\set_transient(
				self::conv_pending_plan_key( $user_id, $conv_id ),
				$pending_plan['id'],
				HOUR_IN_SECONDS
			);
			ChatPostActions::remember_plan_message( $user_id, (string) $pending_plan['id'], $conv_id, $message_id );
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
			// Counts this turn: the Worker's total was recorded from its replies, and
			// log_usage() above covers a site with no reported total yet.
			'credit_status'     => CreditStatus::for_user( $user_id ),
			// Same shape as a reloaded message's steps (see get_messages()).
			'steps'             => ChatSteps::hydrate( $step_meta[ ChatSteps::META_KEY ] ?? [] ),
		];
		// The stored reply's id, so the browser can key it like a reloaded row; absent when the insert failed.
		if ( $message_id > 0 ) {
			$body['id'] = $message_id;
		}
		return $body;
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
