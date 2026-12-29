<?php
/**
 * Integration tests for the line in chat about an old phone number, email address or postcode.
 *
 * Real WordPress and real REST routes. The tool calls are made with ToolExecutor, the way the
 * chat loop makes them, so a model is not needed.
 *
 * @package Plume\Tests\Integration\Chat
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Chat;

use Plume\DB\Schema;
use Plume\Modules\Chat\ChatPostActions;
use Plume\DB\ConversationStore;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolPermissions;
use Plume\Tools\ToolRegistry;

/**
 * Tests when an applied change is followed by the line about Plume Pro.
 *
 * @since NEXT_VERSION
 */
class ContactHintTest extends IntegrationTestCase {

	private const BEFORE = '<!-- wp:paragraph --><p>Call us on 01632 960123.</p><!-- /wp:paragraph -->';

	private const AFTER = '<!-- wp:paragraph --><p>Call us on 01632 960999.</p><!-- /wp:paragraph -->';

	private int $administrator;

	/**
	 * Real tables, made outside a test's transaction.
	 *
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		Schema::create_tables();
	}

	/**
	 * Start every test as an administrator, with the default permissions.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		delete_option( ToolPermissions::OPTION );
		$this->administrator = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->administrator );
	}

	/**
	 * The line is under the approved change, is there after a reload, and stays closed once closed.
	 *
	 * @return void
	 */
	public function test_a_swapped_number_is_followed_by_the_line_until_it_is_closed(): void {
		[ $post_action, $conversation ] = $this->change( $this->page() );

		$this->assertStringContainsString( 'page=plume-settings', $post_action['pro_hint'] );
		$this->assertStringEndsWith( '#plume-plan', $post_action['pro_hint'] );
		$this->assertArrayHasKey( 'pro_hint', $this->reloaded( $conversation ) );

		$this->assertSame( 200, $this->close()->get_status() );

		$this->assertArrayNotHasKey( 'pro_hint', $this->reloaded( $conversation ) );
	}

	/**
	 * A change that keeps the number says nothing.
	 *
	 * @return void
	 */
	public function test_a_change_that_keeps_the_number_says_nothing(): void {
		[ $post_action ] = $this->change( $this->page(), '<!-- wp:paragraph --><p>Ring us on 01632 960123.</p><!-- /wp:paragraph -->' );

		$this->assertArrayNotHasKey( 'pro_hint', $post_action );
	}

	/**
	 * Plume Pro can only list a page builder's page, so the line makes no offer while one is published.
	 *
	 * @return void
	 */
	public function test_a_site_with_a_page_builder_page_is_offered_nothing(): void {
		update_post_meta( $this->page(), '_elementor_edit_mode', 'builder' );

		[ $post_action ] = $this->change( $this->page() );

		$this->assertArrayNotHasKey( 'pro_hint', $post_action );
	}

	/**
	 * A change the site lets the assistant apply itself is followed by the line too.
	 *
	 * @return void
	 */
	public function test_a_change_applied_without_asking_is_remembered(): void {
		ToolPermissions::set( ToolPermissions::UPDATE_POST, ToolPermissions::MODE_ALLOW );
		$page = $this->page();
		wp_update_post(
			[
				'ID'          => $page,
				'post_status' => 'draft',
			]
		);

		$result = ( new ToolExecutor( new ToolRegistry() ) )->execute(
			'plan_update',
			[
				'post_id'      => $page,
				'changes'      => 'New number',
				'content'      => self::AFTER,
				'base_version' => ToolExecutor::read_version( get_post( $page ) ),
			],
			$this->administrator
		);

		$this->assertSame( 'applied', $result['status'] );
		$this->assertTrue( ChatPostActions::from_tool_result( 'plan_update', $result )['contact'] );
	}

	/**
	 * Somebody who cannot manage the site is told nothing about Plume Pro.
	 *
	 * @return void
	 */
	public function test_an_editor_is_offered_nothing(): void {
		$page = $this->page();
		wp_set_current_user( self::$editor_user_id );

		[ $post_action ] = $this->change( $page, self::AFTER, self::$editor_user_id );

		$this->assertArrayNotHasKey( 'pro_hint', $post_action );
		$this->assertSame( 403, $this->close()->get_status() );
	}

	/**
	 * A published page with a phone number on it.
	 *
	 * @return int
	 */
	private function page(): int {
		return self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => self::BEFORE,
			]
		);
	}

	/**
	 * Propose a change as chat does, approve it and return what the approval says about the page.
	 *
	 * @param int      $post_id Page to change.
	 * @param string   $content New body.
	 * @param int|null $user_id Person, the administrator by default.
	 * @return array{0: array<string, mixed>, 1: int} The `post_action` and the conversation.
	 */
	private function change( int $post_id, string $content = self::AFTER, ?int $user_id = null ): array {
		$user_id ??= $this->administrator;
		$plan      = ( new ToolExecutor( new ToolRegistry() ) )->execute(
			'plan_update',
			[
				'post_id'      => $post_id,
				'changes'      => 'New number',
				'content'      => $content,
				'base_version' => ToolExecutor::read_version( get_post( $post_id ) ),
			],
			$user_id
		);
		$this->assertArrayHasKey( 'id', $plan, $plan['error'] ?? 'The plan was not staged.' );

		$store        = new ConversationStore();
		$conversation = $store->create( 'Changes' );
		ChatPostActions::remember_plan_message( $user_id, $plan['id'], $conversation, $store->add_message( $conversation, 'assistant', 'Here is the change.' ) );

		$response = rest_do_request( new \WP_REST_Request( 'POST', '/plume/v1/plans/' . $plan['id'] . '/execute' ) );
		$this->assertSame( 200, $response->get_status() );

		return [ $response->get_data()['post_action'], $conversation ];
	}

	/**
	 * The reply's one post action, as a reload reads it.
	 *
	 * @param int $conversation Conversation id.
	 * @return array<string, mixed>
	 */
	private function reloaded( int $conversation ): array {
		return rest_do_request( new \WP_REST_Request( 'GET', '/plume/v1/conversations/' . $conversation . '/messages' ) )->get_data()[0]['post_actions'][0];
	}

	/**
	 * Close the line.
	 *
	 * @return \WP_REST_Response
	 */
	private function close(): \WP_REST_Response {
		return rest_do_request( new \WP_REST_Request( 'POST', '/plume/v1/chat/contact-hint' ) );
	}
}
