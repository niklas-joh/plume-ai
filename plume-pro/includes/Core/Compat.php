<?php
/**
 * Compatibility check between Plume Pro and Plume AI.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Core;

use Plume\Extension\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decides whether this Plume AI can run Plume Pro, and tells the admin when not.
 *
 * @since NEXT_VERSION
 */
final class Compat {

	/**
	 * The action Plume AI fires once it has loaded (Plume\Extension\Hooks::LOADED).
	 *
	 * Kept as a string so Pro never touches a free class that may not exist.
	 *
	 * @since NEXT_VERSION
	 */
	public const LOADED_HOOK = 'plume_loaded';

	/**
	 * Extension API capabilities Plume Pro needs.
	 *
	 * @since NEXT_VERSION
	 * @var string[]
	 */
	public const REQUIRED_CAPABILITIES = [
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
	 * @since NEXT_VERSION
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
	 * Show the "needs Plume AI" notice when Plume AI did not load.
	 *
	 * Runs on `plugins_loaded` at priority 20, after Plume AI boots at 10.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function maybe_notice(): void {
		if ( ! did_action( self::LOADED_HOOK ) ) {
			add_action( 'admin_notices', [ self::class, 'render_missing_notice' ] );
		}
	}

	/**
	 * Notice shown when Plume AI is missing, inactive or too old to announce itself.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function render_missing_notice(): void {
		self::render( __( 'Plume Pro needs Plume AI. Install or update Plume AI.', 'plume-pro' ) );
	}

	/**
	 * Notice shown when Plume AI is active but lacks what Plume Pro needs.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function render_update_notice(): void {
		self::render( __( 'Plume Pro needs a newer version of Plume AI. Update Plume AI.', 'plume-pro' ) );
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
