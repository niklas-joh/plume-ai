<?php
/**
 * Whether a change swapped a phone number, email address or postcode for another.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Content;

use Plume\PageMake\WrittenWords;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Compares the words a visitor reads before and after a change. It looks nowhere else on the site.
 *
 * @since NEXT_VERSION
 */
final class ContactDetails {

	/**
	 * Postcodes of the United Kingdom, the Netherlands, Canada and, with its state, the United States.
	 * Digits alone are left out, as years and prices read the same. So is a Dutch one whose letters
	 * are a unit or an era.
	 */
	private const POSTCODE = '/(?<![\p{L}\p{N}])(?:[A-Z]{1,2}[0-9][A-Z0-9]?[ \x{00A0}]?[0-9][A-Z]{2}|[0-9]{4}[ \x{00A0}]?(?!(?:MB|GB|KB|TB|KG|KM|CM|MM|ML|AD|BC)(?![\p{L}\p{N}]))[A-Z]{2}|[A-Z][0-9][A-Z][ \x{00A0}]?[0-9][A-Z][0-9]|[A-Z]{2}[ \x{00A0}][0-9]{5}(?:-[0-9]{4})?)(?![\p{L}\p{N}])/u';

	/**
	 * Whether a detail that was there is gone and another of its kind is new. Writing the same
	 * one differently, adding one or taking one away is not a swap.
	 *
	 * @since NEXT_VERSION
	 * @param string $before Words or markup before the change.
	 * @param string $after  The same after it.
	 * @return bool
	 */
	public static function swapped( string $before, string $after ): bool {
		if ( $before === $after ) {
			return false;
		}
		$was = self::in( $before );
		$is  = self::in( $after );
		// Set-based: a page that lists the same detail twice and changes one copy
		// (before ['X', 'X'], after ['X', 'Y']) is not detected as a swap.
		foreach ( $was as $kind => $details ) {
			if ( [] !== array_diff( $details, $is[ $kind ] ) && [] !== array_diff( $is[ $kind ], $details ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The details in the words a visitor reads, so that a picture's file name never counts.
	 *
	 * @param string $markup Words or markup.
	 * @return array{email: string[], phone: string[], postcode: string[]}
	 */
	private static function in( string $markup ): array {
		// A space before each tag, so that the end of one paragraph does not run into the next.
		$text = \html_entity_decode( \wp_strip_all_tags( str_replace( '<', ' <', $markup ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		preg_match_all( self::POSTCODE, $text, $postcodes );

		return WrittenWords::contacts( $text ) + [
			'postcode' => array_map( static fn( string $code ): string => (string) preg_replace( '/[^A-Z0-9]+/', '', $code ), $postcodes[0] ),
		];
	}
}
