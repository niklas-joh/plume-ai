<?php
/**
 * How the active theme shows a page.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

use Plume\PageKit\ThemeColours;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Says whether the theme prints a page's title, and what to set on a new page so that it shows the
 * design as intended. A fixed list: no setting name ever comes from a model.
 *
 * What a theme has no per page setting for, such as turning its title off or giving the sections
 * room, is done while a made page is shown.
 *
 * @since NEXT_VERSION
 */
final class ThemePages {

	/**
	 * Block themes with a page template that hides the title, and that template's name.
	 *
	 * @since NEXT_VERSION
	 */
	private const NO_TITLE_TEMPLATES = [
		'twentytwentyfive' => 'page-no-title',
		'twentytwentyfour' => 'page-no-title',
		'ipsum'            => 'page-no-title',
		// Extendable gives every new page a template with a title unless one is set.
		'extendable'       => 'no-title',
	];

	/**
	 * Classic themes. `shows_title` is false when the settings, or `hide_title()`, take the theme's
	 * title away. `fit_page()` gives some of them room that they have no setting for.
	 *
	 * @since NEXT_VERSION
	 */
	private const SETTINGS = [
		'astra'           => [
			'shows_title' => false,
			'meta'        => [
				'site-post-title'         => 'disabled',
				'ast-site-content-layout' => 'full-width-container',
				'site-sidebar-layout'     => 'no-sidebar',
			],
		],
		'kadence'         => [
			'shows_title' => false,
			'meta'        => [
				'_kad_post_title'            => 'hide',
				'_kad_post_layout'           => 'fullwidth',
				'_kad_post_content_style'    => 'unboxed',
				'_kad_post_vertical_padding' => 'hide',
			],
		],
		'generatepress'   => [
			'shows_title' => false,
			'meta'        => [
				'_generate-disable-headline'    => 'true',
				'_generate-sidebar-layout-meta' => 'no-sidebar',
				'_generate-full-width-content'  => 'true',
			],
		],
		// Blocksy keeps all of a page's settings in one value.
		'blocksy'         => [
			'shows_title' => false,
			'meta'        => [
				'blocksy_post_meta_options' => [
					'has_hero_section'        => 'disabled',
					'page_structure_type'     => 'type-4',
					'content_style_source'    => 'custom',
					'content_style'           => 'wide',
					'vertical_spacing_source' => 'custom',
					'content_area_spacing'    => 'none',
				],
			],
		],
		'neve'            => [
			'shows_title' => false,
			'meta'        => [
				'neve_meta_disable_title' => 'on',
				'neve_meta_container'     => 'full-width',
				'neve_meta_sidebar'       => 'full-width',
			],
		],
		'sydney'          => [
			'shows_title' => false,
			'meta'        => [
				'_sydney_page_disable_title'   => '1',
				'_sydney_page_disable_sidebar' => '1',
			],
		],
		'zakra'           => [
			'shows_title' => false,
			'meta'        => [
				// A yes or no setting, where Zakra stores "no" as an empty value.
				'zakra_page_header'           => '',
				'zakra_sidebar_layout'        => 'stretched',
				'zakra_remove_content_margin' => '1',
			],
		],
		// OceanWP's "full screen" layout scrolls sideways.
		'oceanwp'         => [
			'shows_title' => false,
			'meta'        => [ 'ocean_post_layout' => 'full-width' ],
		],
		'go'              => [
			'shows_title' => false,
			'meta'        => [ 'hide_page_title' => 'enabled' ],
		],
		// The sidebar goes by a setting, the title banner only by a hook.
		'lightning'       => [
			'shows_title' => false,
			'meta'        => [ '_lightning_design_setting' => [ 'layout' => 'col-one-no-subsection' ] ],
		],
		// The full width template is the one without the sidebar.
		'storefront'      => [
			'shows_title' => false,
			'meta'        => [ '_wp_page_template' => 'template-fullwidth.php' ],
		],
		// These have no per page setting for the title: see hide_title().
		'hello-elementor' => [
			'shows_title' => false,
			'meta'        => [],
		],
		'hestia'          => [
			'shows_title' => false,
			'meta'        => [],
		],
		'kubio'           => [
			'shows_title' => false,
			'meta'        => [],
		],
		'twentyseventeen' => [
			'shows_title' => false,
			'meta'        => [],
		],
		'twentytwentyone' => [
			'shows_title' => false,
			'meta'        => [],
		],
		'colormag'        => [
			'shows_title' => false,
			'meta'        => [],
		],
	];

