<?php
/**
 * Integration tests: once the model has read someone else's writing, changes wait for a person.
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
 * Tests Approve all against who wrote what the tools returned.
 *
 * @since NEXT_VERSION
 */
class OthersWritingTest extends IntegrationTestCase {

	/**
	 * The person chatting, an administrator.
	 *
	 * @var int
	 */
	private static int $me;

	/**
	 * A post of theirs.
	 *
	 * @var int
	 */
	private int $mine;

	/**
	 * A post by someone else.
	 *
	 * @var int
	 */
	private int $theirs;

	/**
	 * Executor of one chat turn.
	 *
	 * @var ToolExecutor
	 */
	private ToolExecutor $executor;

	/**
	 * Create the person chatting.
	 *
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		self::$me = self::factory()->user->create( [ 'role' => 'administrator' ] );
	}

	/**
	 * Approve all, with one post of mine and one by someone else.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		update_option(
			ToolPermissions::OPTION,
			[
				ToolPermissions::CREATE_POST => ToolPermissions::MODE_ALLOW,
				ToolPermissions::SEO_META    => ToolPermissions::MODE_ALLOW,
			]
		);
		$this->mine     = self::factory()->post->create( [ 'post_title' => 'Walnut bread', 'post_author' => self::$me, 'post_status' => 'draft' ] );
		$this->theirs   = self::factory()->post->create( [ 'post_title' => 'Rye bread', 'post_author' => self::$editor_user_id, 'post_status' => 'draft' ] );
		$this->executor = new ToolExecutor( new ToolRegistry() );
	}

	/**
	 * Remove what the tests saved.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		delete_option( ToolPermissions::OPTION );
		parent::tear_down();
	}

	/**
	 * Run a tool as the person chatting.
	 *
	 * @param string              $tool Tool name.
	 * @param array<string,mixed> $args Arguments.
	 * @return array<string,mixed>
	 */
	private function run_tool( string $tool, array $args = [] ): array {
		return $this->executor->execute( $tool, $args, self::$me );
	}

	/**
	 * Ask for a new draft, which Approve all would save at once.
	 *
	 * @return array<string,mixed>
	 */
	private function new_draft(): array {
		return $this->run_tool( 'plan_post', [ 'title' => 'New post', 'content' => 'Body.' ] );
	}

	/**
	 * Reading only your own writing changes nothing.
	 *
	 * @return void
	 */
	public function test_reading_your_own_post_still_applies_at_once(): void {
		$this->run_tool( 'get_post_content', [ 'post_id' => $this->mine ] );

		$this->assertSame( 'applied', $this->new_draft()['status'] );
	}

	/**
	 * After reading another person's post the change waits, and a person can still approve it.
	 *
	 * @return void
	 */
	public function test_after_reading_someone_elses_post_the_change_waits(): void {
		$this->run_tool( 'get_post_content', [ 'post_id' => $this->theirs ] );

		$plan = $this->new_draft();

		$this->assertSame( 'pending_approval', $plan['status'] );
		$this->assertFalse( $plan['can_always_allow'], 'The list already allows it.' );

		wp_set_current_user( self::$me );
		$this->assertSame( 200, $this->rest_do( 'POST', '/plume/v1/plans/' . $plan['id'] . '/execute' )->get_status() );
	}

	/**
	 * A search that turns up another person's post counts; one that finds nothing does not.
	 *
	 * @return void
	 */
	public function test_a_search_counts_only_what_it_returns(): void {
		wp_publish_post( $this->theirs );
		$this->run_tool( 'search_posts', [ 'query' => 'no such words anywhere' ] );
		$this->assertSame( 'applied', $this->new_draft()['status'] );

		$this->run_tool( 'search_posts', [ 'query' => 'Rye' ] );
		$this->assertSame( 'pending_approval', $this->new_draft()['status'] );
	}

