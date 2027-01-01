<?php
/**
 * Keeps a link check away from addresses that are not on the public internet.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteCheck;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WordPress's own safe request looks up IPv4 only, looks the name up a second time when it connects
 * and lets some private ranges through. This looks up both kinds of address once, refuses the name if
 * any of them is not public, and hands back the address the request is then pinned to.
 *
 * @since NEXT_VERSION
 */
final class AddressGuard {

	/**
	 * IPv4 ranges that are not the public internet, as address and prefix length. Some are not reserved
	 * ranges but are only used inside a cloud provider's internal network.
	 */
	private const PRIVATE_V4 = [
		[ '0.0.0.0', 8 ],
		[ '10.0.0.0', 8 ],
		[ '100.64.0.0', 10 ],
		[ '127.0.0.0', 8 ],
		[ '161.26.0.0', 16 ], // IBM Cloud.
		[ '166.8.0.0', 14 ], // IBM Cloud.
		[ '168.63.129.16', 32 ], // Azure.
		[ '169.254.0.0', 16 ],
		[ '172.16.0.0', 12 ],
		[ '192.0.0.0', 24 ],
		[ '192.0.2.0', 24 ],
		[ '192.88.99.0', 24 ],
		[ '192.168.0.0', 16 ],
		[ '198.18.0.0', 15 ],
		[ '198.51.100.0', 24 ],
		[ '203.0.113.0', 24 ],
		[ '224.0.0.0', 4 ],
		[ '240.0.0.0', 4 ],
	];

	/**
	 * Only global unicast (2000::/3) is public, less these parts of it, which wrap or reserve addresses.
	 */
	private const RESERVED_V6 = [
		[ '2001::', 23 ],
		[ '2001:db8::', 32 ],
		[ '2002::', 16 ],
		[ '3fff::', 20 ],
	];

	/**
	 * Replaces the name look-up in tests. Takes a host, returns its addresses, or null when the look-up failed.
	 *
	 * @var callable|null
	 */
	private static $resolver = null;

	/**
	 * Use another name look-up, for tests.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param callable|null $resolver The look-up, or null for the real one.
	 */
	public static function resolve_with( ?callable $resolver ): void {
		self::$resolver = $resolver;
	}

	/**
	 * A host in the one form used for the look-up, the pin and the request, or '' for one that is not asked.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param string $host The host as written in the address.
	 */
	public static function normalise( string $host ): string {
		$host = strtolower( rtrim( trim( $host ), '.' ) );
		if ( str_starts_with( $host, '[' ) && str_ends_with( $host, ']' ) ) {
			$inner = substr( $host, 1, -1 );

			return false === filter_var( $inner, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? '' : $inner;
		}
		if ( '' !== $host && preg_match( '/[^\x20-\x7e]/', $host ) ) {
			$host = function_exists( 'idn_to_ascii' ) ? (string) idn_to_ascii( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 ) : '';
		}
		if ( '' === $host || ! preg_match( '/^[a-z0-9_-]+(\.[a-z0-9_-]+)*$/', $host ) ) {
			return '';
		}
		// A browser and cURL read `2130706433` and `0x7f.1` as addresses. Only the plain form is taken.
		if ( preg_match( '/(^|\.)(0x[0-9a-f]*|\d+)$/', $host ) && false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return '';
		}

		return $host;
	}

	/**
	 * Whether a visitor out on the internet could never open this host, so there is no need to ask.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param string $host A normalised host.
	 */
	public static function never_opens( string $host ): bool {
		if ( 'localhost' === $host || preg_match( '/\.(localhost|local|test)$/', $host ) ) {
			return true;
		}

		return false !== filter_var( $host, FILTER_VALIDATE_IP ) && ! self::is_public( $host );
	}

	/**
	 * Look a host up.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param string $host A normalised host.
	 * @return array{found: string, ip: string} `found` is `public`, `private`, `none` or `failed`, and `ip`
	 *                                          the address to connect to when it is public.
	 */
	public static function look( string $host ): array {
		$literal = false !== filter_var( $host, FILTER_VALIDATE_IP );
		$ips     = $literal ? [ $host ] : self::addresses( $host );
		if ( null === $ips ) {
			return [
				'found' => 'failed',
				'ip'    => '',
			];
		}
		if ( [] === $ips ) {
			return [
				'found' => 'none',
				'ip'    => '',
			];
		}
		foreach ( $ips as $ip ) {
			if ( ! self::is_public( $ip ) ) {
				return [
					'found' => 'private',
					'ip'    => '',
				];
			}
		}

		return [
			'found' => 'public',
			'ip'    => $ips[0],
		];
	}

	/**
	 * Whether an address is on the public internet.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param string $ip An IPv4 or IPv6 address.
	 */
	public static function is_public( string $ip ): bool {
		$packed = inet_pton( $ip );
		if ( false === $packed ) {
			return false;
		}
		if ( 4 === strlen( $packed ) ) {
			return ! self::in_any( $packed, self::PRIVATE_V4 );
		}

		return self::in_range( $packed, '2000::', 3 ) && ! self::in_any( $packed, self::RESERVED_V6 );
	}

	/**
	 * Whether a packed address is in one of a list of ranges.
	 *
	 * @param string                        $packed The address.
	 * @param array<int,array{string, int}> $ranges The ranges.
	 */
	private static function in_any( string $packed, array $ranges ): bool {
		foreach ( $ranges as [ $start, $bits ] ) {
			if ( self::in_range( $packed, $start, $bits ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a packed address is in a range.
	 *
	 * @param string $packed The address.
	 * @param string $start  The first address of the range.
	 * @param int    $bits   The prefix length.
	 */
	private static function in_range( string $packed, string $start, int $bits ): bool {
		$from = (string) inet_pton( $start );
		if ( strlen( $from ) !== strlen( $packed ) ) {
			return false;
		}
		$whole = intdiv( $bits, 8 );
		if ( substr( $packed, 0, $whole ) !== substr( $from, 0, $whole ) ) {
			return false;
		}
		$rest = $bits % 8;
		if ( 0 === $rest ) {
			return true;
		}
		$mask = 0xff << ( 8 - $rest ) & 0xff;

		return ( ord( $packed[ $whole ] ) & $mask ) === ( ord( $from[ $whole ] ) & $mask );
	}

	/**
	 * Every IPv4 and IPv6 address of a name, or null when the look-up failed.
	 *
	 * @param string $host The name.
	 * @return string[]|null
	 */
	private static function addresses( string $host ): ?array {
		if ( null !== self::$resolver ) {
			return ( self::$resolver )( $host );
		}
		if ( ! function_exists( 'dns_get_record' ) ) {
			return null;
		}
		$ips    = [];
		$failed = false;
		foreach ( [
			'ip'   => DNS_A,
			'ipv6' => DNS_AAAA,
		] as $field => $type ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed look-up warns, and is read from the answer.
			$records = @dns_get_record( $host, $type );
			if ( false === $records ) {
				$failed = true;
				continue;
			}
			$ips = array_merge( $ips, array_filter( array_column( $records, $field ) ) );
		}
		// The server's own hosts file is read by the request, so it is read here too.
		$hosts = gethostbynamel( $host );
		$ips   = array_merge( $ips, false === $hosts ? [] : $hosts );

		return [] === $ips && $failed ? null : array_values( array_unique( $ips ) );
	}
}
