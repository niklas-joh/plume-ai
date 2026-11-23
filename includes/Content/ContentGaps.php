<?php
/**
 * Counts posts that need SEO fields or a featured image.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Content;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Content gap counts for the posts and pages the current user may edit.
 *
 * A "gap" is a missing SEO title, a missing meta description, either of the
 * two (`seo_fields`, counted once per post), or a missing featured image. Each
 * gap reports a count and the most recently modified post that has it, so the
 * dashboard can link straight to the first thing worth fixing.
 *
 * Why raw SQL instead of WP_Query: every gap would need its own WP_Query with a
 * NOT EXISTS-or-empty meta query (four LEFT JOINs on postmeta plus GROUP BY),
 * and counting needs SQL_CALC_FOUND_ROWS plus FOUND_ROWS(), so three gaps would
 * cost six heavy queries. Loading every post's meta through update_meta_cache()
 * instead reads every meta row of every post. One prepared aggregate query
 * returns every count and every first post in a single scan, and it is not
 * changed by third-party `pre_get_posts` / `posts_where` filters. The trade-off
 * is that query filters from multilingual plugins (WPML, Polylang) are not
 * applied either.
 *
 * Why the `sort_key` trick: `sort_key` is `post_modified_gmt` (always 19
 * characters, `YYYY-MM-DD HH:MM:SS`) followed by the ID zero-padded to 20
 * digits. Because the width is fixed, MAX( sort_key ) over the posts with a gap
 * is the most recently modified one, ties broken by the highest ID, and the ID
 * is recovered with substr( $key, 19 ). That avoids one ORDER BY ... LIMIT 1
 * query per gap. This matches the default sort of PostListTable.jsx (modified,
 * descending), so the linked post is the one the list shows first. The list
 * sorts by local `modified` with no ID tie-break, so the two can differ only on
 * exact ties and for posts modified inside a DST change; that is expected.
 *
 * Capability approximation: the scope mirrors core map_meta_cap( 'edit_post' )
 * per post type and status (own posts, others' posts, published and private
 * posts). Plugins that filter map_meta_cap per post are not modelled. The
 * linked first post is checked exactly through get_edit_post_link() by the
 * REST controller.
 *
 * Caching: one transient holds a map of scope key => entry. Administrators and
 * editors share one entry; restricted users (authors, contributors) get one
 * each. Every entry expires on its own, TTL seconds after it was computed,
 * whatever other scopes write. That per-entry expiry, not the invalidation
 * hooks, is what bounds staleness: paths that are not hooked (direct SQL by
 * other plugins, post reassignment in wp_delete_user(), capability edits) and
 * the lost-update race (request A computes while B invalidates, then A writes
 * back an older map) can each serve an entry for at most TTL seconds after it
 * was computed.
 *
 * Collation edge cases (documented, not handled): PAD SPACE collations treat a
 * whitespace-only meta value as '', and when one key has duplicate meta rows
 * the SQL looks at any row while get_post_meta( ..., true ) reads the first.
 *
 * @since NEXT_VERSION
 */
final class ContentGaps {

	/**
	 * Transient that holds the scope key => entry map.
	 *
	 * @since NEXT_VERSION
	 */
	public const TRANSIENT = 'plume_content_gaps';

	/**
	 * Lifetime of each cached entry, enforced through its computed_at.
	 *
	 * @since NEXT_VERSION
	 */
	public const TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Upper bound on cached scope entries in the single transient.
	 *
	 * @since NEXT_VERSION
	 */
	public const MAX_SCOPES = 20;

	/**
	 * Post types counted. Mirrors src/shared/PostListTable.jsx (posts and pages).
	 *
	 * @since NEXT_VERSION
	 */
	public const POST_TYPES = [ 'post', 'page' ];

	/**
	 * Post statuses counted. Mirrors the status= parameter in PostListTable.jsx.
	 *
	 * @since NEXT_VERSION
	 */
	public const STATUSES = [ 'publish', 'draft', 'pending', 'future', 'private' ];

