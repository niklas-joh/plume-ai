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
		// Styles stay queued between tests.
		wp_dequeue_style( 'plume-made-page' );
		wp_deregister_style( 'plume-made-page' );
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
			'Lightning'       => [ 'lightning' ],
			'Kubio'           => [ 'kubio' ],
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
	 * Hestia prints the title in its banner, or above the content once the banner has none, so
	 * each place is told something different.
	 *
	 * @return void
	 */
	public function test_hestia_prints_the_title_in_neither_place(): void {
		$this->use_theme( 'hestia' );
		$id = $this->made();
		$this->show( $id );
		$above_content = '';
		add_action(
			'hestia_before_page_content',
			static function () use ( &$above_content ): void {
				$above_content = apply_filters( 'hestia_header_layout', 'classic-blog' );
			}
		);

		do_action( 'hestia_before_page_content' );

		$this->assertSame( 'default', $above_content );
		$this->assertSame( 'no-content', apply_filters( 'hestia_header_layout', 'classic-blog' ) );
	}

	/**
	 * Themes that print the title with no hook of its own.
	 *
	 * @return array<string, array{string}>
	 */
	public static function themes_without_a_title_hook(): array {
		return [
			'Twenty Seventeen'  => [ 'twentyseventeen' ],
			'Twenty Twenty-One' => [ 'twentytwentyone' ],
		];
	}

	/**
	 * The page's heading is left empty once. Menus and the browser tab keep the title.
	 *
	 * @dataProvider themes_without_a_title_hook
	 *
	 * @param string $theme Theme folder.
	 * @return void
	 */
	public function test_only_the_page_heading_loses_the_title( string $theme ): void {
		$this->use_theme( $theme );
		$id = $this->made();
		$this->show( $id );

		$this->assertSame( 'Contact us', get_the_title( $id ) );
		the_post();
		get_post_class( '', $id );

		$this->assertSame( '', get_the_title( $id ) );
		$this->assertSame( 'Contact us', get_the_title( $id ) );
	}

	/**
	 * A second post_class call while in the loop does not re-arm the title filter.
	 *
	 * @dataProvider themes_without_a_title_hook
	 *
	 * @param string $theme Theme folder.
	 * @return void
	 */
	public function test_post_class_firing_twice_does_not_re_blank_the_title( string $theme ): void {
		$this->use_theme( $theme );
		$id = $this->made();
		$this->show( $id );

		the_post();
		get_post_class( '', $id );
		$this->assertSame( '', get_the_title( $id ) );
		get_post_class( '', $id );

		$this->assertSame( 'Contact us', get_the_title( $id ) );
	}

	/**
	 * Twenty Seventeen is told to use a one-column layout on a made page.
	 *
	 * @return void
	 */
	public function test_twenty_seventeen_made_page_uses_one_column_layout(): void {
		$this->use_theme( 'twentyseventeen' );
		$id = $this->made();
		$this->show( $id );
		ThemePages::fit_page();

		$this->assertSame( 'one-column', get_theme_mod( 'page_layout' ) );
	}

	/**
	 * A made page keeps Twenty Twenty-One's title when it was built to sit under it, and still
	 * gets wide columns.
	 *
	 * @return void
	 */
	public function test_a_made_page_under_the_theme_title_still_gets_room(): void {
		$this->use_theme( 'twentytwentyone' );
		$id = $this->made();
		update_post_meta( $id, PageMaker::META, [ 'shows_title' => true ] );

		$this->show( $id );
		ThemePages::fit_page();
		do_action( 'wp_enqueue_scripts' );

		$this->assertStringContainsString( '.wp-block-columns', self::made_page_css() );
		the_post();
		get_post_class( '', $id );
		$this->assertSame( 'Contact us', get_the_title( $id ) );
	}

	/**
	 * Only made pages are refitted.
	 *
	 * @return void
	 */
	public function test_a_page_plume_did_not_make_is_not_refitted(): void {
		$this->use_theme( 'twentytwentyone' );
		$id = self::factory()->post->create( [ 'post_type' => 'page' ] );

		$this->show( $id );
		ThemePages::fit_page();
		do_action( 'wp_enqueue_scripts' );

		$this->assertFalse( wp_style_is( 'plume-made-page' ) );
	}

	/**
	 * A change asked for in chat notes what is left to check, which does not make the page ours.
	 *
	 * @return void
	 */
	public function test_a_page_changed_by_asking_is_not_refitted(): void {
		$this->use_theme( 'twentytwentyone' );
		$id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		update_post_meta( $id, PageMaker::META, [ 'to_check' => [] ] );

		$this->show( $id );
		ThemePages::fit_page();
		do_action( 'wp_enqueue_scripts' );

		$this->assertFalse( wp_style_is( 'plume-made-page' ) );
	}

	/**
	 * The card other sites embed keeps the page's title.
	 *
	 * @return void
	 */
	public function test_an_embedded_card_keeps_the_title(): void {
		$this->use_theme( 'twentyseventeen' );
		$id = $this->made();
		wp_publish_post( $id );

		$this->go_to( get_post_embed_url( $id ) );
		$this->assertTrue( is_embed() );
		ThemePages::hide_title();
		the_post();
		get_post_class( '', $id );

		$this->assertSame( 'Contact us', get_the_title( $id ) );
	}

	/**
	 * Twenty Twenty-One prints no title on a front page, so the next place to use it keeps it.
	 *
	 * @return void
	 */
	public function test_a_twenty_twenty_one_front_page_keeps_the_title_elsewhere(): void {
		$this->use_theme( 'twentytwentyone' );
		$id = $this->made();
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $id );

		$this->show( $id );
		$this->assertTrue( is_front_page() );
		the_post();
		get_post_class( '', $id );

		$this->assertSame( 'Contact us', get_the_title( $id ) );
	}

	/**
	 * Contact Form 7's fields are held to the width of a made page's section.
	 *
	 * @return void
	 */
	public function test_form_fields_on_a_made_page_stay_inside_the_screen(): void {
		$id = $this->made();

		$this->show( $id );
		ThemePages::fit_page();
		do_action( 'wp_enqueue_scripts' );

		$this->assertStringContainsString( '.wpcf7', self::made_page_css() );
		$this->assertTrue( wp_style_is( 'plume-made-page' ) );
	}

	/**
	 * What is set on a new page, for themes that have a setting.
	 *
	 * @return array<string, array{string, array<string, mixed>}>
	 */
	public static function page_settings(): array {
		return [
			'Go'         => [ 'go', [ 'hide_page_title' => 'enabled' ] ],
			'Lightning'  => [ 'lightning', [ '_lightning_design_setting' => [ 'layout' => 'col-one-no-subsection' ] ] ],
			'Storefront' => [ 'storefront', [ '_wp_page_template' => 'template-fullwidth.php' ] ],
		];
	}

	/**
	 * A new page takes the theme's own setting for no title or no sidebar.
	 *
	 * @dataProvider page_settings
	 *
	 * @param string               $theme Theme folder.
	 * @param array<string, mixed> $meta  Expected settings.
	 * @return void
	 */
	public function test_a_new_page_takes_the_theme_settings( string $theme, array $meta ): void {
		$this->use_theme( $theme );
		$id = $this->made();

		foreach ( $meta as $key => $value ) {
			$this->assertSame( $value, get_post_meta( $id, $key, true ) );
		}
	}

	/**
	 * Extendable gives a new page a template with a title unless one is set.
	 *
	 * @return void
	 */
	public function test_a_new_page_on_extendable_takes_its_template_without_a_title(): void {
		$this->use_theme( 'extendable' );
		add_filter( 'theme_page_templates', static fn( array $templates ): array => $templates + [ 'no-title' => 'No title' ] );

		$this->assertSame(
			[
				'shows_title' => false,
				'template'    => 'no-title',
				'meta'        => [],
			],
			ThemePages::for_page()
		);
	}

	/**
	 * The rules printed for the made page being viewed.
	 *
	 * @return string
	 */
	private static function made_page_css(): string {
		return implode( '', (array) wp_styles()->get_data( 'plume-made-page', 'after' ) );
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
			&& false === apply_filters( 'lightning_is_page_header', true )
			&& false === get_theme_mod( 'header.title.show', true )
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