	/**
	 * Listen for made pages being shown.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_hooks(): void {
		\add_action( 'template_redirect', [ self::class, 'fit_page' ] );
		\add_action( 'template_redirect', [ self::class, 'hide_title' ] );
		\add_action( 'template_redirect', [ self::class, 'keep_readable' ] );
		\add_filter( 'block_editor_settings_all', [ self::class, 'keep_readable_in_editor' ], 10, 2 );
	}

	/**
	 * Print `readable_css()` on a view of a page that holds sections Plume drew.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function keep_readable(): void {
		$post = \is_singular() && ! \is_embed() ? \get_queried_object() : null;
		if ( ! $post instanceof \WP_Post || \post_password_required( $post ) || ! self::has_sections( $post ) ) {
			return;
		}

		self::add_style( self::readable_css( PageSource::light( $post->ID ) ) );
	}

	/**
	 * The same rules for the block editor, when the page being edited holds sections Plume drew.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed>     $settings Editor settings.
	 * @param \WP_Block_Editor_Context $context  What is being edited.
	 * @return array<string, mixed>
	 */
	public static function keep_readable_in_editor( array $settings, \WP_Block_Editor_Context $context ): array {
		if ( $context->post instanceof \WP_Post && self::has_sections( $context->post ) ) {
			$settings['styles'][] = [ 'css' => self::readable_css() ];
			// The editor has no main element: its body is the page. The class is there so that a
			// theme's own editor rule on body, which may load later, does not win.
			if ( PageSource::light( $context->post->ID ) ) {
				$settings['styles'][] = [ 'css' => self::light_css( 'body.editor-styles-wrapper', '.editor-styles-wrapper' ) ];
			}
		}

		return $settings;
	}

