<?php
/**
 * Shows a page through the site's own front end for one request.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lets a Plume screen frame a page or a post with the theme's header, fonts and colours. The request
 * is not cached or indexed and has no admin bar.
 *
 * Nothing here checks a nonce or a right: each caller does both first.
 *
 * @since NEXT_VERSION
 */
final class FrontFrame {

	/**
	 * Lowest ID used for stand-in posts, far above what a site reaches.
	 *
	 * @since NEXT_VERSION
	 */
	private const ID_FLOOR = 1500000000;

	/**
	 * Span of the ID range, keeping concurrent requests apart without reaching into reserved territory.
	 *
	 * @since NEXT_VERSION
	 */
	private const ID_SPAN = 400000000;

	/**
	 * Turn this front end request into the page. The caller has already checked the nonce and that
	 * this person may see it.
	 *
	 * @since NEXT_VERSION
	 * @param \WP      $wp     The request.
	 * @param \WP_Post $page   A saved page, one from page(), or a post from post().
	 * @param string   $marker Name of the meta tag that tells the frame what it holds.
	 * @return void
	 */
	public static function serve( \WP $wp, \WP_Post $page, string $marker = 'plume-sample' ): void {
		self::frame( $wp, $page, $marker );
	}

	/**
	 * Turn this front end request into a real page with other content, as it would be once saved.
	 * Menu, front page, featured image and parent are the real ones. Nothing is saved or cached. The
	 * caller has already checked the nonce and that this person may see it.
	 *
	 * @since NEXT_VERSION
	 * @param \WP                                                                                           $wp      The request.
	 * @param \WP_Post                                                                                      $page    The saved page.
	 * @param string                                                                                        $content Block content to show on it.
	 * @param array{shows_title: bool, template: string, meta: array<string, string|array<string, string>>} $theme   From ThemePages.
	 * @return void
	 */
	public static function swap( \WP $wp, \WP_Post $page, string $content, array $theme ): void {
		// Neither the copy nor anything read for it may reach a visitor through a cache.
		wp_suspend_cache_addition( true );

		$copy               = clone $page;
		$copy->post_content = $content;
		// The settings the page would be given. Every other one answers as stored.
		$ours   = ThemePages::meta_of( $theme );
		$stored = [];
		foreach ( array_keys( $ours ) as $key ) {
			$stored[ $key ] = get_metadata_raw( 'post', $page->ID, $key, true );
		}
		$meta    = ThemePages::over( $ours, $stored ) + [ PageMaker::META => [ 'shows_title' => $theme['shows_title'] ] ];
		$answers = static function ( mixed $value, int $id, string $key ) use ( $page, $meta ): mixed {
			if ( $id !== $page->ID ) {
				return $value;
			}
			if ( '' === $key ) {
				// Some themes read every setting at once. Each is as stored, so an array comes serialised.
				$given = array_map( static fn( string|array $stored ): array => [ maybe_serialize( $stored ) ], $meta );

				return array_merge( (array) ( update_meta_cache( 'post', [ $id ] )[ $id ] ?? [] ), $given );
			}

			return isset( $meta[ $key ] ) ? [ $meta[ $key ] ] : $value;
		};
		add_filter( 'get_post_metadata', $answers, 10, 3 );

		self::frame( $wp, $copy );
	}

