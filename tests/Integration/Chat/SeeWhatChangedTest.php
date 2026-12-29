<?php
/**
 * Integration tests for finding an approved change again through WordPress revisions.
 *
 * @package Plume\Tests\Integration\Chat
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Chat;

use Plume\DB\ConversationStore;
use Plume\DB\Schema;
use Plume\Modules\Chat\ChatPostActions;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\PostWriter;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolPermissions;
use Plume\Tools\ToolRegistry;

/**
 * Stages update plans with the tools, approves them through the real routes and reads the
 * conversation back, with real revisions.
 *
 * @since NEXT_VERSION
 */
class SeeWhatChangedTest extends IntegrationTestCase {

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
	 * Start every test from the default permissions.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		delete_option( ToolPermissions::OPTION );
		wp_set_current_user( self::$editor_user_id );
	}

	/**
	 * Stage an update of a post, as the chat does in one tool call.
	 *
	 * @since NEXT_VERSION
	 * @param int   $post_id Post to change.
	 * @param array $args    Extra tool arguments.
	 * @return array Tool result.
	 */
	private function plan_update( int $post_id, array $args = [] ): array {
		return ( new ToolExecutor( new ToolRegistry() ) )->execute(
			'plan_update',
			$args + [
				'post_id'      => $post_id,
				'changes'      => 'Tighter intro',
				'base_version' => ToolExecutor::read_version( get_post( $post_id ) ),
				'content'      => 'Rewritten body.',
			],
			self::$editor_user_id
		);
	}

	/**
	 * A post to change.
	 *
	 * @since NEXT_VERSION
	 * @return int
	 */
	private function original_post(): int {
		return self::factory()->post->create( [ 'post_content' => 'Original.' ] );
	}

	/**
	 * Stage a plan, approve it and return what the approval answered about the post.
	 *
	 * @since NEXT_VERSION
	 * @param int   $post_id Post to change.
	 * @param array $body    Extra request parameters.
	 * @return array The `post_action` of the response.
	 */
	private function approve_update( int $post_id, array $body = [] ): array {
		$plan    = $this->plan_update( $post_id );
		$request = new \WP_REST_Request( 'POST', '/plume/v1/plans/' . $plan['id'] . '/execute' );
		$request->set_body_params( $body );
		return rest_do_request( $request )->get_data()['post_action'];
	}

	/**
	 * The revision id in a link to a change.
	 *
	 * @since NEXT_VERSION
	 * @param string $url Link.
	 * @return int
	 */
	private function revision_in( string $url ): int {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		return (int) ( $query['revision'] ?? 0 );
	}

	/**
	 * A conversation whose one reply carried the given plan.
	 *
	 * @since NEXT_VERSION
	 * @param string $plan_id Plan the reply proposed.
	 * @return int Conversation id.
	 */
	private function conversation_with_plan( string $plan_id ): int {
		$store   = new ConversationStore();
		$conv_id = $store->create( 'Changes' );
		$message = $store->add_message( $conv_id, 'assistant', 'Here is the change.' );
		ChatPostActions::remember_plan_message( self::$editor_user_id, $plan_id, $conv_id, $message );
		return $conv_id;
	}

	/**
	 * The post actions of a conversation's one reply, as a reload reads them.
	 *
	 * @since NEXT_VERSION
	 * @param int $conv_id Conversation id.
	 * @return array
	 */
	private function reloaded_actions( int $conv_id ): array {
		$response = rest_do_request( new \WP_REST_Request( 'GET', '/plume/v1/conversations/' . $conv_id . '/messages' ) );
		return $response->get_data()[0]['post_actions'];
	}

	/**
	 * The reply still leads to the approved change after a reload and after later edits.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_reply_keeps_leading_to_the_change_that_was_approved(): void {
		$post_id = $this->original_post();
		$plan    = $this->plan_update( $post_id );
		$conv_id = $this->conversation_with_plan( $plan['id'] );

		$answer = rest_do_request( new \WP_REST_Request( 'POST', '/plume/v1/plans/' . $plan['id'] . '/execute' ) )->get_data();
		$url    = $answer['post_action']['changes_url'];
		$shown  = $this->revision_in( $url );

		$this->assertStringContainsString( 'Rewritten body.', get_post( $shown )->post_content );
		$this->assertSame( $post_id, (int) get_post( $shown )->post_parent );

		wp_update_post( [ 'ID' => $post_id, 'post_content' => 'Edited by hand afterwards.' ] );

		$this->assertSame( $url, $this->reloaded_actions( $conv_id )[0]['changes_url'] );
	}

	/**
	 * A change the site lets the assistant make without asking is found the same way.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_change_made_without_asking_has_the_link_too(): void {
		ToolPermissions::set( ToolPermissions::UPDATE_POST, ToolPermissions::MODE_ALLOW );
		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_ALLOW );

		$result  = $this->plan_update( $this->original_post() );
		$actions = ChatPostActions::hydrate( [ ChatPostActions::from_tool_result( 'plan_update', $result ) ], self::$editor_user_id );

		$this->assertStringContainsString( 'Rewritten body.', get_post( $this->revision_in( $actions[0]['changes_url'] ) )->post_content );
	}

	/**
	 * The block editor shows the change from WordPress 7.1; the compare screen does otherwise.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_link_opens_the_screen_that_can_show_the_change(): void {
		$url = $this->approve_update( $this->original_post() )['changes_url'];

		$this->assertStringContainsString( is_wp_version_compatible( '7.1' ) ? '/wp-admin/post.php?' : '/wp-admin/revision.php?', $url );

		add_filter( 'use_block_editor_for_post', '__return_false' );

		$this->assertStringContainsString( '/wp-admin/revision.php?', $this->approve_update( $this->original_post() )['changes_url'] );
	}

	/**
	 * With no revisions on the site there is no link and no error.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_no_link_when_the_site_keeps_no_revisions(): void {
		add_filter( 'wp_revisions_to_keep', '__return_zero' );

		$this->assertArrayNotHasKey( 'changes_url', $this->approve_update( $this->original_post() ) );
	}

	/**
	 * With one revision kept, the version before the change is gone, so nothing can be compared.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_no_link_when_only_one_revision_is_kept(): void {
		add_filter( 'wp_revisions_to_keep', static fn(): int => 1 );

		$this->assertArrayNotHasKey( 'changes_url', $this->approve_update( $this->original_post() ) );
	}

	/**
	 * A link that was offered goes once either version is deleted or revisions are switched off.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_link_goes_when_the_change_can_no_longer_be_shown(): void {
		$conversations = [];
		foreach ( [ 'before', 'after', 'off' ] as $case ) {
			$post_id                = $this->original_post();
			$plan                   = $this->plan_update( $post_id );
			$conversations[ $case ] = $this->conversation_with_plan( $plan['id'] );
			rest_do_request( new \WP_REST_Request( 'POST', '/plume/v1/plans/' . $plan['id'] . '/execute' ) );
			$revisions = array_values( wp_get_post_revisions( $post_id ) );
			if ( 'off' !== $case ) {
				wp_delete_post_revision( $revisions[ 'after' === $case ? 0 : 1 ]->ID );
			}
		}

		$this->assertArrayNotHasKey( 'changes_url', $this->reloaded_actions( $conversations['before'] )[0] );
		$this->assertArrayNotHasKey( 'changes_url', $this->reloaded_actions( $conversations['after'] )[0] );
		$this->assertArrayHasKey( 'changes_url', $this->reloaded_actions( $conversations['off'] )[0] );

		add_filter( 'wp_revisions_to_keep', '__return_zero' );

		$this->assertArrayNotHasKey( 'changes_url', $this->reloaded_actions( $conversations['off'] )[0] );
	}

	/**
	 * A change of status alone makes no revision, so there is nothing to show.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_no_link_for_a_change_of_status_alone(): void {
		// The plan always carries a body, so the post already holds it, as a save would store it.
		$body    = ( new PostWriter( new ToolRegistry() ) )->saved_content( 'Original.' );
		$post_id = self::factory()->post->create( [ 'post_content' => $body ] );
		$plan    = $this->plan_update( $post_id, [ 'content' => 'Original.', 'status' => 'pending' ] );
		$answer  = rest_do_request( new \WP_REST_Request( 'POST', '/plume/v1/plans/' . $plan['id'] . '/execute' ) )->get_data();

		$this->assertSame( 'pending', get_post_status( $post_id ) );
		$this->assertArrayNotHasKey( 'changes_url', $answer['post_action'] );
	}

	/**
	 * WordPress would compare the change with an autosave that sits between the two versions.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_no_link_when_an_autosave_sits_between_the_two_versions(): void {
		$post_id = $this->original_post();
		wp_save_post_revision( $post_id );
		// Typed in the editor and autosaved, but never saved.
		$autosave                 = (array) get_post( $post_id );
		$autosave['post_content'] = 'Half typed.';
		_wp_put_post_revision( $autosave, true );

		$this->assertArrayNotHasKey( 'changes_url', $this->approve_update( $post_id ) );
	}
}
