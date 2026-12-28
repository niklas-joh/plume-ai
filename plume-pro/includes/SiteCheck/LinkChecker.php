<?php
/**
 * Whether an address still leads anywhere.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteCheck;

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
	 * Whether outside addresses can be asked safely here: the request has to be tied to the address that
	 * was checked, which needs cURL and no proxy in between.
	 *
	 * @since NEXT_VERSION
	 */
	public static function can_ask_outside(): bool {
		// The test WordPress itself makes before it uses cURL. Without it, another way of asking would be
		// used, and that looks the name up again.
		return defined( 'CURLOPT_CONNECT_TO' )
			&& class_exists( \WpOrg\Requests\Transport\Curl::class )
			&& \WpOrg\Requests\Transport\Curl::test( [ \WpOrg\Requests\Capability::SSL => true ] )
			&& ! ( new \WP_HTTP_Proxy() )->is_enabled();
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
			$ip  = '';
			if ( ! $own ) {
				$parts = (array) \wp_parse_url( $url );
				$host  = AddressGuard::normalise( (string) ( $parts['host'] ?? '' ) );
				$port  = (int) ( $parts['port'] ?? ( 'http' === strtolower( $parts['scheme'] ?? '' ) ? 80 : 443 ) );
				if ( '' === $host || ! in_array( $port, [ 80, 443, 8080 ], true ) ) {
					return self::answer( self::UNKNOWN );
				}
				// Written into the link itself: nobody outside could open it, so nothing is asked.
				if ( 0 === $hop && AddressGuard::never_opens( $host ) ) {
					return self::answer( self::DEAD, 'local' );
				}
				$look = AddressGuard::look( $host );
				if ( 'none' === $look['found'] ) {
					// A second look-up, since one empty answer is not proof.
					$look = AddressGuard::look( $host );
					if ( 'none' === $look['found'] ) {
						return self::answer( self::DEAD, 'gone' );
					}
				}
				if ( 'public' !== $look['found'] || ! self::can_ask_outside() ) {
					return self::answer( self::UNKNOWN );
				}
				$ip = $look['ip'];
				// The request names the host as it was looked up.
				$url = self::with_host( $url, $host );
				// WordPress tidies some addresses before it asks, and reads an odd port such as `:443a` another way
				// than PHP does. Only a plain one is asked, so what is asked is what was checked here.
				if ( ! preg_match( '#^https?://(\[[^\]]*\]|[^/:?@\[\]\\\\]+)(:(80|443|8080))?([/?]|$)#D', $url )
					|| \wp_kses_bad_protocol( $url, [ 'http', 'https' ] ) !== $url ) {
					return self::answer( self::UNKNOWN );
				}
			}

			$response = self::ask( 'HEAD', $url, $ip, $own );
			$status   = \is_wp_error( $response ) ? 0 : (int) \wp_remote_retrieve_response_code( $response );
			if ( $status < 200 || $status >= 400 ) {
				$response = self::ask( 'GET', $url, $ip, $own );
				$status   = \is_wp_error( $response ) ? 0 : (int) \wp_remote_retrieve_response_code( $response );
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
	 * The address with its host replaced by the normalised one.
	 *
	 * @param string $url  The address.
	 * @param string $host The normalised host.
	 */
	private static function with_host( string $url, string $host ): string {
		$shown = str_contains( $host, ':' ) ? '[' . $host . ']' : $host;

		return (string) preg_replace_callback(
			'#^(https?://)(\[[^\]]*\]|[^/:?]+)#i',
			static fn( array $found ): string => $found[1] . $shown,
			$url,
			1
		);
	}

	/**
	 * One request, never following a redirect by itself.
	 *
	 * @param string $method `HEAD` or `GET`.
	 * @param string $url    The address.
	 * @param string $ip     The checked address to connect to, or '' for the site itself.
	 * @param bool   $own    Whether it is the site itself.
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function ask( string $method, string $url, string $ip, bool $own ) {
		$host = trim( (string) \wp_parse_url( $url, PHP_URL_HOST ), '[]' );

		$wait = ( self::$asked[ $host ] ?? 0 ) + 1 - microtime( true );
		if ( $wait > 0 ) {
			usleep( (int) ( $wait * 1000000 ) );
		}

		// Only the request made here is pinned: the hook also sees every other plugin's. It is known by a mark
		// in its settings, added after every other filter has had its turn, so none of them can drop it.
		$mark = \wp_generate_uuid4();
		$tag  = static function ( $args, $asked ) use ( $mark, $url ) {
			if ( $asked === $url ) {
				$args['plume_pro_link_check'] = $mark;
			}

			return $args;
		};
		$pin  = static function ( &$handle, $args ) use ( $mark, $ip ): void {
			if ( '' === $ip || ( $args['plume_pro_link_check'] ?? '' ) !== $mark ) {
				return;
			}
			// Every connection goes to the checked address, whatever host and port are read from the URL. A proxy
			// from the environment would get around that.
			// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_setopt -- There is no other way to pin a request.
			$pinned = curl_setopt( $handle, CURLOPT_CONNECT_TO, [ '::' . ( str_contains( $ip, ':' ) ? '[' . $ip . ']' : $ip ) . ':' ] )
				&& curl_setopt( $handle, CURLOPT_PROXY, '' );
			if ( ! $pinned ) {
				// Never sent untied: WordPress turns this into a failed request.
				throw new \WpOrg\Requests\Exception( 'The request could not be tied to the checked address.', 'plume_pro_link_pin' );
			}
			// phpcs:enable WordPress.WP.AlternativeFunctions.curl_curl_setopt
		};
		\add_filter( 'http_request_args', $tag, PHP_INT_MAX, 2 );
		\add_action( 'http_api_curl', $pin, PHP_INT_MAX, 2 );
		try {
			return \wp_remote_request(
				$url,
				[
					'method'              => $method,
					'timeout'             => self::TIMEOUT,
					'redirection'         => 0,
					'cookies'             => [],
					'limit_response_size' => 2048,
					'user-agent'          => self::AGENT,
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter.
					'sslverify'           => $own ? (bool) \apply_filters( 'https_local_ssl_verify', false ) : true,
				]
			);
		} finally {
			\remove_filter( 'http_request_args', $tag, PHP_INT_MAX );
			\remove_action( 'http_api_curl', $pin, PHP_INT_MAX );
			self::$asked[ $host ] = microtime( true );
		}
	}
}
