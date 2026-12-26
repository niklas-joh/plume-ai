<?php
/**
 * The SEO title and description on the public page, for a site with no SEO plugin.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Modules\Seo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Content\SeoPlugins;

/**
 * Prints what was saved through Plume, and stands aside as soon as an SEO plugin is active.
 *
 * Only Plume's own meta keys are read, so nothing left behind by a removed plugin appears.
 *
 * @since NEXT_VERSION
 */
final class SeoTags {

	/**
	 * Register the front end hooks.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register(): void {
		// Late, so a title another plugin or the theme has set is left alone.
		\add_filter( 'pre_get_document_title', [ self::class, 'document_title' ], 20 );
		\add_action( 'wp_head', [ self::class, 'print_description' ], 1 );
	}

	/**
	 * The saved SEO title, in place of the one WordPress would build.
	 *
	 * @since NEXT_VERSION
	 * @param string $title Title set by an earlier filter, empty when none.
	 * @return string
	 */
	public static function document_title( $title ) {
		if ( '' !== (string) $title ) {
			return $title;
		}

		// WordPress prints a title set here as it is, so it is escaped here.
		return \esc_html( self::saved( 'meta_title' ) );
	}

	/**
	 * Print the meta description tag.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function print_description(): void {
		$description = self::saved( 'og_description' );
		if ( '' !== $description ) {
			printf( '<meta name="description" content="%s" />' . "\n", \esc_attr( $description ) );
		}
	}

	/**
	 * The saved value for the page being viewed, or an empty string when Plume must not print it.
	 *
	 * @since NEXT_VERSION
	 * @param string $field 'meta_title' or 'og_description'.
	 * @return string
	 */
	private static function saved( string $field ): string {
		// Later pages of a split post or list keep WordPress's own title, which numbers them.
		if ( ! ( \is_singular() || ( \is_home() && ! \is_front_page() ) ) || \is_paged() || (int) \get_query_var( 'page' ) > 1 ) {
			return '';
		}

		$post_id = (int) \get_queried_object_id();
		if ( 0 === $post_id || [] !== SeoPlugins::active() || \post_password_required( $post_id ) ) {
			return '';
		}

		/**
		 * Whether Plume prints a post's saved SEO title and description.
		 *
		 * Return false to stop it, for example when a theme prints its own.
		 *
		 * @since NEXT_VERSION
		 * @param bool $print   Default true.
		 * @param int  $post_id Post being viewed.
		 */
		if ( ! \apply_filters( 'plume_print_seo_tags', true, $post_id ) ) {
			return '';
		}

		return (string) \get_post_meta( $post_id, SeoPlugins::OWN_KEYS[ $field ], true );
	}
}
