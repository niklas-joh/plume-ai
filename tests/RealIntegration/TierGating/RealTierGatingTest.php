<?php
/**
 * Real tier gating tests — no API key required.
 *
 * Exercises the full WordPress REST permission system without any HTTP mocking.
 * Rejections happen before any AI call, so no secrets are needed.
 *
 * The permission_callback no longer checks tier or quota — credit
 * enforcement happens entirely on the Worker side — so every tier is
 * uniformly permitted to reach every feature endpoint. The only remaining
 * gate is the edit_posts capability (and conversation ownership).
 *
 * @package Plume\Tests\RealIntegration\TierGating
 */

declare( strict_types=1 );

namespace Plume\Tests\RealIntegration\TierGating;

use Plume\Tests\RealIntegration\RealIntegrationTestCase;

/**
 * @since 1.8.0
 */
class RealTierGatingTest extends RealIntegrationTestCase {

	// ── Free tier — every feature is now accessible

	/**
	 * Free tier: conversation creation (chat gateway) is permitted.
	 *
	 * Conversation creation does not invoke an AI call, so this test runs
	 * without any API key.
	 *
	 * @since 1.8.0
	 */
	public function test_free_tier_can_create_conversation(): void {
		$this->activate_free_tier( self::$editor_user_id );
		wp_set_current_user( self::$editor_user_id );

		$response = $this->rest_do( 'POST', '/plume/v1/conversations', [ 'title' => 'Free Tier Test' ] );
		$this->assertSame(
			201,
			$response->get_status(),
			'Free tier must be able to create a conversation (chat is universally accessible).'
		);
	}

	/**
	 * Free tier: SEO generate endpoint is accessible.
	 *
	 * @since 1.8.0
	 */
	public function test_free_tier_seo_is_accessible(): void {
		$this->activate_plume_credits( self::$editor_user_id );
		// Only the permission is under test, so nothing is sent and nothing is spent.
		add_filter( 'pre_http_request', static fn() => new \WP_Error( 'not_sent', 'Not sent by this test.' ) );
		wp_set_current_user( self::$editor_user_id );

		$post_id  = self::factory()->post->create( [ 'post_status' => 'draft', 'post_author' => self::$editor_user_id ] );
		$response = $this->rest_do( 'POST', '/plume/v1/seo/generate', [ 'post_id' => $post_id ] );
		$this->assertNotSame(
			403,
			$response->get_status(),
			'Free tier must not receive 403 from the SEO endpoint — the permission_callback no longer tier-gates.'
		);
	}

	/**
	 * Free tier: images generate endpoint is accessible.
	 *
	 * @since 1.8.0
	 */
	public function test_free_tier_images_is_accessible(): void {
		$this->activate_free_tier( self::$editor_user_id );
		wp_set_current_user( self::$editor_user_id );

		$response = $this->rest_do( 'POST', '/plume/v1/images/generate', [ 'prompt' => 'test' ] );
		$this->assertNotSame(
			403,
			$response->get_status(),
			'Free tier must not receive 403 from the images endpoint — the permission_callback no longer tier-gates.'
		);
	}

	/**
	 * Subscriber role: chat endpoint returns 403 regardless of tier.
	 *
	 * Verifies that the WordPress capability check (edit_posts) operates
	 * independently of tier.
	 *
	 * @since 1.8.0
	 */
	public function test_subscriber_role_is_blocked_from_chat(): void {
		$this->activate_free_tier( self::$subscriber_user_id );
		wp_set_current_user( self::$subscriber_user_id );

		$response = $this->rest_do( 'POST', '/plume/v1/conversations', [ 'title' => 'Subscriber Test' ] );
		$this->assertSame(
			403,
			$response->get_status(),
			'Subscribers (no edit_posts) must receive 403 regardless of tier.'
		);
	}

	// ── Conversation ownership

	/**
	 * A user cannot send messages to another user's conversation.
	 *
	 * @since 1.8.0
	 */
	public function test_cross_user_conversation_access_blocked(): void {
		// Owner creates a conversation.
		$this->activate_free_tier( self::$editor_user_id );
		wp_set_current_user( self::$editor_user_id );
		$create  = $this->rest_do( 'POST', '/plume/v1/conversations', [ 'title' => 'Owner Convo' ] );
		$conv_id = $create->get_data()['id'];

		// A different user tries to post into it.
		$other_user = self::factory()->user->create( [ 'role' => 'editor' ] );
		$this->activate_free_tier( $other_user );
		wp_set_current_user( $other_user );

		$response = $this->rest_do(
			'POST',
			"/plume/v1/conversations/{$conv_id}/messages",
			[ 'content' => 'Intrusion attempt.' ]
		);
		$this->assertSame( 403, $response->get_status(), 'Cross-user conversation access must be blocked.' );
	}
}
