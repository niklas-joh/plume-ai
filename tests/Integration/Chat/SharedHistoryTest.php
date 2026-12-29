<?php
/**
 * Integration tests: one chat history for Plume's own screen and the chat in the editor.
 *
 * @package Plume\Tests\Integration\Chat
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Chat;

use Plume\Core\Connection;
use Plume\DB\ConversationStore;
use Plume\DB\Schema;
use Plume\Modules\Chat\ChatPostActions;
use Plume\Modules\Editor\EditorModule;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolRegistry;

/**
 * Which post a chat belongs to, the order of the history and what the editor asks for.
 *
 * @since NEXT_VERSION
 */
class SharedHistoryTest extends IntegrationTestCase {

	/**
	 * Create the chat tables and sign in the person who owns the chats.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		wp_set_current_user( self::$editor_user_id );
	}

	/**
	 * A chat keeps the first post it was about.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_chat_belongs_to_the_first_post_it_was_about(): void {
		$store = new ConversationStore();
		$chat  = $store->create( 'Unlinked' );
		$first = self::factory()->post->create();

		$store->note_activity( $chat, self::$editor_user_id );
		$this->assertNull( $store->get_conversation( $chat )['post_id'] );

		$store->note_activity( $chat, self::$editor_user_id, $first );
		$store->note_activity( $chat, self::$editor_user_id, self::factory()->post->create() );

		$this->assertSame( $first, (int) $store->get_conversation( $chat )['post_id'] );
	}

	/**
	 * Someone else's chat is neither linked nor moved.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_another_persons_chat_is_left_alone(): void {
		$store = new ConversationStore();
		$chat  = $store->create( 'Mine' );
		$this->last_used( $chat, '2026-01-01 00:00:00' );

		$store->note_activity( $chat, self::$editor_user_id + 1000, self::factory()->post->create() );

		$row = $store->get_conversation( $chat );
		$this->assertNull( $row['post_id'] );
		$this->assertSame( '2026-01-01 00:00:00', $row['updated_at'] );
	}

	/**
	 * The chat used last comes first, and each row says which post it is about.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_history_is_in_order_of_last_use(): void {
		$store = new ConversationStore();
		$post  = self::factory()->post->create();
		$older = $store->create( 'Older' );
		$newer = $store->create( 'Newer' );
		$this->last_used( $older, '2026-01-01 00:00:00' );
		$this->last_used( $newer, '2026-01-02 00:00:00' );

		$store->note_activity( $older, self::$editor_user_id, $post );

		$rows = rest_do_request( new \WP_REST_Request( 'GET', '/plume/v1/conversations' ) )->get_data();
		$this->assertSame( [ $older, $newer ], array_column( $rows, 'id' ) );
		$this->assertSame( [ $post, 0 ], array_column( $rows, 'post_id' ) );
	}

	/**
	 * A chat begun on Plume's own screen is found under the post a message was about.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_message_about_a_post_links_the_chat_to_it(): void {
		$post = self::factory()->post->create();
		$chat = ( new ConversationStore() )->create( 'About a post' );
		$this->mock_http_with_claude_fixture(
			[
				'content' => 'A reply.',
				'usage'   => [
					'input_tokens'  => 10,
					'output_tokens' => 5,
				],
			]
		);

		$request = new \WP_REST_Request( 'POST', "/plume/v1/conversations/{$chat}/messages" );
		$request->set_param( 'content', 'Is the opening clear?' );
		$request->set_param( 'context_post_id', $post );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );

		$rows = rest_do_request( new \WP_REST_Request( 'GET', '/plume/v1/conversations' ) )->get_data();
		$this->assertSame( [ $post ], array_column( $rows, 'post_id' ) );
	}

	/**
	 * Reading a post in passing does not file the chat under it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_reading_a_post_does_not_link_the_chat_to_it(): void {
		$post  = self::factory()->post->create();
		$chat  = ( new ConversationStore() )->create( 'A question' );
		$calls = 0;
		add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( &$calls, $post ): array {
				$reply = [];
				if ( str_ends_with( $url, '/v1/chat' ) ) {
					$reply = 1 === ++$calls
						? [
							'tool_calls' => [
								[
									'id'        => 'call_1',
									'name'      => 'get_post_content',
									'arguments' => [ 'post_id' => $post ],
								],
							],
						]
						: [ 'content' => 'It is about linen.' ];
				}

				return [
					'headers'  => [ 'content-type' => 'application/json' ],
					'body'     => (string) wp_json_encode( $reply ),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'cookies'  => [],
				];
			},
			10,
			3
		);

		$request = new \WP_REST_Request( 'POST', "/plume/v1/conversations/{$chat}/messages" );
		$request->set_param( 'content', 'What does my linen post say?' );
		$reply = rest_do_request( $request );

		$this->assertSame( 200, $reply->get_status() );
		$this->assertSame( [ ChatPostActions::POST_READ ], array_column( $reply->get_data()['post_actions'], 'action' ) );
		$this->assertNull( ( new ConversationStore() )->get_conversation( $chat )['post_id'] );
	}

	/**
	 * Approving a change links the chat that proposed it to the post.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_approved_change_links_the_chat_to_its_post(): void {
		$post  = self::factory()->post->create( [ 'post_content' => 'Original.' ] );
		$plan  = ( new ToolExecutor( new ToolRegistry() ) )->execute(
			'plan_update',
			[
				'post_id'      => $post,
				'changes'      => 'Tighter intro',
				'content'      => 'Rewritten body.',
				'base_version' => ToolExecutor::read_version( get_post( $post ) ),
			],
			self::$editor_user_id
		);
		$store = new ConversationStore();
		$chat  = $store->create( 'Changes' );
		ChatPostActions::remember_plan_message( self::$editor_user_id, $plan['id'], $chat, $store->add_message( $chat, 'assistant', 'Here is the change.' ) );

		rest_do_request( new \WP_REST_Request( 'POST', '/plume/v1/plans/' . $plan['id'] . '/execute' ) );

		$this->assertSame( $post, (int) $store->get_conversation( $chat )['post_id'] );
	}

	/**
	 * The editor's chat gets what Plume's own screen is given, and no nonce.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_chat_screen_data_carries_no_nonce(): void {
		$response = rest_do_request( new \WP_REST_Request( 'GET', '/plume/v1/chat-screen' ) );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertArrayHasKey( 'connection', $data );
		$this->assertArrayNotHasKey( 'nonce', $data );
		$this->assertArrayNotHasKey( 'samples', $data );
		$this->assertStringNotContainsString( '_wpnonce', (string) wp_json_encode( $data ) );
	}

	/**
	 * Someone who may not use the chat is told nothing about it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_chat_screen_data_needs_the_chats_capability(): void {
		wp_set_current_user( self::$subscriber_user_id );

		$this->assertSame( 403, rest_do_request( new \WP_REST_Request( 'GET', '/plume/v1/chat-screen' ) )->get_status() );
	}

	/**
	 * Opening a post asks no AI service and works out no provider, set up or not.
	 *
	 * The credit figure's own cached settings are the one request the editor made before.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_opening_the_editor_works_out_no_provider(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		set_current_screen( 'post' );
		get_current_screen()->is_block_editor( true );
		delete_option( Connection::OPTION );
		$asked = [];
		add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( &$asked ) {
				$asked[] = (string) wp_parse_url( $url, PHP_URL_PATH );
				return new \WP_Error( 'offline', 'No request leaves this test.' );
			},
			10,
			3
		);

		EditorModule::enqueue_assets();

		$this->assertSame( [], array_values( array_diff( $asked, [ '/v1/config' ] ) ) );
		$this->assertStringContainsString( 'chatColumn', (string) wp_scripts()->get_data( 'plume-editor', 'data' ) );
		set_current_screen( 'front' );
	}

	/**
	 * Set when a chat was last used.
	 *
	 * @since NEXT_VERSION
	 * @param int    $chat Chat ID.
	 * @param string $time MySQL datetime.
	 * @return void
	 */
	private function last_used( int $chat, string $time ): void {
		global $wpdb;
		$wpdb->update( Schema::table( 'conversations' ), [ 'updated_at' => $time ], [ 'id' => $chat ], [ '%s' ], [ '%d' ] );
	}
}
