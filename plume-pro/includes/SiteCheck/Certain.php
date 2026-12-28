<?php
/**
 * The few dead links with only one possible fix.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteCheck;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Guessing a new address from similar words sends people to the wrong page, so only four mistakes are
 * put right by themselves, and only when the new address answers at that moment.
 *
 * @since NEXT_VERSION
 */
final class Certain {

	/**
	 * The new address for a dead one, or '' when there is no certain one.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param string            $url   The dead address.
	 * @param array<int,string> $paths Page addresses remembered from the last check, by post id.
	 */
	public static function find( string $url, array $paths ): string {
		foreach ( self::candidates( $url, $paths ) as $candidate ) {
			if ( $candidate !== $url && ! Address::skipped( $candidate ) && LinkChecker::WORKS === LinkChecker::check( $candidate )['verdict'] ) {
				return $candidate;
			}
		}

		return '';
	}

	/**
	 * What the address may have meant.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param string            $url   The dead address.
	 * @param array<int,string> $paths Page addresses remembered from the last check, by post id.
	 * @return string[]
	 */
	public static function candidates( string $url, array $paths ): array {
		// `http://http://example.com` reads as a link to a host called `http`.
		if ( preg_match( '~^https?://(https?):?//(.+)$~i', $url, $doubled ) ) {
			return [ strtolower( $doubled[1] ) . '://' . $doubled[2] ];
		}

		$parts = (array) \wp_parse_url( $url );
		$host  = strtolower( (string) ( $parts['host'] ?? '' ) );
		$path  = (string) ( $parts['path'] ?? '/' );
		$query = isset( $parts['query'] ) ? '?' . $parts['query'] : '';
		$mine  = strtolower( (string) \wp_parse_url( \home_url(), PHP_URL_HOST ) );
		$bare  = (string) preg_replace( '/^www\./', '', $mine );

		// A link copied from the copy of the site it was built on.
		if ( ! Address::is_own( $url ) ) {
			if ( 'localhost' !== $host && ! in_array( $host, [ 'dev.' . $bare, 'staging.' . $bare, 'test.' . $bare ], true ) ) {
				return [];
			}
			$root = (string) \wp_parse_url( \home_url( '/' ), PHP_URL_PATH );
			$rest = str_starts_with( $path, $root ) ? substr( $path, strlen( $root ) ) : ltrim( $path, '/' );

			return [ \home_url( '/' . $rest ) . $query ];
		}

		$out = [];
		if ( preg_match( '~^(.+[^/0-9])-2(/?)$~', $path, $twin ) ) {
			$out[] = (string) preg_replace( '~' . preg_quote( $path, '~' ) . '(?=$|\?)~', $twin[1] . $twin[2], $url );
		}
		$was = array_search( untrailingslashit( $path ), array_map( 'untrailingslashit', $paths ), true );
		if ( false !== $was && 'publish' === \get_post_status( (int) $was ) ) {
			$out[] = (string) \get_permalink( (int) $was );
		}

		return $out;
	}

	/**
	 * The post in the bin that an address used to show, or 0.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param string $url A dead address on this site.
	 */
	public static function binned( string $url ): int {
		if ( ! Address::is_own( $url ) ) {
			return 0;
		}
		$slug = basename( untrailingslashit( (string) \wp_parse_url( $url, PHP_URL_PATH ) ) );
		if ( '' === $slug ) {
			return 0;
		}
		$found = \get_posts(
			[
				'post_type'   => [ 'post', 'page' ],
				'post_status' => 'trash',
				'name'        => $slug . '__trashed',
				'numberposts' => 1,
				'fields'      => 'ids',
			]
		);

		return (int) ( $found[0] ?? 0 );
	}
}
