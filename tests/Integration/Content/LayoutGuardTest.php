<?php
/**
 * Integration tests for keeping designed pages safe from chat rewrites.
 *
 * @package Plume\Tests\Integration\Content
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Content;

use Plume\Content\BlockSerializer;
use Plume\Modules\Seo\SeoModule;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\PlanApplier;
use Plume\Tools\PostWriter;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolRegistry;

/**
 * Chat rewrites a body as plain text, so it must leave alone what text cannot rebuild.
 *
 * @since NEXT_VERSION
 */
class LayoutGuardTest extends IntegrationTestCase {

	/** A designed page: a cover with a button inside columns. */
	private const DESIGNED = '<!-- wp:columns --><div class="wp-block-columns"><!-- wp:column --><div class="wp-block-column">'
		. '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link" href="/book">Book</a></div><!-- /wp:button --></div><!-- /wp:buttons -->'
		. '</div><!-- /wp:column --></div><!-- /wp:columns -->';

	/** An ordinary post: text, a list, a quote and an image. */
	private const ORDINARY = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Title</h2>\n<!-- /wp:heading -->\n\n"
		. "<!-- wp:paragraph -->\n<p>Hello world.</p>\n<!-- /wp:paragraph -->\n\n"
		. "<!-- wp:list -->\n<ul class=\"wp-block-list\"><!-- wp:list-item -->\n<li>One</li>\n<!-- /wp:list-item --></ul>\n<!-- /wp:list -->\n\n"
		. "<!-- wp:quote -->\n<blockquote class=\"wp-block-quote\"><!-- wp:paragraph -->\n<p>Quoted.</p>\n<!-- /wp:paragraph --></blockquote>\n<!-- /wp:quote -->\n\n"
		. "<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"https://example.org/a.png\" alt=\"\"/></figure>\n<!-- /wp:image -->";

	/**
	 * Act as the shared editor, who may edit pages and posts.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( self::$editor_user_id );
	}

	/**
	 * A rewrite of a designed page is declined with a reason, and nothing is written.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_designed_page_is_not_rewritten(): void {
		$post_id = $this->make_post( self::DESIGNED );
		$before  = get_post( $post_id )->post_content;

		$result = $this->plan_update( $post_id );

		$this->assertStringContainsString( 'layout', $result['error'] ?? '' );
		$this->assertSame( $before, get_post( $post_id )->post_content );
	}

	/**
	 * Every page builder's own marker is enough, even when the body looks like plain text.
	 *
	 * @since NEXT_VERSION
	 * @dataProvider builder_markers
	 * @param array<string, string> $meta    Meta the builder stores.
	 * @param string                $builder Name the reason must give.
	 * @return void
	 */
	public function test_a_page_builder_page_is_not_rewritten( array $meta, string $builder ): void {
		$post_id = $this->make_post( self::ORDINARY );
		foreach ( $meta as $key => $value ) {
			update_post_meta( $post_id, $key, $value );
		}

		$result = $this->plan_update( $post_id );

		$this->assertStringContainsString( $builder, $result['error'] ?? '' );
	}

	/**
	 * One case per marker.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array{0: array<string, string>, 1: string}>
	 */
	public static function builder_markers(): array {
		return [
			'Elementor'      => [ [ '_elementor_edit_mode' => 'builder' ], 'Elementor' ],
			'Beaver Builder' => [ [ '_fl_builder_enabled' => '1' ], 'Beaver Builder' ],
			'SiteOrigin'     => [ [ 'panels_data' => 'x' ], 'SiteOrigin' ],
			'Brizy'          => [ [ 'brizy_enabled' => '1' ], 'Brizy' ],
			'Divi'           => [ [ '_et_pb_use_builder' => 'on' ], 'Divi' ],
			'WPBakery'       => [ [ '_wpb_vc_js_status' => 'true' ], 'WPBakery' ],
			'Bricks'         => [ [ '_bricks_page_content_2' => 'x' ], 'Bricks' ],
			'Oxygen'         => [ [ 'ct_builder_shortcodes' => 'x' ], 'Oxygen' ],
			'Breakdance'     => [ [ '_breakdance_data' => 'x' ], 'Breakdance' ],
		];
	}

