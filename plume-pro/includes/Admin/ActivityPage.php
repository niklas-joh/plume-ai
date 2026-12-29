<?php
/**
 * Admin page that shows what background runs are doing.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Pro\Runs\Inbox;
use Plume\Pro\Runs\RunRetention;

/**
 * Renders the Plume Activity screen: Upcoming, Running now and History.
 *
 * Outputs a React mount point and enqueues the inbox bundle. The screen reads and stops runs through
 * `plume-pro/v1/activity`.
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
		ScreenBundle::enqueue( 'plume-inbox', 'inbox', self::data(), [ 'wp-element', 'wp-api-fetch', 'wp-i18n', 'wp-date' ] );
	}

	/**
	 * Runtime data for the inbox bundle.
	 *
	 * `activity` is nested so its integer survives: wp_localize_script() casts top-level scalars to
	 * strings. It carries `retentionDays` (days finished runs are kept, for the note under History).
	 *
	 * @since 2.5.0
	 * @return array{nonce: string, activity: array{retentionDays: int}}
	 */
	public static function data(): array {
		return [
			'nonce'    => \wp_create_nonce( 'wp_rest' ),
			'activity' => [
				'retentionDays' => RunRetention::retention_days(),
			],
		];
	}
}
