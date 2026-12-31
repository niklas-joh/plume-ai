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
		$drawn = $this->shown( FrameView::url( $setup['id'], 'p1', 'mosaic' ) . '&plume_corners=round' );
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

		// By their place in the order of pages, as after publishing.
		$this->assertSame( [ 'Kept page', ...$this->titles( $setup ) ], array_values( array_intersect( $labels, [ ...$this->titles( $setup ), 'Kept page' ] ) ) );
	}

	public function test_the_menu_of_a_frame_leaves_out_a_page_that_was_not_written_except_on_a_design_preview(): void {
		$this->use_block_theme();
		wp_insert_post(
			[
				'post_type'    => 'wp_navigation',
				'post_status'  => 'publish',
				'post_title'   => 'Menu',
				'post_content' => '<!-- wp:page-list /-->',
			]
		);
		$setup                           = $this->written_setup();
		$setup['pages']['p2']['state']    = 'planned';
		$setup['pages']['p2']['sections'] = [];
		SetupStore::save( $setup );

		$this->shown( FrameView::url( $setup['id'], 'p1' ) );
		$this->assertNotContains( 'About', $this->labels( $this->header() ) );

		// A design is previewed before the other pages are written, with the whole menu.
		remove_all_filters( 'get_pages' );
		remove_all_filters( 'posts_results' );
		$this->shown( FrameView::url( $setup['id'], 'p1', 'mosaic' ) );
		$this->assertContains( 'About', $this->labels( $this->header() ) );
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

		// Only the first menu drawn in a request gets the links, so it is drawn once.
		$header = $this->header();

		$this->assertSame( [ 'Elsewhere', ...$this->titles( $setup ) ], array_values( array_intersect( $this->labels( $header ), [ 'Elsewhere', ...$this->titles( $setup ) ] ) ) );

		$this->assertMatchesRegularExpression( '/current-menu-item[^>]*><a[^>]*><span[^>]*>' . $this->titles( $setup )[0] . '</', $header );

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
		$this->assertMatchesRegularExpression(
			'/current-menu-item[^>]*><a[^>]*>' . $this->titles( $setup )[0] . '</',
			(string) wp_nav_menu(
				[
					'theme_location' => 'primary',
					'echo'           => false,
				]
			)
		);
		$this->assertCount( 1, wp_get_nav_menu_items( $menu ) );
	}

	public function test_a_classic_header_without_a_menu_lists_what_it_will_after_publishing(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->editor = get_current_user_id();
		$this->use_classic_theme( [ 'primary' ] );
		self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'sample-page',
			]
		);
		$setup = $this->written_setup();
		$menu  = fn(): array => $this->labels( (string) wp_page_menu( [ 'echo' => false ] ) );
		$this->assertCount( 1, $menu() );

		$this->shown( FrameView::url( $setup['id'], 'p2' ) );

		$this->assertSame( $this->titles( $setup ), $menu() );
	}

	public function test_a_header_that_picks_its_pages_first_picks_from_the_site_as_it_will_be(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->editor = get_current_user_id();
		$this->use_classic_theme( [ 'primary' ] );
		self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'sample-page',
			]
		);
		$setup = $this->written_setup();
		// As Kadence draws a header with no menu: the first few pages of a query, then a page menu of those.
		$menu = function (): array {
			$picked = new \WP_Query(
				[
					'post_type'      => 'page',
					'orderby'        => 'menu_order title',
					'order'          => 'ASC',
					'posts_per_page' => 2,
				]
			);

			return $this->labels(
				(string) wp_page_menu(
					[
						'echo'    => false,
						'include' => implode( ',', wp_list_pluck( $picked->posts, 'ID' ) ),
					]
				)
			);
		};

		$this->shown( FrameView::url( $setup['id'], 'p2' ) );

		$this->assertSame( array_slice( $this->titles( $setup ), 0, 2 ), $menu() );
	}

	public function test_the_homepage_is_framed_as_the_front_page_also_before_it_has_a_draft(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->editor = get_current_user_id();
		update_option( 'show_on_front', 'posts' );
		$setup = $this->written_setup();

		$home = $this->shown( FrameView::url( $setup['id'], 'p1' ) );
		$main = $this->main_query();
		$main->query( [ 'page_id' => $home->ID ] );

		$this->assertTrue( $main->is_front_page() );
		remove_all_filters( 'pre_option_show_on_front' );
		remove_all_filters( 'pre_option_page_on_front' );
		$this->assertSame( 'posts', get_option( 'show_on_front' ) );
	}

	public function test_a_framed_page_leaves_out_sample_page_in_a_menu(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->editor = get_current_user_id();
		$this->use_classic_theme( [ 'primary' ] );
		$sample = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_name'  => 'sample-page',
				'post_title' => 'Sample Page',
			]
		);
		$menu   = wp_create_nav_menu( 'Main' );
		wp_update_nav_menu_item(
			$menu,
			0,
			[
				'menu-item-object-id' => $sample,
				'menu-item-object'    => 'page',
				'menu-item-type'      => 'post_type',
				'menu-item-status'    => 'publish',
			]
		);
		set_theme_mod( 'nav_menu_locations', [ 'primary' => $menu ] );
		$setup = $this->written_setup();

		$this->shown( FrameView::url( $setup['id'], 'p1' ) );
		$labels = $this->labels(
			(string) wp_nav_menu(
				[
					'theme_location' => 'primary',
					'echo'           => false,
				]
			)
		);

		$this->assertNotContains( 'Sample Page', $labels );
		$this->assertContains( 'About', $labels );
	}

	public function test_a_stand_in_page_is_nobody_elses_to_read_and_a_title_is_never_markup(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->editor = get_current_user_id();
		$this->use_classic_theme( [ 'primary' ] );
		$setup = $this->written_setup();
		$this->shown( FrameView::url( $setup['id'], 'p1' ) );

		$listed = get_pages();
		$this->assertCount( 3, $listed );
		foreach ( $listed as $page ) {
			$this->assertSame( 'draft', get_post( $page->ID )->post_status );
		}

		remove_all_filters( 'get_pages' );
		Drafts::make( 0 );
		wp_update_post(
			[
				'ID'         => SetupStore::read()['pages']['p1']['post_id'],
				'post_title' => '&lt;img src=x onerror=alert(1)&gt;',
			]
		);
		$this->shown( FrameView::url( $setup['id'], 'p1' ) );

		$this->assertStringNotContainsString( '<img', (string) wp_page_menu( [ 'echo' => false ] ) );
	}

}
