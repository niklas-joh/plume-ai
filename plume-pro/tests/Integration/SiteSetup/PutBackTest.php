<?php
/**
 * Integration tests: putting everything back, also after publishing died halfway.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\SiteSetup;

use Plume\Pro\SiteSetup\SiteSetup;
use Plume\Pro\SiteSetup\SetupState;
use Plume\Pro\SiteSetup\Drafts;
use Plume\Pro\SiteSetup\Publisher;
use Plume\Pro\SiteSetup\SetupStore;
use Plume\Pro\SiteSetup\SiteMenu;

/**
 * The site after putting back is compared with the site before publishing.
 *
 * @group integration
 */
class PutBackTest extends SetupTestCase {

	private int $menu = 0;

	/**
	 * A site with a menu and WordPress's Sample Page, its drafts checked.
	 *
	 * @param bool $classic Classic theme with a menu WordPress adds pages to, or Twenty Twenty-Five.
	 */
	private function ready( bool $classic ): array {
		self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'sample-page',
			]
		);
		update_option( 'show_on_front', 'posts' );
		update_option( 'page_on_front', 0 );
		if ( $classic ) {
			$this->use_classic_theme( [ 'primary' ] );
			$this->menu = wp_create_nav_menu( 'Mine' );
			wp_update_nav_menu_item(
				$this->menu,
				0,
				[
					'menu-item-title'  => 'Old',
					'menu-item-url'    => home_url( '/old/' ),
					'menu-item-status' => 'publish',
				]
			);
			set_theme_mod( 'nav_menu_locations', [ 'primary' => $this->menu ] );
			update_option( 'nav_menu_options', [ 'auto_add' => [ $this->menu ] ] );
		} else {
			$this->use_block_theme();
			self::factory()->post->create(
				[
					'post_type'    => 'wp_navigation',
					'post_content' => '<!-- wp:navigation-link {"label":"Old","url":"/old/","kind":"custom"} /-->',
				]
			);
		}

		return $this->checked_setup();
	}

	/**
	 * Everything publishing may change.
	 */
	private function site(): array {
		$posts = get_posts(
			[
				'post_type'   => [ 'page', 'wp_navigation' ],
				'post_status' => 'any',
				'numberposts' => -1,
				'orderby'     => 'ID',
				'order'       => 'ASC',
			]
		);

		return [
			'posts' => array_map( static fn( \WP_Post $post ): array => [ $post->ID, $post->post_status, $post->post_content ], $posts ),
			'front' => [ get_option( 'show_on_front' ), (int) get_option( 'page_on_front' ) ],
			'menu'  => $this->menu ? array_map( static fn( object $item ): array => [ $item->ID, $item->url ], (array) wp_get_nav_menu_items( $this->menu ) ) : [],
		];
	}

	public static function steps(): array {
		$steps = [];
		foreach ( [ false, true ] as $classic ) {
			$theme = $classic ? 'classic' : 'block';
			foreach ( [ 'a page', 'the homepage', 'the front page', 'the menu', 'Sample Page' ] as $step ) {
				$steps[ "{$theme}: {$step}" ] = [ $classic, $step ];
			}
		}

		return $steps;
	}

	/**
	 * Die just after the change of one step.
	 */
	private function die_after( string $step, bool $classic ): callable {
		$die   = static function (): void {
			throw new \RuntimeException( 'died' );
		};
		$pages = static function ( string $title ) use ( $die ): callable {
			return static function ( string $to, string $from, \WP_Post $post ) use ( $title, $die ): void {
				if ( 'publish' === $to && 'publish' !== $from && $title === $post->post_title ) {
					$die();
				}
			};
		};
		[ $hook, $callback, $args ] = match ( $step ) {
			'a page'         => [ 'transition_post_status', $pages( 'About' ), 3 ],
			'the homepage'   => [ 'transition_post_status', $pages( 'Home' ), 3 ],
			'the front page' => [ 'update_option_show_on_front', $die, 0 ],
			'the menu'       => [
				$classic ? 'wp_update_nav_menu_item' : 'post_updated',
				static function ( int $id ) use ( $die, $classic ): void {
					if ( $classic || 'wp_navigation' === get_post_type( $id ) ) {
						$die();
					}
				},
				1,
			],
			'Sample Page'    => [
				'transition_post_status',
				static function ( string $to, string $from, \WP_Post $post ) use ( $die ): void {
					if ( 'draft' === $to && 'publish' === $from && 'sample-page' === $post->post_name ) {
						$die();
					}
				},
				3,
			],
		};
		add_action( $hook, $callback, 1000, $args );

		return static fn(): bool => remove_action( $hook, $callback, 1000 );
	}

	/**
	 * @dataProvider steps
	 */
	public function test_publishing_goes_on_after_it_died_and_puts_back_to_how_it_was( bool $classic, string $step ): void {
		$request = $this->ready( $classic );
		$before  = $this->site();
		$stop    = $this->die_after( $step, $classic );
		try {
			Publisher::publish( $request );
			$this->fail( 'It was meant to die.' );
		} catch ( \RuntimeException ) {
			$stop();
		}

		$this->assertSame( [ 'refusal' => null ], Publisher::publish( $this->publish_request() ) );
		$this->assertTrue( SetupStore::read_record()['done'] );
		if ( $classic ) {
			$this->assertCount( 4, wp_get_nav_menu_items( $this->menu ), 'No link twice.' );
		}

		$this->assertSame( [], Publisher::undo()['left'] );
		$this->assertSame( $before, $this->site() );
		$this->assertNull( SetupStore::read_record() );
		$this->assertNull( SetupStore::read() );
	}

	/**
	 * @dataProvider steps
	 */
	public function test_putting_back_right_after_it_died_leaves_the_site_as_it_was( bool $classic, string $step ): void {
		$request = $this->ready( $classic );
		$before  = $this->site();
		$stop    = $this->die_after( $step, $classic );
		try {
			Publisher::publish( $request );
			$this->fail( 'It was meant to die.' );
		} catch ( \RuntimeException ) {
			$stop();
		}

		$this->assertSame( [], Publisher::undo()['left'] );
		$this->assertSame( $before, $this->site() );
		$this->assertSame( 'check', SetupStore::read()['step'] );
	}

	public function test_what_the_person_changed_stays_is_named_and_leaves_nothing_to_finish(): void {
		Publisher::publish( $this->ready( false ) );
		$setup = SetupStore::read();
		$about = $setup['pages']['p2']['post_id'];
		wp_update_post(
			[
				'ID'           => $about,
				'post_content' => 'My own words.',
			]
		);

		$left = Publisher::undo()['left'];

		$this->assertSame( [ 'About' ], array_column( $left, 'title' ) );
		$this->assertSame( 'publish', get_post_status( $about ) );
		$this->assertSame( 'draft', get_post_status( $setup['pages']['p1']['post_id'] ) );
		$this->assertNull( SetupStore::read_record() );
		$this->assertNull( SetupStore::read() );
		// Nothing is left of the set-up, so the page the person kept may get a new look.
		$this->assertSame( 'A new look for my site', SiteSetup::card()['title'] );
	}

	public function test_what_was_refused_is_listed_on_return_and_a_second_press_finishes(): void {
		Publisher::publish( $this->ready( false ) );
		$about = SetupStore::read()['pages']['p2']['post_id'];
		// WordPress keeps the front page published.
		update_option( 'page_on_front', $about );

		$left = Publisher::undo()['left'];

		$this->assertSame( [ 'Front page', 'About' ], array_column( $left, 'title' ) );
		$this->assertSame( 'publish', get_post_status( $about ) );
		$this->assertSame( 'Not everything is back yet', SiteSetup::card()['title'] );
		$state = SetupState::build( SetupStore::read() );
		$this->assertTrue( $state['record']['undoing'] );
		$this->assertTrue( $state['record']['current'] );
		$this->assertSame( $left, $state['record']['left'] );
		$this->assertSame( 'plume_setup_undoing', Publisher::publish( $this->publish_request() )->get_error_code() );

		update_option( 'show_on_front', 'posts' );

		$this->assertSame( [ 'Front page' ], array_column( Publisher::undo()['left'], 'title' ), 'Theirs is still named.' );
		$this->assertNull( SetupStore::read_record() );
	}

	public function test_what_stays_for_good_is_named_on_every_press_until_the_record_goes(): void {
		Publisher::publish( $this->ready( false ) );
		$setup   = SetupStore::read();
		$about   = $setup['pages']['p2']['post_id'];
		$contact = $setup['pages']['p3']['post_id'];
		wp_update_post(
			[
				'ID'           => $about,
				'post_content' => 'My own words.',
			]
		);
		// Somebody has Contact open, so it cannot be put back now.
		wp_set_post_lock( $contact );
		update_post_meta( $contact, '_edit_lock', time() . ':' . self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$first = Publisher::undo()['left'];

		$this->assertSame( [ 'About', 'Contact' ], array_column( $first, 'title' ) );
		$this->assertNotNull( SetupStore::read_record() );

		delete_post_meta( $contact, '_edit_lock' );
		$second = Publisher::undo()['left'];

		$this->assertSame( [ $first[0] ], $second );
		$this->assertSame( 'draft', get_post_status( $contact ) );
		$this->assertSame( 'publish', get_post_status( $about ) );
		$this->assertNull( SetupStore::read_record() );
	}

	public function test_a_menu_link_the_person_changed_is_named_once_and_leaves_the_record(): void {
		Publisher::publish( $this->ready( true ) );
		$about = (int) SetupStore::read()['pages']['p2']['post_id'];
		$item  = SiteMenu::item_for( $this->menu, $about );
		wp_update_post(
			[
				'ID'         => $item,
				'post_title' => 'Who we are',
			]
		);
		// WordPress keeps the front page published, so the record stays.
		update_option( 'page_on_front', $about );

		$left = Publisher::undo()['left'];

		$this->assertContains( 'Its menu link has been changed since, so it was left in the menu.', array_column( $left, 'reason' ) );
		$this->assertSame( [], SetupStore::read_record()['menus'] );
		$this->assertNotNull( get_post( $item ) );
	}

	public function test_a_sample_page_draft_the_person_edited_is_named_once_and_does_not_hold_the_record(): void {
		Publisher::publish( $this->ready( false ) );
		$sample = SetupStore::read_record()['sample']['id'];
		wp_update_post(
			[
				'ID'           => $sample,
				'post_content' => 'Words of my own.',
			]
		);

		$left = Publisher::undo()['left'];

		$this->assertSame( [ 'You have changed this page since, so it stays offline.' ], array_column( $left, 'reason' ) );
		$this->assertSame( 'draft', get_post_status( $sample ) );
		$this->assertNull( SetupStore::read_record() );
	}

	public function test_an_editor_cannot_put_half_of_it_back(): void {
		Publisher::publish( $this->ready( false ) );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$this->assertSame( 'plume_setup_forbidden', Publisher::undo()->get_error_code() );
		$this->assertSame( 'publish', get_post_status( SetupStore::read()['pages']['p1']['post_id'] ) );
	}

	public function test_a_classic_menu_without_auto_add_survives_a_death_and_is_put_back(): void {
		$request = $this->ready( true );
		update_option( 'nav_menu_options', [ 'auto_add' => [] ] );
		$before = $this->site();
		$stop   = $this->die_after( 'the menu', true );
		try {
			Publisher::publish( $request );
			$this->fail( 'It was meant to die.' );
		} catch ( \RuntimeException ) {
			$stop();
		}

		$this->assertSame( [ 'refusal' => null ], Publisher::publish( $this->publish_request() ) );
		$this->assertCount( 4, wp_get_nav_menu_items( $this->menu ), 'No link twice.' );

		$this->assertSame( [], Publisher::undo()['left'] );
		$this->assertSame( $before, $this->site() );
	}

	public function test_a_link_the_person_added_after_publishing_is_kept(): void {
		Publisher::publish( $this->ready( false ) );
		$footer = wp_create_nav_menu( 'Footer' );
		$item   = SiteMenu::add_item( $footer, (int) SetupStore::read()['pages']['p2']['post_id'] );
		update_option( 'nav_menu_options', [ 'auto_add' => [ $footer ] ] );

		Publisher::undo();

		$this->assertNotNull( get_post( $item ) );
	}

	public function test_a_menu_link_with_the_persons_own_links_beneath_it_is_kept_and_named(): void {
		Publisher::publish( $this->ready( true ) );
		$about = SiteMenu::item_for( $this->menu, (int) SetupStore::read()['pages']['p2']['post_id'] );
		wp_update_nav_menu_item(
			$this->menu,
			0,
			[
				'menu-item-title'     => 'Ours',
				'menu-item-url'       => home_url( '/ours/' ),
				'menu-item-parent-id' => $about,
				'menu-item-status'    => 'publish',
			]
		);

		$left = Publisher::undo()['left'];

		$this->assertSame( [ 'About' ], array_column( $left, 'title' ) );
		$this->assertNotNull( get_post( $about ) );
	}

	public function test_putting_back_leaves_the_site_ready_to_be_set_up_again(): void {
		$sample = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'sample-page',
				'post_date' => '2020-01-01 00:00:00',
			]
		);
		update_option( 'show_on_front', 'posts' );
		$dates = [ get_post( $sample )->post_modified, get_post( $sample )->post_modified_gmt ];
		$this->use_block_theme();
		Publisher::publish( $this->checked_setup() );

		Publisher::undo();

		$this->assertSame( $dates, [ get_post( $sample )->post_modified, get_post( $sample )->post_modified_gmt ] );
		$this->assertSame( $sample, SiteSetup::sample_page_id() );
		$this->assertNull( SiteSetup::start_refusal() );
		$this->assertSame( 'Set up my new site', SiteSetup::card()['title'] );
	}

	public function test_classic_menu_links_to_sample_page_go_offline_with_it_and_return_to_their_places(): void {
		$sample = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'sample-page',
			]
		);
		update_option( 'show_on_front', 'posts' );
		$this->use_classic_theme( [ 'primary', 'footer' ] );
		$menu = wp_create_nav_menu( 'Footer' );
		$item = static fn( array $data ): int => (int) wp_update_nav_menu_item( $menu, 0, $data + [ 'menu-item-status' => 'publish' ] );
		$item(
			[
				'menu-item-object-id' => $sample,
				'menu-item-object'    => 'page',
				'menu-item-type'      => 'post_type',
			]
		);
		$item(
			[
				'menu-item-title' => 'Elsewhere',
				'menu-item-url'   => 'https://example.net/',
			]
		);
		set_theme_mod( 'nav_menu_locations', [ 'footer' => $menu ] );
		$titles = static fn(): array => array_column( (array) wp_get_nav_menu_items( $menu ), 'title' );
		$before = $titles();
		Publisher::publish( $this->checked_setup() );
		$this->assertSame( [ 'Elsewhere' ], $titles() );

		Publisher::undo();

		$this->assertSame( $before, $titles() );
	}

	public function test_sample_page_in_a_menu_stays_online_for_someone_who_cannot_change_menus(): void {
		$sample = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'sample-page',
			]
		);
		$menu   = wp_create_nav_menu( 'Footer' );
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
		$this->written_setup();
		Drafts::make( 0 );

		$this->assertFalse( SetupState::build( SetupStore::read() )['sample_page']['offer'] );
		$this->assertSame( [ 'refusal' => null ], Publisher::publish( [ 'sample_page' => true ] + $this->publish_request() ) );
		$this->assertSame( 'publish', get_post_status( $sample ) );
	}

	public function test_a_custom_link_to_sample_page_goes_offline_with_it_and_returns(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$sample = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'sample-page',
			]
		);
		update_option( 'show_on_front', 'posts' );
		$this->use_classic_theme( [ 'primary' ] );
		$menu = wp_create_nav_menu( 'Mine' );
		$item = (int) wp_update_nav_menu_item(
			$menu,
			0,
			[
				'menu-item-title'  => 'Sample',
				'menu-item-url'    => get_permalink( $sample ),
				'menu-item-status' => 'publish',
			]
		);

		Publisher::publish( $this->checked_setup() );

		$this->assertSame( 'draft', get_post_status( $item ), 'No link to a page that is not there.' );
		Publisher::undo();
		$this->assertSame( 'publish', get_post_status( $item ) );
	}

	public function test_putting_back_with_the_drafts_binned_frees_their_addresses(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$this->use_block_theme();
		Publisher::publish( $this->checked_setup() );
		$about = (int) SetupStore::read()['pages']['p2']['post_id'];

		$got = Publisher::undo( null, true );

		$this->assertSame( [ 'Home', 'About', 'Contact' ], $got['trashed'] );
		$this->assertSame( [], $got['kept'] );
		$this->assertSame( 'trash', get_post_status( $about ) );
		Publisher::publish( $this->checked_setup() );
		$this->assertSame( 'about', get_post_field( 'post_name', SetupStore::read()['pages']['p2']['post_id'] ) );
	}

	public function test_a_draft_changed_by_hand_stays_out_of_the_bin(): void {
		$this->use_block_theme();
		Publisher::publish( $this->checked_setup() );
		$about = (int) SetupStore::read()['pages']['p2']['post_id'];
		wp_update_post(
			[
				'ID'           => $about,
				'post_content' => 'My own words.',
				'post_status'  => 'draft',
			]
		);

		$got = Publisher::undo( null, true );

		$this->assertSame( 'draft', get_post_status( $about ) );
		$this->assertSame( [ 'About' ], $got['kept'] );
		$this->assertNotContains( 'About', $got['trashed'] );
	}

	public function test_a_set_up_that_goes_on_after_binning_gets_new_drafts(): void {
		$request = $this->ready( false );
		$stop    = $this->die_after( 'the front page', false );
		try {
			Publisher::publish( $request );
			$this->fail( 'It was meant to die.' );
		} catch ( \RuntimeException ) {
			$stop();
		}

		Publisher::undo( null, true );

		$setup = SetupStore::read();
		$this->assertSame( [ 0, 0, 0 ], array_column( $setup['pages'], 'post_id' ) );
		$this->assertTrue( $setup['pages']['p2']['wanted'] );
		$this->assertTrue( SetupState::build( $setup )['drafts_stale'] );
	}
}
