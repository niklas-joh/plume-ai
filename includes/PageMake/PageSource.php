<?php
/**
 * What a made page was built from.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The section list and design are kept with the page as private meta, so that the page can be
 * given another design later. Nothing reads them yet. Meta is deleted with the page, is not
 * offered over REST and is left out of exports and translations.
 *
 * @since NEXT_VERSION
 */
final class PageSource {

	/**
	 * Meta key. The leading underscore makes it protected.
	 *
	 * @since NEXT_VERSION
	 */
	public const META_KEY = '_plume_page_sections';

	/**
	 * Keep the list out of export files and translations.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_hooks(): void {
		\add_filter( 'wxr_export_skip_postmeta', [ self::class, 'skip_export' ], 10, 2 );
		\add_filter( 'pll_copy_post_metas', [ self::class, 'keep_off_translations' ] );
	}

	/**
	 * Keep what a new page was drawn from.
	 *
	 * @since NEXT_VERSION
	 * @param int                   $post_id  The page.
	 * @param array<int, mixed>     $sections Sections as drawn.
	 * @param array<string, string> $design   Its design's settings.
	 * @return void
	 */
	public static function keep( int $post_id, array $sections, array $design ): void {
		\update_post_meta(
			$post_id,
			self::META_KEY,
			\wp_slash(
				[
					'post_id'  => $post_id,
					'sections' => $sections,
					'design'   => $design,
					'kit'      => PLUME_VERSION,
				]
			)
		);
	}

	/**
	 * What a page was drawn from.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id The page.
	 * @return array{post_id: int, sections: array<int, mixed>, design: array<string, string>, kit: string}|null
	 *         Null for a page with none, such as one copied from another by a plugin.
	 */
	public static function of( int $post_id ): ?array {
		$kept = \get_post_meta( $post_id, self::META_KEY, true );

		return \is_array( $kept ) && ( $kept['post_id'] ?? 0 ) === $post_id ? $kept : null;
	}

	/**
	 * Note the design a page was drawn again in.
	 *
	 * @since NEXT_VERSION
	 * @param int                   $post_id The page.
	 * @param array<string, string> $design  Its new design's settings.
	 * @return void
	 */
	public static function redrawn( int $post_id, array $design ): void {
		$kept = self::of( $post_id );
		if ( null !== $kept ) {
			$kept['design'] = $design;
			\update_post_meta( $post_id, self::META_KEY, \wp_slash( $kept ) );
		}
	}

	/**
	 * Filter callback: leave the list out of an export.
	 *
	 * @since NEXT_VERSION
	 * @param mixed  $skip     Whether the meta is already left out.
	 * @param string $meta_key Meta key.
	 * @return bool
	 */
	public static function skip_export( $skip, string $meta_key ): bool {
		return self::META_KEY === $meta_key || (bool) $skip;
	}

	/**
	 * Filter callback: leave the list out of what Polylang copies between languages.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $keys Meta keys Polylang means to copy.
	 * @return mixed The keys without this one.
	 */
	public static function keep_off_translations( mixed $keys ): mixed {
		return \is_array( $keys ) ? array_values( array_diff( $keys, [ self::META_KEY ] ) ) : $keys;
	}
}
