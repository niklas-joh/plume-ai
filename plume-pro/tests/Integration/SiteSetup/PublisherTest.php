<?php
/**
 * Integration tests: publishing the new site.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\SiteSetup;

use Plume\Pro\SiteSetup\PageWriter;
use Plume\Pro\SiteSetup\Publisher;
use Plume\Pro\SiteSetup\SetupStore;
use Plume\Pro\SiteSetup\SiteSetup;

/**
 * In Twenty Twenty-Five with a menu, and in a classic theme, from WordPress's fresh install.
 *
 * @group integration
 */
class PublisherTest extends SetupTestCase {

	private const OLD_LINK = '<!-- wp:navigation-link {"label":"Old","url":"/old/","kind":"custom"} /-->';

	private int $sample = 0;

	private int $nav = 0;

	public function set_up(): void {
		parent::set_up();
		$this->use_block_theme();
		$this->sample = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'sample-page',
			]
		);
		$this->nav    = self::factory()->post->create(
			[
				'post_type'    => 'wp_navigation',
				'post_content' => self::OLD_LINK,
			]
		);
		update_option( 'show_on_front', 'posts' );
		update_option( 'page_on_front', 0 );
	}

	private function page_id( string $name ): int {
		return (int) SetupStore::read()['pages'][ $name ]['post_id'];
	}

	private function menu_content(): string {
		return (string) get_post( $this->nav )->post_content;
	}

	/**
	 * Page IDs a classic menu links to, in its order.
	 */
	private function linked( int $menu ): array {
		return array_map( static fn( object $item ): int => (int) $item->object_id, (array) wp_get_nav_menu_items( $menu ) );
	}

	public function test_the_pages_go_live_with_the_front_page_the_menu_and_no_sample_page(): void {
		$request = $this->checked_setup();
		$order   = [];
		add_action(
			'transition_post_status',
			static function ( string $to, string $from, \WP_Post $post ) use ( &$order ): void {
				if ( 'publish' === $to && 'publish' !== $from && 'page' === $post->post_type ) {
					$order[] = $post->post_title;
				}
			},
			10,
			3
		);

		$this->assertSame( [ 'refusal' => null ], Publisher::publish( $request ) );

		$this->assertSame( [ 'Contact', 'About', 'Home' ], $order );
		$this->assertSame( 'page', get_option( 'show_on_front' ) );
		$this->assertSame( $this->page_id( 'p1' ), (int) get_option( 'page_on_front' ) );
		$this->assertSame( 'draft', get_post_status( $this->sample ) );
		preg_match_all( '/"label":"([^"]+)"/', $this->menu_content(), $labels );
		$this->assertSame( [ 'Old', 'Home', 'About', 'Contact' ], $labels[1] );
		$setup = SetupStore::read();
		$this->assertSame( 'live', $setup['step'] );
		$this->assertSame( [], $setup['pages']['p1']['sections'] );
		$this->assertTrue( SetupStore::read_record()['done'] );
		$this->assertSame(
			[
				'show_on_front' => 'posts',
				'page_on_front' => 0,
			],
			SetupStore::read_record()['front']['before']
		);
	}

	public function test_a_page_changed_since_the_check_and_unseen_gaps_publish_nothing(): void {
		$request = $this->checked_setup();
		wp_update_post(
			[
				'ID'           => $this->page_id( 'p2' ),
				'post_content' => 'Ring [phone number].',
			]
		);

		$changed = Publisher::publish( $request );

		$this->assertSame( 'plume_setup_changed', $changed->get_error_code() );
		$this->assertSame( [ 'About' ], $changed->get_error_data()['names'] );
		$setup                            = SetupStore::read();
		$setup['pages']['p2']['to_check'] = [
			[
				'label' => 'Phone number',
				'text'  => '[phone number]',
			],
		];
		SetupStore::save( $setup );
		$this->assertSame( 'plume_setup_gaps', Publisher::publish( $this->publish_request() )->get_error_code() );
		$this->assertSame( 'draft', get_post_status( $this->page_id( 'p1' ) ) );
		$this->assertNull( SetupStore::read_record() );
		$this->assertSame( [ 'refusal' => null ], Publisher::publish( [ 'gaps_seen' => true ] + $this->publish_request() ) );
	}

	public function test_a_page_whose_address_changed_is_linked_at_its_new_one_also_with_a_lapsed_licence(): void {
		$this->checked_setup();
		wp_update_post(
			[
				'ID'        => $this->page_id( 'p3' ),
				'post_name' => 'say-hello',
			]
		);
		$this->set_permalink_structure( '/%postname%/' );
		SiteSetup::check_licence_with( static fn(): bool => false );

		$this->assertSame( [ 'refusal' => null ], Publisher::publish( $this->publish_request() ) );

		$this->assertStringContainsString( 'say-hello', (string) get_post( $this->page_id( 'p1' ) )->post_content );
	}

	public function test_drafts_behind_the_choices_are_not_published(): void {
		$request                        = $this->checked_setup();
		$setup                          = SetupStore::read();
		$setup['pages']['p3']['wanted'] = false;
		SetupStore::save( $setup );

		$this->assertSame( 'plume_setup_redraw', Publisher::publish( $request )->get_error_code() );
	}

	public function test_an_editor_publishes_the_pages_and_leaves_the_rest_to_an_administrator(): void {
		$this->checked_setup();
		$editor        = self::factory()->user->create( [ 'role' => 'editor' ] );
		$setup         = SetupStore::read();
		$setup['user'] = $editor;
		SetupStore::save( $setup );
		wp_set_current_user( $editor );

		$this->assertSame( [ 'refusal' => null ], Publisher::publish( $this->publish_request() ) );

		$this->assertSame( 'publish', get_post_status( $this->page_id( 'p1' ) ) );
		$this->assertSame( 'posts', get_option( 'show_on_front' ) );
		$this->assertSame( self::OLD_LINK, $this->menu_content() );
	}

	public function test_nothing_is_written_once_publishing_has_begun(): void {
		Publisher::publish( $this->checked_setup() );

		$got = PageWriter::write( SetupStore::read()['id'], 'p1', true );

		$this->assertSame( 'plume_setup_publishing', $got->get_error_code() );
		$this->assertSame( [], $this->calls );
	}

	public function test_the_front_page_is_not_ticked_over_a_blog(): void {
		$this->checked_setup();
		self::factory()->post->create();

		$front = Publisher::front( SetupStore::read() );

		$this->assertTrue( $front['offer'] );
		$this->assertFalse( $front['ticked'] );
		$this->assertNotSame( '', $front['warning'] );
	}

	public function test_a_classic_menu_keeps_the_order_of_the_site_and_one_home_link(): void {
		$this->use_classic_theme( [ 'primary' ] );
		$menu = wp_create_nav_menu( 'Mine' );
		wp_update_nav_menu_item(
			$menu,
			0,
			[
				'menu-item-title'  => 'Home',
				'menu-item-url'    => home_url( '/' ),
				'menu-item-status' => 'publish',
			]
		);
		set_theme_mod( 'nav_menu_locations', [ 'primary' => $menu ] );
		// WordPress adds each page as it goes live, so last first.
		update_option( 'nav_menu_options', [ 'auto_add' => [ $menu ] ] );
		$request = $this->checked_setup();

		Publisher::publish( $request );

		$this->assertSame( [ $this->page_id( 'p2' ), $this->page_id( 'p3' ) ], array_slice( $this->linked( $menu ), 1 ) );
		$this->assertSame( [ 'p2', 'p3' ], array_keys( SetupStore::read_record()['menus'][ 'classic:' . $menu ]['items'] ) );
	}
}
