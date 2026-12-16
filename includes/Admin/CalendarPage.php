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

use Plume\Content\CalendarSuggestionsRestController;
use Plume\Core\ModuleRegistry;
use Plume\Modules\Generator\GeneratorModule;
use Plume\Runs\Inbox;
use Plume\Tiers\TierManager;
use Plume\Tools\ScheduleDate;

/**
 * Renders the Plume calendar admin page.
 *
 * Outputs a React mount point and enqueues the calendar bundle. The screen reads
 * posts through the core `wp/v2/posts` route and remembers one dismissal in user
 * meta, written through core's `wp/v2/users/me` route, so it has no REST routes or
 * settings of its own.
 *
 * @since NEXT_VERSION
 */
class CalendarPage {

	/**
	 * User meta key that records the Pro box having been dismissed.
	 *
	 * Starts with `plume_`, so uninstall.php already removes it.
	 *
	 * @since NEXT_VERSION
	 */
	public const META_PRO_BOX_DISMISSED = 'plume_calendar_pro_box_dismissed';

	/**
	 * Register WordPress hooks.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register(): void {
		\add_action( 'init', [ self::class, 'register_meta' ] );
	}

	/**
	 * Register the Pro box dismissal as user meta that core's REST users route accepts.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_meta(): void {
		\register_meta(
			'user',
			self::META_PRO_BOX_DISMISSED,
			[
				'type'              => 'boolean',
				'single'            => true,
				'default'           => false,
				'show_in_rest'      => true,
				'sanitize_callback' => 'rest_sanitize_boolean',
				'auth_callback'     => [ self::class, 'can_write_dismissal' ],
			]
		);
	}

	/**
	 * Whether the current user may write the dismissal for a user.
	 *
	 * Core's users route has already checked `edit_user` for the request. This
	 * repeats the check so the meta cannot be written by any other path for a
	 * user the current user may not edit.
	 *
	 * @since NEXT_VERSION
	 * @param bool   $allowed   Whether the meta is already allowed (unused).
	 * @param string $meta_key  Meta key (unused).
	 * @param int    $object_id User the meta belongs to.
	 * @return bool
	 */
	public static function can_write_dismissal( $allowed, $meta_key, $object_id ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Fixed signature of the auth_callback filter.
		return \current_user_can( 'edit_user', (int) $object_id );
	}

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
	 * `calendar` is nested so its integer, boolean and null survive: wp_localize_script()
	 * casts top-level scalars to strings. It carries:
	 * - `userId` and `canEditOthers`, so the screen lists only the user's own posts when
	 *   they may not edit other people's.
	 * - `writeUrl`, the Generator screen, or '' unless the user may edit posts, the
	 *   generator module is on and the user may schedule (the Generator's own test).
	 *   Without it the screen offers no "Write a post" links.
	 * - `canMove`, whether the user may move posts: the same "may publish posts" test as
	 *   `writeUrl`. Without it the screen offers no drag and no "Change date" popover. Core
	 *   still checks `edit_post` and `publish_posts` on every write.
	 * - `minLeadMinutes`, how far ahead a scheduled time must be (the Generator's own rule,
	 *   ScheduleDate::MIN_LEAD_SECONDS), so the screen applies one number, not a copy.
	 * - `suggest`, `{ estimatedCredits, connected }` for the "Suggest posts" button, or null when the user may not
	 *   use it (the same test as `writeUrl`). 0 credits means the site uses its own key or, when `connected`
	 *   is true, a provider connected in WordPress.
	 * - `proBox`, `{ upgradeUrl }` only for an administrator on the free plan who has not
	 *   dismissed it, else null. Administrators only because the Upgrade screen needs
	 *   `manage_options`; the plan test is the one that lists the Upgrade menu entry.
	 *
	 * - `proposals`, `{ activityUrl }` when the screen should show what background runs propose to schedule, else
	 *   null. It is set only while the review inbox is on and in use (a skill can run in the background, or a run
	 *   has been stored) and for a user who may edit and schedule posts. It is a switch for the screen and nothing
	 *   more: every inbox route checks the person again. `activityUrl` is where a proposal is reviewed in full.
	 *
	 * `websiteUrl` and `settingsUrl` sit at the top level because the out-of-credits notice
	 * (shared with the Generator) reads them there.
	 *
	 * @since NEXT_VERSION
	 * @return array{nonce: string, adminUrl: string, websiteUrl: string, settingsUrl: string, calendar: array{userId: int, canEditOthers: bool, writeUrl: string, canMove: bool, minLeadMinutes: int, suggest: array{estimatedCredits: int, connected: bool}|null, proBox: array{upgradeUrl: string}|null, proposals: array{activityUrl: string}|null}}
	 */
	public static function data(): array {
		$user_id = \get_current_user_id();

		return [
			'nonce'       => \wp_create_nonce( 'wp_rest' ),
			'adminUrl'    => \esc_url_raw( \admin_url() ),
			'websiteUrl'  => PLUME_WEBSITE_URL,
			'settingsUrl' => AdminMenu::settings_url(),
			'calendar'    => [
				'userId'         => $user_id,
				'canEditOthers'  => \current_user_can( 'edit_others_posts' ),
				'writeUrl'       => self::write_url(),
				'canMove'        => GeneratorModule::can_schedule(),
				'minLeadMinutes' => intdiv( ScheduleDate::MIN_LEAD_SECONDS, 60 ),
				'suggest'        => CalendarSuggestionsRestController::allowed()
					? [
						'estimatedCredits' => CalendarSuggestionsRestController::estimated_credits(),
						'connected'        => CalendarSuggestionsRestController::writes_through_connected_provider(),
					]
					: null,
				'proBox'         => self::pro_box( $user_id ),
				'proposals'      => self::proposals(),
			],
		];
	}

	/**
	 * Data for showing proposed posts, or null when the screen must not ask for them.
	 *
	 * @since NEXT_VERSION
	 * @return array{activityUrl: string}|null
	 */
	private static function proposals(): ?array {
		if ( ! \current_user_can( 'edit_posts' ) || ! GeneratorModule::can_schedule() || ! Inbox::listed() ) {
			return null;
		}

		return [ 'activityUrl' => \esc_url_raw( \admin_url( 'admin.php?page=plume-activity' ) ) ];
	}

	/**
	 * The Generator URL for "Write a post", or '' when it must not be offered.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	private static function write_url(): string {
		$allowed = \current_user_can( 'edit_posts' )
			&& ( new ModuleRegistry() )->is_enabled( 'generator' )
			&& GeneratorModule::can_schedule();

		return $allowed ? \esc_url_raw( \admin_url( 'admin.php?page=plume-generator' ) ) : '';
	}

	/**
	 * Data for the Pro box, or null when the current user must not see it.
	 *
	 * "Free" is the site tier slug `free`; `pro_managed` and `pro_byok` are paid. An
	 * unknown or unverified paid tier already resolves to `free` in
	 * TierManager::get_user_tier().
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id Current user.
	 * @return array{upgradeUrl: string}|null
	 */
	private static function pro_box( int $user_id ): ?array {
		if (
			! \current_user_can( 'manage_options' )
			|| 'free' !== TierManager::get_user_tier()
			|| \get_user_meta( $user_id, self::META_PRO_BOX_DISMISSED, true )
		) {
			return null;
		}

		return [ 'upgradeUrl' => \esc_url_raw( \admin_url( 'admin.php?page=plume-upgrade' ) ) ];
	}
}
