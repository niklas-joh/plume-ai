<?php
/**
 * Where the old detail stands in a piece of text, and what goes in its place.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteWords;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whole words only, in the ways people write the same thing: an address with a short street word, a
 * phone number with or without its country code, an email address in any case.
 *
 * A hit is `['at' => int, 'length' => int, 'new' => string, 'what' => string]` in bytes of the text
 * given. `what` is `line`, `street`, `postcode`, `town`, `phone` or `email`.
 *
 * @since NEXT_VERSION
 */
final class Matcher {

	/**
	 * A space in an address, which may be a comma too.
	 */
	private const GAP = '[\s\x{00A0},]{1,3}';

	/**
	 * A space inside a street name.
	 */
	private const SPACE = '[\s\x{00A0}]+';

	/**
	 * What may stand between the digits of a phone number.
	 */
	private const BETWEEN = '[\s\x{00A0}().\/\x{2010}-\x{2015}-]{0,3}';

	/**
	 * Words that make a longer street name of this one, when they follow it.
	 */
	private const AFTER_STREET = 'East|West|North|South|Court|Gardens|Close|Mews|Park|Industrial|Crescent|Estate';

	/**
	 * Words that make another street of this one, when they come before it.
	 */
	private const BEFORE_STREET = 'New|Old|Upper|Lower|East|West|North|South|Great|Little';

	/**
	 * How near another part of the address a town or an all-digit postcode must stand, in bytes.
	 */
	private const NEAR = 80;

	/**
	 * The old address in parts.
	 *
	 * @var array<string, mixed>
	 */
	private array $was = [];

	/**
	 * The new address in parts.
	 *
	 * @var array<string, mixed>
	 */
	private array $is = [];

	/**
	 * For one kind of detail.
	 *
	 * @since NEXT_VERSION
	 * @param string $kind One of Fact::KINDS.
	 * @param string $from The old detail.
	 * @param string $to   The new one.
	 */
	public function __construct( private string $kind, private string $from, private string $to ) {
		if ( Fact::ADDRESS === $kind ) {
			$this->was = Fact::address( $from );
			$this->is  = Fact::address( $to );
		}
	}

	/**
	 * The kind of detail looked for.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public function kind(): string {
		return $this->kind;
	}

	/**
	 * Every hit in a piece of readable text, in order, none over another.
	 *
	 * @since NEXT_VERSION
	 * @param string $text Text with its entities decoded.
	 * @return array<int, array{at: int, length: int, new: string, what: string}>
	 */
	public function find( string $text ): array {
		$hits = match ( $this->kind ) {
			Fact::EMAIL => $this->emails( $text ),
			Fact::PHONE => $this->phones( $text ),
			default     => $this->addresses( $text ),
		};
		usort( $hits, static fn( array $a, array $b ): int => $a['at'] <=> $b['at'] );

		return $hits;
	}

	/**
	 * Whether a link leads to a map or directions for the old address.
	 *
	 * @since NEXT_VERSION
	 * @param string $url Link or frame address, entities decoded.
	 * @return bool
	 */
	public function on_map( string $url ): bool {
		return Fact::ADDRESS === $this->kind
			&& 1 === preg_match( '~(?:google\.[a-z.]+/maps|maps\.google|maps\.app\.goo\.gl|goo\.gl/maps|openstreetmap\.org|bing\.com/maps|maps\.apple\.com|what3words)~i', $url )
			&& [] !== $this->addresses( urldecode( $url ) );
	}

	/**
	 * Email hits.
	 *
	 * @param string $text Text.
	 * @return array<int, array<string, mixed>>
	 */
	private function emails( string $text ): array {
		$pattern = '/(?<![A-Za-z0-9._%+-])' . preg_quote( $this->from, '/' ) . '(?![A-Za-z0-9-]|\.[A-Za-z0-9])/i';

		return array_map(
			fn( array $found ): array => self::hit( $found[1], strlen( $found[0] ), $this->to, 'email' ),
			self::all( $pattern, $text )
		);
	}

