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
 * without cookies, and every line of its words and each picture from the library must stand in what
 * comes back.
 *
 * Some sites show a visitor nothing at all: a staging copy behind a password, "coming soon", a site
 * that cannot reach itself. Such a page is judged from inside, as nobody signed in. That finds what a
 * plugin leaves out of the text, not a page it only guards by sending visitors elsewhere.
 *
 * Both methods send requests to the site itself, so call them only for something a person asked for.
 * Each address is asked for once in a request, after one page gives no answer no other page is, and
 * after 20 seconds of asking nothing more is: what was not asked for counts as not seen.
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
	 * Seconds of asking in one request, so that a slow site does not outlast the host's time limit.
	 */
	private const BUDGET = 20;

	/**
	 * Cache key of the seconds spent asking.
	 */
	private const SPENT = 'seconds-spent';

	/**
	 * The `code` of an address that was not asked for, as the time was used up.
	 */
	private const NOT_ASKED = -1;

	/**
	 * Most bytes taken of an answer.
	 */
	private const MAX_ANSWER = 4 * MB_IN_BYTES;

	/**
	 * Cache key saying that a page gave no answer.
	 */
	private const SILENT = 'page-silent';

	/**
	 * An address on the site that leads to nothing.
	 */
	private const MISSING = 'plume-no-such-page-7f3a9c';

	/**
	 * Globals that setup_postdata() writes, with the post itself.
	 */
	private const POST_GLOBALS = [ 'post', 'id', 'authordata', 'currentday', 'currentmonth', 'page', 'pages', 'multipage', 'more', 'numpages' ];

	/**
	 * Whether the words of a published page may be used: a visitor gets every line and picture of
	 * them, or the site is closed to visitors and the page shows them to nobody signed in.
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
		$home     = \wp_cache_get( \home_url( '/' ), self::CACHE );
		$pictures = self::pictures( $page->post_content );
		// A site that cannot reach itself would otherwise be waited for again with every page.
		if ( ! \is_array( $home ) || 0 !== $home['code'] ) {
			$got = self::fetch( (string) \get_permalink( $page ), true );
			if ( self::NOT_ASKED === $got['code'] ) {
				return false;
			}
			if ( $got['code'] > 0 && $got['code'] < 400 && self::holds( $got['text'], $lines ) && self::shows( $got['html'], $pictures ) ) {
				return true;
			}
		}

		return self::closed( $page ) && self::seen_inside( $page, $lines, $pictures );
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
		if ( self::NOT_ASKED === $home['code'] ) {
			return false;
		}
		if ( 0 === $home['code'] || $home['code'] >= 400 ) {
			return true;
		}
		// With plain addresses the server may answer any path with the home page.
		$missing = self::fetch( \get_option( 'permalink_structure' ) ? \home_url( '/' . self::MISSING . '/' ) : \home_url( '/?page_id=2147483000' ) );
		if ( \untrailingslashit( $missing['url'] ) === \untrailingslashit( $home['url'] ) ) {
			return false;
		}

		if ( self::NOT_ASKED === $missing['code'] || $home['text'] !== $missing['text'] ) {
			return false;
		}
		$at_page = self::fetch( (string) \get_permalink( $page ), true );

		return self::NOT_ASKED !== $at_page['code'] && $at_page['text'] === $home['text'];
	}

	/**
	 * Whether some words stand on the home page a visitor gets.
	 *
	 * @since NEXT_VERSION
	 * @param string $words Words.
	 * @return bool False also without an answer, with an error, or for no words.
	 */
	public static function on_home( string $words ): bool {
		$home  = self::fetch( \home_url( '/' ) );
		$words = self::squashed( $words );

		return '' !== $words && $home['code'] > 0 && $home['code'] < 400 && str_contains( $home['text'], $words );
	}

	/**
	 * Ask for an address as a visitor does.
	 *
	 * @param string $url     Address on this site.
	 * @param bool   $of_page Whether it is the address of the page being judged.
	 * @return array{code: int, url: string, text: string, html: string} `code` 0 without an answer and
	 *         NOT_ASKED once the time is used up, `url` where
	 *         redirects ended, `text` the words, as squashed() leaves them, and `html` the answer as sent.
	 */
	private static function fetch( string $url, bool $of_page = false ): array {
		\wp_cache_add_non_persistent_groups( self::CACHE );
		$got = \wp_cache_get( $url, self::CACHE );
		if ( \is_array( $got ) ) {
			return $got;
		}
		$none = [
			'code' => 0,
			'url'  => $url,
			'text' => '',
			'html' => '',
		];
		// A plugin can point a page's address anywhere, and no other host is this page.
		if ( $of_page && ( self::host( $url ) !== self::host( \home_url( '/' ) ) || \wp_cache_get( self::SILENT, self::CACHE ) ) ) {
			return $none;
		}
		$spent = (float) \wp_cache_get( self::SPENT, self::CACHE );
		if ( $spent >= self::BUDGET ) {
			return [ 'code' => self::NOT_ASKED ] + $none;
		}
		$from = microtime( true );
		// The safe request checks the address of each redirect as well.
		$response = \wp_safe_remote_get(
			$url,
			[
				'timeout'             => self::TIMEOUT,
				'limit_response_size' => self::MAX_ANSWER,
				// As WordPress does for its own requests to itself, where a certificate may be self-signed.
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.
				'sslverify'           => \apply_filters( 'https_local_ssl_verify', false ),
			]
		);
		\wp_cache_set( self::SPENT, $spent + microtime( true ) - $from, self::CACHE );
		$got = $none;
		if ( ! \is_wp_error( $response ) ) {
			$html = (string) \wp_remote_retrieve_body( $response );
			$got  = [
				'code' => (int) \wp_remote_retrieve_response_code( $response ),
				'url'  => self::ended_at( $response, $url ),
				'text' => self::squashed( $html ),
				'html' => $html,
			];
		} elseif ( $of_page ) {
			\wp_cache_set( self::SILENT, true, self::CACHE );
		}
		\wp_cache_set( $url, $got, self::CACHE );

		return $got;
	}

	/**
	 * The host of an address, with "www." or without.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	private static function host( string $url ): string {
		return (string) preg_replace( '/^www\./', '', strtolower( (string) \wp_parse_url( $url, PHP_URL_HOST ) ) );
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
	 * @param \WP_Post           $page     Page.
	 * @param string[]           $lines    From lines().
	 * @param array<int, string> $pictures From pictures().
	 * @return bool
	 */
	private static function seen_inside( \WP_Post $page, array $lines, array $pictures ): bool {
		$user   = \get_current_user_id();
		$before = array_intersect_key( $GLOBALS, array_flip( self::POST_GLOBALS ) );
		try {
			\wp_set_current_user( 0 );
			// Membership plugins ask get_the_ID(), which setup_postdata() alone does not set.
			$GLOBALS['post'] = $page; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- put back below.
			\setup_postdata( $page );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.
			$shown = (string) \apply_filters( 'the_content', $page->post_content );

			return self::holds( self::squashed( $shown ), $lines ) && self::shows( $shown, $pictures );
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
	 * An email address is not required to be seen, also one that stands alone in a paragraph:
	 * services that hide addresses from robots change it in what comes back, and the page would
	 * then count as not seen. So an address a plugin keeps from visitors can be read with its
	 * page. The person sees it before it is used.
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
	 * The library pictures that are named with a page's words.
	 *
	 * @param string $content Saved content.
	 * @return array<int, string> ID => the file's name without size and ending, or '' when it is not known.
	 */
	private static function pictures( string $content ): array {
		preg_match_all( '/\[picture (\d+):/', NewVersion::words( $content ), $named );
		$pictures = array_fill_keys( array_map( 'intval', $named[1] ), '' );
		$tags     = new \WP_HTML_Tag_Processor( $content );
		while ( $tags->next_tag( [ 'tag_name' => 'IMG' ] ) ) {
			if ( preg_match( '/(?:^|\s)wp-image-(\d+)(?:\s|$)/', (string) $tags->get_attribute( 'class' ), $found ) && isset( $pictures[ (int) $found[1] ] ) ) {
				$file = (string) preg_replace( '#^.*/|[?\#].*$#s', '', (string) $tags->get_attribute( 'src' ) );

				$pictures[ (int) $found[1] ] = (string) preg_replace( '/(?:-\d+x\d+|-scaled|-rotated)*\.[A-Za-z0-9]+$/', '', $file );
			}
		}

		return $pictures;
	}

	/**
	 * Whether every picture stands in a page's HTML, by its class or its file's name.
	 *
	 * @param string             $html     HTML as sent.
	 * @param array<int, string> $pictures From pictures().
	 * @return bool
	 */
	private static function shows( string $html, array $pictures ): bool {
		foreach ( $pictures as $id => $name ) {
			$file = '/(?<![\w\-])' . preg_quote( $name, '/' ) . '(?:-\d+x\d+|-scaled|-rotated)*\.[A-Za-z0-9]/';
			if ( ! preg_match( "/wp-image-{$id}(?!\d)/", $html ) && ( '' === $name || ! preg_match( $file, $html ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Only the letters and digits of some words or a whole HTML page, in one case. wptexturize() runs
	 * on both sides, since it changes some letters, such as the x in 10x5.
	 *
	 * @param string $html HTML or words.
	 * @return string
	 */
	private static function squashed( string $html ): string {
		$html = (string) preg_replace( '#<!--.*?-->|<(head|script|style|noscript)\b.*?</\1\s*>#is', '', $html );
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
