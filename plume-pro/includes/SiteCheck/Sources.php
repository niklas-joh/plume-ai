<?php
/**
 * Where a site keeps its links.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteCheck;

use Plume\Extension\Content;
use Plume\Pro\SiteWords\Finder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Published content, menus and widgets, each as an "item" the check can name, show and open.
 *
 * @since NEXT_VERSION
 */
final class Sources {

	/**
	 * Texts read at most in one check, pages first.
	 */
	public const MAX_TEXTS = 5000;

	private const PART_TYPES = [ 'wp_block', 'wp_navigation', 'wp_template_part', 'wp_template' ];

	/**
	 * Every published text to read: the front page, pages, then shared parts, then posts, newest first.
	 *
	 * @since NEXT_VERSION
	 *
	 * @return int[]
	 */
	public static function queue(): array {
		$ids = [];
		foreach ( [ [ 'page' ], self::PART_TYPES, [ 'post' ] ] as $types ) {
			$ids = array_merge(
				$ids,
				\get_posts(
					[
						'post_type'        => $types,
						'post_status'      => 'publish',
						'has_password'     => false,
						'numberposts'      => self::MAX_TEXTS, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_numberposts -- Ids only, once a check.
						'orderby'          => [
							'date' => 'DESC',
							'ID'   => 'DESC',
						],
						'fields'           => 'ids',
						'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- Every language.
					]
				)
			);
		}
		$front = self::front_id();
		if ( $front ) {
			$ids = array_merge( [ $front ], $ids );
		}

		return array_slice( array_values( array_unique( array_map( 'intval', $ids ) ) ), 0, self::MAX_TEXTS );
	}

	/**
	 * The id of the page set as the front page, or 0.
	 *
	 * @since NEXT_VERSION
	 */
	public static function front_id(): int {
		return 'page' === \get_option( 'show_on_front' ) ? (int) \get_option( 'page_on_front' ) : 0;
	}

