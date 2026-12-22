<?php
/**
 * Admin page rendering the token usage dashboard.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Core\ModuleRegistry;

/**
 * Renders "Plan and usage": the usage screen, then the plan, connection and licence.
 *
 * The usage screen is a React mount point whose assets are enqueued by UsageModule.
 * The sections below it are printed by TierStatusPage.
 */
class UsagePage {

	/**
	 * Output the page markup.
	 *
	 * @since 1.0.0
	 * @since NEXT_VERSION Prints the plan sections below the usage screen.
	 * @return void
	 */
	public static function render(): void {
		// The Usage module loads the screen's script and registers its route.
		if ( ( new ModuleRegistry() )->is_enabled( 'usage' ) ) {
			echo '<div id="plume-usage" class="plume-page"></div>';
		}
		echo '<section id="plume-plan">';
		TierStatusPage::render_sections();
		echo '</section>';
	}
}