	/**
	 * Phone hits.
	 *
	 * @param string $text Text.
	 * @return array<int, array<string, mixed>>
	 */
	private function phones( string $text ): array {
		$digits = Fact::digits( $this->from );
		$lead   = '(?<![\p{L}\p{N}+])';
		$intl   = '(?<mark>\+|00)[\s\x{00A0}]?';
		$zero   = '(?<zero>[\s\x{00A0}.-]{0,2}\(0\))?';

		if ( 1 === preg_match( '/^\s*(?:\+|00)/', $this->from ) ) {
			$digits  = str_starts_with( trim( $this->from ), '00' ) ? substr( $digits, 2 ) : $digits;
			$country = self::country_code( $digits );
			$pattern = $lead . '(?:' . $intl . '(?<cc>' . $country . ')' . $zero . '|\(?0)' . self::BETWEEN . self::spread( substr( $digits, strlen( $country ) ) ) . '(?![\p{N}])';
		} elseif ( str_starts_with( $digits, '0' ) ) {
			$country = '';
			$pattern = $lead . '(?:' . $intl . '(?<cc>[0-9]{1,3})' . $zero . '|\(?0)' . self::BETWEEN . self::spread( substr( $digits, 1 ) ) . '(?![\p{N}])';
		} else {
			$country = '';
			$pattern = $lead . '(?<![0-9][\s.-])(?:' . $intl . '(?<cc>[0-9]{1,3})' . $zero . self::BETWEEN . ')?' . self::spread( $digits ) . '(?![\p{N}])(?![\s.-][0-9])';
		}

		$hits = [];
		foreach ( self::all( '/' . $pattern . '/u', $text ) as $match ) {
			$written = $match[0];
			$hits[]  = self::hit(
				$match[1],
				strlen( $written ),
				$this->number( $written, (string) ( $match['mark'][0] ?? '' ), (string) ( $match['cc'][0] ?? '' ), '' !== (string) ( $match['zero'][0] ?? '' ), $country ),
				'phone'
			);
		}

		return $hits;
	}

	/**
	 * The country code that starts an international number. The lengths are fixed by the
	 * international numbering plan: 1 and 7 stand alone, these are two digits, all others three.
	 *
	 * @param string $digits The number after its `+` or `00`.
	 * @return string
	 */
	private static function country_code( string $digits ): string {
		if ( str_starts_with( $digits, '1' ) || str_starts_with( $digits, '7' ) ) {
			return substr( $digits, 0, 1 );
		}
		$two = [ '20', '27', '30', '31', '32', '33', '34', '36', '39', '40', '41', '43', '44', '45', '46', '47', '48', '49', '51', '52', '53', '54', '55', '56', '57', '58', '60', '61', '62', '63', '64', '65', '66', '81', '82', '84', '86', '90', '91', '92', '93', '94', '95', '98' ];

		return substr( $digits, 0, in_array( substr( $digits, 0, 2 ), $two, true ) ? 2 : 3 );
	}

