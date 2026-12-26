<?php
/**
 * Integration tests for a chat message that is sent more than once.
 *
 * @package Plume\Tests\Integration\Chat
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Chat;

use Plume\Tests\Integration\IntegrationTestCase;

/**
 * A browser that lost its connection may send the same message again, with the same id.
 *
 * @since NEXT_VERSION
 */
class RepeatedSendTest extends IntegrationTestCase {

	private const REQUEST_ID = 'mb3k9x1a-4f7q2c9d';

	/**
	 * Create a conversation as the shared editor and return its messages route.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	private function messages_route(): string {
		wp_set_current_user( self::$editor_user_id );

		$response = $this->rest_do( 'POST', '/plume/v1/conversations', [ 'title' => 'Sent twice' ] );
		$this->assertSame( 201, $response->get_status() );

		return '/plume/v1/conversations/' . (int) $response->get_data()['id'] . '/messages';
	}

	/**
	 * The second send of one message runs nothing and stores nothing.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_same_message_is_answered_once(): void {
		$this->mock_http_with_claude_fixture(
			[
				'content' => 'Fixture reply',
				'usage'   => [
					'input_tokens'  => 10,
					'output_tokens' => 5,
				],
			]
		);
		$route = $this->messages_route();
		$body  = [
			'content'    => 'Hello',
			'request_id' => self::REQUEST_ID,
		];

		$first  = $this->rest_do( 'POST', $route, $body );
		$second = $this->rest_do( 'POST', $route, $body );

		$this->assertSame( 200, $first->get_status() );
		$this->assertSame( 409, $second->get_status() );
		$this->assertSame( 'message_already_received', $second->get_data()['code'] );

		$rows = $this->rest_do( 'GET', $route )->get_data();
		$this->assertSame( [ 'user', 'assistant' ], array_column( $rows, 'role' ) );
		$this->assertSame( self::REQUEST_ID, $rows[0]['request_id'], 'The browser finds its message by this.' );
		$this->assertArrayNotHasKey( 'meta', $rows[0] );
	}

	/**
	 * Screens that send no id, such as the editor sidebar, are not affected.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_send_without_an_id_is_accepted(): void {
		$this->mock_http_with_claude_fixture(
			[
				'content' => 'Fixture reply',
				'usage'   => [
					'input_tokens'  => 10,
					'output_tokens' => 5,
				],
			]
		);

		$this->assertSame( 200, $this->rest_do( 'POST', $this->messages_route(), [ 'content' => 'Hello' ] )->get_status() );
	}
}
