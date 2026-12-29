<?php
/**
 * How long a new post draft waits, and what it keeps from the version it replaces.
 *
 * @package Plume\Tests\Integration\Chat
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Chat;

use Plume\DB\Schema;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolPermissions;
use Plume\Tools\ToolRegistry;

/**
 * Each message gets a new draft from the AI through the real route.
 *
 * @since NEXT_VERSION
 */
class DraftKeptTest extends IntegrationTestCase {

	/**
	 * Create the chat tables once per class.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		Schema::create_tables();
	}

	/**
	 * Sign in and have every provider call propose a new post.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		delete_option( ToolPermissions::OPTION );
		wp_set_current_user( self::$editor_user_id );
		$this->set_user_tier( self::$editor_user_id, 'free' );
		$this->mock_http_with_claude_fixture(
			[
				'content'    => '',
				'tool_calls' => [
					[
						'id'        => 'toolu_1',
						'name'      => 'plan_post',
						'arguments' => [
							'analysis' => 'Ready.',
							'title'    => 'Spring opening hours',
							'content'  => 'We open at nine.',
						],
					],
				],
				'usage'      => [
					'input_tokens'  => 1,
					'output_tokens' => 1,
				],
			]
		);
	}

	/**
	 * Start a chat.
	 *
	 * @since NEXT_VERSION
	 * @return int Conversation id.
	 */
	private function conversation(): int {
		return (int) $this->rest_do( 'POST', '/plume/v1/conversations' )->get_data()['id'];
	}

	/**
	 * Send a message and return the draft it was answered with.
	 *
	 * @since NEXT_VERSION
	 * @param int   $chat   Conversation.
	 * @param array $params Extra request parameters.
	 * @return array<string, mixed>
	 */
	private function draft( int $chat, array $params = [] ): array {
		$response = $this->rest_do( 'POST', "/plume/v1/conversations/{$chat}/messages", $params + [ 'content' => 'Write it.' ] );
		$this->assertSame( 200, $response->get_status() );

		return $response->get_data()['pending_plan'];
	}

	/**
	 * The plan a reload of the chat brings back.
	 *
	 * @since NEXT_VERSION
	 * @param int $chat Conversation.
	 * @return array<string, mixed>|null
	 */
	private function restored( int $chat ): ?array {
		return $this->rest_do( 'GET', "/plume/v1/conversations/{$chat}/pending-plan" )->get_data()['pending_plan'];
	}

	/**
	 * Seconds a stored plan has left.
	 *
	 * @since NEXT_VERSION
	 * @param string $plan_id Plan.
	 * @return int
	 */
	private function time_left( string $plan_id ): int {
		return (int) get_option( '_transient_timeout_' . ToolExecutor::plan_transient_key( self::$editor_user_id, $plan_id ) ) - time();
	}

	/**
	 * A draft beside the chat looks as if it will stay.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_new_post_draft_waits_a_week(): void {
		$plan = $this->draft( $this->conversation() );

		$this->assertGreaterThan( 6 * DAY_IN_SECONDS, $this->time_left( $plan['id'] ) );
	}

	/**
	 * Only new posts are shown beside the chat, so a change to a saved one waits as before.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_change_to_a_saved_post_waits_an_hour(): void {
		$post = self::factory()->post->create( [ 'post_author' => self::$editor_user_id ] );
		$plan = ( new ToolExecutor( new ToolRegistry() ) )->execute(
			'plan_update',
			[
				'post_id'      => $post,
				'changes'      => 'Tighter opening',
				'content'      => 'Rewritten body.',
				'base_version' => ToolExecutor::read_version( get_post( $post ) ),
			],
			self::$editor_user_id
		);
		$this->assertArrayHasKey( 'id', $plan, (string) wp_json_encode( $plan ) );

		$this->assertLessThanOrEqual( HOUR_IN_SECONDS, $this->time_left( $plan['id'] ) );
	}

	/**
	 * Or an earlier version could still be saved days later.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_later_version_replaces_the_waiting_draft(): void {
		$chat  = $this->conversation();
		$first = $this->draft( $chat );

		$second = $this->draft( $chat );

		$this->assertSame( $second['id'], $this->restored( $chat )['id'] );
		$this->assertSame( 404, $this->rest_do( 'GET', "/plume/v1/plans/{$first['id']}/preview" )->get_status() );
		$this->assertSame( 404, $this->rest_do( 'POST', "/plume/v1/plans/{$first['id']}/execute" )->get_status() );
	}

	/**
	 * Or its words would be kept for days after the chat that showed them.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_deleting_the_chat_removes_its_waiting_draft(): void {
		$chat = $this->conversation();
		$plan = $this->draft( $chat );

		$this->assertSame( 200, $this->rest_do( 'DELETE', "/plume/v1/conversations/{$chat}" )->get_status() );

		$this->assertSame( 404, $this->rest_do( 'GET', "/plume/v1/plans/{$plan['id']}/preview" )->get_status() );
	}

	/**
	 * The day chosen on the Calendar is offered again, and nothing is scheduled by it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_asked_day_stays_with_the_draft(): void {
		$day  = gmdate( 'Y-m-d', time() + WEEK_IN_SECONDS ) . 'T09:00';
		$chat = $this->conversation();

		$first  = $this->draft( $chat, [ 'schedule_at' => $day ] );
		$second = $this->draft( $chat );

		$this->assertSame( $day, $first['suggested_date'] );
		$this->assertSame( $day, $second['suggested_date'] );
		$this->assertSame( $day, $this->restored( $chat )['suggested_date'] );
		$this->assertSame( 'draft', $second['post_status'] );
		$this->assertGreaterThan( 6 * DAY_IN_SECONDS, $this->time_left( $second['id'] ) );
	}

	/**
	 * A day that has passed, or is no date, is not kept.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_day_that_cannot_be_scheduled_is_not_kept(): void {
		$this->assertArrayNotHasKey( 'suggested_date', $this->draft( $this->conversation(), [ 'schedule_at' => '2001-01-01T09:00' ] ) );
		$this->assertArrayNotHasKey( 'suggested_date', $this->draft( $this->conversation(), [ 'schedule_at' => 'next week' ] ) );
	}

	/**
	 * With the view switched off, drafts wait and are kept as before.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_nothing_changes_with_the_view_switched_off(): void {
		add_filter( 'plume_draft_view_enabled', '__return_false' );
		$chat  = $this->conversation();
		$first = $this->draft( $chat );

		$this->draft( $chat );

		$this->assertLessThanOrEqual( HOUR_IN_SECONDS, $this->time_left( $first['id'] ) );
		$this->assertSame( 200, $this->rest_do( 'GET', "/plume/v1/plans/{$first['id']}/preview" )->get_status() );
	}
}
