<?php
/**
 * The sample page shown before the site is connected.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageMake;

use Plume\Admin\AdminMenu;
use Plume\PageKit\SectionKit;
use Plume\PageMake\DesignFeels;
use Plume\PageMake\SamplePage;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Someone who may make pages sees a page in the theme, in the designer and, where a site switches it
 * on, on the first screen. Seeing it changes nothing.
 */
class SamplePageTest extends IntegrationTestCase {

	/**
	 * What the first screen knows about a site that is new to Plume.
	 *
	 * @var array<string, mixed>
	 */
	private const NEW_SITE = [
		'showCard'   => true,
		'canChoose'  => true,
		'route'      => '',
		'mustChoose' => false,
		'ownWriter'  => '',
	];

	public function setUp(): void {
		parent::setUp();
		add_theme_support( 'align-wide' );
		add_filter( 'plume_first_screen_sample_enabled', '__return_true' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	public function tearDown(): void {
		remove_theme_support( 'align-wide' );
		unset( $_GET['connect'] );
		parent::tearDown();
	}

	public function test_a_new_site_is_offered_the_sample_in_each_look(): void {
		$samples = SamplePage::urls( self::NEW_SITE );

		$this->assertSame( SectionKit::LOOKS, array_column( $samples, 'look' ) );
		foreach ( $samples as $sample ) {
			$this->assertStringContainsString( 'plume_sample=' . $sample['look'], $sample['url'] );
			$this->assertStringContainsString( '_wpnonce=', $sample['url'] );
		}
	}

	public function test_without_a_choice_of_looks_only_the_first_is_offered_and_drawn(): void {
		$mosaic = SamplePage::urls( self::NEW_SITE )[2]['url'];
		add_filter( 'plume_page_looks_enabled', '__return_false' );

		$this->assertSame( [ SectionKit::LOOKS[0] ], array_column( SamplePage::urls( self::NEW_SITE ), 'look' ) );
		$this->go_to( $mosaic );
		$this->assertFalse( is_page() );
	}

	/**
	 * @dataProvider looks
	 *
	 * @param string $look One of the page looks.
	 */
	public function test_each_look_is_drawn_as_the_section_kit_draws_it( string $look ): void {
		$pages = [];
		foreach ( SamplePage::urls( self::NEW_SITE ) as $sample ) {
			$this->go_to( $sample['url'] );
			// The picture's ID differs on every request.
			$pages[ $sample['look'] ] = preg_replace( '/1[5-9]\d{8}/', 'ID', (string) get_post()->post_content );
		}

		$this->assertStringContainsString( 'Good coffee and fresh bakes, every morning', $pages[ $look ] );
		$this->assertCount( count( SectionKit::LOOKS ), array_unique( $pages ) );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function looks(): array {
		return array_combine( SectionKit::LOOKS, array_map( static fn( string $look ): array => [ $look ], SectionKit::LOOKS ) );
	}

	public function test_the_link_draws_the_adjustments_asked_for_and_no_others(): void {
		$url    = SamplePage::urls( self::NEW_SITE )[0]['url'];
		$drawn  = function ( array $args ) use ( $url ): string {
			$this->go_to( add_query_arg( $args, $url ) );

			return preg_replace( '/1[5-9]\d{8}/', 'ID', (string) get_post()->post_content );
		};
		$square = $drawn( [ 'plume_corners' => 'square' ] );

		$this->assertStringContainsString( 'border-radius:0px', $square );
		$this->assertSame( $drawn( [] ), $drawn( [ 'plume_corners' => 'neon' ] ) );
	}

	public function test_the_painted_looks_gradient_percentages_survive_scoping(): void {
		$css = DesignFeels::sample_css( 'painted', true, true );

		$this->assertStringContainsString( '55%', $css );
	}

	public function test_the_sample_shows_a_look_in_its_own_colours_unless_the_themes_are_kept(): void {
		$url   = SamplePage::urls( self::NEW_SITE )[0]['url'];
		$drawn = function ( array $args ) use ( $url ): string {
			$this->go_to( add_query_arg( $args, $url ) );

			return preg_replace( '/1[5-9]\d{8}/', 'ID', (string) get_post()->post_content );
		};
		// The soft background of the Playful look, on the sample's cards.
		$playful = $drawn( [ 'plume_feel' => 'playful' ] );

		$this->assertStringContainsString( '#bde8ff', $playful );
		$this->assertStringNotContainsString(
			'#bde8ff',
			$drawn(
				[
					'plume_feel'        => 'playful',
					'plume_own_colours' => '1',
				]
			)
		);
		$this->assertSame( $drawn( [] ), $drawn( [ 'plume_feel' => 'neon' ] ) );

		do_action( 'wp_enqueue_scripts' );
		$this->assertStringContainsString( 'bagel-fat-one-400.woff2', implode( '', (array) wp_styles()->get_data( 'plume-sample-feel', 'after' ) ) );
	}

	public function test_a_look_that_does_not_exist_gets_the_ordinary_site(): void {
		$url = add_query_arg( SamplePage::QUERY, 'neon', SamplePage::urls( self::NEW_SITE )[0]['url'] );

		$this->go_to( $url );

		$this->assertFalse( is_page() );
	}

	/**
	 * @dataProvider connected_sites
	 *
	 * @param array<string, mixed> $change What differs from a new site.
	 */
	public function test_a_site_that_is_not_new_goes_straight_to_the_card( array $change ): void {
		$this->assertSame( [], SamplePage::urls( array_merge( self::NEW_SITE, $change ) ) );
	}

	/**
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function connected_sites(): array {
		return [
			'nothing left to show'  => [ [ 'showCard' => false ] ],
			'cannot choose'         => [ [ 'canChoose' => false ] ],
			'a route is chosen'     => [ [ 'route' => 'plume' ] ],
			'a choice is overdue'   => [ [ 'mustChoose' => true ] ],
			'an own key is writing' => [ [ 'ownWriter' => 'claude' ] ],
		];
	}

	public function test_someone_who_came_to_connect_is_not_shown_the_sample(): void {
		$_GET['connect'] = '1';

		$this->assertSame( [], SamplePage::urls( self::NEW_SITE ) );
	}

	public function test_a_person_who_cannot_make_pages_is_not_shown_the_sample(): void {
		wp_set_current_user( self::$subscriber_user_id );

		$this->assertSame( [], SamplePage::urls( self::NEW_SITE ) );
	}

	public function test_the_sample_is_off_unless_the_site_switches_it_on(): void {
		remove_filter( 'plume_first_screen_sample_enabled', '__return_true' );

		$this->assertSame( [], SamplePage::urls( self::NEW_SITE ) );
	}

	public function test_a_classic_theme_without_wide_sections_gets_the_card(): void {
		$plain = static fn(): string => 'plume-plain-theme';
		add_filter( 'pre_option_stylesheet', $plain );
		add_filter( 'pre_option_template', $plain );
		$with_wide = SamplePage::urls( self::NEW_SITE );
		remove_theme_support( 'align-wide' );

		$this->assertNotSame( [], $with_wide );
		$this->assertSame( [], SamplePage::urls( self::NEW_SITE ) );
	}

	public function test_a_theme_with_a_narrow_column_gets_the_card(): void {
		add_filter( 'pre_option_template', static fn(): string => 'twentytwentyone' );

		$this->assertSame( [], SamplePage::urls( self::NEW_SITE ) );
	}

	public function test_a_front_end_on_another_address_gets_the_card(): void {
		add_filter(
			'admin_url',
			static fn( string $url ): string => str_replace( home_url(), 'https://admin.example.net', $url )
		);

		$this->assertSame( [], SamplePage::urls( self::NEW_SITE ) );
	}

	public function test_nothing_of_the_sample_stays_in_the_object_cache(): void {
		$url = SamplePage::urls( self::NEW_SITE )[0]['url'];
		// Only the shutdown work that drawing the sample adds. WordPress restores the rest after the test.
		remove_all_actions( 'shutdown' );

		$this->go_to( $url );
		$id     = get_queried_object_id();
		$during = wp_cache_get( $id, 'posts' );
		do_action( 'shutdown' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.

		$this->assertInstanceOf( \WP_Post::class, $during );
		$this->assertFalse( wp_cache_get( $id, 'posts' ) );
		$this->assertFalse( wp_cache_get( $id, 'post_meta' ) );
		$this->assertFalse( wp_cache_get( $id + 1, 'posts' ) );
	}

	public function test_the_link_draws_the_sample_with_its_words_and_picture(): void {
		$this->go_to( SamplePage::urls( self::NEW_SITE )[0]['url'] );

		$this->assertTrue( is_page() );
		$this->assertTrue( have_posts() );
		the_post();
		$content = apply_filters( 'the_content', get_the_content() );

		$this->assertStringContainsString( 'Good coffee and fresh bakes, every morning', $content );
		$this->assertStringContainsString( SamplePage::PICTURE, $content );
		$this->assertEmpty( get_edit_post_link() );
		$this->assertStringContainsString( '<meta name="plume-sample" content="1">', $this->head() );
	}

	/**
	 * A theme that stores all its page settings as one array value renders the sample page correctly.
	 *
	 * @return void
	 */
	public function test_the_sample_can_be_drawn_where_a_theme_keeps_an_array_of_settings(): void {
		remove_all_filters( 'pre_option_template' );
		remove_all_filters( 'pre_option_stylesheet' );
		add_filter( 'pre_option_template', static fn(): string => 'blocksy' );
		add_filter( 'pre_option_stylesheet', static fn(): string => 'blocksy' );
		$this->go_to( SamplePage::urls( self::NEW_SITE )[0]['url'] );

		$all = get_post_meta( get_queried_object_id() );

		$this->assertSame( 'disabled', maybe_unserialize( $all['blocksy_post_meta_options'][0] )['has_hero_section'] );
	}

	public function test_drawing_the_sample_saves_and_sends_nothing(): void {
		global $wpdb;
		$url    = SamplePage::urls( self::NEW_SITE )[2]['url'];
		$writes = [];
		$sent   = [];
		add_filter(
			'query',
			static function ( string $query ) use ( &$writes, $wpdb ): string {
				if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $query )
					&& ( str_contains( $query, $wpdb->posts ) || str_contains( $query, $wpdb->postmeta ) || str_contains( $query, 'plume' ) )
				) {
					$writes[] = $query;
				}

				return $query;
			}
		);
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, string $address ) use ( &$sent ) {
				$sent[] = $address;

				return new \WP_Error( 'blocked', 'No requests in this test.' );
			},
			10,
			3
		);

