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
use Plume\Runs\RunStore;
use Plume\Tiers\TierManager;

/**
 * Renders the Plume settings admin page.
 *
 * Outputs a React mount point and enqueues the shared admin bundle.
 * The React app reads the mount-point ID or a URL hash to decide
 * which UI to render (settings vs. chat).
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
		self::render_open_job_warning( $connection );
		echo '<div id="plume-settings" class="plume-page"></div>';
	}

	/**
	 * Enqueue the admin script and stylesheet, and localise runtime data.
	 *
	 * @since 1.0.0
	 * @param array<string, mixed> $connection Pre-computed connection data, or empty to compute now.
	 * @return void
	 */
	public static function enqueue_assets( array $connection = [] ): void {
		$asset_file = PLUME_DIR . 'assets/admin/index.asset.php';
		$asset      = file_exists( $asset_file )
			? require $asset_file
			: [
				'dependencies' => [],
				'version'      => PLUME_VERSION,
			];

		wp_enqueue_script(
			'plume-admin',
			PLUME_URL . 'assets/admin/index.js',
			array_merge( $asset['dependencies'], [ 'wp-element', 'wp-i18n', 'wp-api-fetch' ] ),
			$asset['version'],
			true
		);

		wp_set_script_translations( 'plume-admin', 'plume', PLUME_DIR . 'languages' );

		wp_localize_script(
			'plume-admin',
			'plumeData',
			[
				'currentPostId' => 0,
				'isPaid'        => TierManager::is_paid(),
				'siteTitle'     => get_bloginfo( 'name' ),
				'tier'          => TierManager::get_user_tier(),
				'connection'    => [] === $connection ? ChatPage::connection_data() : $connection,
			]
		);

		wp_enqueue_style(
			'plume-admin',
			PLUME_URL . 'assets/admin/index.css',
			[ 'wp-components' ],
			$asset['version']
		);
	}

	/**
	 * Warn while a background job is still open on Plume's service, which a change of
	 * route would leave to end without a result. Only where there is a route to change to.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $connection Pre-computed connection data from connection_data().
	 * @return void
	 */
	private static function render_open_job_warning( array $connection ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$ready = $connection['providerReady'];
		if ( ( ! $ready && Connection::CONNECTED !== $connection['route'] ) || ! ( new RunStore() )->has_open_job() ) {
			return;
		}
		?>
		<div class="notice notice-warning">
			<p><?php esc_html_e( 'A background task is still waiting on Plume\'s service. If Plume uses your WordPress AI provider, it cannot collect the result, and the task ends at its normal time limit.', 'plume' ); ?></p>
		</div>
		<?php
	}
}
