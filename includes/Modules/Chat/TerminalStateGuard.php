<?php
/**
 * Corrects a chat turn that ended in a wrong state.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\PageEdit\PageEditor;
use Plume\Providers\CompletionResponse;
use Plume\Telemetry\Surface;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolRegistry;

/**
 * The WordPress half of the terminal state guard; TerminalGuard holds the decision table.
 *
 * Internal to Plume.
 *
 * @since 2.6.0
 */
final class TerminalStateGuard {

	/**
	 * The guard stages a post that arrived as prose through the executor.
	 *
	 * @since 2.6.0
	 * @param ToolExecutor $tool_executor Executor that stages the plan.
	 */
	public function __construct( private readonly ToolExecutor $tool_executor ) {}

	/**
	 * What the latest user message asks to have planned, '' for nothing.
	 *
	 * Worked out from the request's own content, before the turn runs: the stored
	 * history holds filtered text, which can differ.
	 *
	 * @since 2.6.0
	 * @param string $content         The message as the request carried it.
	 * @param int    $context_post_id Post in context, 0 for none.
	 * @param string $surface         Plugin screen the request came from.
	 * @return string
	 */
	public static function plan_intent( string $content, int $context_post_id, string $surface ): string {
		$is_text_edit = Surface::EDITOR_BLOCK === $surface;

		// Read from the latest user message only, never the history, so an old request cannot trigger a correction.
		$plan_intent = $is_text_edit ? '' : PlanGuard::intent( $content, $context_post_id );
		if ( '' === $plan_intent && ! $is_text_edit && 0 === $context_post_id ) {
			// German and Swedish requests for a new post, which the English test above cannot read.
			$plan_intent = PlanGuard::intent_other_language( $content );
		}

		return $plan_intent;
	}

	/**
	 * Correct a turn that ended in a wrong state, once, after the loop.
	 *
	 * Sits after the loop, not inside it, so every exit (plain reply, plan, step limit,
	 * credit limit) is covered once and no provider call is added. It replaces a claim that a plan
	 * was staged when none was, and stages a post that arrived as prose so it reaches the review drawer.
	 *
	 * @since 2.5.0
	 * @param TurnContext                      $context        What prepare_turn() resolved.
	 * @param CompletionResponse               $final_response The reply the loop ended with.
	 * @param array<string, mixed>|null        $pending_plan   Plan awaiting approval, if any.
	 * @param bool                             $applied_plan   Whether the loop applied a plan.
	 * @param string[]                         $tools_called   Tool names that ran this turn.
	 * @param array<int, array<string, mixed>> $tools_full     Tools offered this turn.
	 * @param string                           $turn_status    A TurnResult status constant.
	 * @return array{0: CompletionResponse, 1: array<string, mixed>|null, 2: string, 3: array<int, array<string, mixed>>} Reply, pending plan, status and extra post actions.
	 */
	public function guard_terminal_state(
		TurnContext $context,
		CompletionResponse $final_response,
		?array $pending_plan,
		bool $applied_plan,
		array $tools_called,
		array $tools_full,
		string $turn_status
	): array {
		$unchanged = [ $final_response, $pending_plan, $turn_status, [] ];

		/**
		 * Filters whether Plume checks how a chat turn ended and corrects it.
		 *
		 * Return false to restore the plain behaviour: the reply is left as the loop produced it.
		 *
		 * @since 2.5.0
		 * @param bool $enabled Whether the terminal state guard runs. Default true.
		 */
		if ( ! \apply_filters( 'plume_chat_terminal_guard', true ) ) {
			return $unchanged;
		}

		$user_id = $context->user_id;

		$offered = array_map( static fn( array $tool ): string => (string) ( $tool['name'] ?? '' ), $tools_full );

		// Only the branches that read it pay for the two transient reads: a completed turn
		// that staged nothing, with a plan tool on offer. Every other turn passes false.
		$live_pending_plan = TurnResult::COMPLETE === $turn_status
			&& null === $pending_plan
			&& ! $applied_plan
			&& [] !== array_intersect( [ 'plan_post', 'plan_update' ], $offered )
			&& $this->has_live_pending_plan( $user_id, $context->conv_id );

		$post_type_hint = PlanGuard::post_type_hint( $this->latest_user_message( $context->messages ) );
		$facts          = TerminalGuard::facts(
			$turn_status,
			$final_response->content,
			$context->plan_intent,
			$tools_called,
			$offered,
			null !== $pending_plan,
			$applied_plan,
			$live_pending_plan,
			$post_type_hint
		);

		$decision = TerminalGuard::decide( $facts );
		$actions  = [];

		switch ( $decision['action'] ) {
			case TerminalGuard::STAGE_PROSE:
				$parts = ProseDraft::split( $final_response->content );
				$plan  = $this->tool_executor->stage_prose_post( $parts['title'], $parts['body'], $post_type_hint, $user_id );
				// Anything but a plan waiting on the card, including an applied result, is a refusal.
				if ( ! is_array( $plan ) || 'pending_approval' !== ( $plan['status'] ?? '' ) ) {
					return $unchanged;
				}
				$pending_plan = $plan;
				$action       = ChatPostActions::from_tool_result( 'plan_post', $plan );
				if ( null !== $action ) {
					$actions[] = $action;
				}
				break;

			case TerminalGuard::NONE:
				return $unchanged;

			// REWRITE_CLAIM and OFFER_UPDATE need no action here: they change the reply text
			// only, which the tail below applies to every decision.
		}

		if ( $decision['text'] !== $final_response->content ) {
			$final_response = $final_response->with_text( $decision['text'] );
		}

		return [ $final_response, $pending_plan, $turn_status, $actions ];
	}

	/**
	 * The text of the latest user message in a provider history.
	 *
	 * @since 2.5.0
	 * @param array<int, array{role: string, content: string}> $messages Provider history including the new user turn.
	 * @return string
	 */
	private function latest_user_message( array $messages ): string {
		for ( $i = count( $messages ) - 1; $i >= 0; $i-- ) {
			if ( 'user' === ( $messages[ $i ]['role'] ?? '' ) ) {
				return $messages[ $i ]['content'];
			}
		}
		return '';
	}

	/**
	 * Whether the conversation has a plan that is still waiting on the card.
	 *
	 * The pointer lives an hour and is only cleared when get_pending_plan() reads it, so a
	 * bare pointer can be stale after a plan was approved or dismissed. A live plan needs the
	 * pointer and the plan transient. Deletes nothing.
	 *
	 * @since 2.5.0
	 * @param int $user_id WordPress user ID who owns the conversation.
	 * @param int $conv_id Conversation record ID.
	 * @return bool
	 */
	private function has_live_pending_plan( int $user_id, int $conv_id ): bool {
		$plan_id = \get_transient( TurnPersister::conv_pending_plan_key( $user_id, $conv_id ) );
		if ( ! is_string( $plan_id ) || '' === $plan_id ) {
			return false;
		}
		return false !== \get_transient( ToolExecutor::plan_transient_key( $user_id, $plan_id ) )
			|| null !== ( new PageEditor( new ToolRegistry() ) )->pending( $plan_id );
	}
}
