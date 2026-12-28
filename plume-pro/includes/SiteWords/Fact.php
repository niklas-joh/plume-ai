<?php
/**
 * An address, phone number or email address as a person wrote it.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteWords;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cleaning, checking and taking apart the old and the new detail.
 *
 * @since NEXT_VERSION
 */
final class Fact {

	/**
	 * A street address.
	 *
	 * @since NEXT_VERSION
	 */
	public const ADDRESS = 'address';

	/**
	 * A phone number.
	 *
	 * @since NEXT_VERSION
	 */
	public const PHONE = 'phone';

	/**
	 * An email address.
	 *
	 * @since NEXT_VERSION
	 */
	public const EMAIL = 'email';

	/**
	 * All three.
	 *
	 * @since NEXT_VERSION
	 */
	public const KINDS = [ self::ADDRESS, self::PHONE, self::EMAIL ];

	/**
	 * Longest detail, in characters.
	 *
	 * @since NEXT_VERSION
	 */
	public const MAX = 200;

	/**
	 * Street words and their short forms.
	 *
	 * @since NEXT_VERSION
	 */
	public const SHORT = [
		'Lane'      => 'Ln',
		'Road'      => 'Rd',
		'Street'    => 'St',
		'Avenue'    => 'Ave',
		'Drive'     => 'Dr',
		'Court'     => 'Ct',
		'Close'     => 'Cl',
		'Place'     => 'Pl',
		'Square'    => 'Sq',
		'Crescent'  => 'Cres',
		'Terrace'   => 'Terr',
		'Gardens'   => 'Gdns',
		'Boulevard' => 'Blvd',
		'Highway'   => 'Hwy',
	];

	/**
	 * Postcodes of the countries that write letters in them.
	 */
	private const LETTERED_POSTCODE = '(?:[A-Z]{1,2}[0-9][A-Z0-9]?\s*[0-9][A-Z]{2}|[A-Z][0-9][A-Z]\s*[0-9][A-Z][0-9]|[0-9]{4}\s?[A-Z]{2}(?![A-Za-z]))';

	/**
	 * One line of plain words.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $value As typed or sent.
	 * @return string
	 */
	public static function clean( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', \wp_check_invalid_utf8( $value ) );

		return trim( $value, " \t,.;" );
	}

	/**
	 * Why a detail cannot be used.
	 *
	 * @since NEXT_VERSION
	 * @param string $kind  One of KINDS.
	 * @param string $value From clean().
	 * @return string|null Words for the person, or null when it can.
	 */
	public static function problem( string $kind, string $value ): ?string {
		if ( '' === $value ) {
			return \__( 'Please fill this in.', 'plume-pro' );
		}
		if ( mb_strlen( $value ) > self::MAX ) {
			return \__( 'That is too long.', 'plume-pro' );
		}
		if ( 1 === preg_match( '/[<>\[\]{}]|<!--/', $value ) ) {
			return \__( 'Please use plain words, without brackets.', 'plume-pro' );
		}
		if ( self::EMAIL === $kind ) {
			return \is_email( $value ) ? null : \__( 'That does not look like an email address.', 'plume-pro' );
		}
		if ( self::PHONE === $kind ) {
			$digits = strlen( self::digits( $value ) );

			return 1 === preg_match( '/^[0-9 +().\/-]+$/D', $value ) && $digits >= 7 && $digits <= 15
				? null
				: \__( 'That does not look like a phone number.', 'plume-pro' );
		}
		$parts = self::address( $value );

		return 1 === preg_match( '/\p{L}{2}/u', $parts['street'] ) ? null : \__( 'Please give the street as well.', 'plume-pro' );
	}

	/**
	 * Whether the person's own message holds this detail.
	 *
	 * @since NEXT_VERSION
	 * @param string $kind    One of KINDS.
	 * @param string $value   From clean().
	 * @param string $request What the person typed.
	 * @return bool
	 */
	public static function said( string $kind, string $value, string $request ): bool {
		if ( '' === $value ) {
			return false;
		}
		if ( self::PHONE === $kind ) {
			// The same digits, in one run of the message.
			preg_match_all( '/\+?[0-9][0-9 +().\/-]*/', $request, $runs );

			return in_array( self::digits( $value ), array_map( [ self::class, 'digits' ], $runs[0] ), true );
		}
		$plain = static fn( string $words ): string => mb_strtolower( trim( (string) preg_replace( '/[\s\x{00A0},.;:]+/u', ' ', str_replace( '’', "'", $words ) ) ) );

		return str_contains( ' ' . $plain( $request ) . ' ', ' ' . $plain( $value ) . ' ' );
	}

	/**
	 * The digits of a phone number, without a bracketed trunk zero.
	 *
	 * @since NEXT_VERSION
	 * @param string $value Number.
	 * @return string
	 */
	public static function digits( string $value ): string {
		return (string) preg_replace( '/[^0-9]+/', '', str_replace( '(0)', '', $value ) );
	}