	/**
	 * Rules that keep words and links on coloured sections readable: links underlined on every theme,
	 * and the section's colours kept on themes whose own colours win. They change only how a page is
	 * shown, never what is saved in it.
	 *
	 * @since NEXT_VERSION
	 * @param bool $light Whether the page was drawn with no dark background.
	 * @return string Rules.
	 */
	public static function readable_css( bool $light = false ): string {
		$themes = self::active_themes();
		// The kit writes both classes wherever it sets colours. Buttons have their own.
		$section = '.has-text-color.has-link-color';
		$link    = $section . ' a:not(.wp-element-button)';
		// The kit gives links in its words the text colour, or an accent close to it, so an underline has
		// to tell them apart, and some themes drop it, one of them as important. Some drop it in any table,
		// coloured or not. Menus and icons are not words.
		$css = ":is({$section} :is(p,li),.wp-block-table) a:not(.wp-element-button,.wp-block-social-link-anchor,nav a,header a,footer a){text-decoration:underline!important}";

		// Where a picture is cropped, its top stays, because that is where people's heads are.
		$designs = ':is(.plume-magazine,.plume-mosaic,.plume-showcase,.plume-sidebar,.plume-poster)';
		$css    .= "{$designs} :is(.wp-block-image,.wp-block-cover) img{object-position:50% 10%}";
		// Magazine has lines between its columns, which stand under each other on a phone.
		$css .= '@media(max-width:781px){.plume-magazine .wp-block-column[style*="border-left"]{border-left:0!important;padding-left:0!important}}';
		// Mosaic's tiles meet the edges of its wall and stand one gap apart, also on themes that put space
		// of their own in groups and columns. Words on its pictures are white.
		// The gap values (1rem) match MosaicLook::GAP; update both together.
		$css .= '.plume-mosaic>.wp-block-group__inner-container{padding:0!important;max-width:none!important}'
			. '.plume-mosaic .wp-block-columns{gap:1rem;margin-bottom:0}'
			. '.plume-mosaic .wp-block-columns+.wp-block-columns{margin-top:1rem}.plume-mosaic .wp-block-columns .wp-block-column.wp-block-column{margin-bottom:0}'
			. ':is(.plume-mosaic,.plume-edge) .wp-block-cover .has-text-color.has-link-color p{color:inherit}';
		// Parts that reach the edges meet, also on those themes. Sidebar's rail takes no room on a phone when
		// nothing is in it.
		$edge = ':is(.plume-edge,.plume-edge>.wp-block-group__inner-container)>.wp-block-columns';
		$css .= ':is(.plume-showcase,.plume-poster,.plume-edge)>.wp-block-group__inner-container{padding:0!important}'
			. ':is(.plume-showcase,.plume-edge)>.wp-block-group__inner-container{max-width:none!important}'
			. "{$edge}{gap:0;margin-block:0}{$edge}>.wp-block-column.wp-block-column{box-sizing:border-box;margin-bottom:0}"
			. '.plume-edge .wp-block-cover__inner-container>.wp-block-columns{margin-bottom:0}'
			. "@media(max-width:781px){{$edge}>.wp-block-column:empty{padding:0!important}}";

		if ( \array_intersect( [ 'kubio', 'twentytwentyone' ], $themes ) ) {
			$own  = $link;
			$over = $link;
			if ( \in_array( 'twentytwentyone', $themes, true ) ) {
				// It puts a light box behind a focused link, so the link keeps its own colour then. Away from
				// a picture it only overrides where there is a background, and a chosen colour stays elsewhere.
				$own  = '.has-background' . $link . ':not(:focus)';
				$over = $link . ':not(:focus)';
				// Over a picture nothing else sets the focused link's colour, leaving it light on that box.
				$css .= ".wp-block-cover__inner-container {$link}:focus{color:var(--global--color-primary)}";
			}
			// It also has a stronger rule again for links over a picture.
			$cover = '.wp-block-cover .wp-block-cover__inner-container ' . $over;
			$css  .= "{$own},{$own}:hover,{$cover},{$cover}:hover{color:inherit;text-decoration:underline}";
		} elseif ( \array_intersect( [ 'go', 'twentyseventeen' ], $themes ) ) {
			// Their hover colour disappears on a dark section. Go marks its own as important.
			$css .= "{$link}:hover{color:inherit!important}";
		}
		// Go colours an outline button like a link too. A filled one keeps its own colours.
		if ( \in_array( 'go', $themes, true ) ) {
			$css .= "{$section} .is-style-outline>a.wp-element-button:hover{color:inherit!important}";
		}
		// Kubio gives every paragraph the page's text colour.
		if ( \in_array( 'kubio', $themes, true ) ) {
			$css .= "{$section} p:not(.has-text-color){color:inherit}";
		}
		// Storefront gives table cells a light background of their own. It also keeps words on a picture to
		// half the screen, and puts a margin beside every column, which pulls joined parts apart.
		if ( \in_array( 'storefront', $themes, true ) ) {
			$css .= "{$designs} .wp-block-column{margin-inline:0!important}"
				. ':is(.plume-mosaic,.plume-edge) .wp-block-cover__inner-container{width:100%!important;max-width:none!important;padding:0!important}';
			$css .= "{$section} .wp-block-table td,{$section} .wp-block-table th{background-color:transparent!important}";
		}
		// ColorMag's editor makes links and italics in a quote white, on any background.
		if ( \in_array( 'colormag', $themes, true ) ) {
			// The quote may sit on a coloured section or carry the colours itself.
			$quote = ":is({$section} blockquote,blockquote{$section}).block-editor-block-list__block";
			$css  .= "{$quote} a:not(.wp-element-button),{$quote} em,{$quote} i{color:inherit}";
		}
		// Their editors paint blocks, or the lists inside them, with the theme's own text colour.
		if ( \array_intersect( [ 'oceanwp', 'storefront' ], $themes ) ) {
			$css .= "{$section} .block-editor-block-list__block:not(.has-text-color),{$section} .block-editor-block-list__layout:not(.has-text-color){color:inherit}";
		}

		if ( $light ) {
			$holds = ':root :where(main,.site-main,.entry-content)';
			$css   = self::light_css( $holds, $holds ) . $css;
		}

		return $css;
	}