		$this->go_to( $url );
		the_post();
		apply_filters( 'the_content', get_the_content() );
		$refused = update_post_meta( get_the_ID(), '_plume_test', 'value' );

		$this->assertFalse( $refused );
		$this->assertSame( [], $writes );
		$this->assertSame( [], $sent );
	}

	public function test_someone_who_may_make_pages_can_draw_the_sample_while_the_first_screen_is_off(): void {
		remove_filter( 'plume_first_screen_sample_enabled', '__return_true' );
		wp_set_current_user( self::$editor_user_id );

		$this->go_to( SamplePage::addresses()['mosaic'] );

		$this->assertTrue( is_page() );
	}

	public function test_a_wide_sample_on_a_phone_is_drawn_for_a_wide_screen(): void {
		wp_set_current_user( self::$editor_user_id );
		$agent                      = $_SERVER['HTTP_USER_AGENT'] ?? null;
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone) Mobile';

		$this->go_to( SamplePage::addresses()['clear'] );
		$this->assertTrue( wp_is_mobile() );
		$this->go_to( SamplePage::addresses()['clear'] . '&plume_wide=1' );
		$this->assertFalse( wp_is_mobile() );

		remove_filter( 'wp_is_mobile', '__return_false' );
		if ( null === $agent ) {
			unset( $_SERVER['HTTP_USER_AGENT'] );
		} else {
			$_SERVER['HTTP_USER_AGENT'] = $agent;
		}
	}

	private function head(): string {
		ob_start();
		do_action( 'wp_head' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.

		return (string) ob_get_clean();
	}

	/**
	 * @dataProvider uninvited_visitors
	 *
	 * @param string $role  Who asks, '' for a visitor who is signed out.
	 * @param bool   $signed Whether the address carries a good nonce for them.
	 */
	public function test_anyone_else_gets_the_ordinary_site( string $role, bool $signed ): void {
		wp_set_current_user( '' === $role ? 0 : self::factory()->user->create( [ 'role' => $role ] ) );
		$url = home_url( '/?plume_sample=clear' );
		if ( $signed ) {
			$url = add_query_arg( '_wpnonce', wp_create_nonce( SamplePage::QUERY ), $url );
		}

		$this->go_to( $url );

		$this->assertFalse( is_page() );
		$this->assertStringNotContainsString( 'name="plume-sample"', $this->head() );
	}

	/**
	 * @return array<string, array{string, bool}>
	 */
	public static function uninvited_visitors(): array {
		return [
			'signed out, no nonce'       => [ '', false ],
			'signed out, own nonce'      => [ '', true ],
			'an administrator, no nonce' => [ 'administrator', false ],
			'a subscriber with a nonce'  => [ 'subscriber', true ],
			'an author with a nonce'     => [ 'author', true ],
		];
	}

	public function test_the_plugins_screen_links_to_plume_for_people_who_can_use_it(): void {
		$links = AdminMenu::action_links( [ 'deactivate' => 'Deactivate' ] );

		$this->assertSame( 'plume_open', array_key_first( $links ) );
		$this->assertStringContainsString( 'admin.php?page=plume', $links['plume_open'] );

		wp_set_current_user( self::$subscriber_user_id );

		$this->assertSame( [ 'deactivate' => 'Deactivate' ], AdminMenu::action_links( [ 'deactivate' => 'Deactivate' ] ) );
	}
}
