<?php
/**
 * Suggested privacy policy text for Plume Pro.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Licensing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds Plume Pro's section to Settings, Privacy, "Policy guide".
 *
 * The same facts are in the External services section of Plume Pro's readme.txt.
 *
 * @since NEXT_VERSION
 */
final class PrivacyPolicy {

	/**
	 * Hook the policy text.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_init', [ self::class, 'add_content' ] );
	}

	/**
	 * Register the suggested policy text with WordPress.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function add_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content( 'Plume Pro', wp_kses_post( wpautop( self::text(), false ) ) );
	}

	/**
	 * The policy text, as plain paragraphs separated by blank lines.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public static function text(): string {
		$freemius = sprintf(
			'<a href="%1$s">%2$s</a>, <a href="%3$s">%4$s</a>',
			esc_url( 'https://freemius.com/terms/' ),
			esc_html__( 'Freemius terms', 'plume-pro' ),
			esc_url( 'https://freemius.com/privacy/' ),
			esc_html__( 'Freemius privacy policy', 'plume-pro' )
		);

		$paragraphs = [
			__( 'This site uses Plume Pro, which is sold and licensed through Freemius (api.freemius.com, wp.freemius.com). When a licence is activated, Plume Pro sends Freemius the first name, last name and email address of the WordPress user who activates it (this may be someone other than the buyer, for example an agency), a random site identifier, the site address, whether the site looks like a local or staging site, and the Plume Pro and Freemius software versions. Afterwards it reports whether Plume Pro is active, deactivated or uninstalled. This lets the licence owner manage where the licence is used and makes sure updates only go to authorised sites.', 'plume-pro' ),
			__( '"Diagnostic info" (WordPress and PHP versions, site title and language) and the list of plugins and themes are off by default and are only sent if they are turned on during activation. Plume Pro does not sign anyone up for Freemius newsletters.', 'plume-pro' ),
			__( 'After activation, Plume Pro sends the Plume managed service (plume-proxy.plumewp.workers.dev) the site\'s Plume token with the Freemius install and licence numbers, so the service can confirm the licence with Freemius and apply the Pro allowance. It checks again once a day and whenever the licence changes.', 'plume-pro' ),
			sprintf(
				/* translators: %s: links to the Freemius terms and privacy policy. */
				__( 'Freemius terms and privacy: %s', 'plume-pro' ),
				$freemius
			),
		];

		return implode( "\n\n", $paragraphs );
	}
}
