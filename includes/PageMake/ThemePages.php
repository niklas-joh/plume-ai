<?php
/**
 * How the active theme shows a page.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Says whether the theme prints a page's title, and what to set on a new page so that it shows the
 * design as intended. A fixed list: no setting name ever comes from a model.
 *
 * Themes with no per page setting have their title turned off while a made page is shown.
 *
 * @since NEXT_VERSION
 */
final class ThemePages {

	/**
	 * Block themes whose `page-no-title` template hides the title.
	 *
	 * @since NEXT_VERSION
	 */
	private const NO_TITLE_TEMPLATE = [ 'twentytwentyfive', 'twentytwentyfour', 'ipsum' ];

	/**
	 * Classic themes. `shows_title` is false when the settings, or `hide_title()`, take the theme's
	 * title away.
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
		// These have no per page setting for the title: see hide_title().
		'hello-elementor' => [
			'shows_title' => false,
			'meta'        => [],
		],
		'storefront'      => [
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
		\add_action( 'template_redirect', [ self::class, 'hide_title' ] );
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
		$page = \is_page() ? \get_queried_object() : null;
		if ( ! $page instanceof \WP_Post || \post_password_required( $page ) ) {
			return;
		}
		$made = \get_post_meta( $page->ID, PageMaker::META, true );
		// Only a page recorded as built without a theme title. No record of it either way keeps the title.
		if ( ! \is_array( $made ) || false !== ( $made['shows_title'] ?? null )
			|| ! ( new \WP_HTML_Tag_Processor( $page->post_content ) )->next_tag( [ 'tag_name' => 'H1' ] )
		) {
			return;
		}

		\add_filter( 'hello_elementor_page_title', '__return_false' );
		\add_filter( 'ocean_display_page_header', '__return_false' );
		\add_filter( 'theme_mod_colormag_enable_page_header', '__return_false' );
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
	}

	/**
	 * What to do for a new page on the active theme.
	 *
	 * @since NEXT_VERSION
	 * @return array{shows_title: bool, template: string, meta: array<string, string|array<string, string>>}
	 */
	public static function for_page(): array {
		$theme  = \wp_get_theme();
		$themes = [ $theme->get_stylesheet(), $theme->get_template() ];

		if ( array_intersect( $themes, self::NO_TITLE_TEMPLATE )
			&& \array_key_exists( 'page-no-title', $theme->get_page_templates( null, 'page' ) )
		) {
			return [
				'shows_title' => false,
				'template'    => 'page-no-title',
				'meta'        => [],
			];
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
