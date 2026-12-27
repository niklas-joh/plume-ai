<?php
/**
 * The card chat shows to lead to a Plume screen.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Admin\AdminMenu;

/**
 * A tool answers with plain data, and only what passes here is kept on the reply and shown.
 *
 * It holds words the person gave and a link to a screen. A tool that answers with one has changed
 * nothing. See Plume\Extension\Content.
 *
 * @since NEXT_VERSION
 */
final class ChatCard {

	/**
	 * Key of the card inside the meta JSON object, and in a reply's body.
	 *
	 * @since NEXT_VERSION
	 */
	public const META_KEY = 'link_card';

	/**
	 * Longest each text may be, in characters. `title` and `button` are needed, the rest may be ''.
	 */
	private const LENGTHS = [
		'title'  => 160,
		'from'   => 300,
		'to'     => 300,
		'button' => 60,
		'note'   => 200,
	];

	/**
	 * A card as it may be shown.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $card `title`, `from`, `to`, `button`, `url` and `note`.
	 * @return array{title: string, from: string, to: string, button: string, note: string, url: string}|null Null
	 *         without a title, a button or an address of a Plume screen on this site.
	 */
	public static function clean( mixed $card ): ?array {
		if ( ! is_array( $card ) || ! is_string( $card['url'] ?? null ) ) {
			return null;
		}
		$clean = [];
		foreach ( self::LENGTHS as $key => $length ) {
			$text          = is_string( $card[ $key ] ?? null ) ? $card[ $key ] : '';
			$clean[ $key ] = \mb_substr( \sanitize_textarea_field( $text ), 0, $length );
		}
		$url = AdminMenu::plume_screen_url( $card['url'] );
		if ( '' === $clean['title'] || '' === $clean['button'] || null === $url ) {
			return null;
		}

		return $clean + [ 'url' => $url ];
	}

	/**
	 * The card a stored reply holds, checked again.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $meta The message's meta column.
	 * @return array<string, string>|null
	 */
	public static function from_meta( mixed $meta ): ?array {
		$meta = is_string( $meta ) ? \json_decode( $meta, true ) : $meta;

		return is_array( $meta ) ? self::clean( $meta[ self::META_KEY ] ?? null ) : null;
	}
}