	/**
	 * Gap keys, always all present in a result.
	 *
	 * @since NEXT_VERSION
	 */
	public const GAP_TYPES = [ 'seo_fields', 'meta_description', 'seo_title', 'featured_image' ];

	/**
	 * Meta keys that hold an SEO title (Yoast, Rank Math).
	 *
	 * @since NEXT_VERSION
	 */
	public const TITLE_KEYS = [ '_yoast_wpseo_title', 'rank_math_title' ];

	/**
	 * Meta keys that hold a meta description (Yoast, Rank Math).
	 *
	 * @since NEXT_VERSION
	 */
	public const DESC_KEYS = [ '_yoast_wpseo_metadesc', 'rank_math_description' ];

	/**
	 * Meta key that holds the featured image attachment ID.
	 *
	 * @since NEXT_VERSION
	 */
	public const THUMB_KEY = '_thumbnail_id';

	/**
	 * Whether the transient was already deleted in this request.
	 *
	 * @var bool
	 */
	private static bool $cleared = false;

	/**
	 * Register the cache invalidation hooks.
	 *
	 * The save_post hook also covers trash and untrash (both go through wp_update_post()),
	 * status changes and scheduled publishing, so no trash hooks are added.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register(): void {
		add_action( 'save_post', [ self::class, 'on_save_post' ], 10, 2 );
		add_action( 'deleted_post', [ self::class, 'on_deleted_post' ], 10, 2 );
		add_action( 'added_post_meta', [ self::class, 'on_meta_change' ], 10, 3 );
		add_action( 'updated_post_meta', [ self::class, 'on_meta_change' ], 10, 3 );
		add_action( 'deleted_post_meta', [ self::class, 'on_meta_change' ], 10, 3 );
	}

	/**
	 * Return the gap counts for the posts the given user may edit.
	 *
	 * Served from the cache while the user's scope entry is younger than TTL;
	 * otherwise computed with one aggregate query and cached. Database errors
	 * return zero counts and are never cached.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id WordPress user ID.
	 * @return array{scope: string, post_types: string[], total: int, gaps: array<string, array{count: int, first_post_id: int|null}>, computed_at: int}
	 */
	public static function get_for_user( int $user_id ): array {
		$scope = self::build_scope( $user_id );
		$now   = time();

		if ( [] === $scope['clauses'] ) {
			return self::entry( $scope, self::parse_row( null ), $now );
		}

		$key = md5( (string) wp_json_encode( $scope ) );
		$map = get_transient( self::TRANSIENT );

		if ( is_array( $map ) && isset( $map[ $key ] ) && self::is_fresh( $map[ $key ], $now ) ) {
			return $map[ $key ];
		}

		global $wpdb;
		[ $sql, $args ] = self::build_query( $scope );

		$row = $wpdb->get_row( $wpdb->prepare( $sql, ...$args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Aggregate over postmeta has no WP API equivalent (see class docblock); $sql is built only from literal fragments and placeholders; the result is cached in a transient below.

		if ( '' !== (string) $wpdb->last_error ) {
			return self::entry( $scope, self::parse_row( null ), $now );
		}

		$entry = self::entry( $scope, self::parse_row( is_array( $row ) ? $row : null ), $now );

		// Re-reading is cheap but narrows almost nothing: get_transient() usually
		// answers from the in-process cache. Correctness rests on per-entry expiry.
		$map = get_transient( self::TRANSIENT );
		$map = is_array( $map ) ? $map : [];
		$map = array_filter(
			$map,
			static function ( $cached ) use ( $now ): bool {
				return self::is_fresh( $cached, $now );
			}
		);

		$map[ $key ] = $entry;

		if ( count( $map ) > self::MAX_SCOPES ) {
			unset( $map[ $key ] );
			uasort(
				$map,
				static function ( array $a, array $b ): int {
					return (int) $a['computed_at'] <=> (int) $b['computed_at'];
				}
			);
			$map         = array_slice( $map, -( self::MAX_SCOPES - 1 ), null, true );
			$map[ $key ] = $entry;
		}

		set_transient( self::TRANSIENT, $map, self::TTL );
		self::$cleared = false;

		return $entry;
	}

	/**
	 * Delete the cached counts, at most once per request.
	 *
	 * A single save can write several tracked meta rows; one delete is enough.
	 * The guard resets whenever get_for_user() writes the cache again. In a
	 * long-running process (a WP-CLI import), a web request can recompute the
	 * cache after this process deleted it, and this process then skips further
	 * deletes; per-entry expiry still bounds that staleness to TTL.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function invalidate(): void {
		if ( self::$cleared ) {
			return;
		}
		delete_transient( self::TRANSIENT );
		self::$cleared = true;
	}

	/**
	 * Hook callback for save_post.
	 *
	 * @internal
	 * @since NEXT_VERSION
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 * @return void
	 */
	public static function on_save_post( int $post_id, \WP_Post $post ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( 'auto-draft' === $post->post_status || ! in_array( $post->post_type, self::POST_TYPES, true ) ) {
			return;
		}
		self::invalidate();
	}

	/**
	 * Hook callback for deleted_post.
	 *
	 * @internal
	 * @since NEXT_VERSION
	 * @param int           $post_id Post ID.
	 * @param \WP_Post|null $post    Deleted post (WordPress 5.5+ passes it).
	 * @return void
	 */
	public static function on_deleted_post( int $post_id, $post = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Required by the deleted_post hook signature.
		if ( $post instanceof \WP_Post && ! in_array( $post->post_type, self::POST_TYPES, true ) ) {
			return;
		}
		self::invalidate();
	}

	/**
	 * Hook callback for added_post_meta, updated_post_meta and deleted_post_meta.
	 *
	 * The post type is deliberately not checked: wp_delete_attachment() removes
	 * matching _thumbnail_id rows with delete_metadata( ..., true ), which fires
	 * this hook with an object ID of 0.
	 *
	 * @internal
	 * @since NEXT_VERSION
	 * @param int|int[] $meta_ids  Meta ID or IDs.
	 * @param int       $object_id Post ID (0 when deleting a key across all posts).
	 * @param string    $meta_key  Meta key.
	 * @return void
	 */
	public static function on_meta_change( $meta_ids, $object_id, $meta_key ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Required by the *_post_meta hook signature.
		// Untracked keys such as _edit_lock and _edit_last are written constantly
		// while the editor is open, so they must not clear the cache.
		// PHP 8.1 cannot express the merged list as a const, so memoise it in a static
		// local to avoid reallocating it on every site-wide post-meta write.
		static $tracked = null;
		if ( null === $tracked ) {
			$tracked = array_merge( self::TITLE_KEYS, self::DESC_KEYS, [ self::THUMB_KEY ] );
		}
		if ( is_string( $meta_key ) && in_array( $meta_key, $tracked, true ) ) {
			self::invalidate();
		}
	}

	/**
	 * Build the normalised scope of posts the user may edit.
	 *
	 * Mirrors core map_meta_cap( 'edit_post' ): own drafts, pending and private
	 * posts need edit_posts; own published and scheduled posts also need
	 * edit_published_posts; others' posts need edit_others_posts plus
	 * edit_published_posts or edit_private_posts for those statuses. A type the
	 * user can edit fully is a "full" clause with no user ID, so administrators
	 * and editors share one cache entry.
	 *
	 * @internal
	 * @since NEXT_VERSION
	 * @param int $user_id WordPress user ID.
	 * @return array{scope: string, post_types: string[], clauses: array<int, array<string, mixed>>}
	 */
	public static function build_scope( int $user_id ): array {
		$clauses    = [];
		$post_types = [];
		$all_full   = true;

		foreach ( self::POST_TYPES as $type ) {
			if ( ! post_type_exists( $type ) ) {
				continue;
			}
			$object = get_post_type_object( $type );
			if ( null === $object ) {
				continue;
			}
			$cap = $object->cap;

			if ( ! user_can( $user_id, $cap->edit_posts ) ) {
				continue;
			}

			$others  = user_can( $user_id, $cap->edit_others_posts );
			$publish = user_can( $user_id, $cap->edit_published_posts );
			$private = user_can( $user_id, $cap->edit_private_posts );

			$post_types[] = $type;

			if ( $others && $publish && $private ) {
				$clauses[] = [
					'type' => $type,
					'full' => true,
				];
				continue;
			}

			$all_full = false;

			$own = [ 'draft', 'pending', 'private' ];
			if ( $publish ) {
				array_push( $own, 'publish', 'future' );
			}

			$others_statuses = [];
			if ( $others ) {
				$others_statuses = [ 'draft', 'pending' ];
				if ( $publish ) {
					array_push( $others_statuses, 'publish', 'future' );
				}
				if ( $private ) {
					$others_statuses[] = 'private';
				}
			}

			$clauses[] = [
				'type'   => $type,
				'full'   => false,
				'author' => $user_id,
				'own'    => array_values( array_intersect( self::STATUSES, $own ) ),
				'others' => array_values( array_intersect( self::STATUSES, $others_statuses ) ),
			];
		}

		return [
			'scope'      => ( [] !== $clauses && $all_full ) ? 'site' : 'own',
			'post_types' => $post_types,
			'clauses'    => $clauses,
		];
	}

	/**
	 * Build the aggregate SQL and its prepare() arguments for a scope.
	 *
	 * The SQL is assembled only from literal fragments and %i / %s / %d
	 * placeholders; every value is passed as an argument.
	 *
	 * @internal
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $scope Output of build_scope() with at least one clause.
	 * @return array{0: string, 1: array<int, int|string>} SQL and arguments, in placeholder order.
	 */
	public static function build_query( array $scope ): array {
		global $wpdb;

		$scope_sql  = [];
		$scope_args = [];

		foreach ( $scope['clauses'] as $clause ) {
			if ( ! empty( $clause['full'] ) ) {
				$scope_sql[] = '( p.post_type = %s AND p.post_status IN ( ' . self::placeholders( self::STATUSES ) . ' ) )';
				array_push( $scope_args, $clause['type'], ...self::STATUSES );
				continue;
			}

			$branch_sql = '( p.post_author = %d AND p.post_status IN ( ' . self::placeholders( $clause['own'] ) . ' ) )';
			$args       = array_merge( [ $clause['type'], (int) $clause['author'] ], $clause['own'] );

			if ( [] !== $clause['others'] ) {
				$branch_sql .= ' OR ( p.post_author <> %d AND p.post_status IN ( ' . self::placeholders( $clause['others'] ) . ' ) )';
				$args        = array_merge( $args, [ (int) $clause['author'] ], $clause['others'] );
			}

			$scope_sql[] = '( p.post_type = %s AND ( ' . $branch_sql . ' ) )';
			array_push( $scope_args, ...$args );
		}

		$sql = 'SELECT COUNT(*) AS total,'
			. ' COALESCE( SUM( g.no_title ), 0 ) AS seo_title,'
			. ' COALESCE( SUM( g.no_desc ), 0 ) AS meta_description,'
			. ' COALESCE( SUM( g.no_title OR g.no_desc ), 0 ) AS seo_fields,'
			. ' COALESCE( SUM( g.no_thumb ), 0 ) AS featured_image,'
			. ' MAX( CASE WHEN g.no_title THEN g.sort_key END ) AS seo_title_first,'
			. ' MAX( CASE WHEN g.no_desc THEN g.sort_key END ) AS meta_description_first,'
			. ' MAX( CASE WHEN g.no_title OR g.no_desc THEN g.sort_key END ) AS seo_fields_first,'
			. ' MAX( CASE WHEN g.no_thumb THEN g.sort_key END ) AS featured_image_first'
			. ' FROM ( SELECT'
			. " CONCAT( p.post_modified_gmt, LPAD( p.ID, 20, '0' ) ) AS sort_key,"
			. ' NOT EXISTS ( SELECT 1 FROM %i m WHERE m.post_id = p.ID'
			. " AND m.meta_key IN ( %s, %s ) AND m.meta_value NOT IN ( '', '0' ) ) AS no_title,"
			. ' NOT EXISTS ( SELECT 1 FROM %i m WHERE m.post_id = p.ID'
			. " AND m.meta_key IN ( %s, %s ) AND m.meta_value NOT IN ( '', '0' ) ) AS no_desc,"
			. ' NOT EXISTS ( SELECT 1 FROM %i m WHERE m.post_id = p.ID'
			. ' AND m.meta_key = %s AND CAST( m.meta_value AS UNSIGNED ) > 0 ) AS no_thumb'
			. ' FROM %i p'
			. ' WHERE ( ' . implode( ' OR ', $scope_sql ) . ' )'
			// The LIMIT only stops MariaDB merging `g` into the outer query. Merged, it
			// re-runs each NOT EXISTS once per outer reference (about 2.5 times the work).
			// MySQL already materialises `g` because its select list has subqueries.
			. ' LIMIT 18446744073709551615'
			. ' ) g';

		$args = array_merge(
			[ $wpdb->postmeta ],
			self::TITLE_KEYS,
			[ $wpdb->postmeta ],
			self::DESC_KEYS,
			[ $wpdb->postmeta, self::THUMB_KEY, $wpdb->posts ],
			$scope_args
		);

		return [ $sql, $args ];
	}

	/**
	 * Turn the aggregate row into counts and first post IDs.
	 *
	 * @internal
	 * @since NEXT_VERSION
	 * @param array<string, mixed>|null $row Row from the aggregate query, or null.
	 * @return array{total: int, gaps: array<string, array{count: int, first_post_id: int|null}>}
	 */
	public static function parse_row( ?array $row ): array {
		$gaps = [];
		foreach ( self::GAP_TYPES as $type ) {
			$sort_key = $row[ $type . '_first' ] ?? null;

			$gaps[ $type ] = [
				'count'         => (int) ( $row[ $type ] ?? 0 ),
				// The first 19 characters are the post_modified_gmt timestamp (see class docblock).
				'first_post_id' => null === $sort_key ? null : (int) substr( (string) $sort_key, 19 ),
			];
		}

		return [
			'total' => (int) ( $row['total'] ?? 0 ),
			'gaps'  => $gaps,
		];
	}

	/**
	 * Reset the per-request invalidation guard. For tests only.
	 *
	 * @internal
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function reset_request_state(): void {
		self::$cleared = false;
	}

	/**
	 * Assemble a cache entry from a scope and a parsed row.
	 *
	 * @param array<string, mixed> $scope  Output of build_scope().
	 * @param array<string, mixed> $parsed Output of parse_row().
	 * @param int                  $now    Unix time of the computation.
	 * @return array{scope: string, post_types: string[], total: int, gaps: array<string, array{count: int, first_post_id: int|null}>, computed_at: int}
	 */
	private static function entry( array $scope, array $parsed, int $now ): array {
		return [
			'scope'       => $scope['scope'],
			'post_types'  => $scope['post_types'],
			'total'       => $parsed['total'],
			'gaps'        => $parsed['gaps'],
			'computed_at' => $now,
		];
	}

	/**
	 * Whether a cached entry is still within its own lifetime.
	 *
	 * @param mixed $entry Cached entry.
	 * @param int   $now   Current Unix time.
	 * @return bool
	 */
	private static function is_fresh( $entry, int $now ): bool {
		return is_array( $entry )
			&& isset( $entry['computed_at'] )
			&& (int) $entry['computed_at'] + self::TTL > $now;
	}

	/**
	 * Comma-separated %s placeholders, one per value.
	 *
	 * @param array<int, string> $values Values the placeholders stand for.
	 * @return string
	 */
	private static function placeholders( array $values ): string {
		return implode( ', ', array_fill( 0, count( $values ), '%s' ) );
	}
}
