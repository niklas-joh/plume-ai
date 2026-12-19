<?php
/**
 * The Plan my week page.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Admin;

use Plume\Extension\Api;
use Plume\Pro\Licensing\Freemius;
use Plume\Pro\Skills\PlanMyWeek;
use Plume\Pro\Skills\PlanMyWeekSchedule;
use Plume\Pro\Skills\PlanMyWeekSettings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A small page under the Plume menu: a switch, how many posts a week, the day and time of the weekly run, and a "Plan now" button.
 *
 * Plain WordPress form markup and `admin-post.php`, so there is no script to build. Every handler
 * checks the person's capability first, then the nonce, then cleans each field it reads. The person
 * a run acts as is always the logged in person, never a field of the form.
 *
 * @since 2.5.0
 */
final class PlanMyWeekPage {

	/**
	 * Page slug, under the Plume menu.
	 *
	 * @since 2.5.0
	 */
	public const SLUG = 'plume-plan-week';

	/**
	 * The `admin-post.php` action that saves the settings.
	 *
	 * @since 2.5.0
	 */
	public const ACTION_SAVE = 'plume_pro_plan_week_save';

	/**
	 * The `admin-post.php` action behind the "Plan now" button.
	 *
	 * @since 2.5.0
	 */
	public const ACTION_NOW = 'plume_pro_plan_week_now';

