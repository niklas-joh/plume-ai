<?php
/**
 * Some themes' own colours win over a section's, so rules are added while a page is shown or edited.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageMake;

use Plume\PageMake\PageMaker;
use Plume\PageMake\PagePreview;
use Plume\PageMake\ThemePages;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Words and links on coloured sections stay readable, and no other page or theme is touched.
 */
class ReadableSectionsTest extends IntegrationTestCase {

	private const SECTION = '<!-- wp:group {"metadata":{"patternName":"plume/text"},"align":"full"} --><div class="wp-block-group alignfull"></div><!-- /wp:group -->';

	/**
	 * Sign in.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( self::$editor_user_id );
		// Styles stay queued between tests.
		wp_dequeue_style( 'plume-made-page' );
		wp_deregister_style( 'plume-made-page' );
	}

	/**
	 * Themes that need rules, and something each one's rules must hold.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function themes(): array {
		return [
			'Kubio paragraphs'        => [ 'kubio', 'p:not(.has-text-color){color:inherit}' ],
			'Kubio links'             => [ 'kubio', 'a:not(.wp-element-button):hover{color:inherit' ],
			'Twenty Twenty-One links' => [ 'twentytwentyone', 'a:not(.wp-element-button):not(:focus):hover' ],
			'Twenty Twenty-One focus' => [ 'twentytwentyone', ':focus{color:var(--global--color-primary)}' ],
			'Go link hover'           => [ 'go', 'a:not(.wp-element-button):hover{color:inherit!important}' ],
			'Go outline button hover' => [ 'go', '.is-style-outline>a.wp-element-button:hover{color:inherit!important}' ],
			'Twenty Seventeen hover'  => [ 'twentyseventeen', 'a:not(.wp-element-button):hover{color:inherit!important}' ],
			'Storefront tables'       => [ 'storefront', '.wp-block-table td' ],
			'Storefront columns'      => [ 'storefront', '.wp-block-column{margin-inline:0!important}' ],
			'Heads in cropped photos' => [ 'storefront', 'img{object-position:50% 10%}' ],
			'Storefront editor words' => [ 'storefront', '.block-editor-block-list__layout:not(.has-text-color){color:inherit}' ],
			'ColorMag editor quotes'  => [ 'colormag', 'blockquote.has-text-color.has-link-color).block-editor-block-list__block em' ],
			'OceanWP editor words'    => [ 'oceanwp', '.block-editor-block-list__layout:not(.has-text-color){color:inherit}' ],
		];
	}

	/**
	 * A page holding a section Plume drew gets the theme's rules, on the site and in the editor.
	 *
	 * @dataProvider themes
	 *
	 * @param string $theme Theme folder.
	 * @param string $rule  Part of the expected rules.
	 * @return void
	 */
	public function test_a_page_with_sections_gets_the_rules( string $theme, string $rule ): void {
		$this->use_theme( $theme );
		$post = $this->page( self::SECTION );

		$this->assertStringContainsString( $rule, $this->shown( $post ) );

		$styles = ThemePages::keep_readable_in_editor( [ 'styles' => [] ], new \WP_Block_Editor_Context( [ 'post' => $post ] ) )['styles'];
		$this->assertStringContainsString( $rule, implode( '', array_column( $styles, 'css' ) ) );
	}

	/**
	 * A page Plume made keeps the rules after its section names are gone.
	 *
	 * @return void
	 */
	public function test_a_made_page_gets_the_rules_without_section_names(): void {
		$this->use_theme( 'kubio' );
		$post = $this->page( '<!-- wp:paragraph --><p>Words.</p><!-- /wp:paragraph -->' );
		update_post_meta( $post->ID, PageMaker::META, [ 'conversation' => 1 ] );

		$this->assertStringContainsString( 'color:inherit', $this->shown( $post ) );
	}

	/**
	 * Details to check are noted on any page changed in chat, which does not make it Plume's.
	 *
	 * @return void
	 */
	public function test_noted_details_alone_bring_no_rules(): void {
		$this->use_theme( 'kubio' );
		$post = $this->page( '<!-- wp:paragraph --><p>Words.</p><!-- /wp:paragraph -->' );
		update_post_meta( $post->ID, PageMaker::META, [ 'to_check' => [ 'Opening hours' ] ] );

		$this->assertSame( '', $this->shown( $post ) );
	}

