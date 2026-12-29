<?php
/**
 * Compatibility check between Plume Pro and Plume AI.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Core;

use Plume\Extension\Api;
use Plume\Pro\Licensing\Freemius;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decides whether this Plume AI can run Plume Pro, and tells the admin when not.
 *
 * @since 2.4.0
 */
final class Compat {

	/**
	 * The action Plume AI fires once it has loaded (Plume\Extension\Hooks::LOADED).
	 *
	 * Kept as a string so Pro never touches a free class that may not exist.
	 *
	 * @since 2.4.0
	 */
	public const LOADED_HOOK = 'plume_loaded';

	/**
	 * The filter Plume AI asks for the address of an add-on's licence page (the
	 * LICENCE_ACCOUNT_URL hook constant in Plume AI's Extension API).
	 *
	 * Kept as a string for the same reason as LOADED_HOOK: this file loads before Plume AI's
	 * autoloader exists, and Plume AI may not be active at all.
	 *
	 * @since 2.5.0
	 */
	public const LICENCE_ACCOUNT_URL_HOOK = 'plume_licence_account_url';

	/**
	 * Extension API capabilities Plume Pro needs.
	 *
	 * @since 2.4.0
	 * @var string[]
	 */
	public const REQUIRED_CAPABILITIES = [
		'licence.link',
		'registration.ensure',
		'tier.sync',
	];

	/**
	 * Whether the active Plume AI offers everything Plume Pro needs.
	 *
	 * Why the API major and capabilities rather than version numbers: Plume AI updates
	 * from WordPress.org and Plume Pro from Freemius, on separate schedules, so either
	 * can be ahead. The major says the contract has not broken; each capability says a
	 * feature Pro relies on exists.
	 *
	 * @since 2.4.0
	 * @return bool
	 */
	public static function check(): bool {
		/*
		 * The Plume AI copy at runtime may differ from the one analysed, so the major is compared.
		 * @phpstan-ignore notIdentical.alwaysFalse
		 */
		if ( ! class_exists( Api::class ) || Api::VERSION_MAJOR !== PLUME_PRO_REQUIRED_API_MAJOR ) {
			return false;
		}
		foreach ( self::REQUIRED_CAPABILITIES as $capability ) {
			if ( ! Api::supports( $capability ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Say why Plume AI did not load: WordPress is too old for it, or it is missing.
	 *
	 * Runs on `plugins_loaded` at priority 20, after Plume AI boots at 10.
	 *
	 * @since 2.4.0
	 * @return void
	 */
	public static function maybe_notice(): void {
		if ( did_action( self::LOADED_HOOK ) ) {
			return;
		}
		// Plume AI sets this constant before it stops on an old WordPress.
		$too_old = defined( 'PLUME_MIN_WP_VERSION' ) && ! is_wp_version_compatible( (string) constant( 'PLUME_MIN_WP_VERSION' ) );
		add_action( 'admin_notices', [ self::class, $too_old ? 'render_wordpress_notice' : 'render_missing_notice' ] );
	}

	/**
	 * Notice shown when Plume AI stopped because WordPress is too old for it.
	 *
	 * Links to the licence page, because the Plume menu is not there to lead to it. Printed by
	 * hand, because a WordPress this old may not have wp_admin_notice() (added in 6.4).
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function render_wordpress_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$message = sprintf(
			/* translators: %s: WordPress version number. */
			__( 'Plume Pro needs WordPress %s. Update WordPress to go on.', 'plume-pro' ),
			(string) constant( 'PLUME_MIN_WP_VERSION' )
		);
		printf( '<div class="notice notice-error"><p>%s', esc_html( $message ) );
		$url = Freemius::licence_page_url();
		if ( '' !== $url ) {
			printf( ' <a href="%s">%s</a>', esc_url( $url ), esc_html__( 'Open your licence page', 'plume-pro' ) );
		}
		echo '</p></div>';
	}

	/**
	 * Notice shown when Plume AI is missing, inactive or too old to announce itself.
	 *
	 * @since 2.4.0
	 * @return void
	 */
	public static function render_missing_notice(): void {
		self::render( __( 'Plume Pro needs Plume AI. Install or update Plume AI.', 'plume-pro' ) );
	}

	/**
	 * Notice shown when Plume AI is active but lacks what Plume Pro needs.
	 *
	 * @since 2.4.0
	 * @return void
	 */
	public static function render_update_notice(): void {
		self::render( __( 'Plume Pro needs a newer version of Plume AI. Update Plume AI.', 'plume-pro' ) );
	}

	/**
	 * Notice shown when Plume AI lacks what the Calendar and Plan my week need. Licence features carry on.
	 *
	 * @since 2.6.0
	 * @return void
	 */
	public static function render_engine_notice(): void {
		self::render( __( 'Update Plume AI to use the Calendar and Plan my week. No new posts are planned until then.', 'plume-pro' ) );
	}

	/**
	 * Notice shown when Plume AI can run the Calendar but not Plan my week.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function render_plan_notice(): void {
		self::render( __( 'This version of Plume AI cannot run Plan my week. Update Plume AI.', 'plume-pro' ) );
	}

	/**
	 * Print an error notice for administrators.
	 *
	 * @param string $message Plain-text message.
	 * @return void
	 */
	private static function render( string $message ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_admin_notice( esc_html( $message ), [ 'type' => 'error' ] );
	}
}
