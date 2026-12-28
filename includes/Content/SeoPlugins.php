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
 * Which SEO plugins run on this site, and where each one keeps a post's title and description.
 *
 * Ask at the time of use, not while plugins load: the answer depends on which have loaded.
 *
 * @since NEXT_VERSION
 */
final class SeoPlugins {

	/**
	 * A plugin that prints SEO tags and that Plume cannot write to: one Jetpack names as
	 * the reason it prints none.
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
	 * Meta key recording a title or description saved where nothing was kept, so that it, and
	 * nothing anyone else wrote, can be taken away again. Removed by `uninstall.php`, which
	 * cannot load this class, so keep the literal there the same.
	 *
	 * @since NEXT_VERSION
	 */
	private const ADDED_KEY = '_plume_seo_added';

	/**
	 * Meta key of the one array Slim SEO keeps a post's SEO details in.
	 *
	 * @since NEXT_VERSION
	 */
	private const SLIM_SEO_KEY = 'slim_seo';

	/**
	 * What All in One SEO, Slim SEO and Squirrly call each field in their own records.
	 *
	 * @since NEXT_VERSION
	 */
	private const RECORD_FIELDS = [
		'meta_title'     => 'title',
		'og_description' => 'description',
	];

	/**
	 * Post types Squirrly hashes by ID alone (others get the type prepended).
	 *
	 * @since NEXT_VERSION
	 */
	private const SQUIRRLY_STANDARD_TYPES = [ 'post', 'page', 'product', 'attachment', 'cartflows_step' ];

