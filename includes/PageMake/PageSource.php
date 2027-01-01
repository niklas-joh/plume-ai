<?php
/**
 * What a made page was built from.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

use Plume\PageKit\DesignSettings;
use Plume\PageKit\ThemeColours;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The section list, and every design it has been drawn in, are kept with the page as private
 * meta, so that the page can be given another design later. Meta is deleted with the page, is not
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
	 * Most sections and designs a page keeps. The newest are kept.
	 *
	 * @since NEXT_VERSION
	 */
	private const MAX_SECTIONS = 60;
	private const MAX_DESIGNS  = 12;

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
		self::write( $post_id, self::value( $post_id, $sections, $design ) );
	}

	/**
	 * What keep() stores, for a caller that has to know it before it is stored.
	 *
	 * @since NEXT_VERSION
	 * @param int                   $post_id  The page.
	 * @param array<int, mixed>     $sections Sections as drawn.
	 * @param array<string, string> $design   Its design's settings.
	 * @return array{post_id: int, sections: array<int, mixed>, designs: array<int, mixed>, kit: string}
	 */
	public static function value( int $post_id, array $sections, array $design ): array {
		return [
			'post_id'  => $post_id,
			'sections' => $sections,
			'designs'  => [ self::drawn_in( $design ) ],
			'kit'      => PLUME_VERSION,
		];
	}

	/**
	 * What a page was drawn from.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id The page.
	 * @return array{post_id: int, sections: array<int, mixed>, designs: array<int, mixed>, kit: string}|null
	 *         Null for a page with none, such as one copied from another by a plugin.
	 */
	public static function of( int $post_id ): ?array {
		$kept = \get_post_meta( $post_id, self::META_KEY, true );

		return \is_array( $kept ) && ( $kept['post_id'] ?? 0 ) === $post_id && ! empty( $kept['designs'] ) ? $kept : null;
	}

	/**
	 * Whether a page was last drawn with no dark background.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id The page.
	 * @return bool
	 */
	public static function light( int $post_id ): bool {
		$kept    = self::of( $post_id );
		$designs = null === $kept ? [] : self::designs( $kept );

		if ( [] !== $designs ) {
			return DesignSettings::light( end( $designs )['design'] );
		}
		// A page in its own design keeps nothing here, so what it was made with is asked.
		$made = \get_post_meta( $post_id, PageMaker::META, true );

		return is_array( $made ) && DesignSettings::light( (array) ( $made['design'] ?? [] ) );
	}

	/**
	 * The designs a page has been drawn in, the newest last.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $kept From of().
	 * @return array<int, array{design: array<string, string>, surfaces: array<string, array>}>
	 */
	public static function designs( array $kept ): array {
		return array_values( (array) $kept['designs'] );
	}

	/**
	 * Note another design a page has been drawn in, or sections added to it since it was made.
	 * Nothing is taken away: the saved page may still be in an earlier design, or go back to one.
	 *
	 * @since NEXT_VERSION
	 * @param int                   $post_id  The page. One with nothing kept stays so.
	 * @param array<string, string> $design   The design's settings.
	 * @param array<int, mixed>     $sections Sections added.
	 * @return void
	 */
	public static function add( int $post_id, array $design, array $sections = [] ): void {
		$kept = self::of( $post_id );
		if ( null === $kept ) {
			return;
		}
		$entry = self::drawn_in( $design );
		// Each once, moved to the end when it comes again.
		$designs         = array_filter( self::designs( $kept ), static fn( array $old ): bool => $old !== $entry );
		$kept['designs'] = \array_slice( [ ...$designs, $entry ], -self::MAX_DESIGNS );
		$all             = (array) $kept['sections'];
		foreach ( $sections as $section ) {
			if ( ! \in_array( $section, $all, true ) ) {
				$all[] = $section;
			}
		}
		$kept['sections'] = \array_slice( $all, -self::MAX_SECTIONS );
		self::write( $post_id, $kept );
	}

	/**
	 * Put changed sections in place of the kept ones, such as after a link in them moved. The
	 * designs the page has been drawn in stay.
	 *
	 * @since NEXT_VERSION
	 * @param int               $post_id  The page. One with nothing kept stays so.
	 * @param array<int, mixed> $sections Sections, in the order they were kept.
	 * @return void
	 */
	public static function replace_sections( int $post_id, array $sections ): void {
		$kept = self::of( $post_id );
		if ( null !== $kept ) {
			self::write( $post_id, [ 'sections' => $sections ] + $kept );
		}
	}

	/**
	 * A design with the theme's colours as they are now, so that a page drawn with them can
	 * still be matched after the theme changes.
	 *
	 * @param array<string, string> $design Settings.
	 * @return array{design: array<string, string>, surfaces: array<string, array>}
	 */
	private static function drawn_in( array $design ): array {
		$design = DesignSettings::clean( $design );

		return [
			'design'   => $design,
			'surfaces' => ThemeColours::surfaces( $design['colour'], DesignSettings::light( $design ) ),
		];
	}

	/**
	 * Store what is kept.
	 *
	 * @param int                  $post_id The page.
	 * @param array<string, mixed> $kept    What to keep.
	 * @return void
	 */
	private static function write( int $post_id, array $kept ): void {
		\update_post_meta( $post_id, self::META_KEY, \wp_slash( $kept ) );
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