	/**
	 * A page switched back to the WordPress editor is editable again.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_page_handed_back_to_wordpress_can_be_rewritten(): void {
		$post_id = $this->make_post( self::ORDINARY );
		update_post_meta( $post_id, '_elementor_edit_mode', '' );
		update_post_meta( $post_id, '_et_pb_use_builder', 'off' );
		update_post_meta( $post_id, '_bricks_page_content_2', 'x' );
		update_post_meta( $post_id, '_bricks_editor_mode', 'wordpress' );

		$this->assertSame( 'pending_approval', $this->plan_update( $post_id )['status'] ?? '' );
	}

	/**
	 * Bodies of text, images and simple blocks, classic or block based, are still rewritten.
	 *
	 * @since NEXT_VERSION
	 * @dataProvider rewritable_bodies
	 * @param string $content Stored body.
	 * @return void
	 */
	public function test_an_ordinary_body_can_be_rewritten( string $content ): void {
		$this->assertSame( 'pending_approval', $this->plan_update( $this->make_post( $content ) )['status'] ?? '' );
	}

	/**
	 * Bodies chat may rewrite.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array{0: string}>
	 */
	public static function rewritable_bodies(): array {
		$converted = ( new BlockSerializer() )->serialise( '<h3>A</h3><p>B</p><ul><li>C</li></ul><ol><li>D</li></ol><blockquote><p>E</p></blockquote><pre><code>F</code></pre><hr><table><tbody><tr><td>G</td></tr></tbody></table>' );

		return [
			'text, list, quote and image' => [ self::ORDINARY ],
			'what chat itself writes'     => [ $converted ],
			'classic'                     => [ "Hello world.\n\n<strong>More</strong>" ],
			'an old embed block'          => [ "<!-- wp:core-embed/youtube -->\n<figure class=\"wp-block-embed\">https://youtu.be/x</figure>\n<!-- /wp:core-embed/youtube -->" ],
			'a quoted builder shortcode'  => [ "<!-- wp:code -->\n<pre class=\"wp-block-code\"><code>[vc_row][/vc_row]</code></pre>\n<!-- /wp:code -->" ],
			'empty'                       => [ '' ],
		];
	}

	/**
	 * Anything text cannot rebuild declines, also when it sits inside a simple block.
	 *
	 * @since NEXT_VERSION
	 * @dataProvider protected_bodies
	 * @param string $content Stored body.
	 * @param string $reason  Words the refusal must hold.
	 * @return void
	 */
	public function test_a_body_text_cannot_rebuild_is_not_rewritten( string $content, string $reason = 'layout' ): void {
		$this->assertStringContainsString( $reason, $this->plan_update( $this->make_post( $content ) )['error'] ?? '' );
	}

	/**
	 * Bodies chat must leave alone.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array{0: string, 1?: string}>
	 */
	public static function protected_bodies(): array {
		return [
			'group'             => [ '<!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p>A</p><!-- /wp:paragraph --></div><!-- /wp:group -->' ],
			'cover'             => [ '<!-- wp:cover --><div class="wp-block-cover"></div><!-- /wp:cover -->' ],
			'synced pattern'    => [ '<!-- wp:block {"ref":1} /-->' ],
			'custom HTML'       => [ '<!-- wp:html --><div class="grid">A</div><!-- /wp:html -->' ],
			'third party block' => [ '<!-- wp:acme/form /-->' ],
			'nested in a quote' => [ '<!-- wp:quote --><blockquote class="wp-block-quote">' . self::DESIGNED . '</blockquote><!-- /wp:quote -->' ],
			'WPBakery content'  => [ '[vc_row][vc_column]Hello[/vc_column][/vc_row]', 'WPBakery' ],
			'Divi content'      => [ '[et_pb_section][et_pb_row][/et_pb_row][/et_pb_section]', 'Divi' ],
			'Avada content'     => [ '[fusion_builder_container][fusion_builder_row][/fusion_builder_row][/fusion_builder_container]', 'Avada Builder' ],
		];
	}

