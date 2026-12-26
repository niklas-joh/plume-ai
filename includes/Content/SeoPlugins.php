<?php
/**
 * Where a site's SEO title and description live.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Content;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Which SEO plugins run on this site, and the post meta each one reads.
 *
 * Ask at the time of use, not while plugins load: the answer depends on which have loaded.
 *
 * @since NEXT_VERSION
 */
final class SeoPlugins {

	/**
	 * A plugin Plume knows prints SEO tags but cannot write to.
	 *
	 * @since NEXT_VERSION
	 */
	public const OTHER = 'other';

	/**
	 * Meta keys of the title and description Plume prints itself when nothing else does.
	 *
	 * @since NEXT_VERSION
	 */
	public const OWN_KEYS = [
		'meta_title'     => '_plume_seo_title',
		'og_description' => '_plume_seo_description',
	];

	/**
	 * Meta keys per plugin, in the order they are read.
	 *
	 * All in One SEO renders from a table of its own and mirrors these two keys, so
	 * writing them alone is not enough (see save_to_aioseo()). The SEO Framework and the
	 * Genesis theme share their keys.
	 *
	 * @since NEXT_VERSION
	 */
	private const KEYS = [
		'yoast'         => [
			'meta_title'     => '_yoast_wpseo_title',
			'og_description' => '_yoast_wpseo_metadesc',
		],
		'rank-math'     => [
			'meta_title'     => 'rank_math_title',
			'og_description' => 'rank_math_description',
		],
		'aioseo'        => [
			'meta_title'     => '_aioseo_title',
			'og_description' => '_aioseo_description',
		],
		'seopress'      => [
			'meta_title'     => '_seopress_titles_title',
			'og_description' => '_seopress_titles_desc',
		],
		'seo-framework' => [
			'meta_title'     => '_genesis_title',
			'og_description' => '_genesis_description',
		],
	];

	/**
	 * The plugins (or theme) that print SEO tags on this site.
	 *
	 * @since NEXT_VERSION
	 * @return string[] Keys of self::KEYS, and self::OTHER. Empty when nothing Plume knows of does.
	 */
	public static function active(): array {
		$found = [
			'yoast'         => defined( 'WPSEO_VERSION' ),
			'rank-math'     => defined( 'RANK_MATH_VERSION' ),
			'aioseo'        => defined( 'AIOSEO_VERSION' ),
			'seopress'      => defined( 'SEOPRESS_VERSION' ),
			'seo-framework' => defined( 'THE_SEO_FRAMEWORK_VERSION' ) || function_exists( 'genesis' ),
			self::OTHER     => defined( 'SLIM_SEO_VER' ) || defined( 'SMARTCRAWL_VERSION' ) || defined( 'SQ_VERSION' )
				|| ( is_callable( [ 'Jetpack', 'is_module_active' ] ) && call_user_func( [ 'Jetpack', 'is_module_active' ], 'seo-tools' ) ),
		];

		return array_keys( array_filter( $found ) );
	}

	/**
	 * The keys to read a field from: where whatever prints this site's tags looks, so that
	 * a field counts as filled only when the page shows it.
	 *
	 * @since NEXT_VERSION
	 * @param string $field 'meta_title' or 'og_description'.
	 * @return string[] Never empty.
	 */
	public static function read_keys( string $field ): array {
		$active = self::active();
		if ( [] === $active ) {
			return [ self::OWN_KEYS[ $field ] ];
		}

		$keys = array_column( array_intersect_key( self::KEYS, array_flip( $active ) ), $field );

		// Only plugins Plume cannot write to: the keys they are most likely to have imported.
		return [] !== $keys ? $keys : [ self::KEYS['yoast'][ $field ], self::KEYS['rank-math'][ $field ] ];
	}

	/**
	 * The keys an earlier save may have used that this site no longer reads.
	 *
	 * Plume used to save to Yoast SEO and Rank Math only, so the SEO screen offers what is
	 * there for saving again. Nothing is printed from them.
	 *
	 * @since NEXT_VERSION
	 * @param string $field 'meta_title' or 'og_description'.
	 * @return string[]
	 */
	public static function earlier_keys( string $field ): array {
		return array_values( array_diff( [ self::KEYS['yoast'][ $field ], self::KEYS['rank-math'][ $field ] ], self::read_keys( $field ) ) );
	}

	/**
	 * The keys to save a field to.
	 *
	 * Yoast SEO and Rank Math always, so the value is there if either is installed later,
	 * Plume's own, so it still shows if every SEO plugin is removed, and the active plugin's.
	 *
	 * @since NEXT_VERSION
	 * @param string $field 'meta_title' or 'og_description'.
	 * @return string[]
	 */
	public static function write_keys( string $field ): array {
		$plugins = array_merge( [ 'yoast', 'rank-math' ], self::active() );
		$keys    = array_column( array_intersect_key( self::KEYS, array_flip( $plugins ) ), $field );
		$keys[]  = self::OWN_KEYS[ $field ];

		return $keys;
	}

	/**
	 * Every key a field can be read from.
	 *
	 * @since NEXT_VERSION
	 * @return string[]
	 */
	public static function all_keys(): array {
		$keys = array_values( self::OWN_KEYS );
		foreach ( self::KEYS as $pair ) {
			array_push( $keys, ...array_values( $pair ) );
		}

		return $keys;
	}

	/**
	 * Whether All in One SEO lets the current user change SEO details. True without it.
	 *
	 * The same capability its own editor asks for.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function aioseo_allows(): bool {
		if ( ! function_exists( 'aioseo' ) ) {
			return true;
		}

		$access = \aioseo()->access ?? null;

		return ! is_callable( [ $access, 'hasCapability' ] ) || (bool) $access->hasCapability( 'aioseo_page_general_settings' );
	}

	/**
	 * Save the title and description to All in One SEO's own record of a post.
	 *
	 * Its savePost() is not used: before 4.9.8 it reset every setting it was not given.
	 *
	 * @since NEXT_VERSION
	 * @param int                  $post_id Post ID.
	 * @param array<string,string> $fields  'meta_title' and/or 'og_description', unslashed.
	 * @return void
	 */
	public static function save_to_aioseo( int $post_id, array $fields ): void {
		$model = 'AIOSEO\\Plugin\\Common\\Models\\Post';
		if ( [] === $fields || ! is_callable( [ $model, 'getPost' ] ) ) {
			return;
		}

		$record          = $model::getPost( $post_id );
		$record->post_id = $post_id;
		foreach ( [
			'meta_title'     => 'title',
			'og_description' => 'description',
		] as $field => $column ) {
			if ( isset( $fields[ $field ] ) ) {
				$record->$column = $fields[ $field ];
			}
		}
		$record->save();
	}
}