	/**
	 * Rules that paint a light page's own part of the screen on a dark theme. The header and footer
	 * keep the theme's colours. Each rule weighs no more than a theme's rule for headings or links,
	 * so the colours of a section still win.
	 *
	 * @since NEXT_VERSION
	 * @param string $page   What holds the page.
	 * @param string $within What the headings and links sit in.
	 * @return string Rules, or '' on a theme that is light already.
	 */
	private static function light_css( string $page, string $within ): string {
		if ( ! ThemeColours::dark() ) {
			return '';
		}
		$plain = ThemeColours::surfaces( '', true )['plain'];
		$text  = $plain['text']['hex'];

		return "{$page}{background:{$plain['bg']['hex']};color:{$text};margin-block:0}"
			. "{$within} :where(:is(h1,h2,h3,h4,h5,h6,a:not(.wp-element-button)):not(.has-text-color)){color:inherit}";
	}

	/**
	 * Whether a page holds sections Plume drew: one it made, or any with a section added to it.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $post Page or post.
	 * @return bool
	 */
	private static function has_sections( \WP_Post $post ): bool {
		return \str_contains( $post->post_content, '"patternName":"plume/' ) || self::was_made( \get_post_meta( $post->ID, PageMaker::META, true ) );
	}

	/**
	 * Whether PageMaker::META says Plume made the page. A change asked for in chat notes details
	 * to check on any page, so the value alone does not.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $meta The stored value.
	 * @return bool
	 */
	private static function was_made( mixed $meta ): bool {
		return \is_array( $meta ) && ( isset( $meta['conversation'] ) || isset( $meta['shows_title'] ) );
	}

	/**
	 * Give a made page's sections and forms the room the theme would not.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function fit_page(): void {
		$page = self::made_page();
		if ( null === $page ) {
			return;
		}

		// Contact Form 7 sizes its fields by character count, wider than a phone allows inside a section.
		self::add_style( '.wpcf7 label{max-width:100%}.wpcf7 input:not([type="checkbox"]):not([type="radio"]),.wpcf7 select,.wpcf7 textarea{box-sizing:border-box;max-width:100%}' . self::columns_css() );

		$themes = self::active_themes();
		if ( \in_array( 'twentyseventeen', $themes, true ) ) {
			// The theme's own setting for one column, and no limit on that column.
			\add_filter( 'theme_mod_page_layout', static fn(): string => 'one-column' );
			// The theme's title, where the page keeps it, stays off the edge of the screen.
			self::add_style( '.page .site-content .wrap{max-width:none;padding-left:0;padding-right:0}.page .site-content .entry-header{padding-left:2em;padding-right:2em}body.page.page-one-column #primary.content-area{max-width:none}' );
		}
		if ( \in_array( 'kubio', $themes, true ) ) {
			self::add_style( '.wp-block-kubio-section .kubio-post-content.entry-content>.alignfull{margin-left:0;margin-right:0;max-width:none}' );
		}
	}

	/**
	 * Twenty Twenty-One holds a section's columns to its narrow reading width, which squeezes them.
	 *
	 * @since NEXT_VERSION
	 * @return string Rules that give the columns the theme's wide width, or '' on any other theme.
	 */
	public static function columns_css(): string {
		return \in_array( 'twentytwentyone', self::active_themes(), true )
			? '.entry-content .wp-block-group__inner-container>.wp-block-columns{max-width:var(--responsive--alignwide-width)!important}'
			: '';
	}