	/**
	 * Hook the menu entry and the two form handlers.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_menu', [ self::class, 'add_menu' ], 20 );
		add_action( 'admin_post_' . self::ACTION_SAVE, [ self::class, 'handle_save' ] );
		add_action( 'admin_post_' . self::ACTION_NOW, [ self::class, 'handle_now' ] );
	}

	/**
	 * Add the page under the Plume menu.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function add_menu(): void {
		add_submenu_page(
			Freemius::PARENT_MENU,
			__( 'Plan my week', 'plume-pro' ),
			__( 'Plan my week', 'plume-pro' ),
			'manage_options',
			self::SLUG,
			[ self::class, 'render' ]
		);
	}

	/**
	 * Save the switch, the number of posts and the day and time of the weekly run.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function handle_save(): void {
		self::guard( self::ACTION_SAVE );

		$want_on  = isset( $_POST['enabled'] ) && is_string( $_POST['enabled'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['enabled'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard().
		$per_week = isset( $_POST['per_week'] ) ? absint( wp_unslash( $_POST['per_week'] ) ) : PlanMyWeekSettings::DEFAULT_PER_WEEK; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked in guard(); cleaned by absint().
		$user_id  = get_current_user_id();
		$result   = 'saved';

		PlanMyWeekSettings::set_per_week( $per_week );

		// A field that is missing or is not a number leaves the saved day or time as it was.
		$day  = self::posted_whole_number( 'day' );
		$hour = self::posted_whole_number( 'hour' );
		if ( null !== $day ) {
			PlanMyWeekSettings::set_day( $day );
		}
		if ( null !== $hour ) {
			PlanMyWeekSettings::set_hour( $hour );
		}

		if ( $want_on && ! PlanMyWeekSettings::enabled() ) {
			if ( user_can( $user_id, 'publish_posts' ) ) {
				PlanMyWeekSettings::set_enabled( true, $user_id );
			} else {
				$result = 'forbidden';
			}
		} elseif ( ! $want_on && PlanMyWeekSettings::enabled() ) {
			PlanMyWeekSettings::set_enabled( false, 0 );
		}

		PlanMyWeekSchedule::arm();
		self::back( $result );
	}

	/**
	 * Start a run, as the person who pressed a button.
	 *
	 * Plan overnight (the default, and what anything unexpected means) lets the run wait for batch results at
	 * half the credits. Plan now asks for every answer straight away. A plan that is already under way is refused
	 * here, whatever the page showed.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function handle_now(): void {
		self::guard( self::ACTION_NOW );

		if ( PlanMyWeek::is_planning() ) {
			self::back( 'busy' );
		}

		$when = isset( $_POST['when'] ) && is_string( $_POST['when'] ) ? sanitize_key( wp_unslash( $_POST['when'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard().
		$sync = 'now' === ( in_array( $when, [ 'overnight', 'now' ], true ) ? $when : 'overnight' );

		$run = PlanMyWeekSchedule::start_run( true, get_current_user_id(), $sync );
		if ( is_wp_error( $run ) ) {
			self::back( 'refused' );
		}

		self::back( ! $sync && Api::supports( 'background.batch' ) ? 'started_overnight' : 'started' );
	}

	/**
	 * Draw the page.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$enabled  = PlanMyWeekSettings::enabled();
		$per_week = PlanMyWeekSettings::per_week();
		$paused   = PlanMyWeekSettings::paused();
		$batch    = Api::supports( 'background.batch' );
		$planning = PlanMyWeek::is_planning();
		$day      = PlanMyWeekSettings::day();
		$hour     = PlanMyWeekSettings::hour();
		$next     = $enabled ? wp_next_scheduled( PlanMyWeekSchedule::HOOK ) : false;
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Plan my week', 'plume-pro' ); ?></h1>
			<?php self::render_notice(); ?>
			<p><?php echo esc_html__( 'Every week, on the day and at the time you choose below, or soon after, Plume looks at the coming week of your calendar, finds the free days and writes a post for each one. Each post waits in your review inbox, so nothing is scheduled or published until you approve it.', 'plume-pro' ); ?></p>
			<?php if ( '' !== $paused ) : ?>
				<div class="notice notice-warning inline"><p><?php echo esc_html( $paused ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_SAVE ); ?>" />
				<?php wp_nonce_field( self::ACTION_SAVE ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php echo esc_html__( 'Plan my week', 'plume-pro' ); ?></th>
						<td>
							<label for="plume-pro-plan-week-enabled">
								<input type="checkbox" id="plume-pro-plan-week-enabled" name="enabled" value="1" <?php checked( $enabled ); ?> />
								<?php echo esc_html__( 'Plan a week of posts automatically', 'plume-pro' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Plan on', 'plume-pro' ); ?></th>
						<td>
							<label for="plume-pro-plan-week-day" class="screen-reader-text"><?php echo esc_html__( 'Day of the week', 'plume-pro' ); ?></label>
							<select id="plume-pro-plan-week-day" name="day">
								<?php foreach ( range( 0, 6 ) as $option ) : ?>
									<option value="<?php echo esc_attr( (string) $option ); ?>" <?php selected( $day, $option ); ?>><?php echo esc_html( self::day_label( $option ) ); ?></option>
								<?php endforeach; ?>
							</select>
							<label for="plume-pro-plan-week-hour" class="screen-reader-text"><?php echo esc_html__( 'Time of day', 'plume-pro' ); ?></label>
							<select id="plume-pro-plan-week-hour" name="hour">
								<?php foreach ( range( 0, 23 ) as $option ) : ?>
									<option value="<?php echo esc_attr( (string) $option ); ?>" <?php selected( $hour, $option ); ?>><?php echo esc_html( self::hour_label( $option ) ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php echo esc_html( sprintf( /* translators: %s: the site's time zone, for example Europe/Luxembourg. */ __( 'On your site\'s clock (%s). Plume plans the seven days that start two days after it runs.', 'plume-pro' ), wp_timezone_string() ) ); ?></p>
							<?php if ( false !== $next ) : ?>
								<p class="description"><?php echo esc_html( sprintf( /* translators: %s: the date and time of the next planned run. */ __( 'Next plan: %s, or soon after.', 'plume-pro' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $next ) ) ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="plume-pro-plan-week-per-week"><?php echo esc_html__( 'Posts per week', 'plume-pro' ); ?></label></th>
						<td>
							<input type="number" id="plume-pro-plan-week-per-week" name="per_week" class="small-text" min="1" max="<?php echo esc_attr( (string) PlanMyWeekSettings::MAX_PER_WEEK ); ?>" step="1" value="<?php echo esc_attr( (string) $per_week ); ?>" />
							<p class="description"><?php echo esc_html( sprintf( /* translators: %d: the most posts a week. */ __( 'From 1 to %d. Plume uses the free days on your calendar.', 'plume-pro' ), PlanMyWeekSettings::MAX_PER_WEEK ) ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save changes', 'plume-pro' ) ); ?>
			</form>

			<h2><?php echo esc_html__( 'Plan this week', 'plume-pro' ); ?></h2>
			<?php if ( $planning ) : ?>
				<p><?php echo esc_html__( 'A plan may already be under way. See Activity for its progress. If it was stopped, you can plan again within two hours.', 'plume-pro' ); ?></p>
			<?php else : ?>
				<p><?php echo esc_html__( 'Plan the coming week once, outside the weekly schedule. The posts appear in your review inbox.', 'plume-pro' ); ?></p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_NOW ); ?>" />
				<?php wp_nonce_field( self::ACTION_NOW ); ?>
				<?php $off = ! $enabled || $planning ? ' disabled="disabled"' : ''; ?>
				<?php if ( $batch ) : ?>
					<button type="submit" name="when" value="overnight" class="button button-primary"<?php echo $off; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A fixed attribute chosen above. ?>><?php echo esc_html__( 'Plan overnight (recommended)', 'plume-pro' ); ?></button>
					<button type="submit" name="when" value="now" class="button"<?php echo $off; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A fixed attribute chosen above. ?>><?php echo esc_html__( 'Plan now', 'plume-pro' ); ?></button>
					<p class="description"><?php echo esc_html__( 'Overnight starts straight away and runs in the background. It uses less of your included allowance and usually finishes within a few hours. Plan now waits for the answers, takes a few minutes and uses more of your allowance. Sites that use their own AI key always plan straight away.', 'plume-pro' ); ?></p>
				<?php else : ?>
					<button type="submit" name="when" value="now" class="button"<?php echo $off; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A fixed attribute chosen above. ?>><?php echo esc_html__( 'Plan now', 'plume-pro' ); ?></button>
					<p class="description"><?php echo esc_html__( 'It takes a few minutes, and the posts appear in your review inbox.', 'plume-pro' ); ?></p>
				<?php endif; ?>
				<?php if ( ! $enabled ) : ?>
					<p class="description"><?php echo esc_html__( 'Switch Plan my week on first.', 'plume-pro' ); ?></p>
				<?php endif; ?>
			</form>

			<p>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=plume-activity' ) ); ?>"><?php echo esc_html__( 'See what Plume has planned in Activity', 'plume-pro' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * A day of the week as a word in the site's language.
	 *
	 * A fixed midday in UTC is shown in UTC, so no time zone can move it to a neighbouring day.
	 *
	 * @since NEXT_VERSION
	 * @param int $day 0 (Sunday) to 6 (Saturday).
	 * @return string
	 */
	private static function day_label( int $day ): string {
		// 4 January 1970 was a Sunday.
		return wp_date( 'l', ( 3 + $day ) * DAY_IN_SECONDS + 12 * HOUR_IN_SECONDS, new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * An hour of the day, written the way the site writes times, for example 18:00 or 6 pm.
	 *
	 * @since NEXT_VERSION
	 * @param int $hour 0 to 23.
	 * @return string
	 */
	private static function hour_label( int $hour ): string {
		return wp_date( (string) get_option( 'time_format', 'H:i' ), $hour * HOUR_IN_SECONDS, new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * A whole number from the form, or null when the field is missing or is not a number.
	 *
	 * The caller has already checked the person and the nonce, in guard().
	 *
	 * @since NEXT_VERSION
	 * @param string $field Name of the form field.
	 * @return int|null
	 */
	private static function posted_whole_number( string $field ): ?int {
		$raw = isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard().

		return 1 === preg_match( '/^\d{1,3}$/', $raw ) ? absint( $raw ) : null;
	}

	/**
	 * Print the notice for the last action, chosen from a fixed list.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	private static function render_notice(): void {
		$notices = [
			'saved'             => [ 'success', __( 'Saved.', 'plume-pro' ) ],
			'started'           => [ 'success', __( 'Planning has started. See Activity for the result.', 'plume-pro' ) ],
			'started_overnight' => [ 'success', __( 'Planning has started. If it runs in the background it usually finishes within a few hours. You will see a notice here when it is done, and Activity shows its progress and anything that stops it.', 'plume-pro' ) ],
			'busy'              => [ 'warning', __( 'A plan may already be under way. See Activity for its progress.', 'plume-pro' ) ],
			'refused'           => [ 'error', __( 'Planning could not start. Check that Plan my week is switched on, that your Plume Pro licence is active and that you can publish posts.', 'plume-pro' ) ],
			'forbidden'         => [ 'error', __( 'Only someone who can publish posts can switch Plan my week on.', 'plume-pro' ) ],
		];

		$key = isset( $_GET['plan_week'] ) ? sanitize_key( wp_unslash( (string) $_GET['plan_week'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Chooses a fixed message, changes nothing.
		if ( ! isset( $notices[ $key ] ) ) {
			return;
		}
		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $notices[ $key ][0] ),
			esc_html( $notices[ $key ][1] )
		);
	}

	/**
	 * Refuse anyone who may not manage the site, then refuse a request without its nonce.
	 *
	 * @since 2.5.0
	 * @param string $action The nonce action.
	 * @return void
	 */
	private static function guard( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to use Plan my week.', 'plume-pro' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( $action );
	}

	/**
	 * Go back to the page with a notice.
	 *
	 * @since 2.5.0
	 * @param string $result One of the keys of render_notice().
	 * @return void
	 */
	private static function back( string $result ): void {
		wp_safe_redirect( add_query_arg( 'plan_week', $result, admin_url( 'admin.php?page=' . self::SLUG ) ) );
		exit;
	}
}
