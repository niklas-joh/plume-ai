<?php
/**
 * The pages that show visitors no search description.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteCheck;

use Plume\Extension\Content;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Only published pages, only while a saved description would be printed, and only after the page itself
 * has been looked at: another plugin or the theme may print one, or hide the page from search.
 *
 * @since NEXT_VERSION
 */
final class DescriptionReader {

	/**
	 * Pages loaded at most in one check.
	 */
	public const MAX_VISITS = 200;

	/**
	 * The pages worth looking at, home page first.
	 *
	 * @since NEXT_VERSION
	 *
	 * @return int[]
	 */
	public static function candidates(): array {
		$skip = [ (int) \get_option( 'wp_page_for_privacy_policy' ), (int) \get_option( 'page_for_posts' ) ];
		foreach ( [ 'cart', 'checkout', 'myaccount' ] as $shop ) {
			$skip[] = (int) \get_option( 'woocommerce_' . $shop . '_page_id' );
		}
		$front = 'page' === \get_option( 'show_on_front' ) ? (int) \get_option( 'page_on_front' ) : 0;
		$ids   = \get_posts(
			[
				'post_type'        => 'page',
				'post_status'      => 'publish',
				'has_password'     => false,
				'numberposts'      => 1000, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_numberposts -- Every page, once a check.
				'orderby'          => [
					'menu_order' => 'ASC',
					'title'      => 'ASC',
				],
				'fields'           => 'ids',
				'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- Every language.
			]
		);
		if ( $front && in_array( $front, $ids, true ) ) {
			$ids = array_values( array_unique( array_merge( [ $front ], $ids ) ) );
		}

		return array_values( array_diff( $ids, array_filter( $skip ) ) );
	}

	/**
	 * Whether a page needs listing. Only one with no saved description needs its page loaded.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param int $post_id The page.
	 * @return bool|null True when visitors get none, false when they get one or the page is hidden from
	 *                   search, null when the page could not be looked at.
	 */
	public static function lacks( int $post_id ): ?bool {
		$seo = Content::seo( $post_id );
		if ( isset( $seo['code'] ) || '' !== trim( (string) $seo['og_description'] ) ) {
			return false;
		}
		$html = OwnPage::load( (string) \get_permalink( $post_id ) );

		return null === $html ? null : ! self::has_description( $html ) && ! self::hidden( $html );
	}

	/**
	 * Whether a page prints a search description.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param string $html The page.
	 */
	public static function has_description( string $html ): bool {
		return '' !== self::meta( $html, 'description' );
	}

	/**
	 * Whether a page asks search engines to leave it out.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param string $html The page.
	 */
	public static function hidden( string $html ): bool {
		return str_contains( strtolower( self::meta( $html, 'robots' ) ), 'noindex' );
	}

	/**
	 * The content of the named `meta` tags of a page, joined.
	 *
	 * @param string $html The page.
	 * @param string $name The name.
	 */
	private static function meta( string $html, string $name ): string {
		$tags  = new \WP_HTML_Tag_Processor( $html );
		$found = [];
		while ( $tags->next_tag( [ 'tag_name' => 'meta' ] ) ) {
			if ( strtolower( (string) $tags->get_attribute( 'name' ) ) === $name ) {
				$found[] = trim( (string) $tags->get_attribute( 'content' ) );
			}
		}

		return trim( implode( ' ', $found ) );
	}

	/**
	 * Whether there are words an AI could write a description from.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param \WP_Post $post The page.
	 */
	public static function readable( \WP_Post $post ): bool {
		$words = (string) preg_replace( '/\[[^\]]*\]/', ' ', \strip_shortcodes( $post->post_content ) );

		return '' !== trim( \wp_strip_all_tags( $words ) ) || '' !== trim( $post->post_excerpt );
	}
}