	/**
	 * Meta keys per plugin, in the order they are read.
	 *
	 * All in One SEO renders from a table of its own and mirrors these two keys, so
	 * writing them alone is not enough (see save_to_aioseo()). The SEO Framework and the
	 * Genesis theme share their keys. Squirrly reads its two only while its own record
	 * holds nothing (see save_to_squirrly()). Slim SEO has no key per field.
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
		'smartcrawl'    => [
			'meta_title'     => '_wds_title',
			'og_description' => '_wds_metadesc',
		],
		'squirrly'      => [
			'meta_title'     => '_sq_title',
			'og_description' => '_sq_description',
		],
		'jetpack'       => [
			'meta_title'     => 'jetpack_seo_html_title',
			'og_description' => 'advanced_seo_description',
		],
	];

	/**
	 * The plugins (or theme) that print SEO tags on this site.
	 *
	 * Jetpack's SEO tools count only while they print: they print nothing while they stand
	 * down for another plugin. Squirrly counts only with its SEO METAs switch on, which it
	 * is not until its set-up is done.
	 *
	 * @since NEXT_VERSION
	 * @return string[] Keys of self::KEYS, 'slim-seo' and self::OTHER. Empty when nothing Plume knows of does.
	 */
	public static function active(): array {
		// Jetpack loads this class only while its SEO tools run: not with the module or its SEO
		// switch off, nor while it stands down for another plugin, which it then names.
		$jetpack = class_exists( 'Jetpack_SEO', false );

		$found = [
			'yoast'         => defined( 'WPSEO_VERSION' ),
			'rank-math'     => defined( 'RANK_MATH_VERSION' ),
			'aioseo'        => defined( 'AIOSEO_VERSION' ),
			'seopress'      => defined( 'SEOPRESS_VERSION' ),
			'seo-framework' => defined( 'THE_SEO_FRAMEWORK_VERSION' ) || function_exists( 'genesis' ),
			'slim-seo'      => defined( 'SLIM_SEO_VER' ),
			'smartcrawl'    => defined( 'SMARTCRAWL_VERSION' ),
			'squirrly'      => defined( 'SQ_VERSION' ) && is_callable( [ 'SQ_Classes_Helpers_Tools', 'getOption' ] )
				&& call_user_func( [ 'SQ_Classes_Helpers_Tools', 'getOption' ], 'sq_auto_metas' ),
			'jetpack'       => $jetpack,
			self::OTHER     => ! $jetpack && null !== apply_filters( 'jetpack_seo_conflicting_plugin', null ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Jetpack's filter.
		];

		return array_keys( array_filter( $found ) );
	}

	/**
	 * The meta keys to read a field from: where whatever prints this site's tags looks.
	 *
	 * Use value() or has_value_sql() to tell whether a field is filled: Slim SEO and
	 * Squirrly keep it elsewhere.
	 *
	 * @since NEXT_VERSION
	 * @param string $field 'meta_title' or 'og_description'.
	 * @return string[] Empty when Slim SEO is the only one that keeps it.
	 */
	public static function read_keys( string $field ): array {
		$active = self::active();
		if ( [] === $active ) {
			return [ self::OWN_KEYS[ $field ] ];
		}

		$keys = array_column( array_intersect_key( self::KEYS, array_flip( $active ) ), $field );

		if ( [] !== $keys || in_array( 'slim-seo', $active, true ) ) {
			return $keys;
		}

		// Only plugins Plume cannot write to: the keys they are most likely to have imported.
		return [ self::KEYS['yoast'][ $field ], self::KEYS['rank-math'][ $field ] ];
	}

	/**
	 * What the page shows for a field of a post, empty when nothing was saved for it.
	 *
	 * @since NEXT_VERSION
	 * @param int    $post_id Post ID.
	 * @param string $field   'meta_title' or 'og_description'.
	 * @return string
	 */
	public static function value( int $post_id, string $field ): string {
		$active = self::active();
		$name   = self::RECORD_FIELDS[ $field ];
		$value  = in_array( 'squirrly', $active, true ) ? self::squirrly_value( $post_id, $name ) : '';

		if ( '' === $value && in_array( 'slim-seo', $active, true ) ) {
			$details = get_post_meta( $post_id, self::SLIM_SEO_KEY, true );
			$value   = is_array( $details ) ? (string) ( $details[ $name ] ?? '' ) : '';
		}

		return '' !== $value ? $value : self::first_meta( $post_id, self::read_keys( $field ) );
	}

	/**
	 * The first non-empty meta value among the keys.
	 *
	 * @since NEXT_VERSION
	 * @param int      $post_id Post whose meta is read.
	 * @param string[] $keys    Meta keys, tried in order.
	 * @return string The first value found, or an empty string when none is set.
	 */
	public static function first_meta( int $post_id, array $keys ): string {
		foreach ( $keys as $key ) {
			$value = (string) get_post_meta( $post_id, $key, true );
			if ( '' !== $value && '0' !== $value ) {
				return $value;
			}
		}

		return '';
	}

	/**
	 * An SQL condition that is true when the post `p` has a value for a field, the same
	 * test as value() for posts and pages.
	 *
	 * @since NEXT_VERSION
	 * @param string $field 'meta_title' or 'og_description'.
	 * @return array{0: string, 1: array<int, int|string>} SQL with placeholders, and their values.
	 */
	public static function has_value_sql( string $field ): array {
		global $wpdb;

		$active     = self::active();
		$keys       = self::read_keys( $field );
		$conditions = [];
		$args       = [];

		if ( [] !== $keys ) {
			$conditions[] = 'EXISTS ( SELECT 1 FROM %i m WHERE m.post_id = p.ID AND m.meta_key IN ( '
				. implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . " ) AND m.meta_value NOT IN ( '', '0' ) )";
			array_push( $args, $wpdb->postmeta, ...$keys );
		}

		// Both keep a serialised array, where a filled field reads `"title";s:` and then not 0.
		$filled = '%"' . self::RECORD_FIELDS[ $field ] . '";s:%';
		$blank  = '%"' . self::RECORD_FIELDS[ $field ] . '";s:0:"";%';

		if ( in_array( 'slim-seo', $active, true ) ) {
			$conditions[] = 'EXISTS ( SELECT 1 FROM %i m WHERE m.post_id = p.ID AND m.meta_key = %s AND m.meta_value LIKE %s AND m.meta_value NOT LIKE %s )';
			array_push( $args, $wpdb->postmeta, self::SLIM_SEO_KEY, $filled, $blank );
		}

		if ( in_array( 'squirrly', $active, true ) ) {
			// Squirrly finds a post's or page's record by the MD5 of its ID.
			$conditions[] = 'EXISTS ( SELECT 1 FROM %i q WHERE q.blog_id = %d AND q.url_hash = MD5( p.ID ) AND q.seo LIKE %s AND q.seo NOT LIKE %s )';
			array_push( $args, $wpdb->prefix . 'qss', get_current_blog_id(), $filled, $blank );
		}

		return [ '( ' . implode( ' OR ', $conditions ) . ' )', $args ];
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
	 * The keys to save a field's text to.
	 *
	 * Yoast SEO and Rank Math always, so the value is there if either is installed later,
	 * Plume's own, so it still shows if every SEO plugin is removed, and the active plugin's.
	 * Slim SEO and Squirrly are saved by save_to_slim_seo() and save_to_squirrly().
	 *
	 * @since NEXT_VERSION
	 * @param string $field 'meta_title' or 'og_description'.
	 * @return string[]
	 */
	public static function write_keys( string $field ): array {
		$plugins = array_diff( array_merge( [ 'yoast', 'rank-math' ], self::active() ), [ 'squirrly' ] );
		$keys    = array_column( array_intersect_key( self::KEYS, array_flip( $plugins ) ), $field );
		$keys[]  = self::OWN_KEYS[ $field ];

		return $keys;
	}

	/**
	 * Every meta key saving a field may change, to check the user against before any is written.
	 *
	 * @since NEXT_VERSION
	 * @param string $field 'meta_title' or 'og_description'.
	 * @return string[]
	 */
	public static function guarded_keys( string $field ): array {
		$active = self::active();
		$keys   = self::write_keys( $field );
		if ( in_array( 'slim-seo', $active, true ) ) {
			$keys[] = self::SLIM_SEO_KEY;
		}
		if ( in_array( 'squirrly', $active, true ) ) {
			$keys[] = self::KEYS['squirrly'][ $field ];
		}

		return $keys;
	}

	/**
	 * Every meta key a field can be read from.
	 *
	 * @since NEXT_VERSION
	 * @return string[]
	 */
	public static function all_keys(): array {
		$keys = array_values( self::OWN_KEYS );
		foreach ( self::KEYS as $pair ) {
			array_push( $keys, ...array_values( $pair ) );
		}
		$keys[] = self::SLIM_SEO_KEY;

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
		foreach ( self::named( $fields ) as $column => $value ) {
			$record->$column = $value;
		}
		$record->save();
	}

	/**
	 * Save the title and description among Slim SEO's details of a post, keeping the rest.
	 *
	 * @since NEXT_VERSION
	 * @param int                  $post_id Post ID.
	 * @param array<string,string> $fields  'meta_title' and/or 'og_description', unslashed.
	 * @return void
	 */
	public static function save_to_slim_seo( int $post_id, array $fields ): void {
		if ( [] === $fields || ! in_array( 'slim-seo', self::active(), true ) ) {
			return;
		}

		$details = get_post_meta( $post_id, self::SLIM_SEO_KEY, true );
		$details = array_merge( is_array( $details ) ? $details : [], self::named( $fields ) );

		update_post_meta( $post_id, self::SLIM_SEO_KEY, wp_slash( $details ) );
	}

	/**
	 * Save the title and description to Squirrly's own record of a post, which it renders from.
	 *
	 * Its own service is used, so that its cleaning, permission check and page cache purge
	 * apply. Its meta keys are written only where it has no such service: they stay behind
	 * when the text is cleared in Squirrly, and would then be shown again.
	 *
	 * @since NEXT_VERSION
	 * @param int                  $post_id Post ID.
	 * @param array<string,string> $fields  'meta_title' and/or 'og_description', unslashed.
	 * @return string[] The fields that did not reach the page.
	 */
	public static function save_to_squirrly( int $post_id, array $fields ): array {
		if ( [] === $fields || ! in_array( 'squirrly', self::active(), true ) ) {
			return [];
		}

		$service = is_callable( [ 'SQ_Classes_ObjController', 'getClass' ] )
			? call_user_func( [ 'SQ_Classes_ObjController', 'getClass' ], 'SQ_Models_Api_Seo' )
			: null;
		if ( is_object( $service ) && is_callable( [ $service, 'saveSeo' ] ) ) {
			$result = $service->saveSeo( [ 'post_id' => $post_id ], self::named( $fields ) );
			return is_wp_error( $result ) ? array_keys( $fields ) : [];
		}

		$missed = [];
		foreach ( $fields as $field => $value ) {
			update_post_meta( $post_id, self::KEYS['squirrly'][ $field ], wp_slash( $value ) );
			// Text already in its record still wins over the meta.
			$kept = self::squirrly_value( $post_id, self::RECORD_FIELDS[ $field ] );
			if ( '' !== $kept && $kept !== $value ) {
				$missed[] = $field;
			}
		}

		return $missed;
	}

	/**
	 * What a post's title or description says now, taking All in One SEO's own record first
	 * where that plugin runs, because it draws the page from it.
	 *
	 * @since NEXT_VERSION
	 * @param int    $post_id Post ID.
	 * @param string $field   'meta_title' or 'og_description'.
	 * @return string
	 */
	public static function current( int $post_id, string $field ): string {
		$record = self::aioseo_record( $post_id );
		$value  = null === $record ? '' : (string) $record->{self::RECORD_FIELDS[ $field ]};

		return '' !== $value ? $value : self::value( $post_id, $field );
	}

	/**
	 * The meta keys, in any plugin's name, that hold exactly this text for a field.
	 *
	 * @since NEXT_VERSION
	 * @param int    $post_id Post ID.
	 * @param string $field   'meta_title' or 'og_description'.
	 * @param string $text    Text.
	 * @return string[]
	 */
	public static function keys_holding( int $post_id, string $field, string $text ): array {
		$keys = array_unique( array_merge( [ self::OWN_KEYS[ $field ] ], array_column( self::KEYS, $field ) ) );
		$held = array_values( array_filter( $keys, static fn( string $key ): bool => (string) get_post_meta( $post_id, $key, true ) === $text ) );

		$details = get_post_meta( $post_id, self::SLIM_SEO_KEY, true );
		if ( is_array( $details ) && (string) ( $details[ self::RECORD_FIELDS[ $field ] ] ?? '' ) === $text ) {
			$held[] = self::SLIM_SEO_KEY;
		}

		return $held;
	}

	/**
	 * Write new text wherever exactly the old text is kept for a field. Nothing that says
	 * something else is touched and no new copy is made, so swapping back restores what was
	 * there. The caller checks the person's rights on keys_holding() first.
	 *
	 * @since NEXT_VERSION
	 * @param int      $post_id Post ID.
	 * @param string   $field   'meta_title' or 'og_description'.
	 * @param string   $from    Text kept now, not empty.
	 * @param string   $to      Text to keep instead.
	 * @param string[] $keep  Meta keys to leave as they are.
	 * @return void
	 */
	public static function replace( int $post_id, string $field, string $from, string $to, array $keep = [] ): void {
		$name = self::RECORD_FIELDS[ $field ];
		if ( in_array( 'squirrly', self::active(), true ) && self::squirrly_value( $post_id, $name ) === $from ) {
			self::save_to_squirrly( $post_id, [ $field => $to ] );
		}

		foreach ( array_diff( self::keys_holding( $post_id, $field, $from ), $keep ) as $key ) {
			if ( self::SLIM_SEO_KEY === $key ) {
				$details          = (array) get_post_meta( $post_id, $key, true );
				$details[ $name ] = $to;
				update_post_meta( $post_id, $key, wp_slash( $details ) );
				continue;
			}
			update_post_meta( $post_id, $key, wp_slash( $to ) );
		}

		$record = self::aioseo_record( $post_id );
		if ( null !== $record && (string) $record->$name === $from ) {
			self::save_to_aioseo( $post_id, [ $field => $to ] );
		}
	}

	/**
	 * All in One SEO's record of a post, when that plugin runs.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Post ID.
	 * @return object|null
	 */
	private static function aioseo_record( int $post_id ): ?object {
		$model = 'AIOSEO\\Plugin\\Common\\Models\\Post';

		return is_callable( [ $model, 'getPost' ] ) ? $model::getPost( $post_id ) : null;
	}

	/**
	 * The fields under the names the plugins' own records use.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,string> $fields 'meta_title' and/or 'og_description'.
	 * @return array<string,string> 'title' and/or 'description'.
	 */
	private static function named( array $fields ): array {
		$named = [];
		foreach ( array_intersect_key( self::RECORD_FIELDS, $fields ) as $field => $name ) {
			$named[ $name ] = $fields[ $field ];
		}

		return $named;
	}

	/**
	 * A title or description from Squirrly's record of a post, as plain text.
	 *
	 * @since NEXT_VERSION
	 * @param int    $post_id Post ID.
	 * @param string $name    'title' or 'description'.
	 * @return string
	 */
	private static function squirrly_value( int $post_id, string $name ): string {
		global $wpdb;

		// As Squirrly names a record: only custom post types add the type to the ID.
		$type = (string) get_post_type( $post_id );
		$hash = md5( in_array( $type, self::SQUIRRLY_STANDARD_TYPES, true ) ? (string) $post_id : $type . $post_id );

		$stored = $wpdb->get_var( $wpdb->prepare( 'SELECT seo FROM %i WHERE blog_id = %d AND url_hash = %s', $wpdb->prefix . 'qss', get_current_blog_id(), $hash ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Squirrly's table has no WP API, and a save must be read back at once.
		if ( ! is_string( $stored ) || ! is_serialized( $stored ) ) {
			return '';
		}

		$record = unserialize( $stored, [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Squirrly stores it serialised.
		$value  = is_array( $record ) ? ( $record[ $name ] ?? '' ) : '';

		// Squirrly stores the text escaped for HTML.
		return is_string( $value ) ? html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
	}

	/**
	 * Where a field holds nothing yet, so where a new text is to be written.
	 *
	 * @since NEXT_VERSION
	 * @param int    $post_id Post ID.
	 * @param string $field   'meta_title' or 'og_description'.
	 * @return array{keys: string[], slim: bool, aioseo: bool, squirrly: bool}
	 */
	public static function empty_targets( int $post_id, string $field ): array {
		$active  = self::active();
		$name    = self::RECORD_FIELDS[ $field ];
		$record  = self::aioseo_record( $post_id );
		$details = get_post_meta( $post_id, self::SLIM_SEO_KEY, true );

		return [
			'keys'     => array_values( array_filter( self::write_keys( $field ), static fn( string $key ): bool => '' === (string) get_post_meta( $post_id, $key, true ) ) ),
			'slim'     => in_array( 'slim-seo', $active, true ) && '' === (string) ( is_array( $details ) ? ( $details[ $name ] ?? '' ) : '' ),
			'aioseo'   => null !== $record && '' === (string) $record->$name,
			'squirrly' => in_array( 'squirrly', $active, true ) && '' === self::squirrly_value( $post_id, $name ),
		];
	}

	/**
	 * Write a text to the places empty_targets() named. The caller checks the person's rights on
	 * guarded_keys() first, and reads the field back.
	 *
	 * @since NEXT_VERSION
	 * @param int                                                             $post_id Post ID.
	 * @param string                                                          $field   'meta_title' or 'og_description'.
	 * @param string                                                          $text    Text, unslashed, not empty.
	 * @param array{keys: string[], slim: bool, aioseo: bool, squirrly: bool} $targets From empty_targets().
	 * @return void
	 */
	public static function fill( int $post_id, string $field, string $text, array $targets ): void {
		if ( $targets['squirrly'] ) {
			self::save_to_squirrly( $post_id, [ $field => $text ] );
		}
		foreach ( $targets['keys'] as $key ) {
			update_post_meta( $post_id, $key, wp_slash( $text ) );
		}
		if ( $targets['slim'] ) {
			self::save_to_slim_seo( $post_id, [ $field => $text ] );
		}
		if ( $targets['aioseo'] ) {
			self::save_to_aioseo( $post_id, [ $field => $text ] );
		}
	}

	/**
	 * Take a text away again from the places it was written to, wherever they still hold exactly
	 * it. The caller checks the person's rights first, and reads the field back.
	 *
	 * @since NEXT_VERSION
	 * @param int                                                             $post_id Post ID.
	 * @param string                                                          $field   'meta_title' or 'og_description'.
	 * @param string                                                          $text    Text that was written, not empty.
	 * @param array{keys: string[], slim: bool, aioseo: bool, squirrly: bool} $targets Where it was written.
	 * @return void
	 */
	public static function clear( int $post_id, string $field, string $text, array $targets ): void {
		$name = self::RECORD_FIELDS[ $field ];
		if ( $targets['squirrly'] && self::squirrly_value( $post_id, $name ) === $text ) {
			self::save_to_squirrly( $post_id, [ $field => '' ] );
		}
		if ( $targets['squirrly'] ) {
			delete_post_meta( $post_id, self::KEYS['squirrly'][ $field ], wp_slash( $text ) );
		}
		foreach ( $targets['keys'] as $key ) {
			delete_post_meta( $post_id, $key, wp_slash( $text ) );
		}

		$details = get_post_meta( $post_id, self::SLIM_SEO_KEY, true );
		if ( $targets['slim'] && is_array( $details ) && (string) ( $details[ $name ] ?? '' ) === $text ) {
			unset( $details[ $name ] );
			// Its one row holds every Slim SEO setting of the post.
			if ( [] === $details ) {
				delete_post_meta( $post_id, self::SLIM_SEO_KEY );
			} else {
				update_post_meta( $post_id, self::SLIM_SEO_KEY, wp_slash( $details ) );
			}
		}

		$record = self::aioseo_record( $post_id );
		if ( $targets['aioseo'] && null !== $record && (string) $record->$name === $text ) {
			self::save_to_aioseo( $post_id, [ $field => '' ] );
		}
	}

	/**
	 * What was last written where nothing was kept, for one field of a post.
	 *
	 * @since NEXT_VERSION
	 * @param int    $post_id Post ID.
	 * @param string $field   'meta_title' or 'og_description'.
	 * @return array{text: string, targets: array{keys: string[], slim: bool, aioseo: bool, squirrly: bool}}|null
	 */
	public static function added( int $post_id, string $field ): ?array {
		$all = get_post_meta( $post_id, self::ADDED_KEY, true );

		return is_array( $all ) && isset( $all[ $field ]['text'], $all[ $field ]['targets'] ) ? $all[ $field ] : null;
	}

	/**
	 * Keep, or with null forget, what added() answers.
	 *
	 * @since NEXT_VERSION
	 * @param int                       $post_id Post ID.
	 * @param string                    $field   'meta_title' or 'og_description'.
	 * @param array<string, mixed>|null $entry   `text` and `targets`.
	 * @return void
	 */
	public static function remember_added( int $post_id, string $field, ?array $entry ): void {
		$all = get_post_meta( $post_id, self::ADDED_KEY, true );
		$all = is_array( $all ) ? $all : [];
		unset( $all[ $field ] );
		if ( null !== $entry ) {
			$all[ $field ] = $entry;
		}

		if ( [] === $all ) {
			delete_post_meta( $post_id, self::ADDED_KEY );
		} else {
			update_post_meta( $post_id, self::ADDED_KEY, wp_slash( $all ) );
		}
	}
}
