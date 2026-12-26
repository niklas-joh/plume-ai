<?php
/**
 * Integration tests: publishing the new site.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\SiteSetup;

use Plume\Tools\ToolPermissions;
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
				'post_date' => '2020-01-01 00:00:00',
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

	/**
	 * Publish, dying as soon as the hook fires.
	 */
	private function publish_and_die( array $request, string $hook, callable $when ): void {
		$die = static function ( mixed ...$args ) use ( $when ): void {
			if ( $when( ...$args ) ) {
				throw new \RuntimeException( 'died' );
			}
		};
		add_action( $hook, $die, 1000, 3 );
		try {
			Publisher::publish( $request );
			$this->fail( 'It was meant to die.' );
		} catch ( \RuntimeException ) {
			remove_action( $hook, $die, 1000 );
		}
	}

	private static function about_goes_live( string $to, string $from, \WP_Post $post ): bool {
		return 'publish' === $to && 'publish' !== $from && 'About' === $post->post_title;
	}

	public function test_a_menu_the_person_edited_between_two_presses_is_not_overwritten_by_putting_back(): void {
		$request = $this->checked_setup();
		$alter   = static function ( array $data ): array {
			if ( 'wp_navigation' === $data['post_type'] && str_contains( $data['post_content'], 'Contact' ) ) {
				$data['post_content'] .= 'x';
			}

			return $data;
		};
		add_filter( 'wp_insert_post_data', $alter );
		$this->assertSame( 'would_alter', Publisher::publish( $request )['refusal']['code'] );
		remove_filter( 'wp_insert_post_data', $alter );
		wp_update_post(
			[
				'ID'           => $this->nav,
				'post_content' => wp_slash( self::OLD_LINK . '<!-- wp:navigation-link {"label":"Mine","url":"/mine/","kind":"custom"} /-->' ),
			]
		);

		$this->assertSame( [ 'refusal' => null ], Publisher::publish( $this->publish_request() ) );
		Publisher::undo();

		preg_match_all( '/"label":"([^"]+)"/', $this->menu_content(), $labels );
		$this->assertSame( [ 'Old', 'Mine' ], $labels[1] );
	}

	public function test_a_refused_relink_publishes_nothing_until_every_page_is_relinked(): void {
		$this->checked_setup();
		$revision = $this->autosave( $this->page_id( 'p2' ) );
		$this->set_permalink_structure( '/%postname%/' );

		$refusal = Publisher::publish( $this->publish_request() )['refusal'];

		$this->assertSame( 'edited', $refusal['code'] );
		$this->assertStringContainsString( 'About', $refusal['message'] );
		$this->assertSame( 'draft', get_post_status( $this->page_id( 'p1' ) ) );
		wp_delete_post_revision( $revision );
		$this->assertSame( [ 'refusal' => null ], Publisher::publish( $this->publish_request() ) );
		$path = SetupStore::read()['pages']['p3']['path'];
		$this->assertStringContainsString( 'href="' . $path . '"', (string) get_post( $this->page_id( 'p2' ) )->post_content );
	}

	public function test_a_page_in_the_bin_after_a_half_publish_is_named_and_goes_live_once_restored(): void {
		$request = $this->checked_setup();
		$this->publish_and_die( $request, 'transition_post_status', [ self::class, 'about_goes_live' ] );
		$home    = $this->page_id( 'p1' );
		$contact = $this->page_id( 'p3' );

		foreach ( [
			'Home'    => $home,
			'Contact' => $contact,
		] as $title => $id ) {
			wp_trash_post( $id );
			$refusal = Publisher::publish( $this->publish_request() )['refusal'];
			$this->assertSame( 'in_bin', $refusal['code'] );
			$this->assertStringContainsString( $title, $refusal['message'] );
			wp_untrash_post( $id );
		}

		$this->assertSame( [ 'refusal' => null ], Publisher::publish( $this->publish_request() ) );
		$this->assertSame( 'publish', get_post_status( $home ) );
		$this->assertSame( 'publish', get_post_status( $contact ) );
	}

	public function test_a_death_after_the_record_is_done_still_leaves_the_set_up_live(): void {
		$request = $this->checked_setup();
		$this->publish_and_die(
			$request,
			'update_option_' . SetupStore::UNDO,
			static fn( mixed $old, array $record ): bool => $record['done']
		);

		$this->assertSame( [ 'refusal' => null ], Publisher::publish( $this->publish_request() ) );

		$this->assertSame( 'live', SetupStore::read()['step'] );
	}

	public static function front_options(): array {
		return [
			'between the two options' => [ 'update_option_page_on_front' ],
			'after both'              => [ 'update_option_show_on_front' ],
		];
	}

	/**
	 * @dataProvider front_options
	 */
	public function test_a_second_press_keeps_the_front_page_choice_the_first_recorded( string $hook ): void {
		$request = $this->checked_setup();
		$this->publish_and_die( $request, $hook, static fn(): bool => true );

		Publisher::publish( $this->publish_request() );

		$this->assertTrue( SetupStore::read_record()['front']['done'] );
		$this->assertSame( 'page', get_option( 'show_on_front' ) );
	}

	public function test_a_sample_page_edited_between_two_presses_stays_online(): void {
		$sample  = $this->sample;
		$request = $this->checked_setup();
		$this->publish_and_die( $request, 'transition_post_status', [ self::class, 'about_goes_live' ] );
		wp_update_post(
			[
				'ID'           => $sample,
				'post_content' => 'Words of my own.',
			]
		);

		$this->assertSame( [ 'refusal' => null ], Publisher::publish( $this->publish_request() ) );

		$this->assertSame( 'publish', get_post_status( $sample ) );
	}

	public function test_a_page_published_by_hand_stays_live_also_after_putting_back(): void {
		$menu = wp_create_nav_menu( 'Main' );
		$this->use_classic_theme( [ 'primary' ] );
		set_theme_mod( 'nav_menu_locations', [ 'primary' => $menu ] );
		$this->checked_setup();
		$about   = $this->page_id( 'p2' );
		$contact = $this->page_id( 'p3' );
		wp_publish_post( $about );

		$this->assertSame( [ 'refusal' => null ], Publisher::publish( $this->publish_request() ) );
		$this->assertContains( $about, $this->linked( $menu ) );
		$left = Publisher::undo()['left'];

		$this->assertSame( 'publish', get_post_status( $about ) );
		$this->assertSame( 'draft', get_post_status( $contact ) );
		$this->assertSame( [ 'About' ], array_column( $left, 'title' ) );
		$this->assertNull( SetupStore::read_record() );
	}

	public function test_a_page_waiting_for_review_is_named_with_what_to_do(): void {
		$this->checked_setup();
		wp_update_post(
			[
				'ID'          => $this->page_id( 'p2' ),
				'post_status' => 'pending',
			]
		);

		$refusal = Publisher::publish( $this->publish_request() )['refusal'];

		$this->assertSame( 'not_a_draft', $refusal['code'] );
		$this->assertStringContainsString( 'About: Set it back to draft', $refusal['message'] );
	}

	public function test_publishing_switched_off_is_said_once_for_the_site_with_the_way_to_settings(): void {
		$request = $this->checked_setup();
		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_NEVER );

		$refusal = Publisher::publish( $request )['refusal'];
		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::default_mode( ToolPermissions::PUBLISH_POST ) );

		$this->assertSame( 'Publishing is switched off in the Plume settings.', $refusal['message'] );
		$this->assertStringContainsString( 'page=plume-settings', $refusal['url'] );
		$this->assertNull( SetupStore::read_record() );
	}

	public function test_a_page_deleted_after_a_half_publish_leaves_putting_back(): void {
		$request = $this->checked_setup();
		$this->publish_and_die( $request, 'transition_post_status', [ self::class, 'about_goes_live' ] );
		wp_delete_post( $this->page_id( 'p1' ), true );

		$refusal = Publisher::publish( $this->publish_request() )['refusal'];
		$this->assertStringContainsString( 'Home has been deleted', $refusal['message'] );
		Publisher::undo();

		$this->assertNull( SetupStore::read_record() );
		$this->assertSame( 'draft', get_post_status( $this->page_id( 'p3' ) ) );
	}
}
