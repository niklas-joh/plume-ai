<?php
/**
 * Integration tests: the frame of a page of the new site.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\SiteSetup;

use Plume\Pro\SiteSetup\Drafts;
use Plume\Pro\SiteSetup\FrameView;
use Plume\Pro\SiteSetup\SetupStore;

/**
 * A front end request, as the screen's frame makes it.
 *
 * @group integration
 */
class FrameViewTest extends SetupTestCase {

	public function tear_down(): void {
		$_GET = [];
		parent::tear_down();
	}

	/**
	 * What the frame's address shows, or null when the request was left alone.
	 */
	private function shown( string $url ): ?\WP_Post {
		remove_all_filters( 'posts_pre_query' );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $_GET );
		$wp             = new \WP();
		$wp->query_vars = [];
		FrameView::serve( $wp );
		if ( ! isset( $wp->query_vars['page_id'] ) ) {
			return null;
		}

		return apply_filters_ref_array( 'posts_pre_query', [ null, $this->main_query() ] )[0];
	}

	private function main_query(): \WP_Query {
		global $wp_the_query;
		$wp_the_query = new \WP_Query();

		return $wp_the_query;
	}

	public function test_the_person_sees_the_draft_and_a_look_draws_the_written_page(): void {
		$setup = $this->written_setup();
		$this->assertStringContainsString( 'Words of Home', $this->shown( FrameView::url( $setup['id'], 'p1' ) )->post_content );
		Drafts::make( 0 );
		$post_id = SetupStore::read()['pages']['p1']['post_id'];
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'Changed by hand.',
			]
		);

		$this->assertSame( $post_id, $this->shown( FrameView::url( $setup['id'], 'p1' ) )->ID );
		$drawn = $this->shown( FrameView::url( $setup['id'], 'p1', 'bold' ) . '&plume_corners=round' );
		$this->assertNotSame( $post_id, $drawn->ID );
		$this->assertStringContainsString( 'Words of Home', $drawn->post_content );
		$this->assertStringContainsString( SetupStore::read()['pages']['p3']['path'], $drawn->post_content );
	}

	public function test_nobody_else_and_no_bare_address_sees_it(): void {
		$setup = $this->written_setup();
		$url   = FrameView::url( $setup['id'], 'p1' );

		$this->assertNull( $this->shown( add_query_arg( '_wpnonce', 'wrong', $url ) ) );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertNull( $this->shown( FrameView::url( $setup['id'], 'p1' ) ) );
		wp_set_current_user( 0 );
		$this->assertNull( $this->shown( $url ) );
	}
}