	/**
	 * The new number, written the way the one it replaces was.
	 *
	 * @param string $written The old number as found.
	 * @param string $mark    `+` or `00` when found with a country code, else ''.
	 * @param string $code    That country code.
	 * @param bool   $zero    Whether it showed the trunk zero in brackets.
	 * @param string $known   Country code of the old number as the person typed it, or ''.
	 * @return string
	 */
	private function number( string $written, string $mark, string $code, bool $zero, string $known ): string {
		$new           = $this->to;
		$international = 1 === preg_match( '/^(?:\+|00)/', $new );
		if ( '' !== $mark && ! $international ) {
			// The country code is the one this page wrote, never an assumed one.
			$rest = ltrim( (string) preg_replace( '/^\(?0\)?/', '', $new ), ' .-' );
			$new  = $mark . $code . ( $zero ? ' (0)' : ' ' ) . $rest;
		} elseif ( '' === $mark && $international && '' !== $known
			&& 1 === preg_match( '/^(?:\+|00)[\s]?' . $known . '[\s.-]*(?:\(0\))?[\s.-]*(.+)$/', $new, $match ) ) {
			$new = '0' . $match[1];
		}
		// "(01632) 960112": the area code keeps its brackets where the new one is as long.
		if ( '' === $mark && 1 === preg_match( '/^\(([0-9]+)\)/', $written, $area )
			&& 1 === preg_match( '/^([0-9]{' . strlen( $area[1] ) . '})([\s.-].+)$/', $new, $match ) ) {
			return '(' . $match[1] . ')' . ( str_contains( $written, "\u{00A0}" ) ? str_replace( ' ', "\u{00A0}", $match[2] ) : $match[2] );
		}
		// A number written without spaces, as in a link, stays that way.
		if ( 1 !== preg_match( '/[\s\x{00A0}().-]/u', $written ) ) {
			$new = ( str_starts_with( $new, '+' ) ? '+' : '' ) . Fact::digits( $new );
		} elseif ( str_contains( $written, "\u{00A0}" ) ) {
			$new = str_replace( ' ', "\u{00A0}", $new );
		}

		return $new;
	}

	/**
	 * Address hits.
	 *
	 * @param string $text Text.
	 * @return array<int, array<string, mixed>>
	 */
	private function addresses( string $text ): array {
		$was = $this->was;
		$is  = $this->is;
		if ( '' === $was['street'] ) {
			return [];
		}
		$street = self::street( $was['street'] );
		$end    = '(?![\p{L}\p{N}])(?!(?-i:' . self::SPACE . '(?:' . self::AFTER_STREET . '))(?!\p{L}))';
		$hits   = [];

		if ( '' !== $was['number'] ) {
			$number = preg_quote( $was['number'], '/' );
			$line   = $was['number_last']
				? '(?<![\p{L}\p{N}])(?<street>' . $street . ')(?<gap>' . self::GAP . ')' . $number . '(?![\p{L}\p{N}])'
				: '(?<![\p{L}\p{N}])(?<![0-9][\/-])' . $number . '(?<gap>' . self::GAP . ')(?<street>' . $street . ')' . $end;
		} else {
			$line = '(?<![\p{L}\p{N}])(?<gap>)(?<street>' . $street . ')' . $end;
		}
		foreach ( self::all( '/' . $line . '/iu', $text ) as $found ) {
			$hits[] = self::hit( $found[1], strlen( $found[0] ), $this->line( $found[0], (string) $found['gap'][0], (string) $found['street'][0] ), 'line' );
		}

		// The street on its own, where the move takes it somewhere else.
		if ( '' !== $was['number'] && Fact::key( Fact::ADDRESS, $was['street'] ) !== Fact::key( Fact::ADDRESS, $is['street'] ) ) {
			foreach ( self::all( '/(?<![\p{L}\p{N}])' . $street . $end . '/iu', $text ) as $found ) {
				$before = substr( $text, max( 0, $found[1] - 30 ), min( 30, $found[1] ) );
				// Another number makes it another house, and "Old Mill Lane" is another street.
				if ( 1 === preg_match( '/(?:[0-9][A-Za-z]?[\s\x{00A0},]+|(?<![A-Za-z])(?:' . self::BEFORE_STREET . ')[\s\x{00A0}]+)$/', $before ) || self::over( $hits, $found[1], strlen( $found[0] ) ) ) {
					continue;
				}
				$hits[] = self::hit( $found[1], strlen( $found[0] ), self::styled( $found[0], $was['street'], $is['street'] ), 'street' );
			}
		}

		if ( '' !== $was['postcode'] && '' !== $is['postcode'] && self::squeeze( $was['postcode'] ) !== self::squeeze( $is['postcode'] ) ) {
			$digits = 1 === preg_match( '/^[0-9 -]+$/', $was['postcode'] );
			$pieces = preg_split( '/\s+/', $was['postcode'] );
			if ( 1 === count( $pieces ) && ! $digits && strlen( $was['postcode'] ) > 4 ) {
				// A British postcode typed without its space: the last three characters stand alone.
				$pieces = [ substr( $was['postcode'], 0, -3 ), substr( $was['postcode'], -3 ) ];
			}
			$pattern = '/(?<![\p{L}\p{N}])' . implode( '[\s\x{00A0}]*', array_map( static fn( string $piece ): string => preg_quote( $piece, '/' ), $pieces ) ) . '(?![\p{L}\p{N}])/iu';
			foreach ( self::all( $pattern, $text ) as $found ) {
				if ( ( $digits && ! self::near( $hits, $found[1] ) ) || self::over( $hits, $found[1], strlen( $found[0] ) ) ) {
					continue;
				}
				$new = $is['postcode'];
				if ( ! preg_match( '/[\s\x{00A0}]/u', $found[0] ) && preg_match( '/\s/', $was['postcode'] ) ) {
					$new = self::squeeze( $new );
				}
				if ( str_contains( $found[0], "\u{00A0}" ) ) {
					$new = str_replace( ' ', "\u{00A0}", $new );
				}
				$hits[] = self::hit( $found[1], strlen( $found[0] ), $new, 'postcode' );
			}
		}

		$town = $was['town'];
		if ( '' !== $town && '' !== $is['town'] && Fact::key( Fact::ADDRESS, $town ) !== Fact::key( Fact::ADDRESS, $is['town'] ) ) {
			foreach ( self::all( '/(?<![\p{L}\p{N}])' . self::street( $town ) . '(?![\p{L}\p{N}])/iu', $text ) as $found ) {
				// A town is named for many reasons. Only as part of the address is it the old one.
				if ( self::near( $hits, $found[1] ) && ! self::over( $hits, $found[1], strlen( $found[0] ) ) ) {
					$hits[] = self::hit( $found[1], strlen( $found[0] ), $is['town'], 'town' );
				}
			}
		}

		return $hits;
	}

