<?php
/**
 * Integration tests for editing the post that was actually read.
 *
 * @package Plume\Tests\Integration\Chat
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Chat;

use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolPermissions;
use Plume\Tools\ToolRegistry;

/**
 * Reads and plans through the tools, the way the chat does, and approves through the REST route.
 *
 * @since NEXT_VERSION
 */
class ReadVersionTest extends IntegrationTestCase {

	/**
	 * The blocks an edit of the last paragraph must leave exactly as they are.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	private const KEPT = "<!-- wp:gallery -->\n<figure class=\"wp-block-gallery\"><!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"https://example.test/a.jpg\" alt=\"A\"/></figure>\n<!-- /wp:image --></figure>\n<!-- /wp:gallery -->\n\n<!-- wp:paragraph -->\n<p>Read our <a href=\"https://example.test/guide/\">guide</a>.</p>\n<!-- /wp:paragraph -->\n\n<iframe src=\"https://maps.example.test/embed\"></iframe>\n\n<!-- wp:paragraph {\"metadata\":{\"name\":\"a \\u002d\\u002d \\u0022b\\u0022\"}} -->\n<p>Find us.</p>\n<!-- /wp:paragraph -->";

	/**
	 * The paragraph the edits change.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	private const ENDING = "<!-- wp:paragraph -->\n<p>Teh ending.</p>\n<!-- /wp:paragraph -->";

	/**
	 * Act as the editor and start from the default permission list.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		delete_option( ToolPermissions::OPTION );
		wp_set_current_user( self::$editor_user_id );
	}

	/**
	 * Create the post the tests edit.
	 *
	 * @since NEXT_VERSION
	 * @param array $overrides Extra post fields.
	 * @return int
	 */
	private function create_post( array $overrides = [] ): int {
		return self::factory()->post->create( array_merge( [ 'post_content' => wp_slash( self::KEPT . "\n\n" . self::ENDING ) ], $overrides ) );
	}

	/**
	 * Call a tool the way the chat loop does.
	 *
	 * @since NEXT_VERSION
	 * @param string $tool    Tool name.
	 * @param array  $args    Arguments.
	 * @param int    $user_id User, the editor by default.
	 * @return array
	 */
	private function call_tool( string $tool, array $args, int $user_id = 0 ): array {
		return ( new ToolExecutor( new ToolRegistry() ) )->execute( $tool, $args, $user_id ? $user_id : self::$editor_user_id );
	}

	/**
	 * Read a post for editing.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Post.
	 * @return array
	 */
	private function read( int $post_id ): array {
		return $this->call_tool(
			'get_post_content',
			[
				'post_id'  => $post_id,
				'for_edit' => true,
			]
		);
	}

	/**
	 * Plan an edit on a version of a post.
	 *
	 * @since NEXT_VERSION
	 * @param int    $post_id Post.
	 * @param string $version base_version to hand back.
	 * @param string $content The model's answer.
	 * @param array  $extra   Further arguments.
	 * @return array
	 */
	private function plan( int $post_id, string $version, string $content = "[[keep 1-4]]\n\nThe ending.", array $extra = [] ): array {
		return $this->call_tool(
			'plan_update',
			$extra + [
				'post_id'      => $post_id,
				'changes'      => 'Fixed the spelling.',
				'base_version' => $version,
				'content'      => $content,
			]
		);
	}

	/**
	 * Read a post and plan an edit that also writes an SEO title.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Post.
	 * @return array
	 */
	private function plan_with_seo_title( int $post_id ): array {
		return $this->plan(
			$post_id,
			$this->read( $post_id )['base_version'],
			"[[keep 1-4]]\n\nThe ending.",
			[
				'meta_fields' => [
					[
						'key'   => 'rank_math_title',
						'value' => 'Proposed SEO title',
					],
				],
			]
		);
	}

	/**
	 * Open the review of a plan.
	 *
	 * @since NEXT_VERSION
	 * @param array $plan Plan.
	 * @return \WP_REST_Response
	 */
	private function review( array $plan ): \WP_REST_Response {
		return $this->rest_do( 'GET', '/plume/v1/plans/' . $plan['id'] . '/preview' );
	}

