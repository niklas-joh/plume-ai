<?php
/**
 * Admin page rendering the post calendar.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the Plume calendar admin page.
 *
 * Outputs a React mount point and enqueues the calendar bundle. The screen is
 * read-only and reads posts through the core `wp/v2/posts` route, so it has no
 * REST routes or settings of its own.
 *
 * @since NEXT_VERSION
 */
class CalendarPage {

	/**
	 * Output the page markup and enqueue all required assets.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function render(): void {
		// The menu already gates the screen; this covers a direct page request.
		if ( ! \current_user_can( 'edit_posts' ) ) {
			\wp_die( \esc_html__( 'You do not have permission to view the calendar.', 'plume' ), 403 );
		}

		self::enqueue_assets();
		echo '<div id="plume-calendar" class="plume-page"></div>';
	}

	/**
	 * Enqueue the calendar script and stylesheet, and localise runtime data.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function enqueue_assets(): void {
		$asset_file = PLUME_DIR . 'assets/calendar/index.asset.php';
		$asset      = file_exists( $asset_file )
			? require $asset_file
			: [
				'dependencies' => [],
				'version'      => PLUME_VERSION,
			];

		\wp_enqueue_script(
			'plume-calendar',
			PLUME_URL . 'assets/calendar/index.js',
			array_merge( $asset['dependencies'], [ 'wp-element', 'wp-api-fetch', 'wp-i18n', 'wp-date' ] ),
			$asset['version'],
			true
		);

		\wp_set_script_translations( 'plume-calendar', 'plume', PLUME_DIR . 'languages' );
		\wp_localize_script( 'plume-calendar', 'plumeData', self::data() );

		// wp-components: the screen renders core Buttons and Notices.
		\wp_enqueue_style(
			'plume-calendar',
			PLUME_URL . 'assets/calendar/index.css',
			[ 'wp-components' ],
			$asset['version']
		);
	}

	/**
	 * Runtime data for the calendar bundle, for the current user.
	 *
	 * The start of the week and the date formats are not here: WordPress hands
	 * them to the `wp-date` script itself.
	 *
	 * @since NEXT_VERSION
	 * @return array{nonce: string, adminUrl: string, calendar: array{userId: int, canEditOthers: bool}}
	 *         `calendar` is nested so its integer and boolean survive: wp_localize_script()
	 *         casts top-level scalars to strings. It lets the screen list only the user's own
	 *         posts when they may not edit other people's.
	 */
	public static function data(): array {
		return [
			'nonce'         => \wp_create_nonce( 'wp_rest' ),
			'adminUrl'      => \esc_url_raw( \admin_url() ),
			'calendar'      => [
				'userId'        => \get_current_user_id(),
				'canEditOthers' => \current_user_can( 'edit_others_posts' ),
			],
		];
	}
}
