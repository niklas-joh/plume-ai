<?php
/**
 * Which look a page is drawn in.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

use Plume\PageKit\SectionKit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The person picks a look on the page card, and the site keeps the last one used.
 *
 * @since NEXT_VERSION
 */
final class PageLooks {

	/**
	 * Option holding the site's last used look.
	 *
	 * @since NEXT_VERSION
	 */
	private const OPTION = 'plume_page_look';

	/**
	 * Whether a look can be chosen.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function enabled(): bool {
		/**
		 * Switches the choice of page looks off. Every page is then drawn in the first one.
		 *
		 * @since NEXT_VERSION
		 * @param bool $enabled Whether the choice is offered.
		 */
		return (bool) \apply_filters( 'plume_page_looks_enabled', true );
	}

	/**
	 * The look to draw a new page in.
	 *
	 * @since NEXT_VERSION
	 * @param string|null $asked What the person picked, if anything.
	 * @return string One of SectionKit::LOOKS.
	 */
	public static function choose( ?string $asked = null ): string {
		if ( ! self::enabled() ) {
			return SectionKit::LOOKS[0];
		}
		foreach ( [ $asked, \get_option( self::OPTION ) ] as $look ) {
			if ( \in_array( $look, SectionKit::LOOKS, true ) ) {
				return $look;
			}
		}

		return SectionKit::LOOKS[0];
	}

	/**
	 * Keep the look for the next page.
	 *
	 * @since NEXT_VERSION
	 * @param string $look One of SectionKit::LOOKS.
	 * @return void
	 */
	public static function remember( string $look ): void {
		if ( self::enabled() ) {
			\update_option( self::OPTION, $look, false );
		}
	}

	/**
	 * A fingerprint of the sections a page was built from.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, mixed> $sections Sections as built.
	 * @return string
	 */
	public static function fingerprint( array $sections ): string {
		return md5( (string) \wp_json_encode( $sections ) );
	}
}
