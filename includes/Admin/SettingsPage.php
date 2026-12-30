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
use Plume\Core\ModuleRegistry;
use Plume\Core\OwnKeyEnding;
use Plume\Extension\Hooks;

/**
 * Renders the Plume settings admin page.
 *
 * Outputs a React mount point and enqueues the settings bundle.
 */
class SettingsPage {

	/**
	 * Name of the Plan and usage tab in the address. The settings script knows it too.
	 *
	 * @since NEXT_VERSION
	 */
	public const PLAN_TAB = 'usage';

	/**
	 * Output the page markup and enqueue all required assets.
	 *
	 * The plan, connection and licence are printed here and moved into their tab by the
	 * script, so that only PHP decides what they say. They are visible from the start when
	 * the address asks for that tab, so they can be read without the script.
	 *
	 * @since 1.0.0
	 * @since NEXT_VERSION Prints the plan sections of the Plan and usage tab.
	 * @return void
	 */
	public static function render(): void {
		$connection = ChatPage::connection_data();
		self::enqueue_assets( $connection );
		self::announce_choice( $connection );
		echo '<div id="plume-settings" class="plume-page"></div>';
		if ( current_user_can( 'manage_options' ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only: it decides what is shown first.
			echo self::PLAN_TAB === ( $_GET['tab'] ?? '' ) ? '<section id="plume-plan" tabindex="-1">' : '<section id="plume-plan" tabindex="-1" hidden>';
			TierStatusPage::render_sections();
			echo '</section>';
		}
	}

	/**
	 * Enqueue the settings script and stylesheet, and localise runtime data.
	 *
	 * @since 1.0.0
	 * @since 2.7.0 Loads a bundle of its own instead of sharing the chat one.
	 * @param array<string, mixed> $connection Pre-computed connection data, or empty to compute now.
	 * @return void
	 */
	public static function enqueue_assets( array $connection = [] ): void {
		ScreenAssets::enqueue_script( 'settings' );

		wp_localize_script(
			'plume-settings',
			'plumeData',
			[
				'connection'   => [] === $connection ? ChatPage::connection_data() : $connection,
				'hasUsage'     => ( new ModuleRegistry() )->is_enabled( 'usage' ),
				// For the credit actions (own key, more credits) in Plan and usage.
				'websiteUrl'   => PLUME_WEBSITE_URL,
				'settingsUrl'  => AdminMenu::settings_url(),
				'ownKeyEnding' => OwnKeyEnding::for_credit_actions(),
			]
		);

		ScreenAssets::enqueue_style( 'settings', [ 'wp-components' ] );

		// The Features tab opens the install window of WordPress's MCP plugin.
		if ( current_user_can( 'install_plugins' ) ) {
			add_thickbox();
			// Sizes that window to the screen, which the plain thickbox does not on a phone.
			wp_enqueue_script( 'plugin-install' );
		}
	}

	/**
	 * Let an add-on say something before the route changes. Only where there is a route to change to.
	 *
	 * @since 2.7.0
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
		 * @since 2.7.0
		 */
		do_action( Hooks::CONNECTION_CHOICE ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- It is 'plume_connection_choice'.
	}
}
