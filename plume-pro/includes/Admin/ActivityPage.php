<?php
/**
 * Admin page where proposals from background runs wait for a decision.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Pro\Runs\Inbox;
use Plume\Pro\Runs\InboxRestController;
use Plume\Pro\Runs\RunRetention;

/**
 * Renders the Plume Activity screen: "Needs your review", Upcoming, Running now and History.
 *
 * Outputs a React mount point and enqueues the inbox bundle. The screen reads and decides
 * proposals through the `plume-pro/v1/inbox` routes, and reads and stops runs through `plume-pro/v1/activity`.
 *
 * @since 2.5.0
 */
class ActivityPage {

	/**
	 * Output the page markup and enqueue all required assets.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function render(): void {
		// The menu already gates the screen; this covers a direct page request.
		if ( ! \current_user_can( 'edit_posts' ) || ! Inbox::enabled() ) {
			\wp_die( \esc_html__( 'You do not have permission to view this screen.', 'plume-pro' ), 403 );
		}

		self::enqueue_assets();
		CalendarScreen::open( 'plume-activity' );
		echo '<div id="plume-inbox" class="plume-screen__body"></div>';
		CalendarScreen::close();
	}

	/**
	 * Enqueue the inbox script and stylesheet, and localise runtime data.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function enqueue_assets(): void {
		$asset_file = PLUME_PRO_DIR . 'assets/build/inbox/index.asset.php';
		$asset      = file_exists( $asset_file )
			? require $asset_file
			: [
				'dependencies' => [],
				'version'      => PLUME_PRO_VERSION,
			];

		\wp_enqueue_script(
			'plume-inbox',
			plugins_url( 'assets/build/inbox/index.js', PLUME_PRO_FILE ),
			array_merge( $asset['dependencies'], [ 'wp-element', 'wp-api-fetch', 'wp-i18n', 'wp-date' ] ),
			$asset['version'],
			true
		);

		\wp_set_script_translations( 'plume-inbox', 'plume-pro', PLUME_PRO_DIR . 'languages' );
		\wp_localize_script( 'plume-inbox', 'plumeData', self::data() );

		// wp-components: the screen renders core Buttons and Notices.
		\wp_enqueue_style(
			'plume-inbox',
			plugins_url( 'assets/build/inbox/index.css', PLUME_PRO_FILE ),
			[ 'wp-components' ],
			$asset['version']
		);
		\wp_style_add_data( 'plume-inbox', 'rtl', 'replace' );
	}

	/**
	 * Runtime data for the inbox bundle.
	 *
	 * `inbox` and `activity` are nested so their integers survive: wp_localize_script() casts top-level
	 * scalars to strings. `inbox` carries `bulkLimit` (most proposals one bulk request decides) and
	 * `activity` carries `retentionDays` (days finished runs are kept, for the note under History).
	 *
	 * @since 2.5.0
	 * @return array{nonce: string, inbox: array{bulkLimit: int}, activity: array{retentionDays: int}}
	 */
	public static function data(): array {
		return [
			'nonce'    => \wp_create_nonce( 'wp_rest' ),
			'inbox'    => [
				'bulkLimit' => InboxRestController::BULK_LIMIT,
			],
			'activity' => [
				'retentionDays' => RunRetention::retention_days(),
			],
		];
	}
}
