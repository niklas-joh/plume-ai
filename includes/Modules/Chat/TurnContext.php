<?php
/**
 * What one Chat turn resolved before the provider is called.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\DB\ConversationStore;
use Plume\Providers\ProviderInterface;

/**
 * Everything ChatRestController::prepare_turn() resolved for a turn.
 *
 * @since 2.4.0
 */
final class TurnContext {

	/**
	 * Resolve the turn once, then pass it around.
	 *
	 * @since 2.4.0
	 * @since 2.5.0 Carries the plan intent.
	 * @since NEXT_VERSION Carries the waiting draft, the day asked for on the Calendar and the post in context.
	 * @param int                                              $conv_id         Conversation ID.
	 * @param int                                              $user_id         Current user.
	 * @param int                                              $user_message_id Stored user message.
	 * @param ConversationStore                                $store           Conversation store.
	 * @param ProviderInterface                                $provider        Resolved provider.
	 * @param string                                           $provider_slug   Resolved provider slug.
	 * @param string                                           $model           Requested model; empty for the provider default.
	 * @param string                                           $surface         Plugin screen, for usage statistics.
	 * @param string                                           $system          System prompt.
	 * @param array<int, array{role: string, content: string}> $messages     Provider history including the new user turn.
	 * @param string                                           $plan_intent     'create', 'update' or '' from PlanGuard::intent() on the latest user message.
	 * @param string                                           $waiting_draft   The unsaved draft or proposed change as the provider is shown it (see WaitingDraft), or ''.
	 * @param string                                           $schedule_at     Day a new post was asked for (`2026-12-24T09:30`, site time), or ''.
	 * @param int                                              $context_post_id The post in context, already checked with read_post; 0 for none.
	 * @param array<int, string>                               $quotes          Words picked in the post, by position in `$messages` (see SelectedPart).
	 */
	public function __construct(
		public readonly int $conv_id,
		public readonly int $user_id,
		public readonly int $user_message_id,
		public readonly ConversationStore $store,
		public readonly ProviderInterface $provider,
		public readonly string $provider_slug,
		public readonly string $model,
		public readonly string $surface,
		public readonly string $system,
		public readonly array $messages,
		public readonly string $plan_intent = '',
		public readonly string $waiting_draft = '',
		public readonly string $schedule_at = '',
		public readonly int $context_post_id = 0,
		public readonly array $quotes = [],
	) {}
}
