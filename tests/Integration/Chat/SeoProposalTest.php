<?php
/**
 * Integration tests for SEO details as proposals: "Always ask" for the SEO action.
 *
 * Real WordPress, real capabilities and the real plan route. The provider is answered
 * by a fixture, so the tool calls are made with ToolExecutor the way the chat loop makes them.
 *
 * @package Plume\Tests\Integration\Chat
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Chat;

use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\PlanApplier;
use Plume\Tools\PostWriter;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolGate;
use Plume\Tools\ToolPermissions;
use Plume\Tools\ToolRegistry;

/**
 * Tests the seo_meta action through the executor and the plan route.
 *
 * @since NEXT_VERSION
 */
class SeoProposalTest extends IntegrationTestCase {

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
	 * Start every test from the defaults, with the provider answering SEO requests.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		delete_option( ToolPermissions::OPTION );
		$this->set_user_tier( self::$editor_user_id, 'free' );
		$this->mock_http_with_claude_fixture(
			[
				'content' => wp_json_encode(
					[
						'meta_title'     => 'Proposed title',
						'og_description' => 'Proposed description',
						'excerpt'        => 'Proposed excerpt',
						'alt_text'       => 'Proposed alt text',
					]
				),
				'usage'   => [ 'input_tokens' => 10, 'output_tokens' => 10 ],
			]
		);
	}

	/**
	 * Remove what the tests saved.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function tear_down(): void {
		delete_option( ToolPermissions::OPTION );
		delete_option( 'plume_enable_write_tools' );
		( new \Plume\Core\ModuleRegistry() )->set( 'seo', true );
		// The plan route ends the test's transaction early, so what a test saved would outlive it.
		// Commit the cleanup, or it is rolled back too (see the SettingsRestValidationTest tear down).
		self::commit_transaction();
		parent::tear_down();
	}

	/**
	 * Create a published post owned by the editor.
	 *
	 * @since NEXT_VERSION
	 * @return int Post ID.
	 */
	private function create_post(): int {
		return self::factory()->post->create(
			[
				'post_status'  => 'publish',
				'post_author'  => self::$editor_user_id,
				'post_excerpt' => 'Old excerpt',
			]
		);
	}

	/**
	 * Call generate_seo_meta as the editor.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Post to optimise.
	 * @return array Tool result.
	 */
	private function generate( int $post_id ): array {
		return ( new ToolExecutor( new ToolRegistry() ) )->execute( 'generate_seo_meta', [ 'post_id' => $post_id ], self::$editor_user_id );
	}

	/**
	 * Run the plan route.
	 *
	 * @since NEXT_VERSION
	 * @param int                  $user_id User approving.
	 * @param string               $plan_id Plan ID.
	 * @param array<string,mixed>  $params  Request parameters.
	 * @return \WP_REST_Response
	 */
	private function execute_plan( int $user_id, string $plan_id, array $params = [] ): \WP_REST_Response {
		wp_set_current_user( $user_id );
		$request = new \WP_REST_Request( 'POST', '/plume/v1/plans/' . $plan_id . '/execute' );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_do_request( $request );
	}

	/**
	 * Nothing changes until an administrator changes the list: the details are written at once.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_default_is_to_write_at_once(): void {
		$post_id = $this->create_post();

		$result = $this->generate( $post_id );

		$this->assertArrayNotHasKey( 'status', $result );
		$this->assertContains( 'excerpt', $result['applied'] );
		$this->assertSame( 'Proposed excerpt', get_post( $post_id )->post_excerpt );
	}

	/**
	 * Asking stages a proposal and writes nothing.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_ask_stages_a_proposal_and_writes_nothing(): void {
		ToolPermissions::set( ToolPermissions::SEO_META, ToolPermissions::MODE_ASK );
		$post_id = $this->create_post();

		$result = $this->generate( $post_id );

		$this->assertSame( 'pending_approval', $result['status'] );
		$this->assertSame( 'seo', $result['plan_type'] );
		$this->assertSame( 'Old excerpt', get_post( $post_id )->post_excerpt );
		$this->assertSame( '', (string) get_post_meta( $post_id, '_yoast_wpseo_title', true ) );
	}

	/**
	 * A title typed by hand after the card was made refuses the approval.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_approving_is_refused_when_the_seo_title_changed_since_the_card(): void {
		ToolPermissions::set( ToolPermissions::SEO_META, ToolPermissions::MODE_ASK );
		$post_id = $this->create_post();
		$plan    = $this->generate( $post_id );
		$this->assertArrayNotHasKey( 'seen_state', $plan );
		update_post_meta( $post_id, '_yoast_wpseo_title', 'Typed by hand' );

		$response = $this->execute_plan( self::$editor_user_id, $plan['id'] );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'plan_state_changed', $response->get_data()['code'] );
		$this->assertSame( 'Typed by hand', get_post_meta( $post_id, '_yoast_wpseo_title', true ) );
		$this->assertSame( 'Old excerpt', get_post( $post_id )->post_excerpt );
	}

	/**
	 * The description Plume prints itself is written over too, so it counts as much as another plugin's.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_approving_is_refused_when_plumes_own_seo_description_changed_since_the_card(): void {
		ToolPermissions::set( ToolPermissions::SEO_META, ToolPermissions::MODE_ASK );
		$post_id = $this->create_post();
		$plan    = $this->generate( $post_id );
		update_post_meta( $post_id, '_plume_seo_description', 'Typed by hand' );

		$response = $this->execute_plan( self::$editor_user_id, $plan['id'] );

		$this->assertSame( 'plan_state_changed', $response->get_data()['code'] );
		$this->assertSame( 'Typed by hand', get_post_meta( $post_id, '_plume_seo_description', true ) );
	}

	/**
	 * Approving writes the person's edited fields and nothing else about the post.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_approving_writes_the_edited_fields_only(): void {
		ToolPermissions::set( ToolPermissions::SEO_META, ToolPermissions::MODE_ASK );
		$post_id = $this->create_post();
		$title   = get_post( $post_id )->post_title;
		$plan    = $this->generate( $post_id );

		$response = $this->execute_plan(
			self::$editor_user_id,
			$plan['id'],
			[
				'excerpt' => 'Edited excerpt',
				'title'   => 'Hijacked',
				'status'  => 'draft',
			]
		);
		$post     = get_post( $post_id );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Edited excerpt', $post->post_excerpt );
		$this->assertSame( 'Proposed title', get_post_meta( $post_id, '_yoast_wpseo_title', true ) );
		$this->assertSame( $title, $post->post_title );
		$this->assertSame( 'publish', $post->post_status );
		$this->assertSame( 404, $this->execute_plan( self::$editor_user_id, $plan['id'] )->get_status(), 'A plan applies once.' );
	}

	/**
	 * Approving all post changes does not apply SEO details while they still ask.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_approve_all_on_posts_does_not_apply_seo_details(): void {
		ToolPermissions::set( ToolPermissions::SEO_META, ToolPermissions::MODE_ASK );
		ToolPermissions::set( ToolPermissions::CREATE_POST, ToolPermissions::MODE_ALLOW );
		ToolPermissions::set( ToolPermissions::UPDATE_POST, ToolPermissions::MODE_ALLOW );
		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_ALLOW );
		$post_id = $this->create_post();

		$result = $this->generate( $post_id );

		$this->assertSame( 'pending_approval', $result['status'] );
		$this->assertSame( 'Old excerpt', get_post( $post_id )->post_excerpt );
	}

	/**
	 * Never hides the tool and refuses the call before anything is generated.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_never_hides_the_tool_and_refuses_the_call(): void {
		ToolPermissions::set( ToolPermissions::SEO_META, ToolPermissions::MODE_NEVER );
		$registry = new ToolRegistry();

		$this->assertNotContains( 'generate_seo_meta', array_column( $registry->get_available(), 'name' ) );
		$this->assertContains( 'plan_post', array_column( $registry->get_available(), 'name' ) );
		$result = ( new ToolGate( $registry ) )->check( 'generate_seo_meta', [ 'post_id' => $this->create_post() ], self::$editor_user_id );
		$this->assertSame( ToolGate::CODE_TOOL_UNAVAILABLE, $result['code'] );
	}

	/**
	 * A proposal made before the site said never cannot be approved afterwards.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_card_made_before_never_cannot_be_approved(): void {
		ToolPermissions::set( ToolPermissions::SEO_META, ToolPermissions::MODE_ASK );
		$post_id = $this->create_post();
		$plan    = $this->generate( $post_id );
		ToolPermissions::set( ToolPermissions::SEO_META, ToolPermissions::MODE_NEVER );

		$this->assertSame( 403, $this->execute_plan( self::$editor_user_id, $plan['id'] )->get_status() );
		$this->assertSame( 'Old excerpt', get_post( $post_id )->post_excerpt );
	}

	/**
	 * Always allow is for administrators, and sets the SEO action to allow only after the change went through.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_always_allow_is_for_administrators(): void {
		ToolPermissions::set( ToolPermissions::SEO_META, ToolPermissions::MODE_ASK );
		$plan = $this->generate( $this->create_post() );

		$this->assertFalse( $plan['can_always_allow'] );
		$this->assertSame( 403, $this->execute_plan( self::$editor_user_id, $plan['id'], [ 'always_allow' => true ] )->get_status() );
		$this->assertSame( ToolPermissions::MODE_ASK, ToolPermissions::mode( ToolPermissions::SEO_META ) );

		$admin_post = self::factory()->post->create( [ 'post_status' => 'publish', 'post_author' => self::$administrator_user_id ] );
		$plan       = ( new ToolExecutor( new ToolRegistry() ) )->execute( 'generate_seo_meta', [ 'post_id' => $admin_post ], self::$administrator_user_id );

		$this->assertTrue( $plan['can_always_allow'] );
		$this->assertSame( 200, $this->execute_plan( self::$administrator_user_id, $plan['id'], [ 'always_allow' => true ] )->get_status() );
		$this->assertSame( ToolPermissions::MODE_ALLOW, ToolPermissions::mode( ToolPermissions::SEO_META ) );
	}

	/**
	 * apply_seo() refuses with CODE_POST_GONE when the post was trashed after the plan was staged.
	 *
	 * The REST permission callback lets a trashed post through (returns true so execute_plan()
	 * emits its own conflict), so this test exercises the defence-in-depth branch in PlanApplier.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_apply_seo_refuses_when_post_is_trashed(): void {
		ToolPermissions::set( ToolPermissions::SEO_META, ToolPermissions::MODE_ASK );
		$post_id = $this->create_post();
		$plan    = $this->generate( $post_id );
		wp_trash_post( $post_id );

		$response = $this->execute_plan( self::$editor_user_id, $plan['id'] );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( PlanApplier::CODE_POST_GONE, $response->get_data()['code'] );
	}

	/**
	 * apply_seo() refuses with CODE_FAILED when the write-tools option is off.
	 *
	 * The REST permission callback does not check this option for SEO plans, so only
	 * the PlanApplier layer catches it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_apply_seo_refuses_when_write_tools_are_off(): void {
		ToolPermissions::set( ToolPermissions::SEO_META, ToolPermissions::MODE_ASK );
		$post_id = $this->create_post();
		$plan    = $this->generate( $post_id );
		// A stored '0', not false: with no row yet, false equals the default and update_option() would save nothing.
		update_option( 'plume_enable_write_tools', '0' );

		$response = $this->execute_plan( self::$editor_user_id, $plan['id'] );

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( PlanApplier::CODE_FAILED, $response->get_data()['code'] );
		$this->assertSame( 'Old excerpt', get_post( $post_id )->post_excerpt );
	}

	/**
	 * apply_seo() refuses with CODE_FAILED when the SEO module is disabled.
	 *
	 * The REST permission callback only checks the permission mode, not module state, so only
	 * the PlanApplier layer catches a module disabled between plan creation and approval.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_apply_seo_refuses_when_seo_module_is_disabled(): void {
		ToolPermissions::set( ToolPermissions::SEO_META, ToolPermissions::MODE_ASK );
		$post_id = $this->create_post();
		$plan    = $this->generate( $post_id );
		( new \Plume\Core\ModuleRegistry() )->set( 'seo', false );

		$response = $this->execute_plan( self::$editor_user_id, $plan['id'] );

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( PlanApplier::CODE_FAILED, $response->get_data()['code'] );
		$this->assertSame( 'Old excerpt', get_post( $post_id )->post_excerpt );
	}

	/**
	 * apply_seo() refuses with CODE_FAILED when the caller cannot edit the post.
	 *
	 * PlanApplier takes a user_id and re-checks edit_post at apply time, independent
	 * of the REST user. This test calls PlanApplier directly to exercise that branch.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_apply_seo_refuses_when_user_cannot_edit_post(): void {
		ToolPermissions::set( ToolPermissions::SEO_META, ToolPermissions::MODE_ASK );
		$post_id    = $this->create_post();
		$plan_data  = $this->generate( $post_id );
		$stored     = get_transient( ToolExecutor::plan_transient_key( self::$editor_user_id, $plan_data['id'] ) );
		$subscriber = self::factory()->user->create( [ 'role' => 'subscriber' ] );

		$applier = new PlanApplier( new PostWriter( new ToolRegistry() ) );
		$result  = $applier->apply( $stored, $subscriber );

		$this->assertSame( PlanApplier::CODE_FAILED, $result['code'] );
		$this->assertSame( 'Old excerpt', get_post( $post_id )->post_excerpt );
	}

	/**
	 * The editor and Bulk screen route is a person pressing a button, not a tool call.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_seo_apply_route_is_unaffected_by_the_list(): void {
		ToolPermissions::set( ToolPermissions::SEO_META, ToolPermissions::MODE_NEVER );
		$post_id = $this->create_post();
		wp_set_current_user( self::$editor_user_id );
		$request = new \WP_REST_Request( 'POST', '/plume/v1/seo/apply' );
		$request->set_param( 'post_id', $post_id );
		$request->set_param( 'excerpt', 'By hand' );

		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertSame( 'By hand', get_post( $post_id )->post_excerpt );
	}
}
