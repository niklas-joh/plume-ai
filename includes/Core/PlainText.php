<?php
/**
 * Sanitising of text a person typed, without turning its signs into HTML code.
 *
 * @package Plume\Core
 */

declare( strict_types=1 );

namespace Plume\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WordPress's text sanitisers, for text that is later shown as text.
 *
 * Both sanitisers treat every "<" as the start of a tag: "a < b & c" comes back as
 * "a &lt; b &amp; c", and "if x<5 && y>2" comes back as "if x2". A "<" followed by a
 * space, a digit, "=", "-" or nothing cannot start a tag, so it is set aside while they run.
 * Real tags are removed exactly as before.
 *
 * Still changed, as core does it: a "<" followed by anything else, such as a letter, is
 * treated as the start of a tag ("x<y && z" comes back encoded), and "%" followed by two
 * hex digits is removed, except inside a web address. A browser copies an address with
 * letters such as "å" in that form, and without them it leads somewhere else.
 *
 * @since 2.7.0
 */
final class PlainText {

	/**
	 * Stands in for a set-aside "<". A private use character, removed from the input first
	 * so that typed text cannot pose as one.
	 */
	private const STAND_IN = "\u{E000}";

	/**
	 * Stands in for a set-aside "%", in the same way.
	 */
	private const PERCENT = "\u{E001}";

	/**
	 * Sanitise text that may run over several lines.
	 *
	 * @since 2.7.0
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function multiline( mixed $value ): string {
		return self::restore( \sanitize_textarea_field( self::set_aside( $value ) ) );
	}

	/**
	 * Sanitise a single line of text.
	 *
	 * @since 2.7.0
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function line( mixed $value ): string {
		return self::restore( \sanitize_text_field( self::set_aside( $value ) ) );
	}

	/**
	 * Replace each "<" that cannot start a tag, and each "%" in a web address, with a stand-in.
	 *
	 * A run such as "<<" counts only when what follows the whole run cannot start a tag.
	 * Invalid UTF-8 is refused first: taking the stand-in out of broken bytes can join
	 * them into a new one, which would come back as a "<" in front of a tag.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function set_aside( mixed $value ): string {
		$text = is_scalar( $value ) ? (string) $value : '';
		$text = 1 === preg_match( '//u', $text ) ? str_replace( [ self::STAND_IN, self::PERCENT ], '', $text ) : '';
		$text = (string) preg_replace_callback(
			'~(?:https?://|(?:[\p{L}\p{N}\-]+\.)+\p{L}{2,}/)[^\s<>"\']*~iu',
			static fn( array $address ): string => str_replace( '%', self::PERCENT, $address[0] ),
			$text
		);

		return (string) preg_replace_callback(
			'/<+(?=[\s0-9=\-]|$)/',
			static fn( array $run ): string => str_repeat( self::STAND_IN, strlen( $run[0] ) ),
			$text
		);
	}

	/**
	 * Put each set-aside sign back.
	 *
	 * @param string $text Sanitised text.
	 * @return string
	 */
	private static function restore( string $text ): string {
		return str_replace( [ self::STAND_IN, self::PERCENT ], [ '<', '%' ], $text );
	}
}
