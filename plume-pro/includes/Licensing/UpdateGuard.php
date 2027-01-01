<?php
/**
 * Keeps Plume Pro from offering an update that cannot be installed.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Licensing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Holds back Plume Pro updates that need a newer WordPress, and the update button on a site
 * without an active licence.
 *
 * WordPress.org only offers a site the releases its WordPress can run. Plume Pro updates come
 * from Freemius, and the Plugins screen checks the PHP version of an update but not the
 * WordPress version, so it would offer one that WordPress then refuses to install.
 *
 * @since NEXT_VERSION
 */
final class UpdateGuard {

	/**
	 * Take the Plume Pro update out of the list when this WordPress cannot run it.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $updates The `update_plugins` site transient.
	 * @return mixed The same value, or a copy without the Plume Pro update.
	 */
	public static function remove_unusable_update( $updates ) {
		if ( ! is_object( $updates ) || ! isset( $updates->response[ PLUME_PRO_BASENAME ] ) ) {
			return $updates;
		}
		$offered = $updates->response[ PLUME_PRO_BASENAME ];
		if ( ! is_object( $offered ) || is_wp_version_compatible( (string) ( $offered->requires ?? $offered->requires_platform_version ?? '' ) ) ) {
			return $updates;
		}
		$updates = clone $updates;
		unset( $updates->response[ PLUME_PRO_BASENAME ] );
		return $updates;
	}

	/**
	 * Swap the update button in the details window for a way to the licence, on a site without
	 * an active one.
	 *
	 * The Freemius SDK only lets its download through for an active licence, so the button would
	 * answer that the plugin is already at the latest version. The SDK means to replace it with a
	 * licence button, but does not find it in the markup WordPress draws now. Without a download
	 * address WordPress draws no button.
	 *
	 * @since NEXT_VERSION
	 * @param mixed  $result The `plugins_api` answer, after the SDK has filled it in.
	 * @param string $action The `plugins_api` action.
	 * @param mixed  $args   The `plugins_api` arguments.
	 * @return mixed The same value, or a copy without the download and with a link to the licence.
	 */
	public static function explain_in_details( $result, $action = '', $args = null ) {
		if ( 'plugin_information' !== $action || Freemius::SLUG !== ( $args->slug ?? '' ) || ! is_object( $result ) || empty( $result->download_link ) ) {
			return $result;
		}
		if ( ! version_compare( (string) ( $result->version ?? '' ), PLUME_PRO_VERSION, '>' ) ) {
			return $result;
		}
		$fs = Freemius::instance();
		if ( null === $fs || $fs->has_any_active_valid_license() ) {
			return $result;
		}
		$note   = sprintf(
			'<p><a href="%1$s">%2$s</a></p>',
			esc_url( Freemius::licence_page_url() ),
			esc_html__( 'Activate or renew your Plume Pro licence to install this update.', 'plume-pro' )
		);
		$result = clone $result;
		unset( $result->download_link );
		// The window opens on whichever section was asked for, so each one says it.
		$sections         = empty( $result->sections ) ? [ 'description' => '' ] : (array) $result->sections;
		$result->sections = array_map( static fn( $section ): string => $note . $section, $sections );
		return $result;
	}

	/**
	 * Say on the licence page why a newer Plume Pro is not offered.
	 *
	 * The page is the Freemius SDK's, which hides admin notices on it, so the note goes in with the
	 * page itself. The SDK's own "Install Update Now" button would only answer that the plugin is up
	 * to date, so it is hidden with it.
	 *
	 * @since NEXT_VERSION
	 * @param string $html   The licence page.
	 * @param mixed  $update The newest release the SDK knows of (\FS_Plugin_Tag), or false.
	 * @return string
	 */
	public static function explain( string $html, $update ): string {
		$requires = is_object( $update ) ? (string) ( $update->requires_platform_version ?? '' ) : '';
		if ( is_wp_version_compatible( $requires ) ) {
			return $html;
		}
		$note = sprintf(
			/* translators: %s: WordPress version number. */
			__( 'A newer Plume Pro needs WordPress %s. Update WordPress to get it.', 'plume-pro' ),
			$requires
		);
		return '<div class="notice notice-warning inline" style="margin:16px 20px 0 2px"><p>' . esc_html( $note ) . '</p></div>'
			. '<style>a.button[href*="action=upgrade-plugin"]{display:none!important}</style>'
			. $html;
	}
}
