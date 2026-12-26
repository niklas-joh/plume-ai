<?php
/**
 * Integration tests for the site's permission list: never, always ask and approve all.
 *
 * Real WordPress, real capabilities, real REST routes. The tool calls are made with
 * ToolExecutor, the way the chat loop makes them, so a model is not needed.
 *
 * @package Plume\Tests\Integration\Chat
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Chat;

use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\ToolGate;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolPermissions;
use Plume\Tools\ToolRegistry;

/**
 * Tests ToolPermissions through the executor, the plan route and the settings route.
 *
 * @since NEXT_VERSION
 */
class ApproveAllTest extends IntegrationTestCase {

	/**
	 * Administrator shared by the tests in this class.
	 *
	 * @since NEXT_VERSION
	 * @var int
	 */
	protected static int $administrator_user_id;

	/**
	 * Create the shared administrator once per class.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		self::$administrator_user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
	}

	/**
	 * Start every test from the defaults.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		delete_option( ToolPermissions::OPTION );
	}

	/**
	 * Remove what the tests saved.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function tear_down(): void {
		delete_option( ToolPermissions::OPTION );
		parent::tear_down();
	}

	/**
	 * Call plan_post as the editor, with the arguments the model would send.
	 *
	 * @since NEXT_VERSION
	 * @param string $title  Post title.
	 * @param string $status Requested status.
	 * @return array Tool result.
	 */
	private function plan_post( string $title, string $status = 'draft' ): array {
		return ( new ToolExecutor( new ToolRegistry() ) )->execute(
			'plan_post',
			[
				'analysis' => 'Plan ready.',
				'title'    => $title,
				'content'  => 'Body text.',
				'status'   => $status,
			],
			self::$editor_user_id
		);
	}

	/**
	 * Find a post by title in any status.
	 *
	 * @since NEXT_VERSION
	 * @param string $title Post title.
	 * @return \WP_Post|null
	 */
	private function find_post( string $title ): ?\WP_Post {
		$found = get_posts( [ 'title' => $title, 'post_status' => 'any', 'numberposts' => 1 ] );
		return $found[0] ?? null;
	}

