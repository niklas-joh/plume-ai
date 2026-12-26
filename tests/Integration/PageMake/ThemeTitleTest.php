<?php
/**
 * Themes with no per page title setting have their title turned off while a made page is shown.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageMake;

use Plume\PageMake\PageList;
use Plume\PageMake\PageMaker;
use Plume\PageMake\PageTools;
use Plume\PageMake\SamplePage;
use Plume\PageMake\ThemePages;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * A made page shows one title: its own first heading. Any other page keeps the theme's.
 */
class ThemeTitleTest extends IntegrationTestCase {

	/**
	 * Sign in, and give the themes' title hooks something to take away.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( self::$editor_user_id );
		add_action( 'storefront_page', 'storefront_page_header', 10 );
		add_action( 'storefront_homepage', 'storefront_homepage_header', 10 );
	}

	/**
	 * Themes whose title only a hook can turn off.
	 *
	 * @return array<string, array{string}>
	 */
	public static function themes(): array {
		return [
			'Hello Elementor' => [ 'hello-elementor' ],
			'OceanWP'         => [ 'oceanwp' ],
			'Storefront'      => [ 'storefront' ],
			'ColorMag'        => [ 'colormag' ],
		];
	}

	/**
	 * A made page brings its own main heading, and the theme's title goes while it is shown.
	 *
	 * @dataProvider themes
	 *
	 * @param string $theme Theme folder.
	 * @return void
	 */
	public function test_a_made_page_shows_only_its_own_title( string $theme ): void {
		$this->use_theme( $theme );
		$id = $this->made();

		$this->show( $id );

		$this->assertMatchesRegularExpression( '#<h1[^>]*>Get in touch</h1>#', get_post( $id )->post_content );
		$this->assertTrue( self::title_is_off() );
		$this->assertSame( 10, has_action( 'template_redirect', [ ThemePages::class, 'hide_title' ] ) );
	}

	/**
	 * Ways a page still needs the theme's title.
	 *
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function pages_that_need_the_title(): array {
		return [
			'its main heading was removed' => [ [ 'post_content' => '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->' ] ],
			'it asks for a password'       => [ [ 'post_password' => 'secret' ] ],
		];
	}

	/**
	 * A made page whose own heading would not be seen keeps the theme's title.
	 *
	 * @dataProvider pages_that_need_the_title
	 *
	 * @param array<string, mixed> $change What is changed after the page was made.
	 * @return void
	 */
	public function test_a_made_page_without_a_heading_to_show_keeps_the_theme_title( array $change ): void {
		$this->use_theme( 'storefront' );
		$id = $this->made();
		wp_update_post( wp_slash( [ 'ID' => $id ] + $change ) );

		$this->show( $id );

		$this->assertFalse( self::title_is_off() );
		$this->assertSame( 10, has_action( 'storefront_page', 'storefront_page_header' ) );
	}

	/**
	 * A page somebody wrote themselves is left as the theme shows it, heading or not.
	 *
	 * @return void
	 */
	public function test_a_page_plume_did_not_make_keeps_the_theme_title(): void {
		$id = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => '<!-- wp:heading {"level":1} --><h1 class="wp-block-heading">Mine</h1><!-- /wp:heading -->',
			]
		);

		$this->show( $id );

		$this->assertFalse( self::title_is_off() );
		$this->assertSame( 10, has_action( 'storefront_page', 'storefront_page_header' ) );
	}

	/**
	 * Storefront keeps a featured image in its title area, so it is still shown.
	 *
	 * @return void
	 */
	public function test_a_featured_image_is_still_shown_on_storefront(): void {
		$this->use_theme( 'storefront' );
		$id = $this->made();
		update_post_meta( $id, '_thumbnail_id', self::factory()->attachment->create() );
		add_filter( 'post_thumbnail_html', static fn(): string => 'THE PICTURE' );

		$this->show( $id );
		the_post();
		ob_start();
		do_action( 'storefront_page' );

		$this->assertSame( 'THE PICTURE', ob_get_clean() );
	}

	/**
	 * Storefront shows no title area on a full width front page, so none of it is put back.
	 *
	 * @return void
	 */
	public function test_a_full_width_storefront_front_page_gets_no_featured_image(): void {
		$this->use_theme( 'storefront' );
		$id = $this->made();
		update_post_meta( $id, '_wp_page_template', 'template-fullwidth.php' );
		update_post_meta( $id, '_thumbnail_id', self::factory()->attachment->create() );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $id );
		add_filter( 'post_thumbnail_html', static fn(): string => 'THE PICTURE' );

		$this->show( $id );
		the_post();
		ob_start();
		do_action( 'storefront_page' );

		$this->assertSame( '', ob_get_clean() );
	}

	/**
	 * The designer's sample is drawn as a made page would be.
	 *
	 * @dataProvider themes
	 *
	 * @param string $theme Theme folder.
	 * @return void
	 */
	public function test_the_sample_page_shows_only_its_own_title( string $theme ): void {
		$this->use_theme( $theme );
		// The sample is only drawn where wide sections have room.
		$had_wide = current_theme_supports( 'align-wide' );
		add_theme_support( 'align-wide' );
		$addresses = SamplePage::addresses();
		$this->go_to( (string) reset( $addresses ) );

		ThemePages::hide_title();
		if ( ! $had_wide ) {
			remove_theme_support( 'align-wide' );
		}

		$this->assertTrue( self::title_is_off() );
	}

	/**
	 * Whether every theme's title output has been turned off.
	 *
	 * @return bool
	 */
	private static function title_is_off(): bool {
		return false === apply_filters( 'hello_elementor_page_title', true )
			&& false === apply_filters( 'ocean_display_page_header', true )
			&& false === get_theme_mod( 'colormag_enable_page_header', true )
			&& false === has_action( 'storefront_page', 'storefront_page_header' )
			&& false === has_action( 'storefront_homepage', 'storefront_homepage_header' );
	}

	/**
	 * Act as if a theme were active.
	 *
	 * @param string $theme Theme folder.
	 * @return void
	 */
	private function use_theme( string $theme ): void {
		add_filter( 'pre_option_template', static fn(): string => $theme );
		add_filter( 'pre_option_stylesheet', static fn(): string => $theme );
	}

	/**
	 * Visit a page as far as the theme being about to draw it.
	 *
	 * @param int $id Page.
	 * @return void
	 */
	private function show( int $id ): void {
		wp_publish_post( $id );
		$this->go_to( get_permalink( $id ) );
		$this->assertTrue( is_page() );

		ThemePages::hide_title();
	}

	/**
	 * A page planned in chat and made.
	 *
	 * @return int Post ID.
	 */
	private function made(): int {
		$plan = ( new PageTools() )->plan(
			[
				'title'    => 'Contact us',
				'analysis' => 'A contact page.',
				'sections' => [
					[
						'type'  => 'hero',
						'tone'  => 'plain',
						'title' => 'Get in touch',
						'text'  => 'We are happy to hear from you.',
					],
					[
						'type'  => 'text',
						'tone'  => 'plain',
						'title' => 'What to expect',
						'text'  => 'We reply within two working days.',
					],
				],
			],
			self::$editor_user_id
		);
		$this->assertSame( 'page_ready', $plan['status'] ?? $plan['error'] );
		$this->assertNotWPError( ( new PageMaker() )->make( $plan['id'], self::$editor_user_id ) );

		return (int) PageList::get( $plan['id'] )['post_id'];
	}
}
