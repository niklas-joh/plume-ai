<?php
/**
 * Integration tests for the preview of a pending plan.
 *
 * @package Plume\Tests\Integration\Chat
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Chat;

use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolRegistry;

/**
 * Stages a real plan, previews it through the REST route, then applies it and compares.
 *
 * @since NEXT_VERSION
 */
class PlanPreviewTest extends IntegrationTestCase {

	/**
	 * A published page with a title and some meta, one key of it protected.
	 *
	 * @since NEXT_VERSION
	 * @return int Page ID.
	 */
	private function create_page(): int {
		$page_id = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Shop',
				'post_content' => '<!-- wp:paragraph --><p>Original.</p><!-- /wp:paragraph -->',
			]
		);
		update_post_meta( $page_id, 'subtitle', 'Old subtitle' );
		update_post_meta( $page_id, '_yoast_wpseo_title', 'Old SEO title' );

		return $page_id;
	}

	/**
	 * Stage an update plan that changes the title, status and meta of a page.
	 *
	 * @since NEXT_VERSION
	 * @param int $page_id Page the plan rewrites.
	 * @return array Stored plan.
	 */
	private function stage_plan( int $page_id ): array {
		$plan = ( new ToolExecutor( new ToolRegistry() ) )->execute(
			'plan_update',
			[
				'post_id'     => $page_id,
				'changes'     => 'New title, taken offline, fields filled in.',
				'base_version' => substr( ToolExecutor::post_version( get_post( $page_id ) ), 0, ToolExecutor::READ_VERSION_LENGTH ),
				'content'     => 'Rewritten body.',
				'new_title'   => 'Our shop',
				'status'      => 'draft',
				'meta_fields' => [
					[
						'key'   => 'subtitle',
						'value' => 'New subtitle',
					],
					[
						'key'   => '_price',
						'value' => '12.50',
					],
					[
						'key'   => '_yoast_wpseo_title',
						'value' => 'New SEO title',
					],
				],
			],
			self::$editor_user_id
		);
		$this->assertArrayHasKey( 'id', $plan, $plan['error'] ?? 'The plan was not staged.' );

		return $plan;
	}

	/**
	 * Ask for the preview of a plan as a user.
	 *
	 * @since NEXT_VERSION
	 * @param array $plan    Plan to preview.
	 * @param int   $user_id User asking.
	 * @return \WP_REST_Response
	 */
	private function preview( array $plan, int $user_id ): \WP_REST_Response {
		wp_set_current_user( $user_id );
		return rest_do_request( new \WP_REST_Request( 'GET', '/plume/v1/plans/' . $plan['id'] . '/preview' ) );
	}

	/**
	 * What the preview says will change is what is stored after approval.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_preview_matches_what_approval_stores(): void {
		add_filter( 'plume_allowed_protected_meta', static fn(): array => [ '_price' ] );
		$page_id = $this->create_page();
		$plan    = $this->stage_plan( $page_id );

		$preview = $this->preview( $plan, self::$editor_user_id );

		$this->assertSame( 200, $preview->get_status() );
		$data = $preview->get_data();
		$this->assertSame( 'page', $data['post']['type'] );
		$this->assertSame( get_post( $page_id )->post_content, $data['post']['content'] );
		$this->assertSame(
			[ 'post_status', 'post_title', 'subtitle', '_price' ],
			array_column( $data['changes'], 'key' )
		);
		$this->assertSame( [ '_yoast_wpseo_title' ], array_column( $data['skipped'], 'key' ) );
		$this->assertSame( [ 'site' ], array_column( $data['skipped'], 'reason' ) );
		$this->assertSame( 'publish', get_post_status( $page_id ), 'A preview writes nothing.' );

		$execute = rest_do_request( new \WP_REST_Request( 'POST', '/plume/v1/plans/' . $plan['id'] . '/execute' ) );

		$this->assertSame( 200, $execute->get_status() );
		clean_post_cache( $page_id );
		$page = get_post( $page_id );
		foreach ( $data['changes'] as $change ) {
			$stored = match ( $change['field'] ) {
				'status' => $page->post_status,
				'title'  => html_entity_decode( $page->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				default  => get_post_meta( $page_id, $change['key'], true ),
			};
			$this->assertSame( $change['proposed'], $stored, $change['key'] );
		}
		$this->assertSame( 'Old SEO title', get_post_meta( $page_id, '_yoast_wpseo_title', true ), 'A skipped key is left as it was.' );
	}

	/**
	 * A plan belongs to the person it was made for.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_another_users_plan_is_not_found(): void {
		$plan  = $this->stage_plan( $this->create_page() );
		$other = self::factory()->user->create( [ 'role' => 'editor' ] );

		$response = $this->preview( $plan, $other );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'plan_not_found', $response->as_error()->get_error_code() );
	}
}
