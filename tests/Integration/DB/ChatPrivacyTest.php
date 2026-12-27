<?php
/**
 * Integration tests: chats are exported and erased with a person's data, and go with their account.
 *
 * @package Plume\Tests\Integration\DB
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\DB;

use Plume\DB\ConversationStore;
use Plume\DB\Schema;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Tests ChatPrivacy through WordPress's own exporter, eraser and account deletion.
 *
 * @since NEXT_VERSION
 */
class ChatPrivacyTest extends IntegrationTestCase {

	/**
	 * Install the chat tables, as activation does.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
	}

	/**
	 * Start a chat as a person.
	 *
	 * @param int    $user_id Person.
	 * @param string $title   Title.
	 * @return int Chat ID.
	 */
	private function chat( int $user_id, string $title ): int {
		wp_set_current_user( $user_id );
		$store = new ConversationStore();
		$id    = $store->create( $title );
		$store->add_message( $id, 'user', "First line\n<b>second</b>" );
		$store->add_message( $id, 'assistant', 'A reply.' );
		return $id;
	}

	/**
	 * Call the registered exporter or eraser the way WordPress's tools do.
	 *
	 * @param string $kind  'exporters' or 'erasers'.
	 * @param string $email Account email.
	 * @return array<string,mixed>
	 */
	private function privacy_tool( string $kind, string $email ): array {
		$tools = apply_filters( 'wp_privacy_personal_data_' . $kind, [] );
		return call_user_func( $tools['plume-chats']['callback'], $email, 1 );
	}

	/**
	 * The export holds the person's chats and nobody else's, with text shown as typed.
	 *
	 * @return void
	 */
	public function test_export_lists_the_persons_chats(): void {
		$person = self::factory()->user->create( [ 'role' => 'author', 'user_email' => 'person@example.org' ] );
		$mine   = $this->chat( $person, 'My chat' );
		$this->chat( self::$editor_user_id, 'Not theirs' );

		$result = $this->privacy_tool( 'exporters', 'person@example.org' );

		$this->assertTrue( $result['done'] );
		$this->assertSame( [ 'plume-chat-' . $mine ], array_column( $result['data'], 'item_id' ) );
		$values = array_column( $result['data'][0]['data'], 'value' );
		$this->assertSame( 'My chat', $values[0] );
		$this->assertStringContainsString( '&lt;b&gt;second&lt;/b&gt;', $values[2] );
		$this->assertStringContainsString( 'First line', $values[2] );
		$this->assertStringContainsString( 'You', $result['data'][0]['data'][2]['name'] );
		$this->assertStringContainsString( 'Plume', $result['data'][0]['data'][3]['name'] );
	}

	/**
	 * Erasing removes the person's chats and their messages, and leaves other chats.
	 *
	 * @return void
	 */
	public function test_erase_removes_the_persons_chats(): void {
		$person = self::factory()->user->create( [ 'user_email' => 'erase@example.org' ] );
		$mine   = $this->chat( $person, 'Gone' );
		$other  = $this->chat( self::$editor_user_id, 'Stays' );

		$result = $this->privacy_tool( 'erasers', 'erase@example.org' );
		$store  = new ConversationStore();

		$this->assertTrue( $result['items_removed'] );
		$this->assertTrue( $result['done'] );
		$this->assertNull( $store->get_conversation( $mine ) );
		$this->assertSame( [], $store->get_messages( $mine ) );
		$this->assertNotNull( $store->get_conversation( $other ) );
	}

	/**
	 * An address with no account has no chats.
	 *
	 * @return void
	 */
	public function test_an_unknown_address_removes_nothing(): void {
		$chat = $this->chat( self::$editor_user_id, 'Stays' );

		$this->assertFalse( $this->privacy_tool( 'erasers', 'nobody@example.org' )['items_removed'] );
		$this->assertSame( [], $this->privacy_tool( 'exporters', 'nobody@example.org' )['data'] );
		$this->assertNotNull( ( new ConversationStore() )->get_conversation( $chat ) );
	}

	/**
	 * Deleting a network user removes their chats from every site they belong to.
	 *
	 * @group ms-required
	 * @return void
	 */
	public function test_deleting_a_network_user_deletes_chats_across_all_sites(): void {
		if ( ! \is_multisite() ) {
			$this->markTestSkipped( 'Test requires multisite.' );
		}

		$person = self::factory()->user->create();
		$site   = self::factory()->blog->create();
		add_user_to_blog( $site, $person, 'author' );
		switch_to_blog( $site );
		Schema::create_tables();
		$chat_id = $this->chat( $person, 'Other site' );
		restore_current_blog();

		\Plume\DB\ChatPrivacy::delete_across_network( $person );

		switch_to_blog( $site );
		$left = ( new ConversationStore() )->get_messages( $chat_id );
		restore_current_blog();
		$this->assertSame( [], $left );
	}

	/**
	 * Deleting an account deletes its chats, however many pages of them there are.
	 *
	 * @return void
	 */
	public function test_deleting_an_account_deletes_its_chats(): void {
		$person = self::factory()->user->create();
		$chats  = [];
		for ( $i = 0; $i < 25; $i++ ) {
			$chats[] = $this->chat( $person, 'Chat ' . $i );
		}
		$other = $this->chat( self::$editor_user_id, 'Stays' );

		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $person );

		$store = new ConversationStore();
		$this->assertSame( [], $store->ids_for_user( $person, 100 ) );
		$this->assertSame( [], $store->get_messages( $chats[24] ) );
		$this->assertNotNull( $store->get_conversation( $other ) );
	}
}