	/**
	 * The new first line of the address, spaced and shortened like the one it replaces.
	 *
	 * @param string $written The old line as found.
	 * @param string $gap     What stood between number and street.
	 * @param string $street  The street as found.
	 * @return string
	 */
	private function line( string $written, string $gap, string $street ): string {
		$was  = $this->was;
		$is   = $this->is;
		$same = Fact::key( Fact::ADDRESS, $was['street'] ) === Fact::key( Fact::ADDRESS, $is['street'] );
		$name = $same ? $street : self::styled( $street, $was['street'], $is['street'] );
		if ( '' === $is['number'] ) {
			return $name;
		}
		if ( '' === $gap ) {
			$gap = ' ';
		}
		$line = $is['number_last'] ? $name . $gap . $is['number'] : $is['number'] . $gap . $name;

		return mb_strtoupper( $written ) === $written && mb_strtoupper( $street ) === $street ? mb_strtoupper( $line ) : $line;
	}

	/**
	 * A new name in the style of the one it replaces: short street word, capitals.
	 *
	 * @param string $written As found.
	 * @param string $was     The old name.
	 * @param string $is      The new name.
	 * @return string
	 */
	private static function styled( string $written, string $was, string $is ): string {
		$ends        = static function ( string $name ): array {
			$words = preg_split( '/[\s\x{00A0}]+/u', trim( $name ) );
			$last  = (string) array_pop( $words );

			return [ implode( ' ', $words ), $last ];
		};
		[ , $found ] = $ends( $written );
		[ , $asked ] = $ends( $was );
		$short       = array_change_key_case( Fact::SHORT );
		// Written short where the person typed it long.
		if ( isset( $short[ mb_strtolower( $asked ) ] ) && 0 === strcasecmp( rtrim( $found, '.' ), $short[ mb_strtolower( $asked ) ] ) ) {
			[ $head, $last ] = $ends( $is );
			$other           = $short[ mb_strtolower( $last ) ] ?? null;
			if ( null !== $other ) {
				$is = ltrim( $head . ' ' . $other . ( str_ends_with( $found, '.' ) ? '.' : '' ) );
			}
		}
		if ( str_contains( $written, "\u{00A0}" ) ) {
			$is = str_replace( ' ', "\u{00A0}", $is );
		}

		return mb_strtoupper( $written ) === $written ? mb_strtoupper( $is ) : $is;
	}

