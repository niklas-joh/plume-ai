<?php
/**
 * Integration test: chat text reads back exactly as it was typed.
 *
 * The chat screens show stored messages as text, so any HTML encoding on the way into
 * the database is shown to the person as code after a reload. This needs the real
 * WordPress sanitisers, which the unit suite stubs.
 *
 * @package Plume\Tests\Integration\Chat
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Chat;

use Plume\DB\ConversationStore;
use Plume\DB\Schema;
use Plume\Modules\Chat\ChatRestController;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Round trip of chat messages and conversation titles.
 *
 * @since NEXT_VERSION
 */
class MessageRoundTripTest extends IntegrationTestCase {

	/**
	 * Create the tables and sign in the person who owns the conversations.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		wp_set_current_user( self::$editor_user_id );
	}

	/**
	 * Text a person might type that looks like HTML to a filter but is not.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function typed_text(): array {
		return [
			'ampersand'                => [ 'Tom & Jerry' ],
			'ampersand in an address'  => [ 'See https://example.com/?a=1&b=2' ],
			'greater than'             => [ '2 > 1' ],
			'less than'                => [ 'a < b & c' ],
			'comparisons without gaps' => [ 'if x<5 && y>2' ],
			'arrows and hearts'        => [ 'x <- y, a <= b, i <3 it & more' ],
			'typed entity'             => [ 'write &amp; in the HTML' ],
			'quotes and backslashes'   => [ 'say "hi" & \'bye\' in C:\\temp' ],
		];
	}

	/**
	 * A typed message is stored as typed.
	 *
	 * @dataProvider typed_text
	 *
	 * @param string $text Typed text.
	 * @return void
	 */
	public function test_typed_message_reads_back_unchanged( string $text ): void {
		$store   = new ConversationStore();
		$conv_id = $store->create( 'Round trip' );

		$store->add_message( $conv_id, 'user', $this->from_chat_box( $text ) );

		$this->assertSame( $text, $store->get_messages( $conv_id )[0]['content'] );
	}

	/**
	 * A reply with a code block is stored as the model wrote it.
	 *
	 * @return void
	 */
	public function test_reply_code_block_reads_back_unchanged(): void {
		$reply   = "Use this:\n\n```html\n<input type=\"text\"> a && b > 1\n```";
		$store   = new ConversationStore();
		$conv_id = $store->create( 'Round trip' );

		$store->add_message( $conv_id, 'assistant', $reply );

		$this->assertSame( $reply, $store->get_messages( $conv_id )[0]['content'] );
	}

	/**
	 * A renamed conversation keeps its signs.
	 *
	 * @dataProvider typed_text
	 *
	 * @param string $text Typed text.
	 * @return void
	 */
	public function test_title_reads_back_unchanged( string $text ): void {
		$store   = new ConversationStore();
		$conv_id = $store->create( 'Round trip' );

		$request = new \WP_REST_Request( 'PATCH', '/plume/v1/conversations/' . $conv_id );
		$request->set_param( 'title', $text );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $text, $store->get_conversation( $conv_id )['title'] );
	}

	/**
	 * A conversation created with a title keeps its signs.
	 *
	 * @dataProvider typed_text
	 *
	 * @param string $text Typed text.
	 * @return void
	 */
	public function test_new_title_reads_back_unchanged( string $text ): void {
		$store = new ConversationStore();

		$this->assertSame( $text, $store->get_conversation( $store->create( $text ) )['title'] );
	}

	/**
	 * Real tags are still removed from a typed message, however they are wrapped.
	 *
	 * @return void
	 */
	public function test_tags_are_still_removed(): void {
		foreach ( [
			'hi <script>alert(1)</script> & bye',
			'<<b></b>script>alert(1)',
			"\u{E000}script>alert(1)",
			// A stand-in inside the broken halves of another one.
			"\xEE\u{E000}\x80\x80script>alert(1)",
			'x < y <img src=x onerror=alert(1)>',
		] as $attack ) {
			$out = $this->from_chat_box( $attack );
			$this->assertStringNotContainsString( '<script', $out );
			$this->assertStringNotContainsString( '<img', $out );
			$this->assertStringNotContainsString( '<b>', $out );
		}
	}

	/**
	 * Sanitise text as the messages route does for the chat screens.
	 *
	 * @param string $text Typed text.
	 * @return string
	 */
	private function from_chat_box( string $text ): string {
		$request = new \WP_REST_Request( 'POST', '/plume/v1/conversations/1/messages' );
		$request->set_param( 'surface', 'admin_chat' );

		return ChatRestController::sanitise_message_content( $text, $request );
	}
}
