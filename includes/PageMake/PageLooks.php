<?php
/**
 * Which design a page is drawn in.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

use Plume\PageKit\SectionKit;
use Plume\PageKit\ThemeColours;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A page's design is chosen in the chat or on the page card. Each person keeps their own last
 * choice. In code the three designs are still called looks.
 *
 * @since NEXT_VERSION
 */
final class PageLooks {

	/**
	 * User meta holding the design a person last chose.
	 *
	 * @since NEXT_VERSION
	 */
	public const USER_META = 'plume_page_design';

	/**
	 * Option that held the site's last used look. Only read now, until a person has chosen.
	 *
	 * @since NEXT_VERSION
	 */
	private const SITE_OPTION = 'plume_page_look';

	/**
	 * Whether a design can be chosen.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function enabled(): bool {
		/**
		 * Switches the choice of page designs off. Every page is then drawn in the first one.
		 *
		 * @since NEXT_VERSION
		 * @param bool $enabled Whether the choice is offered.
		 */
		return (bool) \apply_filters( 'plume_page_looks_enabled', true );
	}

	/**
	 * The designs a person can choose from.
	 *
	 * @since NEXT_VERSION
	 * @return string[]
	 */
	public static function ids(): array {
		return SectionKit::LOOKS;
	}

	/**
	 * The design to draw a new page in.
	 *
	 * @since NEXT_VERSION
	 * @param string|null $asked   What was picked for this page, if anything.
	 * @param int|null    $user_id Whose last choice counts otherwise. Null means the current user.
	 * @return string One of ids().
	 */
	public static function choose( ?string $asked = null, ?int $user_id = null ): string {
		if ( ! self::enabled() ) {
			return SectionKit::LOOKS[0];
		}
		$user_id ??= \get_current_user_id();
		foreach ( [ $asked, \get_user_meta( $user_id, self::USER_META, true ), \get_option( self::SITE_OPTION ) ] as $look ) {
			if ( \in_array( $look, self::ids(), true ) ) {
				return $look;
			}
		}

		return SectionKit::LOOKS[0];
	}

	/**
	 * Keep a person's choice for their next page.
	 *
	 * @since NEXT_VERSION
	 * @param string   $look    One of ids().
	 * @param int|null $user_id Person. Null means the current user.
	 * @return void
	 */
	public static function remember( string $look, ?int $user_id = null ): void {
		$user_id ??= \get_current_user_id();
		if ( self::enabled() && $user_id > 0 && \in_array( $look, self::ids(), true ) ) {
			\update_user_meta( $user_id, self::USER_META, $look );
		}
	}

	/**
	 * The colour that stands for the designs beside their name: the theme's accent.
	 *
	 * @since NEXT_VERSION
	 * @return string `#rrggbb`.
	 */
	public static function swatch(): string {
		return ThemeColours::surfaces()['accent']['bg']['hex'];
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