	/**
	 * The title of a post open in the editor reaches the model too. A new turn starts afresh.
	 *
	 * @return void
	 */
	public function test_the_post_open_in_the_editor_counts(): void {
		$this->executor->start_turn( get_post( $this->theirs ), self::$me );
		$this->assertSame( 'pending_approval', $this->new_draft()['status'] );

		$this->executor->start_turn( get_post( $this->mine ), self::$me );
		$this->assertSame( 'applied', $this->new_draft()['status'] );
	}

	/**
	 * SEO details for another person's post are written from their text, so they wait.
	 *
	 * @return void
	 */
	public function test_seo_details_for_someone_elses_post_wait(): void {
		$this->set_user_tier( self::$me, 'free' );
		$this->mock_http_with_claude_fixture(
			[
				'content' => wp_json_encode(
					[
						'meta_title'     => 'T',
						'og_description' => 'D',
						'excerpt'        => 'E',
						'alt_text'       => '',
					]
				),
				'usage'   => [ 'input_tokens' => 1, 'output_tokens' => 1 ],
			]
		);

		// Their own post first, as the details of another person's post are someone else's writing.
		$this->run_tool( 'generate_seo_meta', [ 'post_id' => $this->mine ] );
		$this->assertSame( 'E', get_post( $this->mine )->post_excerpt );

		$result = $this->run_tool( 'generate_seo_meta', [ 'post_id' => $this->theirs ] );

		$this->assertSame( 'pending_approval', $result['status'] );
		$this->assertFalse( $result['can_always_allow'] );
		$this->assertNotSame( 'E', get_post( $this->theirs )->post_excerpt );
	}

	/**
	 * A chat message sent with another person's post open leaves the change on the card.
	 *
	 * @return void
	 */
	public function test_a_message_about_someone_elses_post_leaves_the_change_on_the_card(): void {
		wp_set_current_user( self::$me );
		$this->set_user_tier( self::$me, 'free' );
		$this->mock_http_with_claude_fixture(
			[
				'content'    => '',
				'tool_calls' => [
					[
						'id'    => 'toolu_1',
						'name'  => 'plan_post',
						'arguments' => [ 'analysis' => 'Ready.', 'title' => 'From chat', 'content' => 'Body.' ],
					],
				],
				'usage'      => [ 'input_tokens' => 1, 'output_tokens' => 1 ],
			]
		);
		$chat = $this->rest_do( 'POST', '/plume/v1/conversations' )->get_data()['id'];

		$response = $this->rest_do(
			'POST',
			'/plume/v1/conversations/' . $chat . '/messages',
			[ 'content' => 'Write a follow-up.', 'context_post_id' => $this->theirs ]
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [], get_posts( [ 'title' => 'From chat', 'post_status' => 'any' ] ) );
		$this->assertSame( 'pending_approval', $response->get_data()['pending_plan']['status'] );

		// The next message has nothing open, but the earlier reply is still in front of the model.
		$next = $this->rest_do( 'POST', '/plume/v1/conversations/' . $chat . '/messages', [ 'content' => 'Yes, go on.' ] );
		$this->assertSame( 'pending_approval', $next->get_data()['pending_plan']['status'] );

		$new_chat = $this->rest_do( 'POST', '/plume/v1/conversations' )->get_data()['id'];
		$this->rest_do( 'POST', '/plume/v1/conversations/' . $new_chat . '/messages', [ 'content' => 'Write a follow-up.' ] );
		$this->assertCount( 1, get_posts( [ 'title' => 'From chat', 'post_status' => 'any' ] ) );
	}

	/**
	 * A post of their own that lists other people's posts shows their writing too.
	 *
	 * @return void
	 */
	public function test_a_post_that_lists_other_posts_counts(): void {
		wp_update_post(
			[
				'ID'           => $this->mine,
				'post_content' => wp_slash( '<!-- wp:group --><div class="wp-block-group"><!-- wp:latest-posts /--></div><!-- /wp:group -->' ),
			]
		);

		$this->run_tool( 'get_post_content', [ 'post_id' => $this->mine ] );

		$this->assertSame( 'pending_approval', $this->new_draft()['status'] );
	}
}
