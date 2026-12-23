<?php
/**
 * Overridable services shared by the chat REST controllers.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\DB\ConversationStore;
use Plume\Providers\ProviderFactory;
use Plume\Settings\ProviderSettings;
use Plume\Tiers\TierManager;

/**
 * What ChatRestController, ConversationsRestController and ChatLookupsRestController share.
 *
 * The factory methods are protected so that tests can replace what they return.
 *
 * @since NEXT_VERSION
 */
trait ChatRestAccess {

	/**
	 * Factory method for ConversationStore — overridable in tests.
	 * Not called by ChatLookupsRestController.
	 *
	 * @since 1.0.0
	 * @return ConversationStore
	 */
	protected function make_store(): ConversationStore {
		return new ConversationStore();
	}

	/**
	 * Factory method for ProviderFactory — overridable in tests.
	 * Not called by ConversationsRestController.
	 *
	 * @since 1.0.0
	 * @return ProviderFactory
	 */
	protected function make_provider_factory(): ProviderFactory {
		return new ProviderFactory( new ProviderSettings() );
	}

	/**
	 * Current site tier slug — overridable in tests.
	 * Not called by ConversationsRestController.
	 *
	 * @since 2.1.0
	 * @return string
	 */
	protected function current_tier(): string {
		return TierManager::get_user_tier();
	}
}
