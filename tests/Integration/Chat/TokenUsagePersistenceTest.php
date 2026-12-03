<?php
/**
 * Integration test for the token usage stored with each assistant reply.
 *
 * Runs a Chat turn end to end against a real database and reads the stored rows back,
 * so the full path (provider response, turn totals, version guard, INSERT) is covered.
 * No DDL here: the DDL test lives alone in Plume\Tests\Integration\DB\SchemaUpgradeTest.
 *
 * @package Plume\Tests\Integration\Chat
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Chat;

use Plume\DB\ConversationStore;
use Plume\DB\Schema;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Usage columns written by ChatRestController::finish_turn().
 *
 * @since NEXT_VERSION
 */
class TokenUsagePersistenceTest extends IntegrationTestCase {

	/**
	 * Make sure the tables have the usage columns and the recorded version says so.
	 *
	 * The tables are created lazily, so on a fresh run they may not exist yet, and the
	 * store only writes usage once plume_db_version records version 3.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		Schema::create_tables();
	}

	/**
	 * A reply stores the figures the provider reported; the user row stays NULL.
	 *
	 * @return void
	 */
	public function test_the_assistant_row_holds_the_turn_usage_and_the_user_row_is_null(): void {
		wp_set_current_user( self::$editor_user_id );

		$conv_id = $this->rest_do( 'POST', '/plume/v1/conversations', [ 'title' => 'Usage' ] )->get_data()['id'];

		// The proxy's normalised shape: usage.* plus a top-level credits_charged.
		$this->mock_http_with_claude_fixture(
			[
				'content'         => 'Reply with usage',
				'credits_charged' => 3,
				'usage'           => [
					'input_tokens'                => 10,
					'output_tokens'               => 5,
					'cache_read_input_tokens'     => 200,
					'cache_creation_input_tokens' => 40,
				],
			]
		);

		$response = $this->rest_do( 'POST', "/plume/v1/conversations/{$conv_id}/messages", [ 'content' => 'Hello' ] );
		$this->assertSame( 200, $response->get_status() );

		$rows = ( new ConversationStore() )->get_messages( (int) $conv_id );
		$this->assertCount( 2, $rows );
		[ $user, $reply ] = $rows;

		$this->assertSame( 'user', $user['role'] );
		foreach ( Schema::USAGE_COLUMNS as $column ) {
			$this->assertNull( $user[ $column ], "The user row has NULL in {$column}." );
		}

		$this->assertSame( 'assistant', $reply['role'] );
		$this->assertSame( '10', (string) $reply['prompt_tokens'] );
		$this->assertSame( '5', (string) $reply['completion_tokens'] );
		$this->assertSame( '200', (string) $reply['cache_read_tokens'] );
		$this->assertSame( '40', (string) $reply['cache_write_tokens'] );
		$this->assertSame( '3', (string) $reply['credits_charged'] );
		$this->assertSame( '15', (string) $reply['tokens'], 'tokens is still prompt + completion.' );
	}

	/**
	 * A user without edit_posts is rejected and nothing is written.
	 *
	 * @return void
	 */
	public function test_a_subscriber_is_rejected_and_nothing_is_stored(): void {
		wp_set_current_user( self::$editor_user_id );
		$conv_id = $this->rest_do( 'POST', '/plume/v1/conversations', [ 'title' => 'Usage' ] )->get_data()['id'];

		wp_set_current_user( self::$subscriber_user_id );
		$response = $this->rest_do( 'POST', "/plume/v1/conversations/{$conv_id}/messages", [ 'content' => 'Hello' ] );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( [], ( new ConversationStore() )->get_messages( (int) $conv_id ) );
	}
}
