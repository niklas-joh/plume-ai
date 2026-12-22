<?php
/**
 * Integration tests for refusing an update plan whose post changed after the plan was made.
 *
 * @package Plume\Tests\Integration\Chat
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Chat;

use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolRegistry;

/**
 * Stages a real update plan with the tools, then approves it through the real REST route.
 *
 * @since NEXT_VERSION
 */
class StalePlanTest extends IntegrationTestCase {

	/**
	 * Stage an update plan for a post, the way the chat does in one tool call.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Post the plan rewrites.
	 * @return array Stored plan.
	 */
	private function stage_update_plan( int $post_id ): array {
		$executor = new ToolExecutor( new ToolRegistry() );
		return $executor->execute( 'plan_update', [ 'post_id' => $post_id, 'changes' => 'Tighter intro', 'base_version' => substr( ToolExecutor::post_version( get_post( $post_id ) ), 0, ToolExecutor::READ_VERSION_LENGTH ), 'content' => 'Rewritten body.' ], self::$editor_user_id );
	}

	/**
	 * Approve a plan through the REST route as the editor.
	 *
	 * @since NEXT_VERSION
	 * @param array $plan Plan to approve.
	 * @return \WP_REST_Response
	 */
	private function approve( array $plan ): \WP_REST_Response {
		wp_set_current_user( self::$editor_user_id );
		return rest_do_request( new \WP_REST_Request( 'POST', '/plume/v1/plans/' . $plan['id'] . '/execute' ) );
	}

	/**
	 * An unchanged post takes the rewrite.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_unchanged_post_is_updated(): void {
		$post_id = self::factory()->post->create( [ 'post_content' => 'Original.' ] );

		$response = $this->approve( $this->stage_update_plan( $post_id ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( 'Rewritten body.', get_post( $post_id )->post_content );
	}

	/**
	 * A post edited after the plan is left as it is, with a 409 and a message that says what to do.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_post_edited_since_the_plan_is_refused_and_keeps_the_newer_edit(): void {
		$post_id = self::factory()->post->create( [ 'post_content' => 'Original.' ] );
		$plan    = $this->stage_update_plan( $post_id );
		wp_update_post( [ 'ID' => $post_id, 'post_content' => 'Newer human edit.' ] );

		$response = $this->approve( $plan );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'plan_stale', $response->get_data()['code'] );
		$this->assertSame( 'Newer human edit.', get_post( $post_id )->post_content );
	}

	/**
	 * Something else changing on the post, such as the excerpt the assistant writes for SEO, does not make the plan stale.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_change_to_the_excerpt_does_not_make_the_plan_stale(): void {
		$post_id = self::factory()->post->create( [ 'post_content' => 'Original.' ] );
		$plan    = $this->stage_update_plan( $post_id );
		wp_update_post( [ 'ID' => $post_id, 'post_excerpt' => 'Written for SEO.' ] );
		update_post_meta( $post_id, 'rank_math_title', 'An SEO title' );

		$response = $this->approve( $plan );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * A trashed post is refused.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_trashed_post_is_refused(): void {
		$post_id = self::factory()->post->create();
		$plan    = $this->stage_update_plan( $post_id );
		wp_trash_post( $post_id );

		$response = $this->approve( $plan );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'plan_post_gone', $response->get_data()['code'] );
	}

	/**
	 * A plan that creates a post has nothing to compare and is not affected.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_create_plan_is_not_affected(): void {
		$plan = ( new ToolExecutor( new ToolRegistry() ) )->execute( 'plan_post', [ 'title' => 'Fresh', 'content' => 'Body.' ], self::$editor_user_id );

		$this->assertSame( 200, $this->approve( $plan )->get_status() );
	}
}