	/**
	 * What every frame does: the request is not cached or indexed, has no admin bar, and shows this page.
	 *
	 * @param \WP      $wp     The request.
	 * @param \WP_Post $page   Page or post for the main query.
	 * @param string   $marker Name of the meta tag that tells the frame what it holds.
	 * @return void
	 */
	private static function frame( \WP $wp, \WP_Post $page, string $marker = 'plume-sample' ): void {
		nocache_headers();
		if ( ! headers_sent() ) {
			header( 'X-Robots-Tag: noindex, nofollow' );
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Read by page cache plugins.
		}

		add_filter( 'show_admin_bar', '__return_false' );
		// A wide frame on a phone or tablet: draw what a wide screen gets, as some themes choose their header by device.
		if ( isset( $_GET['plume_wide'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The caller checks the nonce.
			add_filter( 'wp_is_mobile', '__return_false' );
		}
		// Themes print an "Edit" link for a signed in person, and a frame is not the place to edit from.
		add_filter( 'get_edit_post_link', '__return_empty_string' );
		remove_action( 'template_redirect', 'redirect_canonical' );
		add_action(
			'wp_head',
			static function () use ( $marker ): void {
				echo '<meta name="' . esc_attr( $marker ) . '" content="1">' . "\n";
			}
		);
		add_filter(
			'posts_pre_query',
			static fn( ?array $posts, \WP_Query $query ): ?array => $query->is_main_query() ? [ $page ] : $posts,
			10,
			2
		);

		$wp->query_vars = [ 'post' === $page->post_type ? 'p' : 'page_id' => $page->ID ];
	}

	/**
	 * Whether the admin screens can read a frame holding a front end page.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function same_origin(): bool {
		$origin = static function ( string $url ): string {
			$parts = (array) wp_parse_url( $url );

			return strtolower( ( $parts['scheme'] ?? '' ) . '://' . ( $parts['host'] ?? '' ) . ':' . ( $parts['port'] ?? '' ) );
		};

		return $origin( home_url() ) === $origin( admin_url() );
	}

	/**
	 * Answer a stand-in post's categories, tags and the like, so that none is looked up or left in
	 * a persistent cache.
	 *
	 * @since NEXT_VERSION
	 * @param int                            $post_id   The stand-in.
	 * @param string                         $post_type Its post type.
	 * @param array<string, array<int, int>> $terms     Term IDs by taxonomy. Any other taxonomy has none.
	 * @return void
	 */
	public static function hold_terms( int $post_id, string $post_type, array $terms ): void {
		$taxonomies = get_object_taxonomies( $post_type );
		foreach ( $taxonomies as $taxonomy ) {
			wp_cache_set( $post_id, $terms[ $taxonomy ] ?? [], "{$taxonomy}_relationships", MINUTE_IN_SECONDS );
		}
		add_action(
			'shutdown',
			static function () use ( $post_id, $taxonomies ): void {
				foreach ( $taxonomies as $taxonomy ) {
					wp_cache_delete( $post_id, "{$taxonomy}_relationships" );
				}
			}
		);
	}

	/**
	 * An ID for a stand-in post. Different on every request, so that one request never removes
	 * another's posts. A few IDs above it are free for the page's attachments.
	 *
	 * @since NEXT_VERSION
	 * @return int
	 */
	public static function new_id(): int {
		return wp_rand( self::ID_FLOOR, self::ID_FLOOR + self::ID_SPAN );
	}

	/**
	 * An unsaved page, with the meta the theme needs.
	 *
	 * @since NEXT_VERSION
	 * @param int                                                                                           $id      From new_id().
	 * @param string                                                                                        $title   Page title.
	 * @param string                                                                                        $content Block content.
	 * @param array{shows_title: bool, template: string, meta: array<string, string|array<string, string>>} $theme   From ThemePages.
	 * @return \WP_Post
	 */
	public static function page( int $id, string $title, string $content, array $theme ): \WP_Post {
		$meta = ThemePages::meta_of( $theme );
		// As on a made page, for themes whose title is turned off while the page is shown.
		$meta[ PageMaker::META ] = [ 'shows_title' => $theme['shows_title'] ];
		self::hold_meta( $id, $meta );

		return self::post(
			$id,
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_name'    => 'plume-sample',
				'post_content' => $content,
			]
		);
	}

	/**
	 * Answer a stand-in post's meta, and refuse writes to it, until the request ends.
	 *
	 * @since NEXT_VERSION
	 * @param int                                $post_id The stand-in.
	 * @param array<string, string|array<mixed>> $meta    Its meta.
	 * @return void
	 */
	public static function hold_meta( int $post_id, array $meta ): void {
		add_filter(
			'get_post_metadata',
			static function ( mixed $value, int $id, string $key, bool $single ) use ( $post_id, $meta ): mixed {
				if ( $id !== $post_id ) {
					return $value;
				}
				if ( '' === $key ) {
					// Every value of a post is read back as stored, so an array comes serialised.
					return array_map( static fn( string|array $stored ): array => [ maybe_serialize( $stored ) ], $meta );
				}
				if ( ! isset( $meta[ $key ] ) ) {
					return $single ? '' : [];
				}

				// WordPress takes the first entry when one value was asked for.
				return [ $meta[ $key ] ];
			},
			10,
			4
		);
		$refuse = static fn( mixed $check, int $id ): mixed => $id === $post_id ? false : $check;
		add_filter( 'add_post_metadata', $refuse, 10, 2 );
		add_filter( 'update_post_metadata', $refuse, 10, 2 );
	}

	/**
	 * A post that is in the object cache until the request ends, and never in the database.
	 *
	 * @since NEXT_VERSION
	 * @param int                   $id     ID, from new_id().
	 * @param array<string, string> $fields Post fields.
	 * @return \WP_Post
	 */
	public static function post( int $id, array $fields ): \WP_Post {
		$post = new \WP_Post(
			(object) ( $fields + [
				'ID'             => $id,
				'post_author'    => (string) get_current_user_id(),
				'post_parent'    => 0,
				'comment_status' => 'closed',
				'ping_status'    => 'closed',
				'filter'         => 'raw',
			] )
		);

		// The expiry covers a request that dies before shutdown on a site with a persistent cache.
		wp_cache_add( $id, $post, 'posts', MINUTE_IN_SECONDS );
		add_action(
			'shutdown',
			static function () use ( $id ): void {
				wp_cache_delete( $id, 'posts' );
				wp_cache_delete( $id, 'post_meta' );
			}
		);

		return $post;
	}
}
