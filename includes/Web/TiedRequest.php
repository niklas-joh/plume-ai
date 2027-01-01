<?php
/**
 * One request to a public address, tied to the address that was checked.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Web;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every call checks its address itself: the host is looked up once, refused if any of its addresses
 * is not public, and the request then connects to exactly the address that was checked. A redirect
 * is never followed here, so the caller passes each one through the same checks.
 *
 * @since NEXT_VERSION
 */
final class TiedRequest {

	private const PORTS = [ 80, 443, 8080 ];

	private const TIMEOUT = 10;

	private const BYTES = 1572864;

	private const AGENT = 'Plume';

	/**
	 * The setting that marks the one request made here.
	 */
	private const MARK = 'plume_tied_request';

	/**
	 * Set by tests that answer a request before it reaches the network, where nothing can be tied.
	 *
	 * @var bool
	 */
	private static bool $untied_in_tests = false;

	/**
	 * Accept answers that never reached the network, for tests only.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param bool $accept Whether to accept them.
	 */
	public static function answers_from_tests( bool $accept ): void {
		self::$untied_in_tests = $accept;
	}

	/**
	 * Whether a request can be tied to a checked address here, which needs cURL and no proxy in between.
	 *
	 * @since NEXT_VERSION
	 */
	public static function can(): bool {
		// The test WordPress itself makes before it uses cURL. Without it, another way of asking would be
		// used, and that looks the name up again.
		return defined( 'CURLOPT_CONNECT_TO' )
			&& class_exists( \WpOrg\Requests\Transport\Curl::class )
			&& \WpOrg\Requests\Transport\Curl::test( [ \WpOrg\Requests\Capability::SSL => true ] )
			&& ! ( new \WP_HTTP_Proxy() )->is_enabled();
	}

	/**
	 * Check an address and, when it may be asked, ask it once.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param string $url  A full http or https address.
	 * @param array  $args Optional `method` (GET or HEAD), `ports`, `timeout` in seconds, `bytes` to
	 *                     keep of the answer and `agent`. Each is held within the limits of this class.
	 * @return array{found: string, url: string, response: array<string,mixed>|\WP_Error|null}
	 *         `found` is `public` when the address was asked, and otherwise says why it was not: `local`
	 *         (no visitor could ever open it), `private`, `none` (the name has no address), `failed` (the
	 *         look-up), `untied` (this server cannot tie a request) or `refused` (not a plain address).
	 *         `url` is the address as asked.
	 */
	public static function send( string $url, array $args = [] ): array {
		$ports  = array_values( array_intersect( self::PORTS, (array) ( $args['ports'] ?? self::PORTS ) ) );
		$parts  = (array) \wp_parse_url( $url );
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = AddressGuard::normalise( (string) ( $parts['host'] ?? '' ) );
		$port   = (int) ( $parts['port'] ?? ( 'http' === $scheme ? 80 : 443 ) );
		// A name or password in the address is not something Plume sends.
		if ( '' === $host || isset( $parts['user'] ) || isset( $parts['pass'] ) || ! in_array( $scheme, [ 'http', 'https' ], true ) || ! in_array( $port, $ports, true ) ) {
			return self::answer( 'refused', $url );
		}
		if ( AddressGuard::never_opens( $host ) ) {
			return self::answer( 'local', $url );
		}
		$look = AddressGuard::look( $host );
		if ( 'public' !== $look['found'] ) {
			return self::answer( $look['found'], $url );
		}
		if ( ! self::can() ) {
			return self::answer( 'untied', $url );
		}

		// The request names the host as it was looked up.
		$url = self::with_host( $url, $host );
		// WordPress tidies some addresses before it asks, and reads an odd port such as `:443a` another way
		// than PHP does. Only a plain one is asked, so what is asked is what was checked here.
		if ( ! preg_match( '#^https?://(\[[^\]]*\]|[^/:?@\[\]\\\\]+)(:(' . implode( '|', $ports ) . '))?([/?]|$)#D', $url )
			|| \wp_kses_bad_protocol( $url, [ 'http', 'https' ] ) !== $url ) {
			return self::answer( 'refused', $url );
		}

		return self::answer( 'public', $url, self::request( $url, $look['ip'], $args ) );
	}

	/**
	 * One outcome.
	 *
	 * @param string $found    What was found.
	 * @param string $url      The address.
	 * @param mixed  $response What answered, when it was asked.
	 * @return array{found: string, url: string, response: mixed}
	 */
	private static function answer( string $found, string $url, mixed $response = null ): array {
		return [
			'found'    => $found,
			'url'      => $url,
			'response' => $response,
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
	 * The request itself, connecting only to the checked address.
	 *
	 * @param string              $url  The address.
	 * @param string              $ip   The checked address to connect to.
	 * @param array<string,mixed> $args As for send().
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function request( string $url, string $ip, array $args ): array|\WP_Error {
		// Only the request made here is pinned: the hook also sees every other plugin's. It is known by a mark
		// in its settings, added after every other filter has had its turn, so none of them can drop it.
		$mark = \wp_generate_uuid4();
		$tied = false;
		$tag  = static function ( $request, $asked ) use ( $mark, $url ) {
			if ( $asked === $url ) {
				$request[ self::MARK ] = $mark;
			}

			return $request;
		};
		$pin  = static function ( &$handle, $request ) use ( $mark, $ip, &$tied ): void {
			if ( ( $request[ self::MARK ] ?? '' ) !== $mark ) {
				return;
			}
			// Every connection goes to the checked address, whatever host and port are read from the URL. A proxy
			// from the environment would get around that.
			// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_setopt -- There is no other way to pin a request.
			$tied = '' !== $ip
				&& curl_setopt( $handle, CURLOPT_CONNECT_TO, [ '::' . ( str_contains( $ip, ':' ) ? '[' . $ip . ']' : $ip ) . ':' ] )
				&& curl_setopt( $handle, CURLOPT_PROXY, '' );
			// phpcs:enable WordPress.WP.AlternativeFunctions.curl_curl_setopt
			if ( ! $tied ) {
				// Never sent untied: WordPress turns this into a failed request.
				throw new \WpOrg\Requests\Exception( 'The request could not be tied to the checked address.', 'plume_untied' );
			}
		};
		\add_filter( 'http_request_args', $tag, PHP_INT_MAX, 2 );
		\add_action( 'http_api_curl', $pin, PHP_INT_MAX, 2 );
		try {
			$response = \wp_remote_request(
				$url,
				[
					'method'              => 'HEAD' === ( $args['method'] ?? '' ) ? 'HEAD' : 'GET',
					'timeout'             => min( self::TIMEOUT, max( 1, (int) ( $args['timeout'] ?? self::TIMEOUT ) ) ),
					'redirection'         => 0,
					'cookies'             => [],
					'limit_response_size' => min( self::BYTES, max( 1, (int) ( $args['bytes'] ?? self::BYTES ) ) ),
					'user-agent'          => (string) ( $args['agent'] ?? self::AGENT ),
					'sslverify'           => true,
				]
			);
		} finally {
			\remove_filter( 'http_request_args', $tag, PHP_INT_MAX );
			\remove_action( 'http_api_curl', $pin, PHP_INT_MAX );
		}

		// An answer that came some other way, such as another plugin's transport, is not one to trust.
		if ( ! $tied && ! self::$untied_in_tests && ! \is_wp_error( $response ) ) {
			return new \WP_Error( 'plume_untied', 'The request was not tied to the checked address.' );
		}

		return $response;
	}
}
