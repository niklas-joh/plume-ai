<?php
/**
 * Whether a visitor gets the words of a page.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

use Plume\PageMake\NewVersion;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The words of a published page are only used when a visitor gets them. WordPress has no question
 * for that, since membership plugins filter, redirect or replace. So the page's address is asked for
 * without cookies, and every line of its words must stand in what comes back.
 *
 * Some sites show a visitor nothing at all: a staging copy behind a password, "coming soon", a site
 * that cannot reach itself. Such a page is judged from inside, as nobody signed in. That finds what a
 * plugin leaves out of the text, not a page it only guards by sending visitors elsewhere.
 *
 * Both methods send requests to the site itself, so call them only for something a person asked for.
 * Each address is asked for once in a request.
 *
 * @since NEXT_VERSION
 */
final class PublicWords {

	/**
	 * Cache group for the answers, which no persistent cache keeps.
	 */
	private const CACHE = 'plume_public_words';

	/**
	 * Seconds to wait for the site.
	 */
	private const TIMEOUT = 10;

	/**
	 * An address on the site that leads to nothing.
	 */
	private const MISSING = 'plume-no-such-page-7f3a9c';

	/**
	 * Globals that setup_postdata() writes, with the post itself.
	 */
	private const POST_GLOBALS = [ 'post', 'id', 'authordata', 'currentday', 'currentmonth', 'page', 'pages', 'multipage', 'more', 'numpages' ];

	/**
	 * Whether the words of a published page may be used: a visitor gets every line of them, or the
	 * site is closed to visitors and the page shows them to nobody signed in.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $page Published page without a password.
	 * @return bool False also for a page with no words.
	 */
	public static function seen( \WP_Post $page ): bool {
		$lines = self::lines( $page->post_content );
		if ( ! $lines ) {
			return false;
		}
		$home = \wp_cache_get( \home_url( '/' ), self::CACHE );
		// A site that cannot reach itself would otherwise be waited for again with every page.
		if ( ! \is_array( $home ) || 0 !== $home['code'] ) {
			$got = self::fetch( (string) \get_permalink( $page ) );
			if ( $got['code'] > 0 && $got['code'] < 400 && self::holds( $got['text'], $lines ) ) {
				return true;
			}
		}

		return self::closed( $page ) && self::seen_inside( $page, $lines );
	}

	/**
	 * Whether the whole site is closed to visitors, judged when one page was not seen: the home
	 * address does not answer or answers with an error, or a visitor gets the same words there, at the
	 * page and at an address that does not exist. An address that does not exist leading to the home
	 * address is what some plugins do on open sites, so that counts as open.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $page The page that was not seen.
	 * @return bool
	 */
	public static function closed( \WP_Post $page ): bool {
		$home = self::fetch( \home_url( '/' ) );
		if ( 0 === $home['code'] || $home['code'] >= 400 ) {
			return true;
		}
		// With plain addresses the server may answer any path with the home page.
		$missing = self::fetch( \get_option( 'permalink_structure' ) ? \home_url( '/' . self::MISSING . '/' ) : \home_url( '/?page_id=2147483000' ) );
		if ( \untrailingslashit( $missing['url'] ) === \untrailingslashit( $home['url'] ) ) {
			return false;
		}

		return $home['text'] === $missing['text'] && self::fetch( (string) \get_permalink( $page ) )['text'] === $home['text'];
	}