	/**
	 * Nothing changes until an administrator changes the list: the plan waits on the card.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_default_is_to_ask(): void {
		$result = $this->plan_post( 'Waits for approval' );

		$this->assertSame( 'pending_approval', $result['status'] );
		$this->assertNull( $this->find_post( 'Waits for approval' ) );
	}

	/**
	 * Approve all applies a draft at once.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_approve_all_applies_a_draft_at_once(): void {
		ToolPermissions::set( ToolPermissions::CREATE_POST, ToolPermissions::MODE_ALLOW );

		$result = $this->plan_post( 'Applied at once' );
		$post   = $this->find_post( 'Applied at once' );

		$this->assertSame( 'applied', $result['status'] );
		$this->assertNotNull( $post );
		$this->assertSame( 'draft', $post->post_status );
	}

	/**
	 * Allowing creation does not allow publishing.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_approve_all_for_creating_does_not_publish(): void {
		ToolPermissions::set( ToolPermissions::CREATE_POST, ToolPermissions::MODE_ALLOW );

		$result = $this->plan_post( 'Wants to publish', 'publish' );

		$this->assertSame( 'pending_approval', $result['status'] );
		$this->assertNull( $this->find_post( 'Wants to publish' ) );
	}

	/**
	 * A user who cannot publish never publishes, whatever the list says.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_contributor_never_publishes_even_with_approve_all(): void {
		ToolPermissions::set( ToolPermissions::CREATE_POST, ToolPermissions::MODE_ALLOW );
		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_ALLOW );
		$contributor = self::factory()->user->create( [ 'role' => 'contributor' ] );

		( new ToolExecutor( new ToolRegistry() ) )->execute(
			'plan_post',
			[
				'title'   => 'Contributor post',
				'content' => 'Body.',
				'status'  => 'publish',
			],
			$contributor
		);

		$this->assertSame( 'pending', $this->find_post( 'Contributor post' )->post_status );
	}

	/**
	 * Never removes the tool from the offer and refuses a call to it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_never_hides_the_tool_and_refuses_the_call(): void {
		ToolPermissions::set( ToolPermissions::CREATE_POST, ToolPermissions::MODE_NEVER );
		$registry = new ToolRegistry();

		$offered = array_column( $registry->get_available(), 'name' );
		$this->assertNotContains( 'plan_post', $offered );
		$this->assertContains( 'plan_update', $offered );

		$result = ( new ToolGate( $registry ) )->check( 'plan_post', [ 'title' => 'T', 'content' => 'C' ], self::$editor_user_id );
		$this->assertSame( ToolGate::CODE_TOOL_UNAVAILABLE, $result['code'] );
	}

	/**
	 * Publishing set to never refuses a publish request but still takes a draft.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_publish_never_refuses_a_publish_request_only(): void {
		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_NEVER );

		$this->assertArrayHasKey( 'error', $this->plan_post( 'No live post', 'publish' ) );
		$this->assertSame( 'pending_approval', $this->plan_post( 'A draft is fine' )['status'] );
	}

	/**
	 * Always allow on the card is for administrators only, and changes the list only after the change went through.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_always_allow_on_the_card_is_for_administrators(): void {
		$plan = $this->plan_post( 'Card for an editor' );
		wp_set_current_user( self::$editor_user_id );
		$request = new \WP_REST_Request( 'POST', '/plume/v1/plans/' . $plan['id'] . '/execute' );
		$request->set_param( 'always_allow', true );
		$this->assertSame( 403, rest_do_request( $request )->get_status() );
		$this->assertSame( ToolPermissions::MODE_ASK, ToolPermissions::mode( ToolPermissions::CREATE_POST ) );

		$plan = ( new ToolExecutor( new ToolRegistry() ) )->execute( 'plan_post', [ 'title' => 'Card for an admin', 'content' => 'B' ], self::$administrator_user_id );
		wp_set_current_user( self::$administrator_user_id );
		$request = new \WP_REST_Request( 'POST', '/plume/v1/plans/' . $plan['id'] . '/execute' );
		$request->set_param( 'always_allow', true );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertSame( ToolPermissions::MODE_ALLOW, ToolPermissions::mode( ToolPermissions::CREATE_POST ) );
	}

	/**
	 * The card cannot be used to publish while publishing is switched off.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_card_cannot_publish_while_publishing_is_never(): void {
		$plan = $this->plan_post( 'Draft on the card' );
		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_NEVER );
		wp_set_current_user( self::$editor_user_id );
		$request = new \WP_REST_Request( 'POST', '/plume/v1/plans/' . $plan['id'] . '/execute' );
		$request->set_param( 'status', 'publish' );

		$this->assertSame( 403, rest_do_request( $request )->get_status() );
	}

	/**
	 * The settings route saves valid changes for administrators and refuses everything else.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_settings_route_saves_and_validates_the_list(): void {
		$post = function ( int $user_id, array $body ): int {
			wp_set_current_user( $user_id );
			$request = new \WP_REST_Request( 'POST', '/plume/v1/settings' );
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
			return rest_do_request( $request )->get_status();
		};

		$this->assertSame( 200, $post( self::$administrator_user_id, [ 'tool_permissions' => [ 'publish_post' => 'never' ] ] ) );
		$this->assertSame( ToolPermissions::MODE_NEVER, ToolPermissions::mode( ToolPermissions::PUBLISH_POST ) );
		$this->assertSame( 400, $post( self::$administrator_user_id, [ 'tool_permissions' => [ 'create_post' => 'sometimes' ] ] ) );
		$this->assertSame( 400, $post( self::$administrator_user_id, [ 'tool_permissions' => [ 'delete_everything' => 'allow' ] ] ) );
		$this->assertSame( 403, $post( self::$editor_user_id, [ 'tool_permissions' => [ 'create_post' => 'never' ] ] ) );
		$this->assertSame( ToolPermissions::MODE_ASK, ToolPermissions::mode( ToolPermissions::CREATE_POST ) );
	}

	/**
	 * Stage an update plan for a post, the way the chat does in one tool call.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Post the plan rewrites.
	 * @return array Tool result of the call.
	 */
	private function update_post( int $post_id ): array {
		$executor = new ToolExecutor( new ToolRegistry() );
		return $executor->execute( 'plan_update', [ 'post_id' => $post_id, 'changes' => 'Tighter intro', 'base_version' => substr( ToolExecutor::post_version( get_post( $post_id ) ), 0, ToolExecutor::READ_VERSION_LENGTH ), 'content' => 'Rewritten body.' ], self::$editor_user_id );
	}

