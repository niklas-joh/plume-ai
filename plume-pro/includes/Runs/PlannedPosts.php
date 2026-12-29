<?php
/**
 * The drafts a background run saved for a day.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Runs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Remembers which drafts were planned, and for when.
 *
 * A planned post is an ordinary draft: the person reviews it in the editor and schedules, publishes or bins
 * it there. The only thing kept besides the post is the date it was planned for, in private meta, which is
 * deleted once the post is published. The meta is not registered for REST, because the block editor would
 * then send it back with its saves, so the Calendar reads a yes or no through a field of its own.
 *
 * @since NEXT_VERSION
 */
final class PlannedPosts {

	/**
	 * Post meta holding the `post_date` a draft was planned for.
	 *
	 * @since NEXT_VERSION
	 */
	public const META = '_plume_pro_planned';

	/**
	 * Read-only REST field on posts, in the edit context.
	 *
	 * @since NEXT_VERSION
	 */
	public const FIELD = 'plume_planned';

	/**
	 * Seconds the waiting-count is cached, to avoid a query on every admin page load.
	 *
	 * @since NEXT_VERSION
	 * @var int
	 */
	private const COUNT_CACHE_TTL = 300;

	/**
	 * Transient that holds the cache generation; bumped whenever a planned draft changes state.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	private const COUNT_CACHE_GEN_KEY = 'plume_pro_plan_gen';

	/**
	 * Hook the field and what happens on publishing.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register(): void {
		\add_action( 'rest_api_init', [ self::class, 'register_field' ] );
		\add_filter( 'wp_insert_post_data', [ self::class, 'date_on_publish' ], 10, 2 );
		\add_action( 'transition_post_status', [ self::class, 'forget_on_publish' ], 10, 3 );
		\add_action( 'added_post_meta', [ self::class, 'maybe_invalidate_count_cache' ], 10, 3 );
		\add_action( 'updated_post_meta', [ self::class, 'maybe_invalidate_count_cache' ], 10, 3 );
		\add_action( 'deleted_post_meta', [ self::class, 'maybe_invalidate_count_cache' ], 10, 3 );
	}

	/**
	 * Mark a draft as planned for the date it has now.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id The draft.
	 * @return void
	 */
	public static function mark( int $post_id ): void {
		\update_post_meta( $post_id, self::META, (string) \get_post_field( 'post_date', $post_id, 'raw' ) );
	}

	/**
	 * Add the field the Calendar reads.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_field(): void {
		\register_rest_field(
			'post',
			self::FIELD,
			[
				'get_callback' => static fn( array $post ): bool => '' !== (string) \get_post_meta( (int) $post['id'], self::META, true ),
				'schema'       => [
					'type'     => 'boolean',
					'context'  => [ 'edit' ],
					'readonly' => true,
				],
			]
		);
	}

	/**
	 * Date a planned draft as it is published now, when its planned date has passed and nobody changed it.
	 *
	 * WordPress would otherwise publish it in the past.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $data    Post data about to be saved.
	 * @param array<string,mixed> $postarr What was asked to be saved.
	 * @return array<string,mixed>
	 */
	public static function date_on_publish( $data, $postarr ) {
		$post_id = (int) ( $postarr['ID'] ?? 0 );
		if ( 'publish' !== $data['post_status'] || 0 === $post_id || 'draft' !== \get_post_status( $post_id ) ) {
			return $data;
		}
		if ( \get_post_meta( $post_id, self::META, true ) === $data['post_date'] && $data['post_date'] < \current_time( 'mysql' ) ) {
			$data['post_date']     = \current_time( 'mysql' );
			$data['post_date_gmt'] = \current_time( 'mysql', true );
		}

		return $data;
	}

	/**
	 * Drop the planned date once the post is published.
	 *
	 * @since NEXT_VERSION
	 * @param string   $new_status Status now.
	 * @param string   $old_status Status before.
	 * @param \WP_Post $post       The post.
	 * @return void
	 */
	public static function forget_on_publish( $new_status, $old_status, $post ): void {
		if ( 'publish' === $new_status && 'publish' !== $old_status ) {
			\delete_post_meta( $post->ID, self::META );
		}
	}

	/**
	 * Expire the waiting-count cache when a planned draft is created, changed or removed.
	 *
	 * Hooked to `added_post_meta`, `updated_post_meta` and `deleted_post_meta`. Returns immediately
	 * for any key other than self::META, so the overhead on other meta changes is negligible.
	 *
	 * @since NEXT_VERSION
	 * @param int|string[] $meta_id  Meta ID, or an array of them for deletions.
	 * @param int          $post_id  The post whose meta changed.
	 * @param string       $meta_key The meta key.
	 * @return void
	 */
	public static function maybe_invalidate_count_cache( $meta_id, $post_id, $meta_key ): void {
		if ( self::META === $meta_key ) {
			\delete_transient( self::COUNT_CACHE_GEN_KEY );
		}
	}

	/**
	 * How many planned drafts dated today or later the current person may edit, for the menu and the home page.
	 *
	 * The result is cached per user for up to COUNT_CACHE_TTL seconds and invalidated whenever
	 * a planned draft changes state (create, publish, delete), restoring the previously cached behaviour.
	 *
	 * @since NEXT_VERSION
	 * @return int
	 */
	public static function waiting_count(): int {
		$gen = \get_transient( self::COUNT_CACHE_GEN_KEY );
		if ( false === $gen ) {
			$gen = (string) time();
			\set_transient( self::COUNT_CACHE_GEN_KEY, $gen, DAY_IN_SECONDS );
		}

		$key    = 'plume_pro_plan_cnt_' . \get_current_user_id();
		$cached = \get_transient( $key );

		if ( is_array( $cached ) && isset( $cached['gen'] ) && $cached['gen'] === $gen ) {
			return (int) $cached['count'];
		}

		$query = new \WP_Query(
			[
				'post_type'      => 'post',
				'post_status'    => 'draft',
				'perm'           => 'editable',
				'meta_key'       => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Indexed, and only drafts.
				'date_query'     => [
					[
						'after'     => \current_time( 'Y-m-d' ),
						'inclusive' => true,
					],
				],
				'fields'         => 'ids',
				'posts_per_page' => 1,
			]
		);

		$count = (int) $query->found_posts;
		\set_transient(
			$key,
			[
				'count' => $count,
				'gen'   => $gen,
			],
			self::COUNT_CACHE_TTL
		);
		return $count;
	}
}