	/**
	 * Ask for an address as a visitor does.
	 *
	 * @param string $url Address on this site.
	 * @return array{code: int, url: string, text: string} `code` 0 without an answer, `url` where redirects
	 *         ended and `text` the words, as squashed() leaves them.
	 */
	private static function fetch( string $url ): array {
		\wp_cache_add_non_persistent_groups( self::CACHE );
		$got = \wp_cache_get( $url, self::CACHE );
		if ( \is_array( $got ) ) {
			return $got;
		}
		$response = \wp_remote_get(
			$url,
			[
				'timeout'   => self::TIMEOUT,
				// As WordPress does for its own requests to itself, where a certificate may be self-signed.
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.
				'sslverify' => \apply_filters( 'https_local_ssl_verify', false ),
			]
		);
		$got      = [
			'code' => 0,
			'url'  => $url,
			'text' => '',
		];
		if ( ! \is_wp_error( $response ) ) {
			$got = [
				'code' => (int) \wp_remote_retrieve_response_code( $response ),
				'url'  => self::ended_at( $response, $url ),
				'text' => self::squashed( (string) \wp_remote_retrieve_body( $response ) ),
			];
		}
		\wp_cache_set( $url, $got, self::CACHE );

		return $got;
	}

	/**
	 * Where a request ended after its redirects. An answer that a filter gave does not say, so the
	 * address asked for stands.
	 *
	 * @param array<string, mixed> $response From wp_remote_get().
	 * @param string               $url      Address asked for.
	 * @return string
	 */
	private static function ended_at( array $response, string $url ): string {
		$sent = $response['http_response'] ?? null;
		$end  = $sent instanceof \WP_HTTP_Requests_Response ? (string) $sent->get_response_object()->url : '';

		return '' === $end ? $url : $end;
	}

	/**
	 * Whether the page shows its words to nobody signed in, asked without a request.
	 *
	 * @param \WP_Post $page  Page.
	 * @param string[] $lines From lines().
	 * @return bool
	 */
	private static function seen_inside( \WP_Post $page, array $lines ): bool {
		$user   = \get_current_user_id();
		$before = array_intersect_key( $GLOBALS, array_flip( self::POST_GLOBALS ) );
		try {
			\wp_set_current_user( 0 );
			// Membership plugins ask get_the_ID(), which setup_postdata() alone does not set.
			$GLOBALS['post'] = $page; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- put back below.
			\setup_postdata( $page );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.
			$shown = (string) \apply_filters( 'the_content', $page->post_content );

			return self::holds( self::squashed( $shown ), $lines );
		} finally {
			foreach ( self::POST_GLOBALS as $name ) {
				if ( \array_key_exists( $name, $before ) ) {
					$GLOBALS[ $name ] = $before[ $name ]; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core's own.
				} else {
					unset( $GLOBALS[ $name ] );
				}
			}
			\wp_set_current_user( $user );
		}
	}

	/**
	 * The lines of a page's words, as squashed() leaves them.
	 *
	 * @param string $content Saved content.
	 * @return string[]
	 */
	private static function lines( string $content ): array {
		// An address alone on a line becomes an embed, and some services hide email addresses.
		$text  = (string) preg_replace( '#^\s*https?://\S+\s*$#m', '', NewVersion::lines( $content ) );
		$lines = (array) preg_split( '/\n|[^\s@<>()]+@[^\s@<>()]+\.[^\s@<>()]+/u', $text );

		return array_values( array_filter( array_map( [ self::class, 'squashed' ], $lines ), static fn( string $line ): bool => '' !== $line ) );
	}

	/**
	 * Only the letters and digits of some words or a whole HTML page, in one case. wptexturize() runs
	 * on both sides, since it changes some letters, such as the x in 10x5.
	 *
	 * @param string $html HTML or words.
	 * @return string
	 */
	private static function squashed( string $html ): string {
		$html = (string) preg_replace( '#<!--.*?-->|<(script|style|noscript)\b.*?</\1\s*>#is', '', $html );
		$text = html_entity_decode( \wptexturize( \wp_strip_all_tags( $html ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', mb_strtolower( \wp_check_invalid_utf8( $text, true ) ) );
	}

	/**
	 * Whether every line stands in a text.
	 *
	 * @param string   $text  From squashed().
	 * @param string[] $lines From lines().
	 * @return bool
	 */
	private static function holds( string $text, array $lines ): bool {
		foreach ( $lines as $line ) {
			if ( ! str_contains( $text, $line ) ) {
				return false;
			}
		}

		return true;
	}
}