	/**
	 * A page without Plume's sections is left as the theme draws it.
	 *
	 * @return void
	 */
	public function test_a_page_without_sections_is_left_alone(): void {
		$this->use_theme( 'kubio' );
		$post     = $this->page( '<!-- wp:paragraph --><p>Ordinary page.</p><!-- /wp:paragraph -->' );
		$settings = [ 'styles' => [] ];

		$this->assertSame( '', $this->shown( $post ) );
		$this->assertSame( $settings, ThemePages::keep_readable_in_editor( $settings, new \WP_Block_Editor_Context( [ 'post' => $post ] ) ) );
	}

	/**
	 * Every theme underlines links in tables and in the words of a coloured section, and leaves
	 * menus, icons, headers and footers alone. A theme without a colour fault gets no colour rule.
	 *
	 * @return void
	 */
	public function test_every_theme_underlines_links_in_words(): void {
		$this->use_theme( 'twentytwentyfive' );
		$post = $this->page( self::SECTION );
		$rule = ':is(.has-text-color.has-link-color :is(p,li),.wp-block-table) a:not(.wp-element-button,.wp-block-social-link-anchor,nav a,header a,footer a){text-decoration:underline!important}';

		$shown = $this->shown( $post );
		$this->assertStringStartsWith( $rule, $shown );
		$this->assertSame( 1, substr_count( $shown, 'color:inherit' ), 'Only the words on Mosaic pictures.' );

		$styles = ThemePages::keep_readable_in_editor( [ 'styles' => [] ], new \WP_Block_Editor_Context( [ 'post' => $post ] ) )['styles'];
		$this->assertSame( $shown, implode( '', array_column( $styles, 'css' ) ) );
	}

	/**
	 * The site editor edits no post.
	 *
	 * @return void
	 */
	public function test_an_editor_without_a_post_is_left_alone(): void {
		$this->use_theme( 'kubio' );
		$settings = [ 'styles' => [] ];

		$this->assertSame( $settings, ThemePages::keep_readable_in_editor( $settings, new \WP_Block_Editor_Context() ) );
	}

	/**
	 * Nothing about a page behind its password is printed.
	 *
	 * @return void
	 */
	public function test_a_password_protected_page_gets_no_rules(): void {
		$this->use_theme( 'kubio' );

		$this->assertSame( '', $this->shown( $this->page( self::SECTION, 'secret' ) ) );
	}

	/**
	 * The preview prints the theme's own styles too, so the rules must follow them.
	 *
	 * @return void
	 */
	public function test_the_preview_rules_follow_the_theme_styles(): void {
		$this->use_theme( 'kubio' );
		add_action(
			'wp_enqueue_scripts',
			static function (): void {
				wp_register_style( 'theme-stand-in', false, [], '1' );
				wp_enqueue_style( 'theme-stand-in' );
				wp_add_inline_style( 'theme-stand-in', '.theme-stand-in{color:red}' );
			}
		);

		$preview = PagePreview::of_content( self::SECTION, false, 'Contact us' );

		$theme       = strpos( $preview, '.theme-stand-in' );
		$readablePos = strpos( $preview, ThemePages::readable_css() );
		$this->assertNotFalse( $theme );
		$this->assertNotFalse( $readablePos );
		$this->assertGreaterThan( $theme, $readablePos );
	}

	/**
	 * A published page.
	 *
	 * @param string $content  Its blocks.
	 * @param string $password Its password, if any.
	 * @return \WP_Post
	 */
	private function page( string $content, string $password = '' ): \WP_Post {
		return self::factory()->post->create_and_get(
			[
				'post_type'     => 'page',
				'post_content'  => wp_slash( $content ),
				'post_password' => $password,
			]
		);
	}

	/**
	 * The rules printed when a page is viewed.
	 *
	 * @param \WP_Post $post Page.
	 * @return string
	 */
	private function shown( \WP_Post $post ): string {
		$this->go_to( get_permalink( $post ) );
		ThemePages::keep_readable();
		do_action( 'wp_enqueue_scripts' );

		return implode( '', (array) wp_styles()->get_data( 'plume-made-page', 'after' ) );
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
}
