<?php
/**
 * What the provider loop of one Chat turn produced.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Providers\CompletionResponse;

/**
 * Outcome of TurnRunner::run_turn(), before it is stored.
 *
 * @since 2.4.0
 */
final class TurnResult {

	public const COMPLETE     = 'complete';
	public const STEP_LIMIT   = 'step_limit';
	public const CREDIT_LIMIT = 'credit_limit';

	/**
	 * The user pressed Stop during a streamed turn.
	 *
	 * @since 2.4.0
	 */
	public const STOPPED = 'stopped';

	/**
	 * The AI service failed after the turn had already saved a change.
	 *
	 * @since 2.6.0
	 */
	public const INTERRUPTED = 'interrupted';

	/**
	 * The model reached its output limit, so the reply or its last step is unfinished.
	 *
	 * @since 2.7.0
	 */
	public const CUT_OFF = 'cut_off';

	/**
	 * Carry the outcome of the provider loop.
	 *
	 * @since 2.4.0
	 * @param CompletionResponse                                   $final_response    The reply.
	 * @param array<string, mixed>|null                            $pending_plan      Plan awaiting approval.
	 * @param string[]                                             $tools_called      Tool names, with repeats.
	 * @param array<int, array<string, mixed>>                     $post_actions Raw post actions, not yet deduplicated.
	 * @param int                                                  $credits           Credits charged across the turn.
	 * @param int                                                  $prompt_tokens     Prompt tokens across the turn.
	 * @param int                                                  $completion_tokens Completion tokens across the turn.
	 * @param string                                               $turn_status       One of the status constants; internal only.
	 * @param int                                                  $cache_read_tokens Prompt-cache tokens read across the turn.
	 * @param int                                                  $cache_write_tokens Prompt-cache tokens written across the turn.
	 * @param array<int, array<string, mixed>>                     $steps             Tool calls of the turn, in order, as ChatSteps::entry() builds them; since NEXT_VERSION.
	 * @param array{id: string, title: string, sections: int}|null $page_card A page written this turn, waiting behind its card, with `from` or `from_site` when written from another page or website; since NEXT_VERSION.
	 * @param array<string, mixed>|null                            $edit_card A change to make on the page itself, or in the open post (`post`); since NEXT_VERSION.
	 * @param array<string, string>|null                           $link_card A card from ChatCard that leads to a Plume screen; since NEXT_VERSION.
	 * @param bool                                                 $read_others Whether the chat has read someone else's writing; since NEXT_VERSION.
	 */
	public function __construct(
		public readonly CompletionResponse $final_response,
		public readonly ?array $pending_plan,
		public readonly array $tools_called,
		public readonly array $post_actions,
		public readonly int $credits,
		public readonly int $prompt_tokens,
		public readonly int $completion_tokens,
		public readonly string $turn_status,
		public readonly int $cache_read_tokens = 0,
		public readonly int $cache_write_tokens = 0,
		public readonly array $steps = [],
		public readonly ?array $page_card = null,
		public readonly ?array $edit_card = null,
		public readonly ?array $link_card = null,
		public readonly bool $read_others = false,
	) {}
}
