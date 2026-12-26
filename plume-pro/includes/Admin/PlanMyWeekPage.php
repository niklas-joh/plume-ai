<?php
/**
 * The Plan my week page.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Admin;

use Plume\Extension\Api;
use Plume\Extension\BackgroundText;
use Plume\Pro\Licensing\Freemius;
use Plume\Pro\Runs\RunEngine;
use Plume\Pro\Runs\RunPresenter;
use Plume\Pro\Skills\PlanMyWeek;
use Plume\Pro\Skills\PlanMyWeekSchedule;
use Plume\Pro\Skills\PlanMyWeekSettings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Plan my week tab of the Calendar: plan the coming week once, or have it planned every week.
 *
 * Plain WordPress form markup and `admin-post.php`, so there is no script to build. It is one form, so a button
 * always acts on what is on screen. The handler checks the person's capability first, then the nonce, then cleans
 * each field it reads. The person a run acts as is always the logged in person, never a field of the form.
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
	 * The `admin-post.php` action behind every button of the form.
	 *
	 * @since 2.5.0
	 */
	public const ACTION_SAVE = 'plume_pro_plan_week_save';

	/**
	 * Hook the page and its form handler.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_menu', [ self::class, 'add_menu' ], 20 );
		add_action( 'admin_post_' . self::ACTION_SAVE, [ self::class, 'handle_save' ] );
	}

	/**
	 * Add the page under the Plume menu. Menu::hide_unlisted() takes its entry out again, because it is a tab.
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
	 * Save what is on the form, then plan if a plan button was pressed.
	 *
	 * Plan overnight lets the run wait for batch results, which uses less of the allowance. Plan now asks for
	 * every answer straight away. Any other value only saves.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function handle_save(): void {
		self::guard( self::ACTION_SAVE );

		$user_id  = get_current_user_id();
		$weekly   = '1' === self::posted( 'enabled' );
		$when     = self::posted( 'when' );
		$plan     = in_array( $when, [ 'overnight', 'now' ], true );
		$switched = $weekly && ! PlanMyWeekSettings::enabled();

		if ( $plan || $switched ) {
			if ( PlanMyWeekSettings::charged() && '1' !== self::posted( 'seen_charge' ) ) {
				// The form was open before the charge, so this person has not been warned yet. The page does that.
				self::back( '' );
			}
			if ( ! PlanMyWeek::has_licence() ) {
				self::back( 'unlicensed' );
			}
			if ( ! user_can( $user_id, 'publish_posts' ) ) {
				self::back( 'forbidden' );
			}
			PlanMyWeekSettings::set_charged( false );
		}

		// A field that is missing or is not a number leaves what was saved as it was.
		$per_week = self::posted_whole_number( 'per_week' );
		$day      = self::posted_whole_number( 'day' );
		$hour     = self::posted_whole_number( 'hour' );
		if ( null !== $per_week ) {
			PlanMyWeekSettings::set_per_week( $per_week );
		}
		if ( null !== $day ) {
			PlanMyWeekSettings::set_day( $day );
		}
		if ( null !== $hour ) {
			PlanMyWeekSettings::set_hour( $hour );
		}
		if ( PlanMyWeekSettings::enabled() !== $weekly ) {
			PlanMyWeekSettings::set_enabled( $weekly, $weekly ? $user_id : 0 );
		}
		PlanMyWeekSchedule::arm();

		if ( ! $plan ) {
			self::back( 'saved' );
		}
		// Whatever the page showed, a second plan never starts beside one that is under way.
		if ( PlanMyWeek::is_under_way() ) {
			self::back( 'busy' );
		}
		$sync = 'now' === $when;
		if ( is_wp_error( PlanMyWeekSchedule::start_run( true, $user_id, $sync ) ) ) {
			self::back( 'refused' );
		}

		self::back( $sync || false === self::uses_allowance() ? 'started' : 'started_overnight' );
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
		$licensed = PlanMyWeek::has_licence();
		$charged  = PlanMyWeekSettings::charged();
		$paused   = PlanMyWeekSettings::paused();
		$day      = PlanMyWeekSettings::day();
		$hour     = PlanMyWeekSettings::hour();
		// An int only for an action waiting for its time.
		$next = $enabled && RunPresenter::queue_available() ? as_next_scheduled_action( PlanMyWeekSchedule::HOOK, null, RunEngine::GROUP ) : false;

		self::enqueue_assets();
		CalendarScreen::open( self::SLUG );
		self::render_notice();
		?>
		<form class="plume-plan-week<?php echo $enabled ? ' is-weekly' : ''; ?>" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_SAVE ); ?>" />
			<?php wp_nonce_field( self::ACTION_SAVE ); ?>
			<?php // The first button is the one Enter presses, and Enter in a field must only save. ?>
			<button type="submit" class="screen-reader-text" tabindex="-1" aria-hidden="true"><?php echo esc_html__( 'Save changes', 'plume-pro' ); ?></button>

			<section>
				<h2><?php echo esc_html__( 'Plan the coming week', 'plume-pro' ); ?></h2>
				<p><?php echo esc_html__( 'Plume finds the free days on your calendar and drafts a post for each one. Every draft waits for your review, so nothing is published until you say yes.', 'plume-pro' ); ?></p>
				<?php if ( $charged ) : ?>
					<input type="hidden" name="seen_charge" value="1" />
					<div class="notice notice-warning inline"><p><?php echo esc_html( PlanMyWeek::charge_notice() ); ?></p></div>
				<?php elseif ( '' !== $paused ) : ?>
					<div class="notice notice-warning inline"><p><?php echo esc_html( $paused ); ?></p></div>
				<?php endif; ?>
				<label class="plume-plan-week__label" for="plume-pro-plan-week-per-week"><?php echo esc_html__( 'Posts to draft', 'plume-pro' ); ?></label>
				<input type="number" id="plume-pro-plan-week-per-week" name="per_week" class="small-text" min="1" max="<?php echo esc_attr( (string) PlanMyWeekSettings::MAX_PER_WEEK ); ?>" step="1" required value="<?php echo esc_attr( (string) PlanMyWeekSettings::per_week() ); ?>" aria-describedby="plume-pro-plan-week-most" />
				<p id="plume-pro-plan-week-most" class="description"><?php echo esc_html( sprintf( /* translators: %d: the most posts one plan can draft. */ __( 'Up to %d each time.', 'plume-pro' ), PlanMyWeekSettings::MAX_PER_WEEK ) ); ?></p>
				<?php
				if ( ! $licensed ) {
					self::render_licence_line();
				} elseif ( PlanMyWeek::is_under_way() ) {
					echo '<p>' . esc_html__( 'A plan is under way. See Activity for its progress. If it was stopped, you can plan again within two hours.', 'plume-pro' ) . '</p>';
				} else {
					self::render_plan_buttons();
				}
				?>
			</section>

			<?php if ( $licensed || $enabled ) : ?>
				<section class="plume-plan-week__weekly">
					<h2><?php echo esc_html__( 'Do this every week', 'plume-pro' ); ?></h2>
					<label for="plume-pro-plan-week-enabled">
						<input type="checkbox" id="plume-pro-plan-week-enabled" name="enabled" value="1" <?php checked( $enabled ); ?> />
						<?php echo esc_html__( 'Plan my week automatically', 'plume-pro' ); ?>
					</label>
					<fieldset class="plume-plan-week__when">
						<legend class="plume-plan-week__label"><?php echo esc_html__( 'Plan on', 'plume-pro' ); ?></legend>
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
						<?php if ( is_int( $next ) ) : ?>
							<p class="description"><?php echo esc_html( sprintf( /* translators: %s: the date and time of the next planned run. */ __( 'Next plan: %s, or soon after.', 'plume-pro' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next ) ) ); ?></p>
						<?php endif; ?>
					</fieldset>
					<p class="plume-plan-week__save"><button type="submit" class="button"><?php echo esc_html__( 'Save changes', 'plume-pro' ); ?></button></p>
				</section>
			<?php endif; ?>
		</form>
		<?php
		CalendarScreen::close();
	}

	/**
	 * Load the page's stylesheet.
	 *
	 * @return void
	 */
	private static function enqueue_assets(): void {
		$asset_file = PLUME_PRO_DIR . 'assets/build/plan-week/index.asset.php';
		$asset      = file_exists( $asset_file ) ? require $asset_file : [ 'version' => PLUME_PRO_VERSION ];

		wp_enqueue_style( 'plume-plan-week', plugins_url( 'assets/build/plan-week/index.css', PLUME_PRO_FILE ), [], $asset['version'] );
		wp_style_add_data( 'plume-plan-week', 'rtl', 'replace' );
	}

	/**
	 * The buttons that plan the coming week once, and what each one means.
	 *
	 * Overnight only differs from Plan now where Plume's own service writes the posts, so other sites get one button.
	 *
	 * @return void
	 */
	private static function render_plan_buttons(): void {
		$uses_allowance = self::uses_allowance();
		if ( false === $uses_allowance ) {
			?>
			<p class="plume-plan-week__buttons"><button type="submit" name="when" value="overnight" class="button button-primary"><?php echo esc_html__( 'Plan now', 'plume-pro' ); ?></button></p>
			<p class="description"><?php echo esc_html__( 'This usually takes a few minutes.', 'plume-pro' ); ?></p>
			<?php
			return;
		}
		?>
		<p class="plume-plan-week__buttons">
			<button type="submit" name="when" value="overnight" class="button button-primary"><?php echo esc_html__( 'Plan overnight', 'plume-pro' ); ?></button>
			<button type="submit" name="when" value="now" class="button"><?php echo esc_html__( 'Plan now', 'plume-pro' ); ?></button>
		</p>
		<p class="description">
			<?php
			if ( $uses_allowance ) {
				echo esc_html__( 'Overnight uses less of your included allowance and is usually ready in a few hours. Plan now takes a few minutes.', 'plume-pro' );
				echo ' ' . esc_html__( 'Plans you start yourself and weekly plans share the same monthly allowance.', 'plume-pro' );
			} else {
				echo esc_html__( 'Overnight is usually ready in a few hours. Plan now takes a few minutes.', 'plume-pro' );
			}
			?>
		</p>
		<?php
	}

	/**
	 * What to do without an active licence, in place of the buttons.
	 *
	 * @return void
	 */
	private static function render_licence_line(): void {
		$url = Freemius::licence_page_url();
		?>
		<p>
			<?php echo esc_html__( 'Planning needs an active Plume Pro licence.', 'plume-pro' ); ?>
			<?php if ( '' !== $url ) : ?>
				<a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html__( 'Go to your licence', 'plume-pro' ); ?></a>
			<?php endif; ?>
		</p>
		<?php
	}

	/**
	 * Whether a plan would use the allowance that comes with Plume, or null when this Plume AI cannot say.
	 *
	 * @return bool|null
	 */
	private static function uses_allowance(): ?bool {
		if ( ! Api::supports( 'background.allowance' ) || ! method_exists( BackgroundText::class, 'uses_allowance' ) ) {
			return null;
		}
		return BackgroundText::uses_allowance();
	}

	/**
	 * A day of the week as a word in the site's language.
	 *
	 * A fixed midday in UTC is shown in UTC, so no time zone can move it to a neighbouring day.
	 *
	 * @since 2.6.0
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
	 * @since 2.6.0
	 * @param int $hour 0 to 23.
	 * @return string
	 */
	private static function hour_label( int $hour ): string {
		return wp_date( (string) get_option( 'time_format', 'H:i' ), $hour * HOUR_IN_SECONDS, new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * A cleaned text field from the form, or '' when it is missing.
	 *
	 * The caller has already checked the person and the nonce, in guard().
	 *
	 * @param string $field Name of the form field.
	 * @return string
	 */
	private static function posted( string $field ): string {
		return isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard().
	}

	/**
	 * A whole number from the form, or null when the field is missing or is not a number.
	 *
	 * @since 2.6.0
	 * @param string $field Name of the form field.
	 * @return int|null
	 */
	private static function posted_whole_number( string $field ): ?int {
		$raw = self::posted( $field );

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
			'refused'           => [ 'error', __( 'Planning could not start. Check that your Plume Pro licence is active and that you can publish posts.', 'plume-pro' ) ],
			'unlicensed'        => [ 'error', __( 'Planning needs an active Plume Pro licence.', 'plume-pro' ) ],
			'forbidden'         => [ 'error', __( 'Only someone who can publish posts can plan a week.', 'plume-pro' ) ],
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
	 * @param string $result One of the keys of render_notice(), or '' for none.
	 * @return void
	 */
	private static function back( string $result ): void {
		$page = admin_url( 'admin.php?page=' . self::SLUG );
		wp_safe_redirect( '' === $result ? $page : add_query_arg( 'plan_week', $result, $page ) );
		exit;
	}
}
