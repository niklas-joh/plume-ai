<?php
/**
 * A picture of a page that has not been made yet.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

use Plume\PageKit\SectionKit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A whole HTML document for a sandboxed frame: the kit's blocks with WordPress's block styles and the
 * theme's colours. Nothing is saved, no shortcode runs and no AI is called.
 *
 * @since NEXT_VERSION
 */
final class PagePreview {

	/**
	 * The document, or null when the list can no longer be built.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $lookup A list from PageList.
	 * @param string               $look   One of SectionKit::LOOKS.
	 * @return string|null
	 */
	public static function document( array $lookup, string $look ): ?string {
		[ $sections ] = PageMaker::still_usable( (array) $lookup['sections'] );
		$theme        = ThemePages::for_page();
		$content      = SectionKit::for_look( $look )->page( [ 'sections' => $sections ], $theme['shows_title'] );

		return \is_wp_error( $content ) ? null : self::of_content( $content, $theme['shows_title'], (string) $lookup['title'] );
	}

	/**
	 * The document for content the kit built.
	 *
	 * @since NEXT_VERSION
	 * @param string $content     Block markup.
	 * @param bool   $shows_title Whether the theme prints the page title above it.
	 * @param string $title       Page title.
	 * @return string
	 */
	public static function of_content( string $content, bool $shows_title, string $title ): string {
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
			. \wp_style_engine_get_stylesheet_from_context( 'block-supports' );

		// The card shows this in a frame with nothing allowed, so a new window target leaves links dead.
		return '<!DOCTYPE html><html><head><meta charset="utf-8"><base target="_blank"><style>' . str_ireplace( '</style', '<\/style', $css )
			. '</style></head><body><div class="wp-site-blocks">' . $body . '</div></body></html>';
	}
}