	/**
	 * Approve all for changing posts rewrites a draft at once.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_approve_all_for_changes_rewrites_a_draft_at_once(): void {
		ToolPermissions::set( ToolPermissions::UPDATE_POST, ToolPermissions::MODE_ALLOW );
		$post_id = self::factory()->post->create( [ 'post_status' => 'draft', 'post_content' => 'Original.' ] );

		$result = $this->update_post( $post_id );

		$this->assertSame( 'applied', $result['status'] );
		$this->assertStringContainsString( 'Rewritten body.', get_post( $post_id )->post_content );
	}

	/**
	 * A live post counts as publishing, so approve all for changes alone still asks.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_live_post_still_asks_unless_publishing_is_allowed_too(): void {
		ToolPermissions::set( ToolPermissions::UPDATE_POST, ToolPermissions::MODE_ALLOW );
		$post_id = self::factory()->post->create( [ 'post_status' => 'publish', 'post_content' => 'Original.' ] );

		$result = $this->update_post( $post_id );
		$this->assertSame( 'pending_approval', $result['status'] );
		$this->assertSame( 'Original.', get_post( $post_id )->post_content );

		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_ALLOW );
		$result = $this->update_post( $post_id );
		$this->assertSame( 'applied', $result['status'] );
		$this->assertStringContainsString( 'Rewritten body.', get_post( $post_id )->post_content );
	}

	/**
	 * Publishing set to never stops the assistant applying a change to a live post, but not a person approving it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_publishing_never_still_lets_a_person_approve_a_change_to_a_live_post(): void {
		ToolPermissions::set( ToolPermissions::UPDATE_POST, ToolPermissions::MODE_ALLOW );
		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_NEVER );
		$post_id = self::factory()->post->create( [ 'post_status' => 'publish', 'post_content' => 'Original.' ] );

		$plan = $this->update_post( $post_id );
		$this->assertSame( 'pending_approval', $plan['status'] );
		$this->assertSame( 'Original.', get_post( $post_id )->post_content );

		wp_set_current_user( self::$editor_user_id );
		$response = rest_do_request( new \WP_REST_Request( 'POST', '/plume/v1/plans/' . $plan['id'] . '/execute' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( 'Rewritten body.', get_post( $post_id )->post_content );
		$this->assertSame( 'publish', get_post( $post_id )->post_status );
	}

	/**
	 * A card made before an action was switched off cannot be used to get round it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_card_made_before_the_action_was_switched_off_is_refused(): void {
		// Plans belong to the user who proposed them, so the administrator proposes this one.
		$plan = ( new ToolExecutor( new ToolRegistry() ) )->execute( 'plan_post', [ 'title' => 'Old card', 'content' => 'Body.' ], self::$administrator_user_id );
		ToolPermissions::set( ToolPermissions::CREATE_POST, ToolPermissions::MODE_NEVER );
		wp_set_current_user( self::$administrator_user_id );
		$request = new \WP_REST_Request( 'POST', '/plume/v1/plans/' . $plan['id'] . '/execute' );
		$request->set_param( 'always_allow', true );

		$this->assertSame( 403, rest_do_request( $request )->get_status() );
		$this->assertSame( ToolPermissions::MODE_NEVER, ToolPermissions::mode( ToolPermissions::CREATE_POST ) );
		$this->assertNull( $this->find_post( 'Old card' ) );
	}

	/**
	 * Always allow cannot turn on something the site owner has switched off, even through a live post's card.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_always_allow_cannot_flip_never_to_allow_for_a_live_post(): void {
		$post_id  = self::factory()->post->create( [ 'post_status' => 'publish', 'post_content' => 'Original.' ] );
		$executor = new ToolExecutor( new ToolRegistry() );
		$plan     = $executor->execute( 'plan_update', [ 'post_id' => $post_id, 'changes' => 'Tidy', 'base_version' => substr( ToolExecutor::post_version( get_post( $post_id ) ), 0, ToolExecutor::READ_VERSION_LENGTH ), 'content' => 'Rewritten body.' ], self::$administrator_user_id );
		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_NEVER );
		wp_set_current_user( self::$administrator_user_id );
		$request = new \WP_REST_Request( 'POST', '/plume/v1/plans/' . $plan['id'] . '/execute' );
		$request->set_param( 'always_allow', true );

		$this->assertSame( 403, rest_do_request( $request )->get_status() );
		$this->assertSame( ToolPermissions::MODE_NEVER, ToolPermissions::mode( ToolPermissions::PUBLISH_POST ) );
		$this->assertSame( 'Original.', get_post( $post_id )->post_content );
	}
}
