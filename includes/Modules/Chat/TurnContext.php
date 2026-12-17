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
	 * @since NEXT_VERSION Carries the plan intent and the context post.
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
	 * @param int                                              $context_post_id Post the chat is attached to, or 0.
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
		public readonly int $context_post_id = 0,
	) {}
}