	/**
	 * An address taken apart. A part it does not have is ''.
	 *
	 * @since NEXT_VERSION
	 * @param string $value Address on one line.
	 * @return array{number: string, street: string, town: string, postcode: string, number_last: bool}
	 */
	public static function address( string $value ): array {
		$postcode = '';
		if ( 1 === preg_match( '/(?<![A-Za-z0-9])' . self::LETTERED_POSTCODE . '(?![A-Za-z0-9])/i', $value, $match, PREG_OFFSET_CAPTURE ) ) {
			$postcode = $match[0][0];
			$value    = substr_replace( $value, ',', $match[0][1], strlen( $postcode ) );
		}
		$parts = array_values( array_filter( array_map( 'trim', explode( ',', $value ) ), [ self::class, 'present' ] ) );
		// "14, Mill Lane".
		if ( count( $parts ) > 1 && 1 === preg_match( '/^[0-9]+[A-Za-z]?$/', $parts[0] ) ) {
			array_splice( $parts, 0, 2, [ $parts[0] . ' ' . $parts[1] ] );
		}
		$line = (string) array_shift( $parts );
		if ( '' === $postcode && [] !== $parts && 1 === preg_match( '/(?<![0-9])[0-9]{4,6}(?:-[0-9]{4})?(?![0-9])/', $parts[ count( $parts ) - 1 ], $match ) ) {
			$postcode                     = $match[0];
			$parts[ count( $parts ) - 1 ] = trim( str_replace( $postcode, '', $parts[ count( $parts ) - 1 ] ) );
		}

		$number      = '';
		$number_last = false;
		$street      = $line;
		if ( 1 === preg_match( '/^([0-9]+[A-Za-z]?(?:\s?[-\/]\s?[0-9]+[A-Za-z]?)?)\s+(.+)$/', $line, $match ) ) {
			[ , $number, $street ] = $match;
		} elseif ( 1 === preg_match( '/^(.+?)\s+([0-9]+[A-Za-z]?)$/', $line, $match ) ) {
			[ , $street, $number ] = $match;
			$number_last           = true;
		}
		// "Mill Lane Hopton" typed with no comma.
		$words = implode( '|', array_merge( array_keys( self::SHORT ), array_values( self::SHORT ), [ 'Way', 'Row', 'Hill' ] ) );
		if ( [] === $parts && 1 === preg_match( '/^(.+?\s(?:' . $words . ')\.?)\s+(\p{Lu}[\p{L} \'’-]+)$/u', $street, $match ) ) {
			[ , $street, $town ] = $match;
			$parts               = [ $town ];
		}

		return [
			'number'      => $number,
			'street'      => $street,
			'town'        => implode( ', ', array_filter( $parts, [ self::class, 'present' ] ) ),
			'postcode'    => $postcode,
			'number_last' => $number_last,
		];
	}

	/**
	 * The details of one kind that stand in a piece of text, as written there.
	 *
	 * @since NEXT_VERSION
	 * @param string $kind  One of KINDS.
	 * @param string $plain Readable text.
	 * @return string[]
	 */
	public static function candidates( string $kind, string $plain ): array {
		$pattern = match ( $kind ) {
			self::EMAIL => '/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+/',
			self::PHONE => '/(?<![\p{L}\p{N}])(?:(?:\+|00)[0-9]{1,3}[ \x{00A0}.-]?(?:\(0\)[ \x{00A0}]?)?|\(?0)[0-9](?:[ \x{00A0}().-]{0,2}[0-9]){6,12}(?![\p{L}\p{N}])/u',
			default     => '/(?<![\p{L}\p{N}])[0-9]+[A-Za-z]?,?[ \x{00A0}]+(?:\p{Lu}[\p{L}\'’]*[ \x{00A0}]+){1,3}?(?:' . implode( '|', array_merge( array_keys( self::SHORT ), [ 'Way', 'Row', 'Hill' ] ) ) . ')(?!\p{L})(?:,[ \x{00A0}]*\p{Lu}[\p{L}\'’ -]+?[ \x{00A0}]+' . self::LETTERED_POSTCODE . ')?/u',
		};
		preg_match_all( $pattern, $plain, $matches );

		return array_map( [ self::class, 'clean' ], $matches[0] );
	}

	/**
	 * A form of a detail that is the same however it was spaced or cased.
	 *
	 * @since NEXT_VERSION
	 * @param string $kind  One of KINDS.
	 * @param string $value Detail.
	 * @return string
	 */
	public static function key( string $kind, string $value ): string {
		if ( self::PHONE === $kind ) {
			return self::digits( $value );
		}

		return mb_strtolower( (string) preg_replace( '/[\s\x{00A0},.]+/u', ' ', $value ) );
	}

	/**
	 * Whether a part of an address holds anything.
	 *
	 * @param string $part Part.
	 * @return bool
	 */
	private static function present( string $part ): bool {
		return '' !== $part;
	}
}
