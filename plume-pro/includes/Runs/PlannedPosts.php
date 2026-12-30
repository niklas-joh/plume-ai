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
	 * Request-level cache for the waiting query; avoids a second identical WP_Query on calendar page loads.
	 *
	 * @since NEXT_VERSION
	 * @var \WP_Query|null
	 */
	private static ?\WP_Query $waiting_cache = null;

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
	 * How many planned drafts dated today or later the current person may edit, for the menu and the home page.
	 *
	 * @since NEXT_VERSION
	 * @return int
	 */
	public static function waiting_count(): int {
		return (int) self::waiting()->found_posts;
	}

	/**
	 * The month of the earliest of those drafts, where the Calendar opens.
	 *
	 * @since NEXT_VERSION
	 * @return string `Y-m`, or an empty string when none is waiting.
	 */
	public static function first_waiting_month(): string {
		$ids = self::waiting()->posts;

		return $ids ? substr( (string) \get_post_field( 'post_date', (int) $ids[0], 'raw' ), 0, 7 ) : '';
	}

	/**
	 * Reset the request-level cache; call in tearDown to prevent cross-test pollution.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function reset_cache(): void {
		self::$waiting_cache = null;
	}

	/**
	 * The planned drafts waiting for review, earliest first, one to a page.
	 *
	 * @return \WP_Query
	 */
	private static function waiting(): \WP_Query {
		if ( null === self::$waiting_cache ) {
			self::$waiting_cache = new \WP_Query(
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
					'orderby'        => 'date',
					'order'          => 'ASC',
					'fields'         => 'ids',
					'posts_per_page' => 1,
				]
			);
		}
		return self::$waiting_cache;
	}
}