	/**
	 * A plan made earlier cannot be approved once a builder has taken the page over.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_approval_is_refused_once_a_builder_takes_the_page(): void {
		$post_id = $this->make_post( self::ORDINARY );
		$before  = get_post( $post_id )->post_content;
		$pending = $this->plan_update( $post_id );
		$plan    = get_transient( ToolExecutor::plan_transient_key( self::$editor_user_id, $pending['id'] ) );

		update_post_meta( $post_id, '_elementor_edit_mode', 'builder' );
		$result = ( new PlanApplier( new PostWriter( new ToolRegistry() ) ) )->apply( $plan, self::$editor_user_id );

		$this->assertStringContainsString( 'Elementor', $result['error'] ?? '' );
		clean_post_cache( $post_id );
		$this->assertSame( $before, get_post( $post_id )->post_content );
	}

	/**
	 * The filter is the way to switch the protection off.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_filter_switches_the_protection_off(): void {
		$post_id = $this->make_post( self::DESIGNED );
		add_filter( 'plume_protect_page_layout', '__return_false' );

		$this->assertSame( 'pending_approval', $this->plan_update( $post_id )['status'] ?? '' );
	}

	/**
	 * Reading a designed page tells the model not to rewrite it; reading a post does not.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_reading_a_designed_page_says_it_cannot_be_rewritten(): void {
		$executor            = new ToolExecutor( new ToolRegistry() );
		$designed            = $executor->execute( 'get_post_content', [ 'post_id' => $this->make_post( self::DESIGNED ) ], self::$editor_user_id );
		$ordinary            = $executor->execute( 'get_post_content', [ 'post_id' => $this->make_post( self::ORDINARY ) ], self::$editor_user_id );
		$designed_subscriber = $executor->execute( 'get_post_content', [ 'post_id' => $this->make_post( self::DESIGNED ) ], self::$subscriber_user_id );

		$this->assertStringContainsString( 'plan_update', $designed['editing_note'] ?? '' );
		$this->assertArrayNotHasKey( 'editing_note', $ordinary );
		$this->assertArrayNotHasKey( 'editing_note', $designed_subscriber );
	}

	/**
	 * A designed page is read as text even when asked for an edit, so no markup is paid for.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_designed_page_read_for_an_edit_gives_no_blocks(): void {
		$result = ( new ToolExecutor( new ToolRegistry() ) )->execute(
			'get_post_content',
			[
				'post_id'  => $this->make_post( self::DESIGNED ),
				'for_edit' => true,
			],
			self::$editor_user_id
		);

		$this->assertArrayNotHasKey( 'base_version', $result );
		$this->assertStringNotContainsString( '<!--', $result['content'] );
		$this->assertStringContainsString( 'plan_update', $result['editing_note'] ?? '' );
	}

	/**
	 * Chat sends a page with blocks to the page's own box, through either update tool, and stages nothing.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_chat_never_rewrites_a_page_with_blocks(): void {
		$post_id = $this->make_post( self::ORDINARY );
		$before  = get_post( $post_id )->post_content;

		foreach ( [ 'plan_update', 'submit_post_content' ] as $tool ) {
			$result = $this->rewrite( $post_id, $tool, 'Please redo my page.' );

			$this->assertSame( 'open_page', $result['status'] ?? '', $tool );
			$this->assertSame( $post_id, $result['post_id'] ?? 0, $tool );
			$this->assertArrayNotHasKey( 'id', $result, $tool );
		}
		$this->assertSame( $before, get_post( $post_id )->post_content );
	}

	/**
	 * The content type decides: a post with the same body is still staged for review.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_chat_still_stages_a_rewrite_of_a_post(): void {
		$post_id = $this->make_post( self::ORDINARY );
		wp_update_post(
			[
				'ID'        => $post_id,
				'post_type' => 'post',
			]
		);

		$this->assertSame( 'pending_approval', $this->rewrite( $post_id, 'plan_update', 'Please redo my post.' )['status'] ?? '' );
	}

	/**
	 * A page the change box is not offered on has no other place to be changed, so chat stages it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_chat_stages_a_page_the_change_box_is_not_offered_on(): void {
		$classic = $this->make_post( "Hello world.\n\n<strong>More</strong>" );
		$this->assertSame( 'pending_approval', $this->rewrite( $classic, 'plan_update', 'Please redo my page.' )['status'] ?? '' );

		add_filter( 'plume_page_editing_enabled', '__return_false' );
		$this->assertSame( 'pending_approval', $this->rewrite( $this->make_post( self::ORDINARY ), 'plan_update', 'Please redo my page.' )['status'] ?? '' );
	}

	/**
	 * Reading a page in chat names the two page routes; a new version only where it would keep what is there.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_reading_a_page_in_chat_names_the_page_routes(): void {
		$plain = $this->make_post( self::ORDINARY );
		$video = $this->make_post( self::ORDINARY . "\n\n<!-- wp:video -->\n<figure class=\"wp-block-video\"></figure>\n<!-- /wp:video -->" );
		$empty = $this->make_post( "<!-- wp:separator -->\n<hr class=\"wp-block-separator\"/>\n<!-- /wp:separator -->" );
		$read  = fn( int $post_id ): string => ( new ToolExecutor( new ToolRegistry() ) )->execute( 'get_post_content', [ 'post_id' => $post_id ], self::$editor_user_id, '', 'Please redo my page.' )['editing_note'] ?? '';

		foreach ( [ $plain, $this->make_post( self::DESIGNED ) ] as $post_id ) {
			$this->assertStringContainsString( 'plan_update', $read( $post_id ) );
			$this->assertStringContainsString( 'from_page set to ' . $post_id, $read( $post_id ) );
			$this->assertStringContainsString( 'custom fields cannot be changed from chat', $read( $post_id ) );
		}
		foreach ( [ $video, $empty ] as $post_id ) {
			$this->assertStringContainsString( 'plan_update', $read( $post_id ) );
			$this->assertStringNotContainsString( 'plan_page', $read( $post_id ) );
		}
	}

	/**
	 * The first change to a post with no revisions keeps the original as one.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_original_body_is_kept_as_a_revision(): void {
		$post_id = $this->make_post( self::ORDINARY );
		$before  = get_post( $post_id )->post_content;
		$this->assertSame( [], wp_get_post_revisions( $post_id ) );

		( new PostWriter( new ToolRegistry() ) )->update(
			[
				'post_id' => $post_id,
				'content' => 'New text.',
			],
			self::$editor_user_id
		);

		$this->assertContains( $before, wp_list_pluck( wp_get_post_revisions( $post_id ), 'post_content' ) );
	}

	/**
	 * Writing an SEO excerpt keeps the excerpt it replaces as a revision.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_original_excerpt_is_kept_as_a_revision(): void {
		$post_id = $this->make_post( self::ORDINARY, 'Old excerpt.' );

		SeoModule::apply_for_post( $post_id, [ 'excerpt' => 'New excerpt.' ], self::$editor_user_id );

		$this->assertContains( 'Old excerpt.', wp_list_pluck( wp_get_post_revisions( $post_id ), 'post_excerpt' ) );
	}

	/**
	 * A published page with the given body and no revisions.
	 *
	 * @since NEXT_VERSION
	 * @param string $content Body.
	 * @param string $excerpt Excerpt.
	 * @return int
	 */
	private function make_post( string $content, string $excerpt = '' ): int {
		// wp_insert_post() unslashes, and KSES would rewrite fixtures for this user.
		kses_remove_filters();
		$post_id = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'A page',
				'post_content' => wp_slash( $content ),
				'post_excerpt' => $excerpt,
			]
		);
		kses_init();

		return $post_id;
	}

	/**
	 * Ask for a rewrite of the body, as a background run does.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Post to rewrite.
	 * @return array
	 */
	private function plan_update( int $post_id ): array {
		return $this->rewrite( $post_id, 'plan_update', '' );
	}

	/**
	 * Ask for a rewrite of the body with one of the two update tools.
	 *
	 * @since NEXT_VERSION
	 * @param int    $post_id Post to rewrite.
	 * @param string $tool    Tool name.
	 * @param string $request What the person typed in the chat, or '' outside it.
	 * @return array
	 */
	private function rewrite( int $post_id, string $tool, string $request ): array {
		return ( new ToolExecutor( new ToolRegistry() ) )->execute(
			$tool,
			[
				'post_id'      => $post_id,
				'changes'      => 'Rewrite it.',
				// What a read for an edit would have given out.
				'base_version' => substr( ToolExecutor::post_version( get_post( $post_id ) ), 0, ToolExecutor::READ_VERSION_LENGTH ),
				'content'      => "## New heading\n\nNew text.",
			],
			self::$editor_user_id,
			'',
			$request
		);
	}
}