	/**
	 * Approve a plan through the REST route.
	 *
	 * @since NEXT_VERSION
	 * @param array $plan Plan.
	 * @return \WP_REST_Response
	 */
	private function approve( array $plan ): \WP_REST_Response {
		return $this->rest_do( 'POST', '/plume/v1/plans/' . $plan['id'] . '/execute' );
	}

	/**
	 * The stored body of a post.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Post.
	 * @return string
	 */
	private function stored( int $post_id ): string {
		clean_post_cache( $post_id );
		return get_post( $post_id )->post_content;
	}

	/**
	 * How many plans are waiting.
	 *
	 * @since NEXT_VERSION
	 * @return int
	 */
	private function stored_plans(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_plume\\_plan\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Assert that only the last paragraph of the post changed.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Post.
	 * @return void
	 */
	private function assert_only_the_ending_changed( int $post_id ): void {
		$stored = $this->stored( $post_id );
		$this->assertStringStartsWith( self::KEPT . "\n\n", $stored );
		$this->assertStringContainsString( '<p>The ending.</p>', $stored );
		$this->assertStringNotContainsString( 'Teh ending.', $stored );
	}

	/**
	 * Read, change one paragraph, approve: everything else is stored unchanged.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_approved_edit_leaves_the_other_blocks_unchanged(): void {
		$post_id = $this->create_post();
		$read    = $this->read( $post_id );

		$this->assertStringContainsString( "=== block 5 ===\n" . self::ENDING, $read['content'] );
		$this->assertSame( 8, strlen( $read['base_version'] ) );

		$response = $this->approve( $this->plan( $post_id, $read['base_version'] ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assert_only_the_ending_changed( $post_id );
	}

	/**
	 * A script or a new iframe from the model is stripped; the one already there stays.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_new_scripts_and_iframes_are_stripped(): void {
		$post_id = $this->create_post();
		$answer  = "[[keep 1-4]]\n\n<!-- wp:html -->\n<script>alert(1)</script><iframe src=\"https://evil.example.test/\"></iframe>\n<!-- /wp:html -->";

		$this->approve( $this->plan( $post_id, $this->read( $post_id )['base_version'], $answer ) );

		$stored = $this->stored( $post_id );
		$this->assertStringContainsString( 'maps.example.test', $stored );
		$this->assertStringNotContainsString( '<script', $stored );
		$this->assertStringNotContainsString( 'evil.example.test', $stored );
	}

	/**
	 * A post saved between the read and the plan refuses the plan and keeps the newer text.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_post_saved_after_the_read_refuses_the_plan(): void {
		$post_id = $this->create_post();
		$version = $this->read( $post_id )['base_version'];
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'Newer human edit.',
			]
		);
		$before = $this->stored_plans();

		$result = $this->plan( $post_id, $version );

		$this->assertStringContainsString( 'changed since it was read', $result['error'] );
		$this->assertSame( $before, $this->stored_plans() );
		$this->assertSame( 'Newer human edit.', $this->stored( $post_id ) );
	}

	/**
	 * A plan needs the version a read gave out.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_missing_or_made_up_version_is_refused(): void {
		$post_id = $this->create_post();

		$missing = $this->call_tool(
			'plan_update',
			[
				'post_id' => $post_id,
				'changes' => 'x',
				'content' => 'New body.',
			]
		);

		$this->assertStringContainsString( 'for_edit true', $missing['error'] );
		$this->assertStringContainsString( 'for_edit true', $this->plan( $post_id, '' )['error'] );
		$this->assertStringContainsString( 'for_edit true', $this->plan( $post_id, 'deadbeef' )['error'] );
	}

	/**
	 * Someone who may read but not edit gets today's text, never the markup.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_markup_needs_the_right_to_edit(): void {
		$post_id     = $this->create_post();
		$contributor = self::factory()->user->create( [ 'role' => 'contributor' ] );

		$for_edit = $this->call_tool(
			'get_post_content',
			[
				'post_id'  => $post_id,
				'for_edit' => true,
			],
			$contributor
		);
		$plain = $this->call_tool( 'get_post_content', [ 'post_id' => $post_id ], $contributor );

		$this->assertSame( [ 'error' ], array_keys( $for_edit ) );
		$this->assertArrayNotHasKey( 'base_version', $plain );
		$this->assertStringNotContainsString( '<!--', $plain['content'] );
		$this->assertStringContainsString( 'Read our guide.', $plain['content'] );
	}

	/**
	 * The review is drawn from what approval will store, kept blocks included.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_review_shows_what_approval_stores(): void {
		$post_id = $this->create_post();
		$plan    = $this->plan( $post_id, $this->read( $post_id )['base_version'] );

		$proposed = $this->review( $plan )->get_data()['proposed'];
		$this->assertSame( 200, $this->approve( $plan )->get_status() );

		$this->assertStringContainsString( '<iframe src="https://maps.example.test/embed">', $proposed );
		$this->assertSame( $this->stored( $post_id ), $proposed );
	}

	/**
	 * With updates on "approve all" the same blocks are preserved.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_edit_applied_at_once_preserves_the_other_blocks(): void {
		ToolPermissions::set( ToolPermissions::UPDATE_POST, ToolPermissions::MODE_ALLOW );
		$post_id = $this->create_post( [ 'post_status' => 'draft' ] );

		$result = $this->plan( $post_id, $this->read( $post_id )['base_version'] );

		$this->assertSame( 'applied', $result['status'] );
		$this->assert_only_the_ending_changed( $post_id );
	}

	/**
	 * A status changed while the review is open refuses the approval; a new review allows it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_status_change_during_the_review_refuses_the_approval(): void {
		$post_id = $this->create_post( [ 'post_status' => 'draft' ] );
		$plan    = $this->plan( $post_id, $this->read( $post_id )['base_version'] );

		$review = $this->review( $plan );
		$this->assertSame( 200, $review->get_status() );
		$this->assertArrayNotHasKey( 'seen_state', $review->get_data() );
		wp_update_post(
			[
				'ID'          => $post_id,
				'post_status' => 'pending',
			]
		);
		$refused = $this->approve( $plan );

		$this->assertSame( 409, $refused->get_status() );
		$this->assertSame( 'plan_state_changed', $refused->get_data()['code'] );
		$this->assertSame( self::KEPT . "\n\n" . self::ENDING, $this->stored( $post_id ) );

		$this->review( $plan );
		$this->assertSame( 200, $this->approve( $plan )->get_status() );
		$this->assert_only_the_ending_changed( $post_id );
		$this->assertSame( 'pending', get_post_status( $post_id ) );
	}

	/**
	 * An SEO field the plan writes counts.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_changed_field_that_the_plan_writes_refuses_the_approval(): void {
		$post_id = $this->create_post();
		$plan    = $this->plan_with_seo_title( $post_id );
		$this->review( $plan );
		update_post_meta( $post_id, 'rank_math_title', 'Typed by hand' );

		$response = $this->approve( $plan );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'Typed by hand', get_post_meta( $post_id, 'rank_math_title', true ) );
		$this->assertStringContainsString( 'Teh ending.', $this->stored( $post_id ) );
	}

	/**
	 * A field or excerpt the plan does not write does not count.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_changed_field_that_the_plan_does_not_write_is_ignored(): void {
		$post_id = $this->create_post();
		$plan    = $this->plan_with_seo_title( $post_id );
		$this->review( $plan );
		update_post_meta( $post_id, '_yoast_wpseo_metadesc', 'Typed by hand' );
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_excerpt' => 'New excerpt',
			]
		);

		$this->assertSame( 200, $this->approve( $plan )->get_status() );
		$this->assertSame( 'Proposed SEO title', get_post_meta( $post_id, 'rank_math_title', true ) );
	}

	/**
	 * The review is the baseline, so a change made before it opened is not held against the plan.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_status_change_before_the_review_opens_is_accepted(): void {
		$post_id = $this->create_post( [ 'post_status' => 'draft' ] );
		$plan    = $this->plan( $post_id, $this->read( $post_id )['base_version'] );
		wp_publish_post( $post_id );

		$this->review( $plan );

		$this->assertSame( 200, $this->approve( $plan )->get_status() );
	}

	/**
	 * A plan whose review was never opened carries no baseline and is applied.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_plan_with_no_review_baseline_is_applied(): void {
		$post_id = $this->create_post( [ 'post_status' => 'draft' ] );
		$plan    = $this->plan( $post_id, $this->read( $post_id )['base_version'] );
		wp_publish_post( $post_id );

		$this->assertSame( 200, $this->approve( $plan )->get_status() );
	}
}
