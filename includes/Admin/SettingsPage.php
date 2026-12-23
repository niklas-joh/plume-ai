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
		self::enqueue_assets();
		echo '<div id="plume-settings" class="plume-page"></div>';
	}

	/**
	 * Enqueue the settings script and stylesheet, and localise runtime data.
	 *
	 * @since 1.0.0
	 * @since NEXT_VERSION Loads a bundle of its own instead of sharing the chat one.
	 * @return void
	 */
	public static function enqueue_assets(): void {
		ScreenAssets::enqueue_script( 'settings' );

		wp_localize_script(
			'plume-settings',
			'plumeData',
			[
				'currentPostId' => 0,
				'isPaid'        => TierManager::is_paid(),
				'siteTitle'     => get_bloginfo( 'name' ),
				'tier'          => TierManager::get_user_tier(),
			]
		);

		ScreenAssets::enqueue_style( 'settings' );
	}
}
