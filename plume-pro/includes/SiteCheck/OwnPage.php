<?php
/**
 * One of the site's own pages, as a visitor gets it.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteCheck;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loads a page with no cookies, staying on the same site however it redirects.
 *
 * @since NEXT_VERSION
 */
final class OwnPage {

	private const HOPS = 5;

	private const MAX_BYTES = 1500000;

	/**
	 * The page, or null when it could not be looked at. Null never says anything about the page.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param string $url Its address.
	 */
	public static function load( string $url ): ?string {
		for ( $hop = 0; $hop <= self::HOPS; $hop++ ) {
			if ( ! Address::is_own( $url ) || Address::skipped( $url ) ) {
				return null;
			}
			$answer = \wp_remote_get(
				$url,
				[
					'timeout'             => 10,
					'redirection'         => 0,
					'cookies'             => [],
					'limit_response_size' => self::MAX_BYTES,
					// As WordPress does for its own requests to itself.
					'sslverify'           => (bool) \apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter.
				]
			);
			if ( \is_wp_error( $answer ) ) {
				return null;
			}
			$status = (int) \wp_remote_retrieve_response_code( $answer );
			if ( 200 === $status ) {
				return (string) \wp_remote_retrieve_body( $answer );
			}
			$next = (string) \wp_remote_retrieve_header( $answer, 'location' );
			if ( $status < 300 || $status >= 400 || '' === $next ) {
				return null;
			}
			$next = Address::resolve( $next, $url );
			// A redirect may move to https, never away from it.
			if ( '' === $next || ( str_starts_with( $url, 'https:' ) && ! str_starts_with( $next, 'https:' ) ) ) {
				return null;
			}
			$url = $next;
		}

		return null;
	}
}