	/**
	 * Turn the theme's title off on a made page whose first heading is its title. Only while the page
	 * still holds a main heading, so that removing it brings the theme's title back.
	 *
	 * Each hook belongs to one theme and does nothing on the others.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function hide_title(): void {
		$made = null;
		$page = self::made_page( $made );
		if ( null === $page ) {
			return;
		}
		// Only a page recorded as built without a theme title. No record of it either way keeps the title.
		if ( false !== ( $made['shows_title'] ?? null )
			|| ! ( new \WP_HTML_Tag_Processor( $page->post_content ) )->next_tag( [ 'tag_name' => 'H1' ] )
		) {
			return;
		}

		\add_filter( 'hello_elementor_page_title', '__return_false' );
		\add_filter( 'ocean_display_page_header', '__return_false' );
		\add_filter( 'theme_mod_colormag_enable_page_header', '__return_false' );
		\add_filter( 'lightning_is_page_header', '__return_false' );
		\add_filter( 'theme_mod_header.title.show', '__return_false' );
		// Storefront's "Homepage" template prints the title through its own hook.
		\remove_action( 'storefront_homepage', 'storefront_homepage_header' );
		// The header held the featured image too, except on a full width front page.
		if ( \remove_action( 'storefront_page', 'storefront_page_header' )
			&& ! ( \is_front_page() && \is_page_template( 'template-fullwidth.php' ) )
		) {
			\add_action(
				'storefront_page',
				static function (): void {
					\the_post_thumbnail( 'full' );
				}
			);
		}

		$themes = self::active_themes();
		// Both print the title straight after the page's opening tag, with no hook of its own.
		if ( \in_array( 'twentyseventeen', $themes, true ) ) {
			self::blank_next_title( $page->ID );
			self::add_style( '.site-content{padding-top:0}.site-content .entry-header{margin:0;padding-bottom:0;padding-top:0}' );
		}
		// Its front page prints no title, so there is none to leave empty.
		if ( \in_array( 'twentytwentyone', $themes, true ) && ! \is_front_page() ) {
			self::blank_next_title( $page->ID );
			self::add_style( '.singular .entry-header{border-bottom:0;margin-bottom:0;margin-top:0;padding-bottom:0}' );
		}
		// These two draw a banner behind the menu, which stays as tall as the menu needs.
		if ( \in_array( 'kubio', $themes, true ) ) {
			self::add_style( '.header-inner-page #hero{min-height:0;padding-bottom:0;padding-top:0}' );
		}
		if ( \in_array( 'hestia', $themes, true ) ) {
			// The banner without its title, and no second title above the content, where that
			// layout would otherwise print one.
			\add_filter(
				'hestia_header_layout',
				static fn(): string => \doing_action( 'hestia_before_page_content' ) ? 'default' : 'no-content',
				99
			);
			self::add_style( '.page-header.header-small{height:auto;min-height:100px}' );
		}
	}

	/**
	 * The made page being viewed.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed>|null $meta Receives PageMaker::META for the page when non-null is returned.
	 * @return \WP_Post|null Null for any other view, for the card other sites embed, and for a page
	 *                       still behind its password.
	 */
	private static function made_page( &$meta = null ): ?\WP_Post {
		$page = \is_page() && ! \is_embed() ? \get_queried_object() : null;
		if ( ! $page instanceof \WP_Post || \post_password_required( $page ) ) {
			return null;
		}
		$meta = \get_post_meta( $page->ID, PageMaker::META, true );

		return self::was_made( $meta ) ? $page : null;
	}

	/**
	 * The active theme and, for a child theme, its parent.
	 *
	 * @since NEXT_VERSION
	 * @return string[]
	 */
	private static function active_themes(): array {
		return [ \get_stylesheet(), \get_template() ];
	}

	/**
	 * Print a few style rules on this view, after the theme's.
	 *
	 * @since NEXT_VERSION
	 * @param string $css Rules.
	 * @return void
	 */
	private static function add_style( string $css ): void {
		\add_action(
			'wp_enqueue_scripts',
			static function () use ( $css ): void {
				\wp_register_style( 'plume-made-page', false, [], PLUME_VERSION );
				\wp_enqueue_style( 'plume-made-page' );
				\wp_add_inline_style( 'plume-made-page', $css );
			},
			100
		);
	}

	/**
	 * Leave the page's main title empty, so that the theme prints no heading for it. Only that one
	 * time: menus and the browser tab keep the title.
	 *
	 * @since NEXT_VERSION
	 * @param int $page_id The page being viewed.
	 * @return void
	 */
	private static function blank_next_title( int $page_id ): void {
		$blank = static function ( $title, $id = 0 ) use ( &$blank, $page_id ) {
			if ( (int) $id !== $page_id ) {
				return $title;
			}
			\remove_filter( 'the_title', $blank, 99 );

			return '';
		};

		// Left registered for the full request; harmless once in_the_loop() is false.
		$armed = false;
		\add_filter(
			'post_class',
			static function ( $classes, $extra, $id ) use ( $blank, $page_id, &$armed ) {
				if ( ! $armed && \in_the_loop() && (int) $id === $page_id ) {
					$armed = true;
					\add_filter( 'the_title', $blank, 99, 2 );
				}

				return $classes;
			},
			10,
			3
		);
	}

