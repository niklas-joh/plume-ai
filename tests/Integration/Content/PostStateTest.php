<?php
/**
 * Integration tests for PostState, which tells Chat what a post still lacks.
 *
 * @package Plume\Tests\Integration\Content
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Content;

use Plume\Content\PostState;
use Plume\Settings\ProviderSettings;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * State read from real posts, meta and theme support.
 *
 * @since NEXT_VERSION
 */
class PostStateTest extends IntegrationTestCase {

	/**
	 * Start with no posts, and a theme that shows featured images.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		add_theme_support( 'post-thumbnails' );

		global $wpdb;
		// Inside the per-test transaction, so the default install content comes back afterwards.
		$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_type IN ( 'post', 'page' )" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_flush();
		wp_set_current_user( self::$editor_user_id );
	}

	/**
	 * A post's state as the editor sees it.
	 *
	 * @param array<string,mixed> $args Post fields.
	 * @return array{post_status:string,needs:string[],rewritable:bool}
	 */
	private function state( array $args = [] ): array {
		$post = self::factory()->post->create_and_get( $args );
		return ( new PostState( self::$editor_user_id ) )->of( $post );
	}

	/**
	 * A draft with no SEO details and no link asks for both once there is a post to link to.
	 *
	 * @return void
	 */
	public function test_a_bare_draft_lacks_seo_details_and_links(): void {
		self::factory()->post->create();

		$state = $this->state(
			[
				'post_status'  => 'draft',
				'post_content' => '<!-- wp:paragraph --><p>Plain words.</p><!-- /wp:paragraph -->',
			]
		);

		$this->assertSame( 'draft', $state['post_status'] );
		$this->assertContains( 'seo', $state['needs'] );
		$this->assertContains( 'links', $state['needs'] );
		$this->assertTrue( $state['rewritable'] );
	}

	/**
	 * Both SEO fields must be filled, in the keys the page reads (Plume's own with no SEO plugin).
	 *
	 * @return void
	 */
	public function test_seo_details_count_only_when_both_are_filled(): void {
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, '_plume_seo_title', 'A title' );
		$state = new PostState( self::$editor_user_id );

		$this->assertContains( 'seo', $state->of( get_post( $post_id ) )['needs'], 'A description is still missing.' );

		update_post_meta( $post_id, '_plume_seo_description', 'A description' );

		$this->assertNotContains( 'seo', ( new PostState( self::$editor_user_id ) )->of( get_post( $post_id ) )['needs'] );
	}

	/**
	 * A body that holds more than text is not offered a rewrite, which could lose it.
	 *
	 * @dataProvider more_than_text
	 *
	 * @param string $content Post content.
	 * @return void
	 */
	public function test_no_rewrite_is_offered_for_more_than_text( string $content ): void {
		self::factory()->post->create();

		$state = $this->state( [ 'post_content' => $content ] );

		$this->assertFalse( $state['rewritable'] );
		$this->assertNotContains( 'links', $state['needs'] );
	}

	/**
	 * Bodies a plain-text read would lose something from.
	 *
	 * @return array<string, array{0:string}>
	 */
	public static function more_than_text(): array {
		return [
			'a link'      => [ '<p><a href="https://elsewhere.example/">Read</a></p>' ],
			'a picture'   => [ '<p><img src="https://elsewhere.example/a.jpg" alt=""></p>' ],
			'a table'     => [ '<table><tbody><tr><td>One</td></tr></tbody></table>' ],
			'an embed'    => [ '<!-- wp:embed {"url":"https://elsewhere.example/v"} /-->' ],
			'a shortcode' => [ '<p>[gallery ids="1,2"]</p>' ],
			'a bare link' => [ "Watch this.\n\nhttps://elsewhere.example/v\n\nThen bake." ],
			'a bare link in a paragraph' => [ '<p>https://elsewhere.example/v</p>' ],
		];
	}

	/**
	 * Square brackets that are not a shortcode are ordinary words.
	 *
	 * @return void
	 */
	public function test_square_brackets_in_text_are_not_a_shortcode(): void {
		$this->assertTrue( $this->state( [ 'post_content' => '<p>Bake [about] ten.</p>' ] )['rewritable'] );
	}

	/**
	 * Nothing to link to, so links are not asked for.
	 *
	 * @return void
	 */
	public function test_links_are_not_asked_for_without_another_published_post(): void {
		$this->assertNotContains( 'links', $this->state()['needs'] );
	}

	/**
	 * A featured image is asked for once one can be made, and only where it would show.
	 *
	 * @return void
	 */
	public function test_a_featured_image_needs_a_picture_ai_and_somewhere_to_show(): void {
		( new ProviderSettings() )->set_api_key( 'gemini', 'test-key' );

		$this->assertContains( 'image', $this->state()['needs'] );

		remove_theme_support( 'post-thumbnails' );

		$this->assertNotContains( 'image', $this->state()['needs'] );
	}

	/**
	 * Other post types are on neither the SEO nor the Images screen.
	 *
	 * @return void
	 */
	public function test_other_post_types_lack_nothing(): void {
		register_post_type( 'plume_test_item', [ 'public' => true ] );

		$state = $this->state( [ 'post_type' => 'plume_test_item' ] );

		$this->assertSame( [], $state['needs'] );
		$this->assertFalse( $state['rewritable'] );
		unregister_post_type( 'plume_test_item' );
	}
}
