<?php
/**
 * Admin page rendering the post calendar.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Extension\ScheduledPosts;
use Plume\Pro\Runs\PlannedPosts;

/**
 * Renders the Plume calendar admin page.
 *
 * Outputs a React mount point and enqueues the calendar bundle. The screen reads
 * posts through the core `wp/v2/posts` route, so it has no REST routes or settings
 * of its own.
 *
 * @since 2.5.0
 */
class CalendarPage {

	/**
	 * Output the page markup and enqueue all required assets.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function render(): void {
		// The menu already gates the screen; this covers a direct page request.
		if ( ! \current_user_can( 'edit_posts' ) ) {
			\wp_die( \esc_html__( 'You do not have permission to view the calendar.', 'plume-pro' ), 403 );
		}

		self::enqueue_assets();
		CalendarScreen::open( 'plume-calendar' );
		echo '<div id="plume-calendar" class="plume-screen__body"></div>';
		CalendarScreen::close();
	}

	/**
	 * Enqueue the calendar script and stylesheet, and localise runtime data.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function enqueue_assets(): void {
		ScreenBundle::enqueue( 'plume-calendar', 'calendar', self::data(), [ 'wp-element', 'wp-api-fetch', 'wp-i18n', 'wp-date' ] );
	}

	/**
	 * Runtime data for the calendar bundle, for the current user.
	 *
	 * The start of the week and the date formats are not here: WordPress hands
	 * them to the `wp-date` script itself.
	 *
	 * `calendar` is nested so its integer, boolean and null survive: wp_localize_script()
	 * casts top-level scalars to strings. It carries:
	 * - `userId` and `canEditOthers`, so the screen lists only the user's own posts when
	 *   they may not edit other people's.
	 * - `writeUrl`, "Write a post" in chat (ScheduledPosts::write_url()), or '' unless the user
	 *   may also publish posts, because the links name a day to schedule for.
	 *   Without it the screen offers no "Write a post" links.
	 * - `canMove`, whether the user may move posts: the same "may publish posts" test as
	 *   `writeUrl`. Without it the screen offers no drag and no "Change date" popover. Core
	 *   still checks `edit_post` and `publish_posts` on every write.
	 * - `minLeadMinutes`, how far ahead a scheduled time must be
	 *   (ScheduledPosts::LEAD_SECONDS), so the screen applies one number, not a copy.
	 * - `openMonth`, the month (`Y-m`) of the earliest planned draft waiting for review, or ''. The
	 *   screen opens there, so the "drafts to review" links lead to the drafts they count.
	 *
	 * `websiteUrl` and `settingsUrl` sit at the top level because the shared
	 * out-of-credits notice reads them there.
	 *
	 * @since 2.5.0
	 * @return array{nonce: string, adminUrl: string, websiteUrl: string, settingsUrl: string, calendar: array{userId: int, canEditOthers: bool, writeUrl: string, canMove: bool, minLeadMinutes: int, openMonth: string}}
	 */
	public static function data(): array {
		$user_id = \get_current_user_id();
		$allowed = \current_user_can( 'edit_posts' ) && ScheduledPosts::allowed( $user_id );

		return [
			'nonce'       => \wp_create_nonce( 'wp_rest' ),
			'adminUrl'    => \esc_url_raw( \admin_url() ),
			'websiteUrl'  => 'https://wpaimind.com',
			'settingsUrl' => \current_user_can( 'manage_options' ) ? \esc_url_raw( \admin_url( 'admin.php?page=plume-settings' ) ) : '',
			'calendar'    => [
				'userId'         => $user_id,
				'canEditOthers'  => \current_user_can( 'edit_others_posts' ),
				'writeUrl'       => $allowed ? ScheduledPosts::write_url() : '',
				'canMove'        => ScheduledPosts::allowed( $user_id ),
				'minLeadMinutes' => intdiv( ScheduledPosts::LEAD_SECONDS, 60 ),
				'openMonth'      => PlannedPosts::first_waiting_month(),
			],
		];
	}
}
