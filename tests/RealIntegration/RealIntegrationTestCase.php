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
use Plume\Tiers\TierManager;
use Plume\Proxy\SiteRegistration;
use Plume\Settings\ProviderSettings;

/**
 * @since 1.8.0
 */
abstract class RealIntegrationTestCase extends IntegrationTestCase {

	/**
	 * The cheapest Claude model, for tests whose result does not depend on the model.
	 *
	 * Use it wherever a test only needs "a real reply came back". Keep a production
	 * model only in a test that is about that model.
	 *
	 * @since NEXT_VERSION
	 */
	protected const CHEAP_MODEL = 'claude-haiku-5-5';

	/**
	 * Which live tests this run pays for, from the PLUME_LIVE_SET env var.
	 *
	 * `core` (the default, and what a pull request runs) holds the cheap checks. `full`
	 * runs before a release. `measure` adds the measurements, which assert very little
	 * and cost the most.
	 *
	 * @since NEXT_VERSION
	 * @return string One of core, full or measure.
	 */
	protected static function live_set(): string {
		$set = (string) getenv( 'PLUME_LIVE_SET' );
		return in_array( $set, [ 'full', 'measure' ], true ) ? $set : 'core';
	}

	/**
	 * Skip in the core set.
	 *
	 * @since NEXT_VERSION
	 */
	protected static function skip_in_core_set(): void {
		if ( 'core' === self::live_set() ) {
			self::markTestSkipped( 'Runs before a release (PLUME_LIVE_SET=full).' );
		}
	}

	/**
	 * Skip unless measurements were asked for.
	 *
	 * @since NEXT_VERSION
	 */
	protected static function skip_unless_measuring(): void {
		if ( 'measure' !== self::live_set() ) {
			self::markTestSkipped( 'Measurement, run on request (PLUME_LIVE_SET=measure).' );
		}
	}

	/**
	 * Skip if CLAUDE_API_KEY env var is absent.
	 *
	 * Call from setUpBeforeClass() in test classes that need real Anthropic calls.
	 *
	 * @since 1.8.0
	 */
	protected static function skip_without_api_key(): void {
		if ( '' === ( getenv( 'CLAUDE_API_KEY' ) ?: '' ) ) {
			self::markTestSkipped( 'CLAUDE_API_KEY not set — skipping real API tests.' );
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
	 * Configure the site and user for the Pro-BYOK tier with a real Anthropic API key.
	 *
	 * Sets the site-level tier option to pro_byok, removes the HMAC secret so
	 * is_site_tier_verified() passes for this unregistered test install, stores
	 * the CLAUDE_API_KEY env var via ProviderSettings so the Claude provider can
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
		( new ProviderSettings() )->set_api_key( 'claude', getenv( 'CLAUDE_API_KEY' ) ?: '' );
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
