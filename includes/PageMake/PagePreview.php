<?php
/**
 * A picture of a page that has not been made yet.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

use Plume\PageKit\DesignSettings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A whole HTML document for a sandboxed frame: the kit's blocks with WordPress's block styles and the
 * styles the theme gives a page. Nothing is saved, no shortcode runs and no AI is called.
 *
 * @since NEXT_VERSION
 */
final class PagePreview {

	/**
	 * ID of the page that stands in while the theme prints its styles, far above what a site reaches.
	 *
	 * @since NEXT_VERSION
	 */
	private const STAND_IN_ID = 1999999999;

	/**
	 * The document, or null when the list can no longer be built.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $lookup A list from PageList.
	 * @param string               $look   One of PageLooks::ids().
	 * @return string|null
	 */
	public static function document( array $lookup, string $look ): ?string {
		[ $sections ] = PageMaker::still_usable( (array) $lookup['sections'] );
		$made         = PageDesigner::of( $lookup, $look );
		$theme        = ThemePages::for_page( PageDesigner::bare( $made, $sections ) );
		$light        = DesignSettings::light( $lookup );
		$design       = PageLooks::settings( $look ) + ( $light ? [ 'background' => 'light' ] : [] );
		$content      = PageBuilder::draw( $sections, $design, $theme['shows_title'], $made );

		return \is_wp_error( $content ) ? null : self::of_content( $content, $theme['shows_title'], (string) $lookup['title'], $light );
	}

