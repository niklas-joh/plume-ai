<?php
/**
 * Base class for all real integration tests.
 *
 * Extends IntegrationTestCase so every test has a real WordPress environment,
 * including a live database and functional REST server. Adds skip-if-no-key
 * helpers and tier-configuration shortcuts needed for real API calls.
 *
 * @package Plume\Tests\RealIntegration
 */

declare( strict_types=1 );

namespace Plume\Tests\RealIntegration;

use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Providers\ClaudeProvider;
use Plume\Tiers\TierManager;
use Plume\Proxy\SiteRegistration;
use Plume\Settings\ProviderSettings;

/**
 * @since 1.8.0
 */
abstract class RealIntegrationTestCase extends IntegrationTestCase {

	/**
	 * The Anthropic credential for live calls.
	 *
	 * Prefers ANTHROPIC_ACCESS_TOKEN, the short-lived token that CI gets from
	 * workload identity federation, and falls back to the CLAUDE_API_KEY secret.
	 *
	 * @since NEXT_VERSION
	 * @return string Credential, or an empty string when neither is set.
	 */
	protected static function anthropic_credential(): string {
		$token = getenv( 'ANTHROPIC_ACCESS_TOKEN' ) ?: '';
		if ( '' !== $token ) {
			return $token;
		}
		return getenv( 'CLAUDE_API_KEY' ) ?: '';
	}

	/**
	 * Request headers for a direct Anthropic Messages API call.
	 *
	 * An access token goes in a bearer header, an API key in x-api-key.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, string> Header name => value.
	 */
	protected static function anthropic_headers(): array {
		$credential = self::anthropic_credential();
		$auth       = str_starts_with( $credential, ClaudeProvider::ACCESS_TOKEN_PREFIX )
			? [ 'authorization' => 'Bearer ' . $credential ]
			: [ 'x-api-key' => $credential ];
		return $auth + [
			'anthropic-version' => ClaudeProvider::API_VERSION,
			'content-type'      => 'application/json',
		];
	}

	/**
	 * Skip if no Anthropic credential is available.
	 *
	 * Call from setUpBeforeClass() in test classes that need real Anthropic calls.
	 *
	 * @since 1.8.0
	 */
	protected static function skip_without_credential(): void {
		if ( '' === self::anthropic_credential() ) {
			self::markTestSkipped( 'Neither ANTHROPIC_ACCESS_TOKEN nor CLAUDE_API_KEY is set, skipping real API tests.' );
		}
	}

	/**
	 * Skip if PLUME_CI_SITE_TOKEN env var is absent.
	 *
	 * @since 1.8.0
	 */
	protected static function skip_without_proxy_token(): void {
		if ( '' === ( getenv( 'PLUME_CI_SITE_TOKEN' ) ?: '' ) ) {
			self::markTestSkipped( 'PLUME_CI_SITE_TOKEN not set — skipping real proxy tests.' );
		}
	}

	/**
	 * Configure the site and user for the Pro-BYOK tier with a real Anthropic credential.
	 *
	 * Sets the site-level tier option to pro_byok, removes the HMAC secret so
	 * is_site_tier_verified() passes for this unregistered test install, stores
	 * the Anthropic credential via ProviderSettings so the Claude provider can
	 * make live API calls, and applies the matching user-level tier meta so the
	 * per-user tier resolution is consistent with activate_free_tier.
	 *
	 * @since 1.8.0
	 * @param int $user_id WordPress user ID.
	 */
	protected function activate_byok_tier( int $user_id ): void {
		// set_user_tier() (base class) resets SITE_OPTION to 'free' — call it first
		// so our update_option below is the last write and is not overwritten.
		$this->set_user_tier( $user_id, 'pro_byok' );
		// Now set the site-level option; is_site_tier_verified() returns true when
		// no HMAC secret is registered, so deleting OPTION_SECRET is the unlock.
		update_option( TierManager::SITE_OPTION, 'pro_byok', false );
		delete_option( SiteRegistration::OPTION_SECRET );
		// Store the real API key so the Claude provider can call the Anthropic API directly.
		( new ProviderSettings() )->set_api_key( 'claude', self::anthropic_credential() );
	}

	/**
	 * Configure a user for the free tier (chat only; all other features blocked).
	 *
	 * @since 1.8.0
	 * @param int $user_id WordPress user ID.
	 */
	protected function activate_free_tier( int $user_id ): void {
		$this->set_user_tier( $user_id, 'free' );
	}
}