	/**
	 * A pattern for a street or town name, with the ways its words are written.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	private static function street( string $name ): string {
		$words = preg_split( '/[\s\x{00A0}]+/u', trim( $name ) );
		$last  = count( $words ) - 1;
		$out   = [];
		foreach ( $words as $index => $word ) {
			$pattern = preg_quote( $word, '/' );
			if ( $index === $last ) {
				$plain = rtrim( $word, '.' );
				foreach ( Fact::SHORT as $long => $short ) {
					if ( 0 === strcasecmp( $plain, $long ) || 0 === strcasecmp( $plain, $short ) ) {
						$pattern = '(?:' . $long . '|' . $short . '(?:\.(?=[\s,]))?)';
						break;
					}
				}
			}
			$pattern = str_replace( [ "'", '’' ], "['’]", $pattern );
			$out[]   = 0 === strcasecmp( $word, 'and' ) || '&' === $word ? '(?:and|&)' : $pattern;
		}

		return implode( self::SPACE, $out );
	}

	/**
	 * Digits with room between them.
	 *
	 * @param string $digits Digits.
	 * @return string
	 */
	private static function spread( string $digits ): string {
		return implode( self::BETWEEN, str_split( $digits ) );
	}

	/**
	 * Every match with its position and named groups.
	 *
	 * @param string $pattern Pattern.
	 * @param string $text    Text.
	 * @return array<int, array<int|string, mixed>> `[0]` the words, `[1]` where.
	 */
	private static function all( string $pattern, string $text ): array {
		if ( false === preg_match_all( $pattern, $text, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return [];
		}

		return array_map(
			static fn( array $found ): array => [
				0 => $found[0][0],
				1 => $found[0][1],
			] + $found,
			$found
		);
	}

	/**
	 * One hit.
	 *
	 * @param int    $at     Where.
	 * @param int    $length Bytes.
	 * @param string $put    What goes there.
	 * @param string $what   What it is.
	 * @return array{at: int, length: int, new: string, what: string}
	 */
	private static function hit( int $at, int $length, string $put, string $what ): array {
		return [
			'at'     => $at,
			'length' => $length,
			'new'    => $put,
			'what'   => $what,
		];
	}

	/**
	 * Whether a stretch overlaps a hit.
	 *
	 * @param array<int, array<string, mixed>> $hits   Hits.
	 * @param int                              $at     Where.
	 * @param int                              $length Bytes.
	 * @return bool
	 */
	private static function over( array $hits, int $at, int $length ): bool {
		foreach ( $hits as $hit ) {
			if ( $at < $hit['at'] + $hit['length'] && $hit['at'] < $at + $length ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether another part of the address stands close by.
	 *
	 * @param array<int, array<string, mixed>> $hits Hits.
	 * @param int                              $at   Where.
	 * @return bool
	 */
	private static function near( array $hits, int $at ): bool {
		foreach ( $hits as $hit ) {
			if ( abs( $at - $hit['at'] ) <= self::NEAR ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A postcode with no spaces and no case.
	 *
	 * @param string $postcode Postcode.
	 * @return string
	 */
	private static function squeeze( string $postcode ): string {
		return strtoupper( (string) preg_replace( '/\s+/', '', $postcode ) );
	}
}