	/**
	 * The page template Plume adds for a page without the theme's header and footer.
	 *
	 * @since NEXT_VERSION
	 */
	public const BARE_TEMPLATE = 'plume-no-header-footer';

	/**
	 * Whether this person can have a page without the theme's header and footer. It takes a block
	 * theme, and the right the Site Editor asks for.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id The person.
	 * @return bool
	 */
	public static function can_drop_header( int $user_id ): bool {
		return \wp_is_block_theme() && \user_can( $user_id, 'edit_theme_options' );
	}

	/**
	 * Whether a page uses that template.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Page.
	 * @return bool
	 */
	public static function is_bare( int $post_id ): bool {
		return self::BARE_TEMPLATE === \get_post_meta( $post_id, '_wp_page_template', true );
	}

	/**
	 * Make sure the theme has the template. It is saved as the Site Editor saves one, so it stays
	 * without Plume. One already there is left as its owner has it.
	 *
	 * @since NEXT_VERSION
	 * @return bool False when it could not be saved.
	 */
	public static function add_bare_template(): bool {
		if ( null !== \get_block_template( \get_stylesheet() . '//' . self::BARE_TEMPLATE ) ) {
			return true;
		}

		$request = new \WP_REST_Request( 'POST', '/wp/v2/templates' );
		$request->set_param( 'slug', self::BARE_TEMPLATE );
		$request->set_param( 'title', \__( 'Page without header and footer', 'plume' ) );
		$request->set_param(
			'content',
			'<!-- wp:group {"tagName":"main","layout":{"type":"default"}} -->' . "\n"
			. '<main class="wp-block-group"><!-- wp:post-content {"layout":{"type":"constrained"}} /--></main>' . "\n"
			. '<!-- /wp:group -->'
		);

		return ! \rest_do_request( $request )->is_error();
	}

	/**
	 * What to do for a new page on the active theme.
	 *
	 * @since NEXT_VERSION
	 * @param bool $bare Whether the page goes without the theme's header and footer.
	 * @return array{shows_title: bool, template: string, meta: array<string, string|array<string, string>>}
	 */
	public static function for_page( bool $bare = false ): array {
		if ( $bare && \wp_is_block_theme() ) {
			return [
				'shows_title' => false,
				'template'    => self::BARE_TEMPLATE,
				'meta'        => [],
			];
		}

		$theme  = \wp_get_theme();
		$themes = self::active_themes();

		foreach ( self::NO_TITLE_TEMPLATES as $name => $template ) {
			if ( \in_array( $name, $themes, true )
				&& \array_key_exists( $template, $theme->get_page_templates( null, 'page' ) )
			) {
				return [
					'shows_title' => false,
					'template'    => $template,
					'meta'        => [],
				];
			}
		}

		foreach ( self::SETTINGS as $name => $settings ) {
			if ( \in_array( $name, $themes, true ) ) {
				return [
					'shows_title' => $settings['shows_title'],
					'template'    => '',
					'meta'        => $settings['meta'],
				];
			}
		}

		return [
			'shows_title' => ! \wp_is_block_theme() || self::template_prints_title( $theme->get_stylesheet() ),
			'template'    => '',
			'meta'        => [],
		];
	}

	/**
	 * The settings for_page() stands for, as they are stored on a page.
	 *
	 * @since NEXT_VERSION
	 * @param array{shows_title: bool, template: string, meta: array<string, string|array<string, string>>} $theme From for_page().
	 * @return array<string, string|array<string, string>> Meta key => value.
	 */
	public static function meta_of( array $theme ): array {
		return $theme['meta'] + ( '' === $theme['template'] ? [] : [ '_wp_page_template' => $theme['template'] ] );
	}

