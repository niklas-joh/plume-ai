<?php
/**
 * Admin page where proposals from background runs wait for a decision.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Runs\Inbox;
use Plume\Runs\InboxRestController;
use Plume\Runs\RunRetention;
use Plume\Skills\WeeklyBriefingSchedule;

/**
 * Renders the Plume Activity screen: "Needs your review", Upcoming, Running now and History.
 *
 * Outputs a React mount point and enqueues the inbox bundle. The screen reads and decides
 * proposals through the `plume/v1/inbox` routes, and reads and stops runs through `plume/v1/activity`.
 *
 * @since NEXT_VERSION
 */
class ActivityPage {

	/**
	 * Output the page markup and enqueue all required assets.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function render(): void {
		// The menu already gates the screen; this covers a direct page request.
		if ( ! \current_user_can( 'edit_posts' ) || ! Inbox::enabled() ) {
			\wp_die( \esc_html__( 'You do not have permission to view this screen.', 'plume' ), 403 );
		}

		self::enqueue_assets();
		echo '<div id="plume-inbox" class="plume-page"></div>';
	}

	/**
	 * Enqueue the inbox script and stylesheet, and localise runtime data.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function enqueue_assets(): void {
		$asset_file = PLUME_DIR . 'assets/inbox/index.asset.php';
		$asset      = file_exists( $asset_file )
			? require $asset_file
			: [
				'dependencies' => [],
				'version'      => PLUME_VERSION,
			];

		\wp_enqueue_script(
			'plume-inbox',
			PLUME_URL . 'assets/inbox/index.js',
			array_merge( $asset['dependencies'], [ 'wp-element', 'wp-api-fetch', 'wp-i18n', 'wp-date' ] ),
			$asset['version'],
			true
		);

		\wp_set_script_translations( 'plume-inbox', 'plume', PLUME_DIR . 'languages' );
		\wp_localize_script( 'plume-inbox', 'plumeData', self::data() );

		// wp-components: the screen renders core Buttons and Notices.
		\wp_enqueue_style(
			'plume-inbox',
			PLUME_URL . 'assets/inbox/index.css',
			[ 'wp-components' ],
			$asset['version']
		);
	}

	/**
	 * Runtime data for the inbox bundle.
	 *
	 * `inbox` and `activity` are nested so their integers survive: wp_localize_script() casts top-level
	 * scalars to strings. `inbox` carries `bulkLimit` (most proposals one bulk request decides) and
	 * `activity` carries `retentionDays` (days finished runs are kept, for the note under History).
	 *
	 * @since NEXT_VERSION
	 * `weeklyBriefing` is the state of the weekly briefing switch for someone who manages the site, and null for anyone else.
	 *
	 * @return array{nonce: string, inbox: array{bulkLimit: int}, activity: array{retentionDays: int}, weeklyBriefing: array<string,mixed>|null}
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
			// Nested, so its booleans survive wp_localize_script().
			'weeklyBriefing' => \current_user_can( 'manage_options' ) ? ( new WeeklyBriefingSchedule() )->state() : null,
		];
	}
}
