<?php
/**
 * A waiting change to a post seen through the site's own front end.
 *
 * @package Plume\Tests\Integration\Chat
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Chat;

use Plume\DB\Schema;
use Plume\Modules\Chat\DraftPage;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolPermissions;
use Plume\Tools\ToolRegistry;

/**
 * The person sees their post with the change in place, and seeing it writes nothing.
 *
 * @since NEXT_VERSION
 */
class ChangeViewTest extends IntegrationTestCase {

	private const SAVED = "<!-- wp:paragraph -->\n<p>Order early.</p>\n<!-- /wp:paragraph -->";

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		Schema::create_tables();
	}

	public function set_up(): void {
		parent::set_up();
		delete_option( ToolPermissions::OPTION );
		wp_set_current_user( self::$editor_user_id );
	}

	/**
	 * A published post of the person's own.
	 *
	 * @param array<string, mixed> $args Overrides.
	 * @return int
	 */
	private function saved( array $args = [] ): int {
		return self::factory()->post->create(
			$args + [
				'post_author'  => self::$editor_user_id,
				'post_title'   => 'Ordering cakes',
				'post_content' => self::SAVED,
			]
		);
	}

	/**
	 * Stage a change as the chat does.
	 *
	 * @param int                  $post_id Post.
	 * @param array<string, mixed> $args    What to change.
	 * @return string Plan ID.
	 */
	private function stage( int $post_id, array $args = [ 'content' => "Order early.\n\nFive days notice." ] ): string {
		$plan = ( new ToolExecutor( new ToolRegistry() ) )->execute(
			'plan_update',
			$args + [
				'post_id'      => $post_id,
				'changes'      => 'Added the notice.',
				'base_version' => ToolExecutor::read_version( get_post( $post_id ) ),
			],
			get_current_user_id()
		);
		$this->assertArrayHasKey( 'id', $plan, (string) wp_json_encode( $plan ) );

		return $plan['id'];
	}

	/**
	 * @param string $plan_id Plan.
	 * @return array<string, mixed>
	 */
	private function preview( string $plan_id ): array {
		$response = $this->rest_do( 'GET', "/plume/v1/plans/{$plan_id}/preview" );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $response->get_data();
	}

	/**
	 * The address the front end would answer, built without asking whether it would.
	 *
	 * @param string $plan_id Plan.
	 * @return string
	 */
	private function address( string $plan_id ): string {
		return add_query_arg(
			[
				DraftPage::QUERY => $plan_id,
				'_wpnonce'       => wp_create_nonce( DraftPage::QUERY . '_' . $plan_id ),
			],
			home_url( '/' )
		);
	}

	/**
	 * What the front end shows at an address: the title and body of the single post, or ''.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	private function shown( string $url ): string {
		$this->go_to( $url );
		if ( ! is_single() ) {
			return '';
		}
		ob_start();
		the_content();

		return get_the_title() . "\n" . ob_get_clean();
	}

	public function test_the_post_is_drawn_with_the_change_marked_and_nothing_is_written(): void {
		$post_id = $this->saved( [ 'post_status' => 'private' ] );
		$view    = $this->preview( $this->stage(
			$post_id,
			[
				'new_title' => 'Ordering your cake',
				'content'   => "Order early.\n\nFive days notice.",
			]
		) );

		$this->assertSame( 1, $view['parts'] );
		$this->assertStringContainsString( 'post=' . $post_id, $view['edit_url'] );

		$shown = $this->shown( $view['draft_url'] );

		$this->assertStringContainsString( 'Ordering your cake', $shown );
		$this->assertStringNotContainsString( 'Private', $shown );
		$this->assertStringContainsString( 'data-plume-part="0">Five days notice.', $shown );
		clean_post_cache( $post_id );
		$this->assertSame( self::SAVED, get_post( $post_id )->post_content );
		$this->assertSame( 'Ordering cakes', get_post( $post_id )->post_title );
	}

	public function test_a_change_that_is_not_plain_writing_has_no_address_and_is_not_drawn(): void {
		$plan_id = $this->stage( $this->saved(), [ 'content' => 'Seen <span style="display:none">and not</span>.' ] );
		$view    = $this->preview( $plan_id );

		$this->assertSame( '', $view['draft_url'] );
		$this->assertNotSame( '', $view['edit_url'] );
		$this->assertSame( '', $this->shown( $this->address( $plan_id ) ) );
	}

	public function test_formatting_that_cannot_be_drawn_is_still_named_beside_the_list(): void {
		$plan_id = $this->stage( $this->saved(), [ 'content' => "<!-- wp:paragraph {\"align\":\"center\"} -->\n<p class=\"has-text-align-center\">Order early.</p>\n<!-- /wp:paragraph -->" ] );
		$view    = $this->preview( $plan_id );

		$this->assertSame( [ '', 0 ], [ $view['draft_url'], $view['parts'] ] );
		$this->assertGreaterThan( 0, $view['formatting'] );
	}

	public function test_a_post_edited_since_the_change_was_made_is_not_drawn(): void {
		$post_id = $this->saved();
		$plan_id = $this->stage( $post_id );
		$this->assertNotSame( '', $this->shown( $this->address( $plan_id ) ) );

		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'Someone else wrote this.',
			]
		);

		$this->assertSame( '', $this->shown( $this->address( $plan_id ) ) );
	}

	public function test_only_the_person_who_asked_sees_it(): void {
		$plan_id = $this->stage( $this->saved() );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertSame( '', $this->shown( $this->address( $plan_id ) ) );

		wp_set_current_user( 0 );
		$this->assertSame( '', $this->shown( $this->address( $plan_id ) ) );
	}

	public function test_a_change_that_may_no_longer_be_made_is_not_drawn(): void {
		$plan_id = $this->stage( $this->saved() );

		ToolPermissions::set( ToolPermissions::UPDATE_POST, ToolPermissions::MODE_NEVER );

		$this->assertSame( '', $this->shown( $this->address( $plan_id ) ) );
	}

	public function test_a_change_to_a_page_is_not_drawn(): void {
		$plan_id = $this->stage( $this->saved( [ 'post_type' => 'page' ] ) );

		$this->assertArrayNotHasKey( 'draft_url', $this->preview( $plan_id ) );
		$this->assertSame( '', $this->shown( $this->address( $plan_id ) ) );
	}

	public function test_the_off_switch_covers_the_address_and_the_page(): void {
		$plan_id = $this->stage( $this->saved() );
		add_filter( 'plume_draft_view_enabled', '__return_false' );

		$this->assertArrayNotHasKey( 'draft_url', $this->preview( $plan_id ) );
		$this->assertSame( '', $this->shown( $this->address( $plan_id ) ) );
	}

	/**
	 * Or the person could still apply the change they asked to have redone.
	 */
	public function test_a_later_change_to_the_same_post_replaces_the_waiting_one(): void {
		$post_id = $this->saved();
		$this->set_user_tier( self::$editor_user_id, 'free' );
		$this->mock_http_with_claude_fixture(
			[
				'content'    => '',
				'tool_calls' => [
					[
						'id'        => 'toolu_1',
						'name'      => 'plan_update',
						'arguments' => [
							'post_id'      => $post_id,
							'changes'      => 'Added the notice.',
							'base_version' => ToolExecutor::read_version( get_post( $post_id ) ),
							'content'      => "Order early.\n\nFive days notice.",
						],
					],
				],
				'usage'      => [
					'input_tokens'  => 1,
					'output_tokens' => 1,
				],
			]
		);
		$chat = (int) $this->rest_do( 'POST', '/plume/v1/conversations' )->get_data()['id'];
		$send = fn(): string => $this->rest_do( 'POST', "/plume/v1/conversations/{$chat}/messages", [ 'content' => 'Change it.' ] )->get_data()['pending_plan']['id'];

		$first  = $send();
		$second = $send();

		$this->assertNotSame( $first, $second );
		$this->assertSame( 404, $this->rest_do( 'GET', "/plume/v1/plans/{$first}/preview" )->get_status() );
		$this->assertSame( 200, $this->rest_do( 'GET', "/plume/v1/plans/{$second}/preview" )->get_status() );
	}
}
