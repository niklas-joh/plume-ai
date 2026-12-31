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
use Plume\Tools\UnseenBlocks;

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
	 * A block the site draws from its settings has no words for the review to compare, so the
	 * preview names it where it sits, and approving stores the block, not the line.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_blocks_the_review_cannot_show_are_named_in_the_preview_only(): void {
		$page_id = self::factory()->post->create(
			[
				'post_status'  => 'draft',
				'post_content' => '<!-- wp:paragraph --><p>Original.</p><!-- /wp:paragraph -->',
			]
		);
		$pattern = self::factory()->post->create(
			[
				'post_type'  => 'wp_block',
				'post_title' => 'Opening times',
			]
		);
		$added   = '<!-- wp:latest-posts /-->'
			. '<!-- wp:block {"ref":' . $pattern . '} /-->'
			. '<!-- wp:columns --><div class="wp-block-columns"><!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:rss {"feedURL":"https://elsewhere.example/feed"} /-->'
			. '</div><!-- /wp:column --></div><!-- /wp:columns -->';
		$plan    = ( new ToolExecutor( new ToolRegistry() ) )->execute(
			'plan_update',
			[
				'post_id'      => $page_id,
				'changes'      => 'Added blocks.',
				'base_version' => substr( ToolExecutor::post_version( get_post( $page_id ) ), 0, ToolExecutor::READ_VERSION_LENGTH ),
				'content'      => "[[keep 1]]\n\n" . $added,
			],
			self::$editor_user_id
		);
		$this->assertArrayHasKey( 'id', $plan, $plan['error'] ?? 'The plan was not staged.' );

		$data = $this->preview( $plan, self::$editor_user_id )->get_data();

		$this->assertStringContainsString( '[Latest Posts block]', $data['proposed'] );
		$this->assertStringContainsString( 'Opening times (' . $pattern . ')]', $data['proposed'] );
		$this->assertStringContainsString( '[RSS block: feedURL: https://elsewhere.example/feed]', $data['proposed'] );
		$this->assertStringNotContainsString( 'plume-unseen', $data['post']['content'] );

		$request = new \WP_REST_Request( 'POST', '/plume/v1/plans/' . $plan['id'] . '/execute' );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		clean_post_cache( $page_id );
		$saved = get_post( $page_id )->post_content;
		$this->assertStringContainsString( '<!-- wp:latest-posts /-->', $saved );
		$this->assertStringNotContainsString( 'plume-unseen', $saved );
		// What the editor is given to put in place is what approving stores.
		$this->assertSame( $saved, $data['saves'] );
	}

	/**
	 * The title is listed decoded, for reading. The editor is given the one approving stores, so
	 * words written as entities never become markup there.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_editor_gets_the_title_as_approving_stores_it(): void {
		$page_id = self::factory()->post->create(
			[
				'post_status'  => 'draft',
				'post_content' => '<!-- wp:paragraph --><p>Original.</p><!-- /wp:paragraph -->',
			]
		);
		$plan    = ( new ToolExecutor( new ToolRegistry() ) )->execute(
			'plan_update',
			[
				'post_id'      => $page_id,
				'changes'      => 'New title.',
				'base_version' => substr( ToolExecutor::post_version( get_post( $page_id ) ), 0, ToolExecutor::READ_VERSION_LENGTH ),
				'content'      => '[[keep 1]]',
				'new_title'    => 'Come by &lt;img src=x&gt;',
			],
			self::$editor_user_id
		);
		$this->assertArrayHasKey( 'id', $plan, $plan['error'] ?? 'The plan was not staged.' );

		$data = $this->preview( $plan, self::$editor_user_id )->get_data();

		$this->assertSame( 'Come by &lt;img src=x&gt;', $data['saves_title'] );
		$request = new \WP_REST_Request( 'POST', '/plume/v1/plans/' . $plan['id'] . '/execute' );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		clean_post_cache( $page_id );
		$this->assertSame( get_post( $page_id )->post_title, $data['saves_title'] );
	}

	/**
	 * A post saved once has no copy of its words, and the editor's autosave would write over them.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_post_is_kept_as_a_revision_before_the_editor_takes_a_change(): void {
		$post_id = self::factory()->post->create(
			[
				'post_status'  => 'draft',
				'post_content' => '<!-- wp:paragraph --><p>Original.</p><!-- /wp:paragraph -->',
			]
		);
		$plan    = ( new ToolExecutor( new ToolRegistry() ) )->execute(
			'plan_update',
			[
				'post_id'      => $post_id,
				'changes'      => 'New words.',
				'base_version' => substr( ToolExecutor::post_version( get_post( $post_id ) ), 0, ToolExecutor::READ_VERSION_LENGTH ),
				'content'      => 'New words.',
			],
			self::$editor_user_id
		);

		$this->preview( $plan, self::$editor_user_id );
		$this->assertSame( [], wp_get_post_revisions( $post_id ) );

		$request = new \WP_REST_Request( 'POST', '/plume/v1/plans/' . $plan['id'] . '/preview' );
		$request->set_param( 'keep', true );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );

		$this->assertSame(
			[ '<!-- wp:paragraph --><p>Original.</p><!-- /wp:paragraph -->' ],
			array_values( wp_list_pluck( wp_get_post_revisions( $post_id ), 'post_content' ) )
		);
	}

	/**
	 * What a block's HTML does not say is named too: a custom field filling it, and an address
	 * that is only in its settings. Ordinary writing, embeds and pictures are left alone.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_only_blocks_whose_html_does_not_say_it_all_are_named(): void {
		$plain = '<!-- wp:paragraph --><p>Words.</p><!-- /wp:paragraph -->'
			. '<!-- wp:embed {"url":"https://video.example/a?b=1&c=2"} --><figure class="wp-block-embed"><div class="wp-block-embed__wrapper">'
			. 'https://video.example/a?b=1&amp;c=2</div></figure><!-- /wp:embed -->';
		$this->assertSame( $plain, UnseenBlocks::named( $plain ) );

		$bound = '<!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"core/post-meta","args":{"key":"note"}}}}} --><p>Shown.</p><!-- /wp:paragraph -->';
		$this->assertStringContainsString( '[Paragraph block: metadata:', UnseenBlocks::named( $bound ) );

		$background = '<!-- wp:group {"style":{"background":{"backgroundImage":{"url":"https://elsewhere.example/a.png"}}}} -->'
			. '<div class="wp-block-group"><!-- wp:paragraph --><p>Words.</p><!-- /wp:paragraph --></div><!-- /wp:group -->';
		$this->assertStringContainsString( 'https://elsewhere.example/a.png', wp_strip_all_tags( UnseenBlocks::named( $background ) ) );

		// An entity in a setting is shown as written, not turned into a character nobody sees.
		$unknown = '<!-- wp:acme/widget {"id":"7\\u0026#8238;"} --><div>Loading</div><!-- /wp:acme/widget -->';
		$this->assertStringContainsString( '[acme/widget block: id: 7&amp;#8238;]', UnseenBlocks::named( $unknown ) );
	}

	/**
	 * A block's number can be any post's, so only a pattern the person may read gives its title.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_title_is_named_only_for_a_pattern_the_person_may_read(): void {
		$private = self::factory()->post->create(
			[
				'post_status' => 'private',
				'post_title'  => 'Not for you',
				'post_author' => self::$editor_user_id,
			]
		);
		$pattern = self::factory()->post->create(
			[
				'post_type'  => 'wp_block',
				'post_title' => "Baker's hours & prices",
			]
		);
		// Readable but no pattern, and a pattern but not readable.
		$article = self::factory()->post->create( [ 'post_title' => 'An article' ] );
		$hidden  = self::factory()->post->create(
			[
				'post_type'   => 'wp_block',
				'post_status' => 'private',
				'post_title'  => 'Hidden pattern',
				'post_author' => self::$editor_user_id,
			]
		);
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'contributor' ] ) );

		$content = '';
		foreach ( [ $private, $pattern, $article, $hidden ] as $id ) {
			$content .= '<!-- wp:block {"ref":' . $id . '} /-->';
		}
		$named = UnseenBlocks::named( $content );

		$this->assertStringNotContainsString( 'Not for you', $named );
		$this->assertStringContainsString( ": {$private}]", $named );
		$this->assertStringNotContainsString( 'An article', $named );
		$this->assertStringContainsString( ": {$article}]", $named );
		$this->assertStringNotContainsString( 'Hidden pattern', $named );
		$this->assertStringContainsString( ": {$hidden}]", $named );
		$this->assertStringContainsString( "Baker&#039;s hours &amp; prices ({$pattern})]", $named );
	}

	/**
	 * A line says what the review does not show already, and no more.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_line_leaves_out_looks_and_long_writing_already_shown(): void {
		$faq = '<!-- wp:acme/faq {"className":"is-wide","count":2,"items":[{"question":"Do you deliver on Sundays as well?"}],"source":"https://elsewhere.example/faq"} -->'
			. '<div><h3>Do you deliver on Sundays as well?</h3></div><!-- /wp:acme/faq -->';

		$this->assertStringContainsString(
			'<p class="plume-unseen">[acme/faq block: count: 2, source: https://elsewhere.example/faq]</p>',
			UnseenBlocks::named( $faq )
		);

		// A link inside writing that is also shown is still an address the review lacks.
		$linked = '<!-- wp:acme/note {"text":"Read our full opening hours \\u003ca href=\\u0022https://elsewhere.example/x\\u0022\\u003ehere\\u003c/a\\u003e"} -->'
			. '<div>Read our full opening hours here</div><!-- /wp:acme/note -->';

		$this->assertStringContainsString( 'https://elsewhere.example/x', UnseenBlocks::named( $linked ) );
	}

	/**
	 * A picture that is only a background, or the post's own, is not on the review's screen.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_pictures_the_review_does_not_draw_from_a_block_are_named(): void {
		$parallax = '<!-- wp:cover {"url":"https://elsewhere.example/b.png","hasParallax":true} -->'
			. '<div class="wp-block-cover has-parallax"><div style="background-image:url(https://elsewhere.example/b.png)"></div></div><!-- /wp:cover -->';
		$featured = '<!-- wp:cover {"useFeaturedImage":true} --><div class="wp-block-cover"></div><!-- /wp:cover -->';

		$this->assertStringContainsString( 'url: https://elsewhere.example/b.png', wp_strip_all_tags( UnseenBlocks::named( $parallax ) ) );
		$this->assertStringContainsString( 'useFeaturedImage: true', UnseenBlocks::named( $featured ) );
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
