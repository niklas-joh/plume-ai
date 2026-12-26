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
use Plume\Pro\SiteSetup\SitePlan;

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

	/**
	 * The words of the menu links in some markup, in order.
	 */
	private function labels( string $html ): array {
		preg_match_all( '#<a[^>]*>(?:<span[^>]*>)?([^<]+)(?:</span>)?</a>#', $html, $found );

		return $found[1];
	}

	private function header(): string {
		return do_blocks( (string) get_block_template( get_stylesheet() . '//header', 'wp_template_part' )->content );
	}

	private function footer_menu(): string {
		return do_blocks( '<!-- wp:navigation /-->' );
	}

	private function titles( array $setup ): array {
		return array_column( SitePlan::ordered( $setup['pages'] ), 'title' );
	}

	public function test_a_framed_page_shows_the_menu_as_it_will_be_and_a_visitor_the_one_there_is(): void {
		$this->use_block_theme();
		wp_insert_post(
			[
				'post_type'    => 'wp_navigation',
				'post_status'  => 'publish',
				'post_title'   => 'Menu',
				'post_content' => '<!-- wp:page-list /-->',
			]
		);
		wp_insert_post(
			[
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Kept page',
			]
		);
		$setup  = $this->written_setup();
		$before = $this->header();

		wp_set_current_user( 0 );
		$this->shown( FrameView::url( $setup['id'], 'p1' ) );
		$this->assertSame( $this->labels( $before ), $this->labels( $this->header() ) );

		wp_set_current_user( $this->editor );
		$this->shown( FrameView::url( $setup['id'], 'p1' ) );
		$labels = $this->labels( $this->header() );

		$this->assertSame( [ ...$this->titles( $setup ), 'Kept page' ], array_values( array_intersect( $labels, [ ...$this->titles( $setup ), 'Kept page' ] ) ) );
		// Only the first menu drawn, which is the header's.
		$this->assertNotContains( $this->titles( $setup )[1], $this->labels( $this->footer_menu() ) );
	}

	public function test_links_are_added_after_the_ones_a_menu_holds_unless_no_menu_is_chosen(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->editor = get_current_user_id();
		$this->use_block_theme();
		wp_insert_post(
			[
				'post_type'    => 'wp_navigation',
				'post_status'  => 'publish',
				'post_title'   => 'Menu',
				'post_content' => '<!-- wp:navigation-link {"label":"Elsewhere","url":"https://example.net/"} /-->',
			]
		);
		$setup = $this->written_setup();
		$this->shown( FrameView::url( $setup['id'], 'p1' ) );

		$this->assertSame( [ 'Elsewhere', ...$this->titles( $setup ) ], array_values( array_intersect( $this->labels( $this->header() ), [ 'Elsewhere', ...$this->titles( $setup ) ] ) ) );

		remove_all_filters( 'block_core_navigation_render_inner_blocks' );
		$setup['menu'] = false;
		SetupStore::save( $setup );
		$this->shown( FrameView::url( $setup['id'], 'p1' ) );
		$this->assertNotContains( $this->titles( $setup )[1], $this->labels( $this->header() ) );
	}

	public function test_a_classic_header_menu_shows_the_new_pages(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->editor = get_current_user_id();
		$this->use_classic_theme( [ 'primary', 'footer' ] );
		$menu = wp_create_nav_menu( 'Main' );
		wp_update_nav_menu_item(
			$menu,
			0,
			[
				'menu-item-title'  => 'Elsewhere',
				'menu-item-url'    => 'https://example.net/',
				'menu-item-status' => 'publish',
			]
		);
		set_theme_mod(
			'nav_menu_locations',
			[
				'primary' => $menu,
				'footer'  => $menu,
			]
		);
		$setup = $this->written_setup();
		$draw  = fn( string $location ) => $this->labels(
			(string) wp_nav_menu(
				[
					'theme_location' => $location,
					'echo'           => false,
				]
			)
		);
		$this->shown( FrameView::url( $setup['id'], 'p1' ) );

		$this->assertSame( [ 'Elsewhere', ...$this->titles( $setup ) ], $draw( 'primary' ) );
		$this->assertSame( [ 'Elsewhere' ], $draw( 'footer' ) );
		$this->assertCount( 1, wp_get_nav_menu_items( $menu ) );
	}
}
