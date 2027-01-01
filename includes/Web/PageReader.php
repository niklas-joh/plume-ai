<?php
/**
 * Reads one page from another website.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Web;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One page is asked for once, under Plume's own name. A site that refuses is not asked another way,
 * and a redirect is followed only within the same site.
 *
 * @since NEXT_VERSION
 */
final class PageReader {

	private const HOPS = 3;

	private const TIMEOUT = 10;

	/**
	 * Seconds for the page and its redirects together.
	 */
	private const PATIENCE = 20;

	/**
	 * Fewer letters than this is a page that was not read, such as one drawn by scripts.
	 */
	private const LETTERS = 200;

	/**
	 * Read a page's words.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param string $url A full http or https address.
	 * @return array{words: string, host: string}|\WP_Error The words and the host they came from.
	 */
	public static function read( string $url ): array|\WP_Error {
		$host = self::host( $url );
		$stop = microtime( true ) + self::PATIENCE;

		for ( $hop = 0; $hop <= self::HOPS; $hop++ ) {
			$left = (int) ceil( $stop - microtime( true ) );
			if ( $left < 1 || '' === $host || self::host( $url ) !== $host ) {
				break;
			}
			$asked    = TiedRequest::send(
				$url,
				[
					'ports'   => [ 80, 443 ],
					'timeout' => min( self::TIMEOUT, $left ),
					'agent'   => 'Plume/' . \PLUME_VERSION,
				]
			);
			$response = $asked['response'];
			if ( null === $response || \is_wp_error( $response ) ) {
				break;
			}
			$status = (int) \wp_remote_retrieve_response_code( $response );
			if ( $status >= 300 && $status < 400 ) {
				$next = self::header( $response, 'location' );
				$next = '' === $next ? '' : (string) \WP_Http::make_absolute_url( $next, $asked['url'] );
				// Never from https to http.
				if ( '' === $next || ( 0 === stripos( $url, 'https:' ) && 0 !== stripos( $next, 'https:' ) ) ) {
					break;
				}
				$url = $next;
				continue;
			}
			$type = self::header( $response, 'content-type' );
			if ( 200 !== $status || 1 !== preg_match( '~^\s*(?:text/html|application/xhtml\+xml)\b~i', $type ) ) {
				break;
			}
			$words = PageWords::from_html( self::as_utf8( (string) \wp_remote_retrieve_body( $response ), $type ) );
			if ( preg_match_all( '/\p{L}/u', $words ) < self::LETTERS ) {
				return new \WP_Error( 'plume_read_no_words', 'The page has too few words to read.' );
			}

			return [
				'words' => $words,
				'host'  => $host,
			];
		}

		return new \WP_Error( 'plume_read_failed', 'The page could not be read.' );
	}

	/**
	 * The host of an address, without "www.", in the form two writings of one site share.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param string $url The address.
	 * @return string '' for a host that is not asked.
	 */
	public static function host( string $url ): string {
		return (string) preg_replace( '/^www\./', '', AddressGuard::normalise( (string) \wp_parse_url( $url, PHP_URL_HOST ) ) );
	}

	/**
	 * One header of an answer.
	 *
	 * @param array<string,mixed> $response The answer.
	 * @param string              $name     The header.
	 */
	private static function header( array $response, string $name ): string {
		$value = \wp_remote_retrieve_header( $response, $name );

		return (string) ( is_array( $value ) ? end( $value ) : $value );
	}

	/**
	 * A page's bytes as UTF-8, by the character set it names. Bytes that still do not fit are read
	 * as Windows-1252, which is what an old page that names nothing usually is.
	 *
	 * @param string $body The page.
	 * @param string $type Its content type.
	 */
	private static function as_utf8( string $body, string $type ): string {
		$charset = '';
		if ( preg_match( '/charset\s*=\s*["\']?([\w.:-]+)/i', $type, $found )
			|| preg_match( '/<meta[^>]+charset\s*=\s*["\']?([\w.:-]+)/i', substr( $body, 0, 4096 ), $found ) ) {
			$charset = strtoupper( $found[1] );
		}
		if ( '' !== $charset && 'UTF-8' !== $charset && function_exists( 'iconv' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A name iconv does not know leaves the page as it is.
			$converted = @iconv( $charset, 'UTF-8//IGNORE', $body );

			return false === $converted ? $body : $converted;
		}
		// The size limit can cut the last letter in half, which alone is no reason to read the page as another set.
		$whole = (string) preg_replace( '/[\xC2-\xF4][\x80-\xBF]*$/', '', $body );

		// Without the mbstring extension such a page stays as it is, and counts as having too few words.
		if ( 1 === preg_match( '//u', $whole ) || ! function_exists( 'mb_convert_encoding' ) ) {
			return $whole;
		}

		return (string) mb_convert_encoding( $body, 'UTF-8', 'UTF-8' === $charset ? 'UTF-8' : 'Windows-1252' );
	}
}
