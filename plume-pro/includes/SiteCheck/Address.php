<?php
/**
 * Web addresses as the check reads them.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteCheck;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turning what a link says into the address a visitor would open, and saying which are never asked.
 *
 * @since NEXT_VERSION
 */
final class Address {

	private const MAX_LENGTH = 2000;

	/**
	 * Query keys and path parts that do something when opened, so a check never opens them.
	 */
	private const ACTIONS = [ 'add-to-cart', '_wpnonce', 'action', 'logout', 'unsubscribe', 'remove_item', 'wc-ajax', 'confirm', 'approve' ];

	private const PATHS = [ 'cdn-cgi', 'wp-login.php', 'wp-admin', 'wp-json' ];

	/**
	 * The full address a link leads to, without its fragment, or '' for one the check leaves alone.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param string $link The link as written, not HTML encoded.
	 * @param string $base The address of the page it is on.
	 */
	public static function resolve( string $link, string $base = '' ): string {
		$link = trim( $link );
		$link = (string) preg_replace( '/#.*$/s', '', $link );
		if ( '' === $link || strlen( $link ) > self::MAX_LENGTH || preg_match( '/[\x00-\x20<>"]/', $link ) ) {
			return '';
		}
		$base = '' === $base ? \home_url( '/' ) : $base;
		if ( preg_match( '/^[a-z][a-z0-9+.-]*:/i', $link ) ) {
			if ( ! preg_match( '#^https?://#i', $link ) ) {
				return '';
			}
		} elseif ( str_starts_with( $link, '//' ) ) {
			$link = 'https:' . $link;
		} else {
			$parts  = (array) \wp_parse_url( $base );
			$origin = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
			$path   = $parts['path'] ?? '/';
			if ( str_starts_with( $link, '/' ) ) {
				$link = $origin . $link;
			} elseif ( str_starts_with( $link, '?' ) ) {
				$link = $origin . $path . $link;
			} else {
				$link = $origin . substr( $path, 0, (int) strrpos( $path, '/' ) + 1 ) . $link;
			}
		}

		// `HTTPS://` means the same, and WordPress would rewrite it between the check and the request.
		$link = (string) preg_replace_callback( '#^https?://#i', static fn( array $found ): string => strtolower( $found[0] ), $link );

		return '' === (string) \wp_parse_url( $link, PHP_URL_HOST ) ? '' : $link;
	}

	/**
	 * Whether an address is one a check never opens.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param string $url A full address.
	 */
	public static function skipped( string $url ): bool {
		$parts = \wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! in_array( strtolower( $parts['scheme'] ?? '' ), [ 'http', 'https' ], true ) || empty( $parts['host'] ) ) {
			return true;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return true;
		}
		$path = strtolower( rawurldecode( $parts['path'] ?? '' ) );
		if ( array_intersect( explode( '/', $path ), array_merge( self::PATHS, self::ACTIONS ) ) ) {
			return true;
		}
		$query = [];
		\wp_parse_str( $parts['query'] ?? '', $query );

		return [] !== array_intersect( array_map( 'strtolower', array_map( 'strval', array_keys( $query ) ) ), self::ACTIONS );
	}

	/**
	 * Whether an address is on this site.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param string $url A full address.
	 */
	public static function is_own( string $url ): bool {
		$mine = [ self::origin( \home_url( '/' ) ), self::origin( \site_url( '/' ) ) ];

		return in_array( self::origin( $url ), $mine, true );
	}

	/**
	 * Host and port, with the port a scheme implies left out so http and https count as one site.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param string $url A full address.
	 */
	public static function origin( string $url ): string {
		$parts = (array) \wp_parse_url( $url );
		$port  = (int) ( $parts['port'] ?? 0 );
		if ( 80 === $port || 443 === $port ) {
			$port = 0;
		}

		return strtolower( (string) ( $parts['host'] ?? '' ) ) . ( $port ? ':' . $port : '' );
	}
}
