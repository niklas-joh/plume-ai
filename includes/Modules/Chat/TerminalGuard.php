<?php
/**
 * Decides how a finished chat turn should be corrected, from plain facts about how it ended.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure decision table for the terminal state guard.
 *
 * It takes plain values, so the controller's loop state never has to be mocked to test it,
 * and the plain PHP verifier runs the same derivation as the controller. It never calls a
 * model and never touches WordPress; the controller carries out the action it returns.
 *
 * @since NEXT_VERSION
 */
final class TerminalGuard {

	public const NONE          = 'none';
	public const DISCARD_DRAFT = 'discard_draft';
	public const REWRITE_CLAIM = 'rewrite_claim';
	public const STAGE_PROSE   = 'stage_prose';
	public const OFFER_UPDATE  = 'offer_update';

	/**
	 * Tools that count as the model having tried to stage a plan.
	 *
	 * @since NEXT_VERSION
	 */
	private const PLAN_TOOLS = [ 'plan_post', 'plan_update', 'submit_post_content' ];

	/**
	 * Longest remainder, in characters, after which a reply counts as claim only.
	 *
	 * @since NEXT_VERSION
	 */
	private const CLAIM_ONLY_MAX = 40;

	/**
	 * Build the facts the decision reads from the values the tool loop already holds.
	 *
	 * @since NEXT_VERSION
	 * @param string   $status             A TurnResult status constant.
	 * @param bool     $draft_staged       Whether a draft is waiting for content that never came.
	 * @param string   $text               The final reply text.
	 * @param string   $intent             'create', 'update' or '' from PlanGuard::intent().
	 * @param string[] $tools_called       Names of the tools that ran this turn.
	 * @param string[] $offered_tool_names Names of the tools offered to the model this turn.
	 * @param bool     $has_pending_plan   Whether the loop produced a plan awaiting approval.
	 * @param bool     $applied_plan       Whether the loop applied a plan.
	 * @param bool     $live_pending_plan  Whether the conversation already has a live plan on its card.
	 *                                     False also means "not looked up": the controller reads this
	 *                                     only for a completed turn that staged nothing, which is the
	 *                                     only branch of decide() that consults it.
	 * @param string   $post_type_hint     'post' or 'page'.
	 * @return array{status: string, draft_staged: bool, text: string, intent: string, plan_tool_called: bool, plan_staged: bool, live_pending_plan: bool, create_offered: bool, update_offered: bool, post_type_hint: string}
	 */
	public static function facts(
		string $status,
		bool $draft_staged,
		string $text,
		string $intent,
		array $tools_called,
		array $offered_tool_names,
		bool $has_pending_plan,
		bool $applied_plan,
		bool $live_pending_plan,
		string $post_type_hint
	): array {
		return [
			'status'            => $status,
			'draft_staged'      => $draft_staged,
			'text'              => $text,
			'intent'            => $intent,
			'plan_tool_called'  => [] !== array_intersect( self::PLAN_TOOLS, $tools_called ),
			'plan_staged'       => $has_pending_plan || $applied_plan,
			'live_pending_plan' => $live_pending_plan,
			'create_offered'    => in_array( 'plan_post', $offered_tool_names, true ),
			'update_offered'    => in_array( 'plan_update', $offered_tool_names, true ),
			'post_type_hint'    => $post_type_hint,
		];
	}

	/**
	 * Decide what to do with a finished turn. The first matching row wins.
	 *
	 * @since NEXT_VERSION
	 * @param array{status: string, draft_staged: bool, text: string, intent: string, plan_tool_called: bool, plan_staged: bool, live_pending_plan: bool, create_offered: bool, update_offered: bool, post_type_hint: string} $facts From facts().
	 * @return array{action: string, text: string} One of the action constants, and the reply text to use.
	 */
	public static function decide( array $facts ): array {
		$status = $facts['status'];
		$text   = $facts['text'];
		$none   = [
			'action' => self::NONE,
			'text'   => $text,
		];

		// Stop already discards its own draft.
		if ( TurnResult::STOPPED === $status ) {
			return $none;
		}

		// 1a: a draft that never received its body. The step limit and credit limit texts are
		// Plume's own constants, so 1b and 1c cannot apply to them.
		if ( $facts['draft_staged'] ) {
			if ( TurnResult::COMPLETE === $status || TurnResult::STEP_LIMIT === $status ) {
				return [
					'action' => self::DISCARD_DRAFT,
					'text'   => PlanGuard::staged_unfinished_notice(),
				];
			}
			if ( TurnResult::CREDIT_LIMIT === $status ) {
				return [
					'action' => self::DISCARD_DRAFT,
					'text'   => $text . "\n\n" . PlanGuard::staged_unfinished_notice(),
				];
			}
			return $none;
		}

		if ( TurnResult::COMPLETE !== $status ) {
			return $none;
		}

		$nothing_staged = ! $facts['plan_tool_called'] && ! $facts['plan_staged'] && ! $facts['live_pending_plan'];
		$intent         = $facts['intent'];

		// 1c: a post or a rewrite written as prose instead of a plan tool call.
		$offered = ( 'create' === $intent && $facts['create_offered'] )
			|| ( 'update' === $intent && $facts['update_offered'] );
		if ( $nothing_staged && $offered && ProseDraft::looks_like_article( $text ) ) {
			if ( 'create' === $intent ) {
				return [
					'action' => self::STAGE_PROSE,
					'text'   => $text . "\n\n" . PlanGuard::prose_staged_line(),
				];
			}
			$kept = PlanGuard::claims_staged( $text, true ) ? PlanGuard::strip_claims( $text, true ) : $text;
			return [
				'action' => self::OFFER_UPDATE,
				'text'   => '' === $kept ? PlanGuard::offer_update_line() : $kept . "\n\n" . PlanGuard::offer_update_line(),
			];
		}

		// 1b: a claim that a plan was staged when nothing is.
		if ( $nothing_staged
			&& ( $facts['create_offered'] || $facts['update_offered'] )
			&& PlanGuard::claims_staged( $text, '' !== $intent ) ) {
			$remaining = PlanGuard::strip_claims( $text, '' !== $intent );
			return [
				'action' => self::REWRITE_CLAIM,
				'text'   => mb_strlen( $remaining ) <= self::CLAIM_ONLY_MAX
					? PlanGuard::failure_notice()
					: $remaining . "\n\n" . PlanGuard::failure_notice(),
			];
		}

		return $none;
	}
}
