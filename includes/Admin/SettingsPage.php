<?php
/**
 * Admin page rendering the plugin settings screen.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Core\Connection;
use Plume\Extension\Hooks;
use Plume\Tiers\TierManager;

/**
 * Renders the Plume settings admin page.
 *
 * Outputs a React mount point and enqueues the settings bundle.
 */
class SettingsPage {

	/**
	 * Output the page markup and enqueue all required assets.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function render(): void {
		$connection = ChatPage::connection_data();
		self::enqueue_assets( $connection );
		self::announce_choice( $connection );
		echo '<div id="plume-settings" class="plume-page"></div>';
	}

	/**
	 * Enqueue the settings script and stylesheet, and localise runtime data.
	 *
	 * @since 1.0.0
	 * @since NEXT_VERSION Loads a bundle of its own instead of sharing the chat one.
	 * @param array<string, mixed> $connection Pre-computed connection data, or empty to compute now.
	 * @return void
	 */
	public static function enqueue_assets( array $connection = [] ): void {
		ScreenAssets::enqueue_script( 'settings' );

		wp_localize_script(
			'plume-settings',
			'plumeData',
			[
				'currentPostId' => 0,
				'isPaid'        => TierManager::is_paid(),
				'siteTitle'     => get_bloginfo( 'name' ),
				'tier'          => TierManager::get_user_tier(),
				'connection'    => [] === $connection ? ChatPage::connection_data() : $connection,
			]
		);

		ScreenAssets::enqueue_style( 'settings', [ 'wp-components' ] );
	}

	/**
	 * Let an add-on say something before the route changes. Only where there is a route to change to.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $connection Pre-computed connection data from connection_data().
	 * @return void
	 */
	private static function announce_choice( array $connection ): void {
		if ( ! current_user_can( 'manage_options' ) || ( ! $connection['providerReady'] && Connection::CONNECTED !== $connection['route'] ) ) {
			return;
		}
		/**
		 * An administrator can change how Plume connects on this screen. See Hooks::CONNECTION_CHOICE.
		 *
		 * @since NEXT_VERSION
		 */
		do_action( Hooks::CONNECTION_CHOICE ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- It is 'plume_connection_choice'.
	}
}
