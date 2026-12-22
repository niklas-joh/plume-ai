<?php
/**
 * Permission check and overridable services shared by the chat REST controllers.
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
	 * Checks that the current user may access chat REST endpoints.
	 *
	 * Tier and quota are no longer checked here — the Worker's credit ledger is
	 * the sole enforcement point now. This collapses to a single capability
	 * check, identical across every tier.
	 *
	 * @since 1.0.0
	 * @since 1.11.0 Removed the tier and quota checks (and the user_can_chat()/
	 *                      user_within_quota() helper methods entirely) as part of the
	 *                      credits-based redesign.
	 * @return bool|\WP_Error True on success; WP_Error with 403 status on failure.
	 */
	public function check_permission(): bool|\WP_Error {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'Insufficient permissions.', 'plume' ),
				[ 'status' => 403 ]
			);
		}

		return true;
	}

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
