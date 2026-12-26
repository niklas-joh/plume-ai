<?php
/**
 * Integration tests: finding the header's menu, in a block theme and a classic one.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\SiteSetup;

use Plume\Pro\SiteSetup\SiteMenu;

/**
 * Twenty Twenty-Five, its own header and the site's edited copies, and a classic test theme.
 *
 * @group integration
 */
class SiteMenuTest extends SetupTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->use_block_theme();
	}

	private function found(): array {
		return array_intersect_key(
			SiteMenu::find(),
			[
				'status' => 1,
				'id'     => 1,
			]
		);
	}

	private static function menu( string $content = '<!-- wp:navigation-link {"label":"Old","url":"/old/","kind":"custom"} /-->' ): int {
		return self::factory()->post->create(
			[
				'post_type'    => 'wp_navigation',
				'post_content' => $content,
			]
		);
	}

	/**
	 * The site's own copy of the header, as the Site Editor saves it.
	 */
	private function header( string $content ): void {
		$id = self::factory()->post->create(
			[
				'post_type'    => 'wp_template_part',
				'post_name'    => 'header',
				'post_content' => wp_slash( $content ),
			]
		);
		wp_set_post_terms( $id, get_stylesheet(), 'wp_theme' );
		wp_set_post_terms( $id, 'header', 'wp_template_part_area' );
	}

	public function test_a_header_menu_shows_the_newest_menu_and_none_is_ever_made(): void {
		$this->assertSame(
			[
				'status' => 'none',
				'id'     => 0,
			],
			$this->found()
		);
		$this->assertSame( [], get_posts( [ 'post_type' => 'wp_navigation' ] ) );

		$id = self::menu();

		$this->assertSame(
			[
				'status' => 'adds',
				'id'     => $id,
			],
			$this->found()
		);
		self::menu( '<!-- wp:page-list /-->' );
		wp_update_post(
			[
				'ID'            => $id,
				'post_date'     => '2020-01-01 00:00:00',
				'post_date_gmt' => '2020-01-01 00:00:00',
			]
		);
		$this->assertSame( 'none', SiteMenu::find()['status'] );
	}

	public function test_an_edited_header_is_read_as_it_is(): void {
		$id = self::menu();
		self::menu();
		$this->header( '<!-- wp:navigation {"ref":' . $id . '} /-->' );

		$this->assertSame(
			[
				'status' => 'adds',
				'id'     => $id,
			],
			$this->found()
		);
	}

	/**
	 * @dataProvider headers_left_to_the_person
	 */
	public function test_a_header_plume_cannot_be_sure_of_is_left_to_the_person( string $content ): void {
		self::menu();
		$this->header( $content );

		$found = SiteMenu::find();

		$this->assertSame( 'screen', $found['status'] );
		$this->assertNotSame( '', $found['reason'] );
	}

	public static function headers_left_to_the_person(): array {
		return [
			'two menus'             => [ '<!-- wp:navigation /--><!-- wp:navigation /-->' ],
			'links written into it' => [ '<!-- wp:navigation --><!-- wp:navigation-link {"label":"A","url":"/a/"} /--><!-- /wp:navigation -->' ],
			'no menu'               => [ '<!-- wp:site-title /-->' ],
			'a menu that is gone'   => [ '<!-- wp:navigation {"ref":999999} /-->' ],
		];
	}

	public function test_a_classic_theme_gives_the_menu_of_its_header_or_none(): void {
		$this->use_classic_theme( [ 'primary' ] );
		$this->assertSame( 'none', SiteMenu::find()['status'] );

		$menu = wp_create_nav_menu( 'Mine' );
		set_theme_mod( 'nav_menu_locations', [ 'primary' => $menu ] );

		$this->assertSame(
			[
				'status' => 'adds',
				'id'     => $menu,
			],
			$this->found()
		);
	}

	public function test_a_classic_theme_with_no_clear_header_menu_is_left_to_the_person(): void {
		$this->use_classic_theme( [ 'social', 'sidebar' ] );

		$this->assertSame( 'screen', SiteMenu::find()['status'] );
	}

	public function test_removing_the_added_links_gives_the_block_menu_back(): void {
		$page    = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_title' => 'A & B',
			]
		);
		$content = '<!-- wp:home-link {"label":"Start"} /-->';
		$pages   = [
			'p1' => [
				'id'    => $page,
				'title' => 'Home',
				'home'  => true,
			],
			'p2' => [
				'id'    => $page + 1,
				'title' => 'A & B',
				'home'  => false,
			],
		];

		$added = SiteMenu::with_links( $content, $pages, true );

		$this->assertSame( [ 'p2' ], array_keys( $added['items'] ) );
		$this->assertSame( $content, SiteMenu::without_links( $added['content'], $added['items'] )['content'] );
		$changed = str_replace( '"label":"A', '"label":"Mine', $added['content'] );
		$this->assertSame( [ 'p2' ], SiteMenu::without_links( $changed, $added['items'] )['left'] );
	}

	public function test_a_block_link_with_links_beneath_it_is_kept(): void {
		$attrs = [
			'label' => 'About',
			'id'    => 7,
		];
		foreach ( [ 'core/navigation-link', 'core/navigation-submenu' ] as $name ) {
			$content = serialize_blocks(
				[
					[
						'blockName'    => $name,
						'attrs'        => $attrs,
						'innerBlocks'  => [
							[
								'blockName'    => 'core/navigation-link',
								'attrs'        => [ 'label' => 'Mine' ],
								'innerBlocks'  => [],
								'innerHTML'    => '',
								'innerContent' => [],
							],
						],
						'innerHTML'    => '',
						'innerContent' => [ null ],
					],
				]
			);

			$got = SiteMenu::without_links( $content, [ 'p2' => $attrs ] );

			$this->assertSame( [ $content, [ 'p2' ] ], [ $got['content'], $got['left'] ], $name );
		}
	}
}
