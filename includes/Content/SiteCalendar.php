<?php
/**
 * What the site already has on its publishing calendar, and what it is about.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Content;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the site facts the calendar ideas are built from: which days are taken, the busiest
 * categories and the latest public titles.
 *
 * Shared by the calendar ideas route and the weekly briefing skill, so both see the site the same way.
 *
 * @since NEXT_VERSION
 */
final class SiteCalendar {

	/**
	 * Civil dates from `$from` onwards that already have a post the calendar shows.
	 *
	 * A draft with no date of its own sits in the drafts tray, not on a day, so it does not
	 * count. Someone who may not edit others' posts sees only their own, as on the grid.
	 *
	 * @since NEXT_VERSION
	 * @param int    $user_id Current user.
	 * @param string $from    First day of the window (`Y-m-d`).
	 * @return string[]
	 */
	public static function occupied_days( int $user_id, string $from ): array {
		$to   = ( new \DateTimeImmutable( $from, new \DateTimeZone( 'UTC' ) ) )->modify( '+' . ( CalendarSuggestions::WINDOW_DAYS - 1 ) . ' days' )->format( 'Y-m-d' );
		$args = [
			'post_type'              => 'post',
			'post_status'            => [ 'publish', 'future', 'private', 'draft', 'pending' ],
			'posts_per_page'         => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- bounded two-week window, not unbounded pagination.
			'no_found_rows'          => true,
			'orderby'                => 'date',
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'date_query'             => [
				[
					'after'     => $from . ' 00:00:00',
					'before'    => $to . ' 23:59:59',
					'inclusive' => true,
				],
			],
		];
		if ( ! \user_can( $user_id, 'edit_others_posts' ) ) {
			$args['author'] = $user_id;
		}

		$days = [];
		foreach ( ( new \WP_Query( $args ) )->posts as $post ) {
			if ( self::is_undated( $post ) ) {
				continue;
			}
			$days[] = substr( (string) $post->post_date, 0, 10 );
		}

		return $days;
	}

	/**
	 * Whether a draft or pending post has no date of its own: the rule the calendar's tray uses.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $post Post from the query.
	 * @return bool
	 */
	public static function is_undated( \WP_Post $post ): bool {
		if ( ! in_array( $post->post_status, [ 'draft', 'pending' ], true ) ) {
			return false;
		}

		return '0000-00-00 00:00:00' === $post->post_date_gmt
			|| abs( strtotime( $post->post_date ) - strtotime( $post->post_modified ) ) <= 2;
	}

	/**
	 * The site's busiest categories with their post counts.
	 *
	 * @since NEXT_VERSION
	 * @return array<int, array{name: string, count: int}>
	 */
	public static function categories(): array {
		$terms = get_terms(
			[
				'taxonomy'   => 'category',
				'hide_empty' => true,
				'orderby'    => 'count',
				'order'      => 'DESC',
				'number'     => CalendarSuggestions::MAX_CATEGORIES,
			]
		);
		if ( ! is_array( $terms ) ) {
			return [];
		}

		$out = [];
		foreach ( $terms as $term ) {
			$out[] = [
				'name'  => wp_strip_all_tags( $term->name ),
				'count' => (int) $term->count,
			];
		}

		return $out;
	}

	/**
	 * Titles of the latest published posts. Public content only, never drafts or private posts.
	 *
	 * @since NEXT_VERSION
	 * @return string[]
	 */
	public static function recent_titles(): array {
		$titles = [];
		foreach (
			get_posts(
				[
					'post_type'              => 'post',
					'post_status'            => 'publish',
					'posts_per_page'         => CalendarSuggestions::MAX_TITLES,
					'orderby'                => 'date',
					'order'                  => 'DESC',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				]
			) as $post
		) {
			$title = trim( wp_strip_all_tags( $post->post_title ) );
			if ( '' !== $title ) {
				$titles[] = $title;
			}
		}

		return $titles;
	}
}
