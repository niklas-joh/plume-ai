<?php
/**
 * Integration tests for the chat `provider` argument's allow-list.
 *
 * POST /plume/v1/conversations/{id}/messages declares a schema `enum` on
 * `provider` and no callbacks, so WordPress injects `rest_parse_request_arg` and an
 * unrecognised slug is refused with 400 rather than reaching ProviderFactory::make()
 * as an uncaught \InvalidArgumentException.
 *
 * The accepting cases assert only that validation did not reject the request. They
 * do not assert that a turn completed, which is ChatConversationTest's job.
 *
 * @package Plume\Tests\Integration\Chat
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Chat;

use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Integration tests for the chat provider allow-list.
 *
 * @since NEXT_VERSION
 */
class ChatProviderArgTest extends IntegrationTestCase {

	/**
	 * Create a conversation as the shared editor and return its ID.
	 *
	 * @since NEXT_VERSION
	 * @return int Conversation ID.
	 */
	private function make_conversation(): int {
		wp_set_current_user( self::$editor_user_id );

		$response = $this->rest_do( 'POST', '/plume/v1/conversations', [ 'title' => 'Provider arg' ] );
		$this->assertSame( 201, $response->get_status() );

		return (int) $response->get_data()['id'];
	}

	/**
	 * Intercept the provider call with the proxy's normalised response shape.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	private function mock_provider_call(): void {
		$this->mock_http_with_claude_fixture(
			[
				'content' => 'Fixture reply',
				'usage'   => [
					'input_tokens'  => 10,
					'output_tokens' => 5,
				],
			]
		);
	}

	/**
	 * Send a message with the given parameters and return the status code.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $params Body parameters, merged over `content`.
	 * @return int HTTP status code.
	 */
	private function send( array $params ): int {
		$conv_id = $this->make_conversation();

		return $this->rest_do(
			'POST',
			"/plume/v1/conversations/{$conv_id}/messages",
			array_merge( [ 'content' => 'Hello' ], $params )
		)->get_status();
	}

	/**
	 * T44: the AI Client slug is refused at the route, not in the factory.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_wp_ai_provider_is_rejected(): void {
		$this->assertSame( 400, $this->send( [ 'provider' => 'wp_ai' ] ) );
	}

	/**
	 * T45: 'auto' is a stored route value, not something chat may request.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_auto_provider_is_rejected(): void {
		$this->assertSame( 400, $this->send( [ 'provider' => 'auto' ] ) );
	}

	/**
	 * T46: an empty provider is still accepted.
	 *
	 * The chat screen sends '' on every message until a provider is picked, so an
	 * enum without it would 400 every message from a fresh page load.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_empty_provider_is_accepted(): void {
		$this->mock_provider_call();
		$this->assertNotSame( 400, $this->send( [ 'provider' => '' ] ) );
	}

	/**
	 * T47: a native slug is accepted.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_native_provider_is_accepted(): void {
		$this->mock_provider_call();
		$this->assertNotSame( 400, $this->send( [ 'provider' => 'claude' ] ) );
	}

	/**
	 * T48: omitting the parameter altogether is accepted.
	 *
	 * A regression guard, not a courtesy case: a `default` is set at route match and
	 * then validated through sanitize_params(), so an enum lacking '' would refuse a
	 * request that simply leaves the parameter out.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_omitted_provider_is_accepted(): void {
		$this->mock_provider_call();
		$this->assertNotSame( 400, $this->send( [] ) );
	}
}
