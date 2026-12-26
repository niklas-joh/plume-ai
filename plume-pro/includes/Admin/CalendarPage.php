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
use Plume\Pro\Runs\Inbox;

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
		$asset_file = PLUME_PRO_DIR . 'assets/build/calendar/index.asset.php';
		$asset      = file_exists( $asset_file )
			? require $asset_file
			: [
				'dependencies' => [],
				'version'      => PLUME_PRO_VERSION,
			];

		\wp_enqueue_script(
			'plume-calendar',
			plugins_url( 'assets/build/calendar/index.js', PLUME_PRO_FILE ),
			array_merge( $asset['dependencies'], [ 'wp-element', 'wp-api-fetch', 'wp-i18n', 'wp-date' ] ),
			$asset['version'],
			true
		);

		\wp_set_script_translations( 'plume-calendar', 'plume-pro', PLUME_PRO_DIR . 'languages' );
		\wp_localize_script( 'plume-calendar', 'plumeData', self::data() );

		// wp-components: the screen renders core Buttons and Notices.
		\wp_enqueue_style(
			'plume-calendar',
			plugins_url( 'assets/build/calendar/index.css', PLUME_PRO_FILE ),
			[ 'wp-components' ],
			$asset['version']
		);
		\wp_style_add_data( 'plume-calendar', 'rtl', 'replace' );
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
	 *
	 * - `proposals`, `{ activityUrl }` when the screen should show what background runs propose to schedule, else
	 *   null. It is set only while the review inbox is on and in use (a skill can run in the background, or a run
	 *   has been stored) and for a user who may edit and schedule posts. It is a switch for the screen and nothing
	 *   more: every inbox route checks the person again. `activityUrl` is where a proposal is reviewed in full.
	 *
	 * `websiteUrl` and `settingsUrl` sit at the top level because the shared
	 * out-of-credits notice reads them there.
	 *
	 * @since 2.5.0
	 * @return array{nonce: string, adminUrl: string, websiteUrl: string, settingsUrl: string, calendar: array{userId: int, canEditOthers: bool, writeUrl: string, canMove: bool, minLeadMinutes: int, proposals: array{activityUrl: string}|null}}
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
				'proposals'      => self::proposals(),
			],
		];
	}

	/**
	 * Data for showing proposed posts, or null when the screen must not ask for them.
	 *
	 * @since 2.5.0
	 * @return array{activityUrl: string}|null
	 */
	private static function proposals(): ?array {
		if ( ! \current_user_can( 'edit_posts' ) || ! ScheduledPosts::allowed( \get_current_user_id() ) || ! Inbox::listed() ) {
			return null;
		}

		return [ 'activityUrl' => \esc_url_raw( \admin_url( 'admin.php?page=plume-activity' ) ) ];
	}
}