	/**
	 * Whether a page builder draws this, so its links can only be read from the page a visitor gets.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param int $post_id The post.
	 */
	public static function built( int $post_id ): bool {
		if ( 'builder' === \get_post_meta( $post_id, '_elementor_edit_mode', true ) ) {
			return true;
		}
		foreach ( Finder::BUILDER_KEYS as $key ) {
			// Elementor keeps its copy after a page goes back to the block editor, so its mode decides.
			if ( '_elementor_data' !== $key && \metadata_exists( 'post', $post_id, $key ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A post as an item.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param \WP_Post $post The post.
	 * @return array<string,mixed>|null Null for a template of a theme that is not in use.
	 */
	public static function post_item( \WP_Post $post ): ?array {
		$template = in_array( $post->post_type, [ 'wp_template', 'wp_template_part' ], true );
		if ( $template && ! \has_term( \get_stylesheet(), 'wp_theme', $post ) ) {
			return null;
		}
		$front = self::front_id() === $post->ID;
		$title = \wp_strip_all_tags( $post->post_title );
		$note  = '';
		$url   = \home_url( '/' );
		$rank  = 2;
		switch ( $post->post_type ) {
			case 'wp_navigation':
				$title = \__( 'Menu', 'plume-pro' );
				$note  = \__( 'Every page', 'plume-pro' );
				break;
			case 'wp_template_part':
				$title = 'footer' === $post->post_name ? \__( 'Footer', 'plume-pro' ) : $title;
				$note  = \__( 'Every page', 'plume-pro' );
				break;
			case 'wp_template':
				$note = \__( 'Page layout', 'plume-pro' );
				break;
			case 'wp_block':
				$note = \__( 'Pattern', 'plume-pro' );
				break;
			default:
				$url  = (string) \get_permalink( $post );
				$rank = $front ? 0 : ( 'page' === $post->post_type ? 1 : 3 );
		}

		return [
			'key'   => 'p_' . $post->ID,
			'kind'  => 'post',
			'id'    => $post->ID,
			'title' => '' === $title ? \__( '(no title)', 'plume-pro' ) : $title,
			'note'  => $note,
			'url'   => $url,
			'edit'  => (string) \get_edit_post_link( $post->ID, 'raw' ),
			'rank'  => $rank,
			'date'  => 'post' === $post->post_type ? (int) \get_post_timestamp( $post ) : 0,
		];
	}

	/**
	 * Menus and widgets, which are few enough to read in one go.
	 *
	 * @since NEXT_VERSION
	 *
	 * @return array<int,array{item: array<string,mixed>, links: array<int,array<string,mixed>>}>
	 */
	public static function menus_and_widgets(): array {
		$out   = [];
		$every = \__( 'Every page', 'plume-pro' );
		$home  = \home_url( '/' );

		foreach ( \get_posts(
			[
				'post_type'        => 'nav_menu_item',
				'post_status'      => 'publish',
				'numberposts'      => 500, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_numberposts -- Every menu link, once a check.
				'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- As stored.
			]
		) as $link ) {
			// Only a link typed by hand can be wrong: the others follow their page.
			if ( 'custom' !== \get_post_meta( $link->ID, '_menu_item_type', true ) ) {
				continue;
			}
			$url = Address::resolve( (string) \get_post_meta( $link->ID, '_menu_item_url', true ), $home );
			if ( '' === $url || Address::skipped( $url ) ) {
				continue;
			}
			$out[] = [
				'item'  => self::other_item( 'm_' . $link->ID, 'menu', $link->ID, \__( 'Menu', 'plume-pro' ), $every, \admin_url( 'nav-menus.php' ) ),
				'links' => [ self::plain_link( $url, \wp_strip_all_tags( $link->post_title ) ) ],
			];
		}

		$stored = (array) \get_option( Content::WIDGETS, [] );
		foreach ( \wp_get_sidebars_widgets() as $sidebar => $widgets ) {
			if ( 'wp_inactive_widgets' === $sidebar ) {
				continue;
			}
			foreach ( (array) $widgets as $widget ) {
				$widget = (string) $widget;
				if ( preg_match( '/^block-(\d+)$/', $widget, $match ) && isset( $stored[ (int) $match[1] ]['content'] ) ) {
					$out[] = [
						'item'  => self::other_item( 'w_' . $match[1], 'widget', (int) $match[1], \__( 'Widget', 'plume-pro' ), $every, \admin_url( 'widgets.php' ) ),
						'links' => LinkReader::links( (string) $stored[ (int) $match[1] ]['content'], $home ),
					];
				} elseif ( preg_match( '/^(text|custom_html)-(\d+)$/', $widget, $match ) ) {
					$instance = (array) ( ( (array) \get_option( 'widget_' . $match[1], [] ) )[ (int) $match[2] ] ?? [] );
					$out[]    = [
						'item'  => self::other_item( 'c_' . $widget, 'classic', 0, \__( 'Widget', 'plume-pro' ), $every, \admin_url( 'widgets.php' ) ),
						'links' => LinkReader::page_links( (string) ( $instance['text'] ?? $instance['content'] ?? '' ), $home ),
					];
				}
			}
		}

		return $out;
	}

	/**
	 * A page a builder draws, or the front page as a visitor gets it, as an item.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param int $post_id The page, or 0 for the front page.
	 * @return array<string,mixed>
	 */
	public static function visited_item( int $post_id ): array {
		if ( ! $post_id ) {
			return self::other_item( 'v_0', 'view', 0, \__( 'Home page', 'plume-pro' ), '', '' );
		}
		$front = self::front_id() === $post_id;
		$post  = \get_post( $post_id );
		$item  = self::other_item( 'v_' . $post_id, 'view', $post_id, \wp_strip_all_tags( (string) \get_the_title( $post_id ) ), '', (string) \get_edit_post_link( $post_id, 'raw' ) );

		$item['url']  = (string) \get_permalink( $post_id );
		$item['rank'] = $front ? 0 : ( $post && 'post' === $post->post_type ? 3 : 1 );
		$item['date'] = $post && 'post' === $post->post_type ? (int) \get_post_timestamp( $post ) : 0;

		return $item;
	}

	/**
	 * An item that is not a post's content.
	 *
	 * @param string $key   Its key.
	 * @param string $kind  `menu`, `widget`, `classic` or `view`.
	 * @param int    $id    Its number.
	 * @param string $title What to call it.
	 * @param string $note  Where it shows.
	 * @param string $edit  Where it is changed.
	 * @return array<string,mixed>
	 */
	private static function other_item( string $key, string $kind, int $id, string $title, string $note, string $edit ): array {
		return [
			'key'   => $key,
			'kind'  => $kind,
			'id'    => $id,
			'title' => $title,
			'note'  => $note,
			'url'   => \home_url( '/' ),
			'edit'  => $edit,
			'rank'  => 'view' === $kind && ! $id ? 0 : 2,
			'date'  => 0,
		];
	}

	/**
	 * A link with no sentence around it.
	 *
	 * @param string $url   The address.
	 * @param string $words Its words.
	 * @return array<string,mixed>
	 */
	private static function plain_link( string $url, string $words ): array {
		return [
			'url'    => $url,
			'before' => '',
			'words'  => $words,
			'after'  => '',
			'fix'    => 'open',
		];
	}
}
