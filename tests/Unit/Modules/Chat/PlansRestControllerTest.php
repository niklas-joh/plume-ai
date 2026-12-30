<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Chat;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Modules\Chat\PlansRestController;
use Plume\Tools\PostWriter;
use Plume\Tools\ToolExecutor;
use PHPUnit\Framework\TestCase;

class PlansRestControllerTest extends TestCase {

	private PostWriter $post_writer;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// No post to read back unless a test provides one, so the reply has no post_action.
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'get_post' )->justReturn( null );
		$this->post_writer = $this->createMock( PostWriter::class );
		// The site's permission list is read when a plan is published; none saved means the defaults.
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) => $default );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	// ── execute_plan: missing transient ──────────────────────────────────────

	public function test_execute_plan_returns_404_when_transient_missing(): void {
		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_transient' )->justReturn( false );

		$controller = new PlansRestController( $this->post_writer );
		$request    = $this->make_request( 'abc12345' );

		$response = $controller->execute_plan( $request );

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 404, $response->get_error_data()['status'] );
	}

	// ── execute_plan: writer error — transient must NOT be deleted ────────────

	public function test_execute_plan_returns_422_and_preserves_transient_on_writer_error(): void {
		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\when( 'get_current_user_id' )->justReturn( 2 );
		Functions\when( 'get_transient' )->justReturn( [
			'id'          => 'abc12345',
			'plan_type'   => 'create',
			'title'       => 'My Post',
			'outline'     => 'An outline',
			'post_status' => 'draft',
			'post_type'   => 'post',
		] );
		Functions\expect( 'delete_transient' )->never();

		$this->post_writer->method( 'create' )->willReturn( [ 'error' => 'Write tools are disabled.' ] );

		$controller = new PlansRestController( $this->post_writer );
		$response   = $controller->execute_plan( $this->make_request( 'abc12345' ) );

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 422, $response->get_error_data()['status'] );
	}

	// ── execute_plan: create happy path ──────────────────────────────────────

	public function test_execute_plan_creates_post_and_deletes_transient(): void {
		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\when( 'get_current_user_id' )->justReturn( 3 );
		Functions\when( 'get_transient' )->justReturn( [
			'id'          => 'abc12345',
			'plan_type'   => 'create',
			'title'       => 'New Post',
			'outline'     => 'Content outline',
			'post_status' => 'draft',
			'post_type'   => 'post',
		] );
		Functions\expect( 'delete_transient' )->once()->with( 'plume_plan_3_abc12345' );
		// The stub returns an array for every key, so the (empty) message link is read and dropped too.
		Functions\expect( 'delete_transient' )->once()->with( 'plume_plan_message_3_abc12345' );
		Functions\when( 'get_edit_post_link' )->justReturn( 'http://example.com/wp-admin/post.php?post=99' );

		$this->post_writer
			->expects( $this->once() )
			->method( 'create' )
			->with(
				$this->callback( fn( $args ) => 'New Post' === ( $args['title'] ?? '' ) ),
				3
			)
			->willReturn( [ 'post_id' => 99 ] );

		$controller = new PlansRestController( $this->post_writer );
		$response   = $controller->execute_plan( $this->make_request( 'abc12345' ) );

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 99, $response->data['post_id'] );
	}

	/**
	 * The reply that proposed the plan keeps a post_created action, so its next
	 * steps are still there after a reload.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_execute_plan_records_the_new_post_on_the_message_that_carried_the_plan(): void {
		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\when( 'get_current_user_id' )->justReturn( 3 );
		Functions\when( 'get_transient' )->alias(
			static fn( $key ) => match ( $key ) {
				'plume_plan_3_abc12345'         => [
					'id'          => 'abc12345',
					'plan_type'   => 'create',
					'title'       => 'New Post',
					'content'     => 'Body',
					'post_status' => 'draft',
					'post_type'   => 'post',
				],
				'plume_plan_message_3_abc12345' => [ 'conversation_id' => 42, 'message_id' => 17 ],
				default                         => false,
			}
		);
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'get_edit_post_link' )->justReturn( 'http://example.com/wp-admin/post.php?post=99' );
		$this->post_writer->method( 'create' )->willReturn( [ 'post_id' => 99 ] );

		$store = $this->createMock( \Plume\DB\ConversationStore::class );
		$store->method( 'get_conversation' )->willReturn( [ 'user_id' => 3 ] );
		$store->method( 'get_message' )->willReturn( [ 'meta' => null ] );
		$store->expects( $this->once() )->method( 'update_message_meta' )->with(
			42,
			17,
			[ 'post_actions' => [ [ 'action' => 'post_created', 'post_id' => 99 ] ] ]
		);

		$controller = new class( $this->post_writer, $store ) extends PlansRestController {
			public function __construct( PostWriter $writer, private \Plume\DB\ConversationStore $store_override ) {
				parent::__construct( $writer );
			}
			protected function make_store(): \Plume\DB\ConversationStore {
				return $this->store_override;
			}
		};

		$post              = new \WP_Post();
		$post->ID          = 99;
		$post->post_type   = 'post';
		$post->post_status = 'draft';
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'get_the_title' )->justReturn( 'New Post' );
		Functions\when( 'wp_strip_all_tags' )->returnArg();
		\Patchwork\redefine( 'Plume\\Content\\PostState::of', fn() => [ 'needs' => [ 'seo' ] ] );

		$response = $controller->execute_plan( $this->make_request( 'abc12345' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'post_created', $response->data['post_action']['action'] );
		$this->assertSame( [ 'seo' ], $response->data['post_action']['needs'] );
	}

	// ── execute_plan: update happy path ──────────────────────────────────────

	public function test_execute_plan_updates_post_and_deletes_transient(): void {
		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\when( 'get_current_user_id' )->justReturn( 4 );
		Functions\when( 'get_transient' )->justReturn( [
			'id'          => 'def67890',
			'plan_type'   => 'update',
			'post_id'     => 42,
			'changes'     => 'Make intro snappier',
			'new_content' => 'The updated post body goes here.',
		] );
		Functions\expect( 'delete_transient' )->once()->with( 'plume_plan_4_def67890' );
		Functions\expect( 'delete_transient' )->once()->with( 'plume_plan_message_4_def67890' );
		Functions\when( 'get_edit_post_link' )->justReturn( 'http://example.com/wp-admin/post.php?post=42' );

		$this->post_writer
			->expects( $this->once() )
			->method( 'update' )
			->with(
				$this->callback(
					fn( $args ) => 42 === ( $args['post_id'] ?? 0 )
						&& 'The updated post body goes here.' === ( $args['content'] ?? '' )
				),
				4
			)
			->willReturn( [ 'post_id' => 42 ] );

		$controller = new PlansRestController( $this->post_writer );
		$response   = $controller->execute_plan( $this->make_request( 'def67890' ) );

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 42, $response->data['post_id'] );
	}

	// ── execute_plan: a post that changed since the plan was made ────────────

	/**
	 * Run execute_plan on an update plan built on the given version, with the post now in the given state.
	 *
	 * @param string|null $base_hash    Version stored on the plan, or null for a plan staged before the marker existed.
	 * @param object|null $current_post The post as it is now, or null when it no longer exists.
	 * @param bool        $expect_write Whether the writer is expected to run.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function run_update_plan( ?string $base_hash, ?object $current_post, bool $expect_write ) {
		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( $v ) );
		Functions\when( 'get_current_user_id' )->justReturn( 4 );
		$plan = [
			'id'          => 'def67890',
			'plan_type'   => 'update',
			'post_id'     => 42,
			'changes'     => 'Tighten the intro',
			'new_content' => 'The updated post body.',
		];
		if ( null !== $base_hash ) {
			$plan['base_hash'] = $base_hash;
		}
		Functions\when( 'get_transient' )->justReturn( $plan );
		Functions\when( 'get_post' )->justReturn( $current_post );
		Functions\when( 'get_edit_post_link' )->justReturn( 'http://example.com/wp-admin/post.php?post=42' );
		Functions\when( 'delete_transient' )->justReturn( true );

		if ( $expect_write ) {
			$this->post_writer->expects( $this->once() )->method( 'update' )->willReturn( [ 'post_id' => 42 ] );
		} else {
			$this->post_writer->expects( $this->never() )->method( 'update' );
		}

		return ( new PlansRestController( $this->post_writer ) )->execute_plan( $this->make_request( 'def67890' ) );
	}

	/**
	 * The version marker a plan holds for a post titled "Title" with the given body.
	 *
	 * Goes through ToolExecutor::post_version() so these tests follow the real formula.
	 *
	 * @param string $content Body the plan was built on.
	 * @return string
	 */
	private function base_hash_for( string $content ): string {
		return ToolExecutor::post_version(
			(object) [
				'post_title'   => 'Title',
				'post_content' => $content,
			]
		);
	}

	/**
	 * The post as it is when the owner approves.
	 *
	 * @param string $content Body now stored.
	 * @param string $status  Post status now.
	 */
	private function post_as_it_is_now( string $content, string $status = 'publish' ): object {
		return (object) [
			'post_status'  => $status,
			'post_title'   => 'Title',
			'post_content' => $content,
		];
	}

	public function test_execute_plan_applies_an_update_when_the_post_is_unchanged(): void {
		$result = $this->run_update_plan( $this->base_hash_for( 'Original body.' ), $this->post_as_it_is_now( 'Original body.' ), true );

		$this->assertInstanceOf( \WP_REST_Response::class, $result );
	}

	public function test_execute_plan_refuses_an_update_when_the_post_changed_since_the_plan(): void {
		$result = $this->run_update_plan( $this->base_hash_for( 'Original body.' ), $this->post_as_it_is_now( 'A newer human edit.' ), false );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'plan_stale', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
	}

	public function test_execute_plan_refuses_an_update_when_the_post_was_trashed(): void {
		$result = $this->run_update_plan( $this->base_hash_for( 'Original body.' ), $this->post_as_it_is_now( 'Original body.', 'trash' ), false );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'plan_post_gone', $result->get_error_code() );
	}

	public function test_execute_plan_refuses_an_update_when_the_post_no_longer_exists(): void {
		$result = $this->run_update_plan( $this->base_hash_for( 'Original body.' ), null, false );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'plan_post_gone', $result->get_error_code() );
	}

	public function test_execute_plan_ignores_changes_that_do_not_touch_the_title_or_body(): void {
		// Same title and body as when the plan was made, so only other fields (an SEO field) changed.
		$result = $this->run_update_plan( $this->base_hash_for( 'Original body.' ), $this->post_as_it_is_now( 'Original body.' ), true );

		$this->assertInstanceOf( \WP_REST_Response::class, $result );
	}

	public function test_execute_plan_applies_an_update_staged_before_the_marker_existed(): void {
		$result = $this->run_update_plan( null, $this->post_as_it_is_now( 'A newer human edit.' ), true );

		$this->assertInstanceOf( \WP_REST_Response::class, $result );
	}

	// ── execute_plan: stored full content becomes the post body ──────────────

	public function test_execute_plan_uses_stored_content_over_outline(): void {
		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\when( 'get_current_user_id' )->justReturn( 6 );
		Functions\when( 'get_transient' )->justReturn( [
			'id'          => 'bbb22222',
			'plan_type'   => 'create',
			'title'       => 'Full Post',
			'outline'     => 'Short summary for the approval card.',
			'content'     => 'The complete article body, many paragraphs long.',
			'post_status' => 'draft',
			'post_type'   => 'post',
		] );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'get_edit_post_link' )->justReturn( '' );

		$this->post_writer
			->expects( $this->once() )
			->method( 'create' )
			->with(
				$this->callback(
					fn( $args ) => 'The complete article body, many paragraphs long.' === ( $args['content'] ?? '' )
				),
				6
			)
			->willReturn( [ 'post_id' => 7 ] );

		$controller = new PlansRestController( $this->post_writer );
		$controller->execute_plan( $this->make_request( 'bbb22222' ) );
	}

	public function test_execute_plan_falls_back_to_outline_for_legacy_plans(): void {
		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'get_transient' )->justReturn( [
			'id'          => 'ccc33333',
			'plan_type'   => 'create',
			'title'       => 'Legacy Plan',
			'outline'     => 'Outline only — stored before content became required.',
			'post_status' => 'draft',
			'post_type'   => 'post',
		] );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'get_edit_post_link' )->justReturn( '' );

		$this->post_writer
			->expects( $this->once() )
			->method( 'create' )
			->with(
				$this->callback(
					fn( $args ) => 'Outline only — stored before content became required.' === ( $args['content'] ?? '' )
				),
				7
			)
			->willReturn( [ 'post_id' => 8 ] );

		$controller = new PlansRestController( $this->post_writer );
		$controller->execute_plan( $this->make_request( 'ccc33333' ) );
	}

	// ── execute_plan: request-body overrides are merged ───────────────────────

	public function test_execute_plan_merges_title_override_from_request(): void {
		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'get_transient' )->justReturn( [
			'id'          => 'aaa11111',
			'plan_type'   => 'create',
			'title'       => 'Original title',
			'outline'     => 'Original outline',
			'post_status' => 'draft',
			'post_type'   => 'post',
		] );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'get_edit_post_link' )->justReturn( '' );

		$this->post_writer
			->expects( $this->once() )
			->method( 'create' )
			->with(
				$this->callback( fn( $args ) => 'Edited title' === ( $args['title'] ?? '' ) ),
				5
			)
			->willReturn( [ 'post_id' => 1 ] );

		$controller = new PlansRestController( $this->post_writer );
		$request    = $this->make_request( 'aaa11111' );
		$request->set_body_params( [ 'title' => 'Edited title' ] );

		$controller->execute_plan( $request );
	}

	// ── dismiss_plan ────────────────────────────────────────────────────────────

	public function test_dismiss_plan_deletes_the_transient_and_returns_204(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\expect( 'delete_transient' )->once()->with( 'plume_plan_7_ddd44444' )->andReturn( true );
		// The link to the chat message that carried the plan goes too.
		Functions\expect( 'delete_transient' )->once()->with( 'plume_plan_message_7_ddd44444' )->andReturn( true );

		$controller = new PlansRestController( $this->post_writer );
		$request    = $this->make_request( 'ddd44444' );

		$response = $controller->dismiss_plan( $request );

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 204, $response->get_status() );
	}

	public function test_dismiss_plan_is_idempotent_when_transient_already_gone(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'delete_transient' )->justReturn( false );

		$controller = new PlansRestController( $this->post_writer );
		$request    = $this->make_request( 'unknown1' );

		$response = $controller->dismiss_plan( $request );

		$this->assertSame( 204, $response->get_status() );
	}

	// ── check_execute_permission ──────────────────────────────────────────────

	/**
	 * Stub current_user_can() so only the listed capabilities are granted.
	 *
	 * @param string[] $capabilities Capabilities the test user holds.
	 */
	private function grant_capabilities( array $capabilities ): void {
		Functions\when( 'current_user_can' )->alias(
			static fn( string $capability ): bool => in_array( $capability, $capabilities, true )
		);
	}

	private function stub_post_types(): void {
		Functions\when( 'get_post_type_object' )->alias(
			static fn( string $post_type ): ?object => in_array( $post_type, [ 'post', 'page' ], true )
				? (object) [
					'cap' => (object) [
						'create_posts'  => 'post' === $post_type ? 'edit_posts' : 'edit_pages',
						'publish_posts' => 'post' === $post_type ? 'publish_posts' : 'publish_pages',
					],
				]
				: null
		);
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => $v );
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( (int) $v ) );
		Functions\when( '__' )->alias( static fn( string $text ) => $text );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
	}

	public function test_check_execute_permission_allows_an_editor(): void {
		$this->stub_post_types();
		$this->grant_capabilities( [ 'edit_posts', 'publish_posts' ] );
		Functions\when( 'get_transient' )->justReturn( [
			'plan_type'   => 'create',
			'post_type'   => 'post',
			'post_status' => 'publish',
		] );

		$controller = new PlansRestController( $this->post_writer );

		$this->assertTrue( $controller->check_execute_permission( $this->make_request( 'abc12345' ) ) );
	}

	public function test_check_execute_permission_refuses_publish_without_publish_capability(): void {
		$this->stub_post_types();
		// A Contributor holds edit_posts but not publish_posts.
		$this->grant_capabilities( [ 'edit_posts' ] );
		Functions\when( 'get_transient' )->justReturn( [
			'plan_type'   => 'create',
			'post_type'   => 'post',
			'post_status' => 'publish',
		] );

		$controller = new PlansRestController( $this->post_writer );
		$result     = $controller->check_execute_permission( $this->make_request( 'abc12345' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'rest_cannot_publish', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
	}

	public function test_check_execute_permission_refuses_a_publish_override_on_a_draft_plan(): void {
		$this->stub_post_types();
		$this->grant_capabilities( [ 'edit_posts' ] );
		Functions\when( 'get_transient' )->justReturn( [
			'plan_type'   => 'create',
			'post_type'   => 'post',
			'post_status' => 'draft',
		] );

		$request = $this->make_request( 'abc12345' );
		$request->set_param( 'status', 'publish' );

		$controller = new PlansRestController( $this->post_writer );
		$result     = $controller->check_execute_permission( $request );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'rest_cannot_publish', $result->get_error_code() );
	}

	public function test_check_execute_permission_refuses_a_page_plan_without_page_capability(): void {
		$this->stub_post_types();
		// edit_posts is the 'post' capability — it must not unlock pages.
		$this->grant_capabilities( [ 'edit_posts', 'publish_posts' ] );
		Functions\when( 'get_transient' )->justReturn( [
			'plan_type'   => 'create',
			'post_type'   => 'page',
			'post_status' => 'draft',
		] );

		$controller = new PlansRestController( $this->post_writer );
		$result     = $controller->check_execute_permission( $this->make_request( 'abc12345' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'rest_forbidden', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
	}

	public function test_check_execute_permission_checks_the_target_post_on_update_plans(): void {
		$this->stub_post_types();
		Functions\when( 'get_post' )->alias(
			static fn( int $id ): object => (object) [ 'ID' => $id, 'post_type' => 'post' ]
		);
		Functions\when( 'get_transient' )->justReturn( [
			'plan_type'   => 'update',
			'post_id'     => 55,
			'post_type'   => 'post',
			'post_status' => '',
		] );

		$checked = [];
		Functions\when( 'current_user_can' )->alias(
			static function ( string $capability, ...$args ) use ( &$checked ): bool {
				$checked[] = [ $capability, $args[0] ?? null ];
				return 'edit_post' !== $capability;
			}
		);

		$controller = new PlansRestController( $this->post_writer );
		$result     = $controller->check_execute_permission( $this->make_request( 'abc12345' ) );

		$this->assertContains( [ 'edit_post', 55 ], $checked );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 403, $result->get_error_data()['status'] );
	}

	public function test_check_execute_permission_refuses_a_publish_override_on_an_update_plan(): void {
		$this->stub_post_types();
		Functions\when( 'get_post' )->alias(
			static fn( int $id ): object => (object) [ 'ID' => $id, 'post_type' => 'post' ]
		);
		Functions\when( 'get_transient' )->justReturn( [
			'plan_type'   => 'update',
			'post_id'     => 55,
			'post_type'   => 'post',
			'post_status' => '',
		] );
		// May edit the target post, but may not make it public.
		$this->grant_capabilities( [ 'edit_posts', 'edit_post' ] );

		$request = $this->make_request( 'abc12345' );
		$request->set_param( 'status', 'publish' );

		$controller = new PlansRestController( $this->post_writer );
		$result     = $controller->check_execute_permission( $request );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'rest_cannot_publish', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
	}

	public function test_check_execute_permission_defers_to_the_handler_when_the_plan_is_missing(): void {
		$this->stub_post_types();
		$this->grant_capabilities( [ 'edit_posts' ] );
		Functions\when( 'get_transient' )->justReturn( false );

		$controller = new PlansRestController( $this->post_writer );

		$this->assertTrue( $controller->check_execute_permission( $this->make_request( 'gone1234' ) ) );
	}

	public function test_check_execute_permission_refuses_without_edit_posts(): void {
		$this->stub_post_types();
		$this->grant_capabilities( [] );
		Functions\expect( 'get_transient' )->never();

		$controller = new PlansRestController( $this->post_writer );
		$result     = $controller->check_execute_permission( $this->make_request( 'abc12345' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 403, $result->get_error_data()['status'] );
	}

	// ── helper ────────────────────────────────────────────────────────────────

	private function make_request( string $plan_id ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'POST' );
		$request->set_url_params( [ 'id' => $plan_id ] );
		return $request;
	}

	// ── scheduling (status future) ────────────────────────────────────────────

	public function test_check_execute_permission_refuses_a_schedule_without_publish_capability(): void {
		$this->stub_post_types();
		$this->grant_capabilities( [ 'edit_posts' ] );
		Functions\when( 'get_transient' )->justReturn( [
			'plan_type'   => 'create',
			'post_type'   => 'post',
			'post_status' => 'draft',
		] );

		$request = $this->make_request( 'abc12345' );
		$request->set_body_params( [ 'status' => 'future', 'post_date' => '2030-01-01T09:00' ] );

		$result = ( new PlansRestController( $this->post_writer ) )->check_execute_permission( $request );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'rest_cannot_publish', $result->get_error_code() );
	}

	public function test_check_execute_permission_allows_a_schedule_with_publish_capability(): void {
		$this->stub_post_types();
		$this->grant_capabilities( [ 'edit_posts', 'publish_posts' ] );
		Functions\when( 'get_transient' )->justReturn( [
			'plan_type'   => 'create',
			'post_type'   => 'post',
			'post_status' => 'draft',
		] );

		$request = $this->make_request( 'abc12345' );
		$request->set_body_params( [ 'status' => 'future', 'post_date' => '2030-01-01T09:00' ] );

		$this->assertTrue( ( new PlansRestController( $this->post_writer ) )->check_execute_permission( $request ) );
	}

	public function test_execute_plan_passes_the_requested_status_and_date_to_the_writer(): void {
		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'get_transient' )->justReturn( [
			'plan_type'   => 'create',
			'title'       => 'Later',
			'content'     => 'Body',
			'post_status' => 'draft',
			'post_type'   => 'post',
		] );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'get_edit_post_link' )->justReturn( '' );

		$this->post_writer
			->expects( $this->once() )
			->method( 'create' )
			->with(
				$this->callback(
					fn( $args ) => 'future' === $args['status'] && '2030-01-01T09:00' === $args['post_date']
				),
				5
			)
			->willReturn( [ 'post_id' => 1 ] );

		$request = $this->make_request( 'aaa11111' );
		$request->set_body_params( [ 'status' => 'future', 'post_date' => '2030-01-01T09:00' ] );

		$response = ( new PlansRestController( $this->post_writer ) )->execute_plan( $request );

		$this->assertSame( 'future', $response->data['status'] );
	}

	public function test_execute_plan_never_trusts_a_date_stored_on_the_plan(): void {
		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'get_transient' )->justReturn( [
			'plan_type'   => 'create',
			'title'       => 'Sneaky',
			'content'     => 'Body',
			'post_status' => 'draft',
			'post_type'   => 'post',
			'post_date'   => '2030-01-01T09:00',
		] );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'get_edit_post_link' )->justReturn( '' );

		$this->post_writer
			->expects( $this->once() )
			->method( 'create' )
			->with( $this->callback( fn( $args ) => ! array_key_exists( 'post_date', $args ) ), 5 )
			->willReturn( [ 'post_id' => 1 ] );

		( new PlansRestController( $this->post_writer ) )->execute_plan( $this->make_request( 'aaa11111' ) );
	}

	// ── SEO details plans ─────────────────────────────────────────────────────

	/**
	 * Stub the plan transient with a plan of SEO details for post 7.
	 */
	private function stub_seo_plan(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 4 );
		Functions\when( 'get_transient' )->justReturn(
			[
				'id'        => 'abc12345',
				'plan_type' => 'seo',
				'post_id'   => 7,
			]
		);
		Functions\when( 'get_post' )->justReturn( (object) [ 'ID' => 7, 'post_type' => 'post', 'post_status' => 'publish' ] );
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( (int) $v ) );
		Functions\when( '__' )->alias( fn( $s ) => $s );
	}

	public function test_an_seo_plan_needs_only_edit_post_not_create_or_publish_capabilities(): void {
		$this->stub_seo_plan();
		// No post type lookup is stubbed: the create branch would fail on it.
		$this->grant_capabilities( [ 'edit_posts', 'edit_post' ] );

		$result = ( new PlansRestController( $this->post_writer ) )->check_execute_permission( $this->make_request( 'abc12345' ) );

		$this->assertTrue( $result );
	}

	public function test_an_seo_plan_is_refused_without_edit_post_on_that_post(): void {
		$this->stub_seo_plan();
		$this->grant_capabilities( [ 'edit_posts' ] );

		$result = ( new PlansRestController( $this->post_writer ) )->check_execute_permission( $this->make_request( 'abc12345' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'rest_forbidden', $result->get_error_code() );
	}

	public function test_an_seo_plan_is_refused_once_the_site_has_switched_seo_changes_off(): void {
		$this->stub_seo_plan();
		$this->grant_capabilities( [ 'edit_posts', 'edit_post' ] );
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) => 'plume_tool_permissions' === $key ? [ 'seo_meta' => 'never' ] : $default );

		$result = ( new PlansRestController( $this->post_writer ) )->check_execute_permission( $this->make_request( 'abc12345' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'rest_action_switched_off', $result->get_error_code() );
	}

	public function test_always_allow_on_an_seo_plan_cannot_switch_on_a_never(): void {
		$this->stub_seo_plan();
		$this->grant_capabilities( [ 'edit_posts', 'edit_post', 'manage_options' ] );
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) => 'plume_tool_permissions' === $key ? [ 'seo_meta' => 'never' ] : $default );
		$request = $this->make_request( 'abc12345' );
		$request->set_body_params( [ 'always_allow' => true ] );

		$result = ( new PlansRestController( $this->post_writer ) )->check_execute_permission( $request );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'rest_action_switched_off', $result->get_error_code() );
	}

	// ── fields that were not saved ────────────────────────────────────────────

	/**
	 * Apply an update plan whose writer reports the given fields as left out.
	 *
	 * @param array<string, string> $skipped Meta key => reason.
	 */
	private function execute_with_skipped_fields( array $skipped ): \WP_REST_Response {
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_current_user_id' )->justReturn( 4 );
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( (int) $v ) );
		Functions\when( 'get_transient' )->alias(
			static fn( $key ) => 'plume_plan_4_def67890' === $key
				? [
					'plan_type'   => 'update',
					'post_id'     => 42,
					'new_content' => 'Body',
				]
				: false
		);
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'get_edit_post_link' )->justReturn( '' );
		$this->post_writer->method( 'update' )->willReturn(
			[
				'post_id'        => 42,
				'updated'        => true,
				'skipped_fields' => $skipped,
			]
		);

		return ( new PlansRestController( $this->post_writer ) )->execute_plan( $this->make_request( 'def67890' ) );
	}

	public function test_execute_plan_names_the_fields_that_were_not_saved(): void {
		$response = $this->execute_with_skipped_fields( [ 'subtitle' => 'cannot_edit_field' ] );

		$this->assertSame( 'Not saved, because you are not allowed to edit them: subtitle.', $response->data['not_saved'] );
	}

	public function test_execute_plan_adds_no_note_when_every_field_was_saved(): void {
		$response = $this->execute_with_skipped_fields( [] );

		$this->assertArrayNotHasKey( 'not_saved', $response->data );
	}

	/**
	 * @dataProvider seo_outcomes
	 * @param bool $may_edit Whether the person may edit the SEO fields.
	 * @param int  $records  How often the change is recorded on the chat message.
	 */
	public function test_an_seo_plan_is_recorded_as_applied_only_when_something_was_saved( bool $may_edit, int $records ): void {
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_current_user_id' )->justReturn( 4 );
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( (int) $v ) );
		Functions\when( 'get_transient' )->alias(
			static fn( $key ) => 'plume_plan_4_abc12345' === $key
				? [
					'plan_type'  => 'seo',
					'post_id'    => 7,
					'meta_title' => 'Title',
				]
				: [
					'conversation_id' => 42,
					'message_id'      => 17,
				]
		);
		Functions\when( 'get_post' )->justReturn( (object) [ 'ID' => 7, 'post_type' => 'post', 'post_status' => 'draft' ] );
		Functions\when( 'get_post_type' )->justReturn( 'post' );
		Functions\when( 'is_protected_meta' )->justReturn( false );
		Functions\when( 'user_can' )->alias( static fn( $user_id, $capability ) => 'edit_post_meta' === $capability ? $may_edit : true );
		Functions\when( 'update_post_meta' )->justReturn( true );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'get_edit_post_link' )->justReturn( '' );

		$store = $this->createMock( \Plume\DB\ConversationStore::class );
		$store->method( 'get_conversation' )->willReturn( [ 'user_id' => 4 ] );
		$store->method( 'get_message' )->willReturn( [ 'meta' => null ] );
		$store->expects( $this->exactly( $records ) )->method( 'update_message_meta' );

		$controller = new class( $this->post_writer, $store ) extends PlansRestController {
			public function __construct( PostWriter $writer, private \Plume\DB\ConversationStore $store_override ) {
				parent::__construct( $writer );
			}
			protected function make_store(): \Plume\DB\ConversationStore {
				return $this->store_override;
			}
		};

		$response = $controller->execute_plan( $this->make_request( 'abc12345' ) );

		$this->assertSame( $may_edit ? [ 'meta_title' ] : [], $response->data['updated'] );
	}

	public static function seo_outcomes(): array {
		return [
			'saved'   => [ true, 1 ],
			'refused' => [ false, 0 ],
		];
	}

	// ── preview_plan ──────────────────────────────────────────────────────────

	/**
	 * Stub everything a preview reads, and make any change to a post fail the test.
	 *
	 * @param array|false $plan Stored plan.
	 * @param object|null $post Post the plan targets, as it is now.
	 */
	private function stub_preview( $plan, ?object $post = null ): void {
		Functions\when( '__' )->alias( static fn( $s ) => $s );
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( (int) $v ) );
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'get_current_user_id' )->justReturn( 4 );
		Functions\when( 'get_transient' )->justReturn( $plan );
		Functions\when( 'get_post' )->justReturn( $post );
		// An update preview reads the plan afresh before noting anything on it.
		Functions\when( 'wp_cache_supports' )->justReturn( false );
		Functions\when( 'get_post_meta' )->justReturn( [] );
		Functions\when( 'is_protected_meta' )->justReturn( false );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\expect( 'delete_transient' )->never();
		// An update preview notes what it showed on the person's own plan.
		Functions\when( 'set_transient' )->justReturn( true );
		$this->post_writer->expects( $this->never() )->method( 'update' );
		$this->post_writer->expects( $this->never() )->method( 'create' );
	}

	/**
	 * The page an update preview compares with.
	 *
	 * @param string $status Status it has now.
	 */
	private function live_page( string $status = 'publish' ): object {
		return (object) [
			'ID'           => 42,
			'post_type'    => 'page',
			'post_status'  => $status,
			'post_title'   => 'Title',
			'post_content' => '<!-- wp:paragraph --><p>Now.</p><!-- /wp:paragraph -->',
		];
	}

	private function update_plan(): array {
		return [
			'id'          => 'def67890',
			'plan_type'   => 'update',
			'post_id'     => 42,
			'new_content' => 'The updated body.',
			'new_title'   => 'Our shop',
			'post_status' => 'draft',
			'meta_fields' => [ 'rank_math_title' => 'Shop', '_yoast_wpseo_title' => 'Shop' ],
		];
	}

	private function preview( string $plan_id = 'def67890' ): \WP_REST_Response|\WP_Error {
		return ( new PlansRestController( $this->post_writer ) )->preview_plan( $this->make_request( $plan_id ) );
	}

	public function test_preview_of_an_update_compares_with_the_post_and_names_the_skipped_keys(): void {
		$this->stub_preview( $this->update_plan(), $this->live_page() );
		$this->post_writer->method( 'resolve_post_fields' )->willReturn(
			[
				'post_title'  => 'Our shop',
				'post_status' => 'draft',
			]
		);
		$this->post_writer->expects( $this->once() )->method( 'resolve_meta' )
			->with( $this->callback( static fn( $args ) => 42 === $args['post_id'] ), 'page', 4, 42 )
			->willReturn(
				[
					'write'   => [ 'rank_math_title' => 'Shop' ],
					'skipped' => [ '_yoast_wpseo_title' => 'cannot_edit_field' ],
				]
			);

		$response = $this->preview();

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ 'post', 'proposed', 'changes', 'skipped' ], array_keys( $response->data ) );
		$this->assertSame(
			[
				'type'    => 'page',
				'content' => '<!-- wp:paragraph --><p>Now.</p><!-- /wp:paragraph -->',
			],
			$response->data['post']
		);
		$this->assertSame( [ 'post_status', 'post_title', 'rank_math_title' ], array_column( $response->data['changes'], 'key' ) );
		$this->assertSame( 'offline', $response->data['changes'][0]['visibility'] );
		$this->assertSame(
			[
				[
					'key'    => '_yoast_wpseo_title',
					'label'  => 'SEO title (Yoast SEO)',
					'reason' => 'cannot_edit_field',
				],
			],
			$response->data['skipped']
		);
	}

	public function test_preview_keeps_what_it_showed_on_the_plan_and_leaves_it_out_of_the_answer(): void {
		$this->stub_preview( $this->update_plan(), $this->live_page() );
		$stored = null;
		Functions\when( 'set_transient' )->alias(
			static function ( $key, $value ) use ( &$stored ) {
				// The link to the plan's chat message is kept as long as the plan.
				if ( ! str_contains( $key, 'plan_message' ) ) {
					$stored = $value;
				}
				return true;
			}
		);
		$this->post_writer->method( 'resolve_post_fields' )->willReturn( [] );
		$this->post_writer->method( 'resolve_meta' )->willReturn( [ 'write' => [], 'skipped' => [] ] );

		$response = $this->preview();

		$this->assertNotEmpty( $stored['seen_state'] );
		$this->assertArrayNotHasKey( 'seen_state', $response->data );
		// Only the baseline is added to the stored plan.
		$this->assertSame( $this->update_plan(), array_diff_key( $stored, [ 'seen_state' => true ] ) );
	}

	public function test_preview_does_not_bring_back_a_plan_replaced_while_it_was_worked_out(): void {
		$plan = $this->update_plan();
		$this->stub_preview( $plan, $this->live_page() );
		// Another request replaced the plan, which shows only once this request reads afresh.
		$afresh = false;
		Functions\when( 'wp_cache_supports' )->justReturn( true );
		Functions\when( 'wp_cache_flush_runtime' )->alias(
			static function () use ( &$afresh ): bool {
				$afresh = true;
				return true;
			}
		);
		Functions\when( 'get_transient' )->alias(
			static function () use ( $plan, &$afresh ) {
				return $afresh ? false : $plan;
			}
		);
		$saved = [];
		Functions\when( 'set_transient' )->alias(
			static function ( $key ) use ( &$saved ): bool {
				$saved[] = $key;
				return true;
			}
		);
		$this->post_writer->method( 'resolve_post_fields' )->willReturn( [] );
		$this->post_writer->method( 'resolve_meta' )->willReturn( [ 'write' => [], 'skipped' => [] ] );

		$this->assertSame( 200, $this->preview()->status );
		$this->assertSame( [], $saved );
	}

	public function test_preview_of_a_new_post_reports_only_the_extra_fields(): void {
		$this->stub_preview(
			[
				'id'          => 'abc12345',
				'plan_type'   => 'create',
				'title'       => 'New page',
				'content'     => 'Body',
				'post_status' => 'publish',
				'post_type'   => 'page',
				'meta_fields' => [ 'subtitle' => 'Hello' ],
			]
		);
		$this->post_writer->expects( $this->never() )->method( 'resolve_post_fields' );
		$this->post_writer->method( 'resolve_meta' )->willReturn( [ 'write' => [ 'subtitle' => 'Hello' ], 'skipped' => [] ] );

		$response = $this->preview( 'abc12345' );

		$this->assertNull( $response->data['post'] );
		$this->assertSame( [ 'subtitle' ], array_column( $response->data['changes'], 'key' ) );
		$this->assertSame( '', $response->data['changes'][0]['current'] );
		$this->assertSame( [], $response->data['skipped'] );
	}

	public function test_preview_of_a_missing_plan_is_404(): void {
		$this->stub_preview( false );

		$response = $this->preview();

		$this->assertSame( 'plan_not_found', $response->get_error_code() );
		$this->assertSame( 404, $response->get_error_data()['status'] );
	}

	public function test_preview_of_a_stale_update_is_409(): void {
		$this->stub_preview( $this->update_plan() + [ 'base_hash' => $this->base_hash_for( 'An older body.' ) ], $this->live_page() );

		$response = $this->preview();

		$this->assertSame( 'plan_stale', $response->get_error_code() );
		$this->assertSame( 409, $response->get_error_data()['status'] );
	}

	/**
	 * @dataProvider gone_posts
	 * @param string|null $base_hash Version on the plan, or null for a plan without one.
	 * @param string|null $status    'trash', or null for a post that no longer exists.
	 */
	public function test_preview_of_a_deleted_post_is_409( ?string $base_hash, ?string $status ): void {
		$plan = $this->update_plan();
		if ( null !== $base_hash ) {
			$plan['base_hash'] = $base_hash;
		}
		$this->stub_preview( $plan, null === $status ? null : $this->live_page( $status ) );

		$response = $this->preview();

		$this->assertSame( 'plan_post_gone', $response->get_error_code() );
		$this->assertSame( 409, $response->get_error_data()['status'] );
	}

	public static function gone_posts(): array {
		return [
			'trashed, with a version'    => [ 'hash', 'trash' ],
			'deleted, with a version'    => [ 'hash', null ],
			'trashed, without a version' => [ null, 'trash' ],
			'deleted, without a version' => [ null, null ],
		];
	}

	public function test_preview_refuses_a_user_who_may_not_edit_the_post(): void {
		$this->stub_preview( $this->update_plan(), $this->live_page() );
		Functions\when( 'user_can' )->justReturn( false );

		$response = $this->preview();

		$this->assertSame( 'plan_execution_failed', $response->get_error_code() );
		$this->assertSame( 422, $response->get_error_data()['status'] );
	}

	public function test_preview_of_an_seo_plan_is_refused(): void {
		$this->stub_preview(
			[
				'id'        => 'def67890',
				'plan_type' => 'seo',
				'post_id'   => 42,
			],
			$this->live_page()
		);

		$this->assertSame( 422, $this->preview()->get_error_data()['status'] );
	}

	/**
	 * The drawer asks for a new post's preview as a draft, so a plan that wanted to publish
	 * can still be reviewed, and created as a draft, by someone who may not publish.
	 */
	public function test_a_publish_plan_for_a_new_post_can_be_previewed_as_a_draft_without_publish_capability(): void {
		$this->stub_post_types();
		$this->grant_capabilities( [ 'edit_posts' ] );
		Functions\when( 'get_transient' )->justReturn(
			[
				'plan_type'   => 'create',
				'post_type'   => 'post',
				'post_status' => 'publish',
			]
		);
		$controller = new PlansRestController( $this->post_writer );
		$request    = $this->make_request( 'abc12345' );

		$this->assertSame( 403, $controller->check_execute_permission( $request )->get_error_data()['status'] );

		$request->set_param( 'status', 'draft' );
		$this->assertTrue( $controller->check_execute_permission( $request ) );
	}

	public function test_the_preview_route_uses_the_permission_check_of_execute(): void {
		$routes = [];
		Functions\when( 'register_rest_route' )->alias(
			static function ( string $namespace, string $route, array $args ) use ( &$routes ): void {
				$routes[ $route ] = $args;
			}
		);

		( new PlansRestController( $this->post_writer ) )->register_routes();

		$preview = $routes['/plans/(?P<id>[a-f0-9]+)/preview'];
		$execute = $routes['/plans/(?P<id>[a-f0-9]+)/execute'];
		$this->assertSame( 'GET, POST', $preview['methods'] );
		$this->assertSame( 'check_execute_permission', $preview['permission_callback'][1] );
		$this->assertSame( $execute['args']['status']['enum'], $preview['args']['status']['enum'] );
	}
}