	/**
	 * What the model writing a whole page is told about the page title. Without it, a theme that
	 * shows the title gets an opening heading that says the same words again.
	 *
	 * @since NEXT_VERSION
	 * @return string The instruction, or '' where the theme shows no title and the first section's
	 *                heading is the only one.
	 */
	public static function title_rule(): string {
		return self::for_page()['shows_title']
			? 'The theme shows the page title as a heading above the page. Do not repeat the words of that title in the first section\'s title, unless the person asked for those words there: say something else, such as what the page offers. If they ask you to remove the heading above the page, tell them it comes from their theme, so changing the page\'s words does not remove it.'
			: '';
	}

	/**
	 * What the model changing a made page is told when the theme shows its title. Without it,
	 * asked to remove a title that shows twice, it can neither tell where the other one comes
	 * from nor say that no change to the page removes it.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $post Page or post being changed.
	 * @return string The instruction, or '' unless Plume made this page on a theme whose title it
	 *                could not turn off, and no other template was chosen since.
	 */
	public static function repeated_title_rule( \WP_Post $post ): string {
		if ( 'page' !== $post->post_type ) {
			return '';
		}
		$made = \get_post_meta( $post->ID, PageMaker::META, true );
		if ( ! self::was_made( $made ) || empty( $made['shows_title'] ) || '' !== (string) \get_page_template_slug( $post ) ) {
			return '';
		}

		return 'The theme shows the page title as a heading above the page, outside its content, so no change to the page removes it. If the first heading of the page repeats that title and the person wants one of them gone, reword that heading, and say that the title above the page comes from their theme and stays.';
	}

	/**
	 * The settings of meta_of() as they are written over what a page holds. A theme that keeps all
	 * of a page's choices in one value gets only its own keys changed there.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, string|array<string, string>> $meta   From meta_of().
	 * @param array<string, mixed>                        $stored Meta key => what the page holds.
	 * @return array<string, mixed>
	 */
	public static function over( array $meta, array $stored ): array {
		foreach ( $meta as $key => $value ) {
			if ( \is_array( $value ) && \is_array( $stored[ $key ] ?? null ) ) {
				$meta[ $key ] = array_merge( $stored[ $key ], $value );
			}
		}

		return $meta;
	}

	/**
	 * Every meta key that meta_of() can give, on any theme.
	 *
	 * @since NEXT_VERSION
	 * @return string[]
	 */
	public static function meta_keys(): array {
		$keys = [ '_wp_page_template' ];
		foreach ( self::SETTINGS as $settings ) {
			$keys = array_merge( $keys, array_keys( $settings['meta'] ) );
		}

		return array_values( array_unique( $keys ) );
	}

	/**
	 * Whether a block theme's page template holds the title block.
	 *
	 * @since NEXT_VERSION
	 * @param string $stylesheet Theme.
	 * @return bool True when it does, or when no template can be read: two headings are a smaller
	 *              fault than none.
	 */
	private static function template_prints_title( string $stylesheet ): bool {
		foreach ( [ 'page', 'singular', 'index' ] as $slug ) {
			$template = \get_block_template( $stylesheet . '//' . $slug );
			if ( null !== $template ) {
				return self::holds_title( \parse_blocks( (string) $template->content ), 0 );
			}
		}

		return true;
	}

	/**
	 * Look for the title block, through patterns and template parts.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @param int                              $depth  How many patterns and parts deep.
	 * @return bool
	 */
	private static function holds_title( array $blocks, int $depth ): bool {
		foreach ( $blocks as $block ) {
			$name = $block['blockName'] ?? '';
			if ( 'core/post-title' === $name ) {
				return true;
			}
			$inside = $block['innerBlocks'] ?? [];
			if ( $depth < 3 && 'core/pattern' === $name ) {
				$pattern = \WP_Block_Patterns_Registry::get_instance()->get_registered( (string) ( $block['attrs']['slug'] ?? '' ) );
				if ( $pattern && self::holds_title( \parse_blocks( (string) $pattern['content'] ), $depth + 1 ) ) {
					return true;
				}
			}
			if ( $inside && self::holds_title( $inside, $depth ) ) {
				return true;
			}
		}

		return false;
	}
}