	/**
	 * The document for content the kit built.
	 *
	 * @since NEXT_VERSION
	 * @param string $content     Block markup.
	 * @param bool   $shows_title Whether the theme prints the page title above it.
	 * @param string $title       Page title.
	 * @param bool   $light       Whether the page was drawn with no dark background.
	 * @return string
	 */
	public static function of_content( string $content, bool $shows_title, string $title, bool $light = false ): string {
		// A form plugin's markup needs its own scripts, so a box stands in for it.
		$content = (string) preg_replace(
			'/\[(?:contact-form-7|wpforms) id="\d+"\]/',
			'<p style="border:1px dashed currentColor;border-radius:8px;padding:2.5rem;text-align:center">' . \esc_html__( 'Contact form', 'plume' ) . '</p>',
			$content
		);
		$body    = \do_blocks( $content );
		if ( $shows_title ) {
			$body = '<h1 style="text-align:center;padding:0 1.5rem">' . \esc_html( $title ) . '</h1>' . $body;
		}

		static $library_css = null;
		if ( null === $library_css ) {
			$library_path = ABSPATH . WPINC . '/css/dist/block-library/style.min.css';
			$library_css  = is_readable( $library_path ) ? (string) file_get_contents( $library_path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		}
		$css = 'body{margin:0}img{max-width:100%;height:auto}'
			. $library_css
			. \wp_get_global_stylesheet()
			. \wp_style_engine_get_stylesheet_from_context( 'block-supports' )
			. ThemePages::columns_css()
			// What do_blocks() gathered from blocks with CSS of their own, which wins over the above.
			. implode( '', (array) \wp_styles()->get_data( 'wp-block-custom-css', 'after' ) );

		$meta = ThemePages::for_page()['meta'];
		$site = self::as_on_the_site( $title, $meta );

		// The card shows this in a frame that may not open windows, so a new window target leaves links dead.
		// The theme's styles come last, to win over WordPress's as they do on the site.
		return '<!DOCTYPE html><html><head><meta charset="utf-8"><base target="_blank"><style>' . self::escape_css_content( $css )
			// The readability rules come after the theme's styles, which they are there to beat.
			. '</style>' . $site['styles']
			. '<style>' . self::escape_css_content( ThemePages::readable_css( $light ) ) . '</style>'
			. '</head><body class="' . \esc_attr( implode( ' ', $site['classes'] ) ) . '">'
			// The wrappers classic themes hang a page's background, type and spacing rules on.
			. '<div class="wp-site-blocks site"><div class="site-main"><article class="content-bg"><div class="inside-article">'
			. '<div class="entry-content single-content">' . $body . '</div></div></article></div></div></body></html>';
	}

	/**
	 * The style sheets, inline styles and body classes the theme gives a new page. Classic themes keep
	 * colours and fonts in these, outside WordPress's global styles.
	 *
	 * A theme chooses them from the page being viewed, so for this one call a page that is saved
	 * nowhere takes that place, with the settings a new page gets.
	 *
	 * @since NEXT_VERSION
	 * @param string                                      $title Page title.
	 * @param array<string, string|array<string, string>> $meta Page meta from ThemePages::for_page().
	 * @return array{styles: string, classes: string[]} Both empty when the theme fails to give them.
	 */
	private static function as_on_the_site( string $title, array $meta ): array {
		global $wp_query, $post;
		$page     = new \WP_Post(
			(object) [
				'ID'          => self::STAND_IN_ID,
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => $title,
				'filter'      => 'raw',
			]
		);
		$settings = static function ( $value, $object_id, $key, $single ) use ( $meta ) {
			if ( self::STAND_IN_ID !== (int) $object_id ) {
				return $value;
			}
			return $single || isset( $meta[ $key ] ) ? [ $meta[ $key ] ?? '' ] : [];
		};

		$saved_globals = [ $wp_query, $post ];
		$printed       = \wp_styles()->done;

		$wp_query                    = new \WP_Query(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Put back below.
		$wp_query->is_page           = true;
		$wp_query->is_singular       = true;
		$wp_query->queried_object    = $page;
		$wp_query->queried_object_id = $page->ID;
		$wp_query->posts             = [ $page ];
		$wp_query->post              = $page;
		$wp_query->post_count        = 1;
		$post                        = $page; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Put back below.
		\wp_styles()->done           = [];
		// Short lived, so a site with a persistent cache never keeps the stand-in.
		\wp_cache_set( $page->ID, $page, 'posts', MINUTE_IN_SECONDS );
		\add_filter( 'get_post_metadata', $settings, 10, 4 );

		$found = [
			'styles'  => '',
			'classes' => [],
		];
		$depth = ob_get_level();
		ob_start();
		try {
			$found['classes'] = \get_body_class();
			\wp_head();
			// A plugin may leave its own buffer open, so it is emptied into this one.
			while ( ob_get_level() > $depth + 1 && ob_end_flush() ) {
				continue;
			}
			// Scripts and comments are matched first, so a style written inside one is not copied.
			preg_match_all( '#<script\b.*?</script>|<!--.*?-->|(<style\b[^>]*>.*?</style>|<link\b[^>]*\brel=([\'"])stylesheet\\2[^>]*>)#is', (string) ob_get_contents(), $tags );
			// A classic theme's page prints an outlined button's styles after its head, so they are added here.
			$late_styles     = implode( '', (array) \wp_styles()->get_data( 'block-style-variation-styles', 'after' ) );
			$found['styles'] = implode( '', $tags[1] ) . ( '' !== $late_styles ? '<style>' . self::escape_css_content( $late_styles ) . '</style>' : '' );
		} catch ( \Throwable $error ) {
			// The picture is then drawn with WordPress's own styles.
			\do_action( 'plume_log', 'Page preview could not read the theme styles: ' . $error->getMessage(), 'warning' );
		} finally {
			while ( ob_get_level() > $depth && ob_end_clean() ) {
				continue;
			}
			\remove_filter( 'get_post_metadata', $settings, 10 );
			\wp_cache_delete( $page->ID, 'posts' );
			\wp_styles()->done   = $printed;
			[ $wp_query, $post ] = $saved_globals; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Put back.
		}

		return $found;
	}

	/**
	 * Prevents a closing style tag inside CSS from escaping the surrounding block.
	 *
	 * @since NEXT_VERSION
	 * @param string $css Raw CSS.
	 * @return string
	 */
	private static function escape_css_content( string $css ): string {
		return str_ireplace( '</style', '<\/style', $css );
	}
}
