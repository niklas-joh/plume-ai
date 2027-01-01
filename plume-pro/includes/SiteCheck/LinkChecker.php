<?php
/**
 * Whether an address still leads anywhere.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteCheck;

use Plume\Extension\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An address is `dead` only when it plainly is: not found, gone, a domain with no address at all, or a
 * host no visitor could ever open. A refusal, a time out or a server error is `unknown`, because many
 * working sites answer a checker that way.
 *
 * @since NEXT_VERSION
 */
final class LinkChecker {

	public const WORKS = 'works';

	public const DEAD = 'dead';

	public const UNKNOWN = 'unknown';

	private const HOPS = 5;

	private const TIMEOUT = 8;

	/**
	 * After this many seconds no further redirect of one address is followed.
	 */
	private const PATIENCE = 20;

	private const AGENT = 'Mozilla/5.0 (compatible; Plume link check)';

	/**
	 * When each host was last asked, so it is never asked twice within a second.
	 *
	 * @var array<string,float>
	 */
	private static array $asked = [];

	/**
	 * Whether outside addresses can be asked safely here. Plume AI makes those requests, and an older one
	 * cannot, so nothing outside the site is asked beside it.
	 *
	 * @since NEXT_VERSION
	 */
	public static function can_ask_outside(): bool {
		return Api::supports( 'web.request' ) && Api::can_request_web();
	}

	/**
	 * What an address is like now.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param string $url A full address, as Address::resolve() gives it.
	 * @return array{verdict: string, why: string} `why` is `404`, `410`, `gone` or `local` for a dead one.
	 */
	public static function check( string $url ): array {
		if ( Address::is_own( $url ) ) {
			$post_id = \url_to_postid( $url );
			if ( $post_id && 'publish' === \get_post_status( $post_id ) && \is_post_type_viewable( (string) \get_post_type( $post_id ) ) ) {
				return self::answer( self::WORKS );
			}
		}

		$stop = microtime( true ) + self::PATIENCE;
		for ( $hop = 0; $hop <= self::HOPS; $hop++ ) {
			// Slow redirects are given up on, so one address cannot hold a whole step.
			if ( ( $hop && microtime( true ) >= $stop ) || Address::skipped( $url ) ) {
				return self::answer( self::UNKNOWN );
			}
			$own = Address::is_own( $url );
			if ( ! $own && ! Api::supports( 'web.request' ) ) {
				return self::answer( self::UNKNOWN );
			}

			$asked = self::ask( 'HEAD', $url, $own );
			if ( 'none' === $asked['found'] ) {
				// A second look-up, since one empty answer is not proof.
				$asked = self::ask( 'HEAD', $url, $own );
				if ( 'none' === $asked['found'] ) {
					return self::answer( self::DEAD, 'gone' );
				}
			}
			// Written into the link itself: nobody outside could open it.
			if ( 'local' === $asked['found'] && 0 === $hop ) {
				return self::answer( self::DEAD, 'local' );
			}
			if ( 'public' !== $asked['found'] ) {
				return self::answer( self::UNKNOWN );
			}
			$url      = $asked['url'];
			$response = $asked['response'];
			$status   = \is_wp_error( $response ) ? 0 : (int) \wp_remote_retrieve_response_code( $response );
			if ( $status < 200 || $status >= 400 ) {
				$asked    = self::ask( 'GET', $url, $own );
				$response = $asked['response'];
				$status   = null === $response || \is_wp_error( $response ) ? 0 : (int) \wp_remote_retrieve_response_code( $response );
			}

			if ( $status >= 200 && $status < 300 ) {
				return self::answer( self::WORKS );
			}
			if ( 404 === $status || 410 === $status ) {
				return self::answer( self::DEAD, (string) $status );
			}
			$next = $status >= 300 && $status < 400 ? (string) \wp_remote_retrieve_header( $response, 'location' ) : '';
			$next = '' === $next ? '' : Address::resolve( $next, $url );
			if ( '' === $next ) {
				break;
			}
			$url = $next;
		}

		return self::answer( self::UNKNOWN );
	}

	/**
	 * One verdict.
	 *
	 * @param string $verdict The verdict.
	 * @param string $why     Why it is dead.
	 * @return array{verdict: string, why: string}
	 */
	private static function answer( string $verdict, string $why = '' ): array {
		return [
			'verdict' => $verdict,
			'why'     => $why,
		];
	}

	/**
	 * One request, never following a redirect by itself. The site itself is asked directly, and anything
	 * else through Plume AI, which asks only public addresses.
	 *
	 * @param string $method `HEAD` or `GET`.
	 * @param string $url    The address.
	 * @param bool   $own    Whether it is the site itself.
	 * @return array{found: string, url: string, response: mixed} As Api::web_request() gives it.
	 */
	private static function ask( string $method, string $url, bool $own ): array {
		$host = strtolower( trim( (string) \wp_parse_url( $url, PHP_URL_HOST ), '[]' ) );

		$wait = ( self::$asked[ $host ] ?? 0 ) + 1 - microtime( true );
		if ( $wait > 0 ) {
			usleep( (int) ( $wait * 1000000 ) );
		}

		try {
			if ( ! $own ) {
				return Api::web_request(
					$url,
					[
						'method'  => $method,
						'ports'   => [ 80, 443, 8080 ],
						'timeout' => self::TIMEOUT,
						'bytes'   => 2048,
						'agent'   => self::AGENT,
					]
				);
			}

			return [
				'found'    => 'public',
				'url'      => $url,
				'response' => \wp_remote_request(
					$url,
					[
						'method'              => $method,
						'timeout'             => self::TIMEOUT,
						'redirection'         => 0,
						'cookies'             => [],
						'limit_response_size' => 2048,
						'user-agent'          => self::AGENT,
						// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter.
						'sslverify'           => (bool) \apply_filters( 'https_local_ssl_verify', false ),
					]
				),
			];
		} finally {
			self::$asked[ $host ] = microtime( true );
		}
	}
}
