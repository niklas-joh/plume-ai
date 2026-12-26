<?php
/**
 * Integration tests for PostState, which tells Chat what a post still lacks.
 *
 * @package Plume\Tests\Integration\Content
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Content;

use Plume\Content\PostState;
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
	 * Both SEO fields must be filled, whichever SEO plugin holds them.
	 *
	 * @return void
	 */
	public function test_seo_details_from_an_seo_plugin_count(): void {
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, '_yoast_wpseo_title', 'A title' );
		$state = new PostState( self::$editor_user_id );

		$this->assertContains( 'seo', $state->of( get_post( $post_id ) )['needs'], 'A description is still missing.' );

		update_post_meta( $post_id, '_yoast_wpseo_metadesc', 'A description' );

		$this->assertNotContains( 'seo', ( new PostState( self::$editor_user_id ) )->of( get_post( $post_id ) )['needs'] );
	}

	/**
	 * Only a link to another page of this site counts.
	 *
	 * @dataProvider links
	 *
	 * @param string $href  Link target; %s is the site address.
	 * @param bool   $lacks Whether the post still lacks a link to the site.
	 * @return void
	 */
	public function test_links_to_this_site( string $href, bool $lacks ): void {
		self::factory()->post->create();

		$state = $this->state( [ 'post_content' => sprintf( '<p><a href="%s">Read</a></p>', sprintf( $href, home_url() ) ) ] );

		$this->assertSame( $lacks, in_array( 'links', $state['needs'], true ) );
	}

	/**
	 * Link targets and whether they leave the post lacking one.
	 *
	 * @return array<string, array{0:string,1:bool}>
	 */
	public static function links(): array {
		return [
			'full address'    => [ '%s/about/', false ],
			'root relative'   => [ '/about/', false ],
			'query only'      => [ '?p=2', false ],
			'another site'    => [ 'https://elsewhere.example/about/', true ],
			'an anchor'       => [ '#section', true ],
			'an upload'       => [ '%s/wp-content/uploads/file.pdf', true ],
			'an email'        => [ 'mailto:hello@example.org', true ],
		];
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
	 * A featured image is asked for only where the theme and post type show one.
	 *
	 * @return void
	 */
	public function test_a_featured_image_needs_somewhere_to_show(): void {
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
