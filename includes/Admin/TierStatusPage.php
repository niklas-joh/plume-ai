<?php
/**
 * Admin page displaying the current user's licence tier and usage status.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Admin;

use Plume\Proxy\SiteRegistration;
use Plume\Telemetry\UpgradeRedirect;
use Plume\Tiers\TierConfig;
use Plume\Tiers\TierManager;
use Plume\Tiers\UsageTracker;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin page displaying the site's current plan and monthly token usage.
 *
 * Registered as the render callback for the "Upgrade" submenu page under the
 * plugin's own admin menu. Not added to the Settings menu.
 *
 * @since 1.2.0
 */
class TierStatusPage {

	private const STYLE_HOOKS = [
		'ai-mind_page_plume-upgrade',
	];

	/**
	 * Register WordPress hooks for the tier status page.
	 *
	 * @since 1.2.0
	 * @return void
	 */
	public static function register_hooks(): void {
		add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue_styles' ] );
	}

	/**
	 * Enqueue the admin stylesheet on the upgrade page only.
	 *
	 * @since 1.2.0
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public static function enqueue_styles( string $hook ): void {
		if ( ! in_array( $hook, self::STYLE_HOOKS, true ) ) {
			return;
		}
		wp_enqueue_style(
			'plume-admin-widgets',
			PLUME_URL . 'assets/admin/plume-admin-widgets.css',
			[],
			PLUME_VERSION
		);
	}

	/**
	 * Render the Plan & Usage page for administrators.
	 *
	 * @since 1.2.0
	 * @since NEXT_VERSION Adds a "Credits reset" row.
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tier  = TierManager::get_user_tier();
		$usage = UsageTracker::get_usage();

		$tier_labels = TierConfig::get_tier_labels();
		$tier_label  = $tier_labels[ $tier ] ?? TierConfig::tier_label( $tier );
		$registered  = SiteRegistration::is_registered();
		?>
		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Current plan', 'plume' ); ?></th>
					<td><strong><?php echo esc_html( $tier_label ); ?></strong></td>
				</tr>
				<tr>
				<th scope="row"><?php esc_html_e( 'Service connection', 'plume' ); ?></th>
					<td>
						<?php if ( $registered ) : ?>
							<span class="plume-status--active">&#10003; <?php esc_html_e( 'Connected', 'plume' ); ?></span>
						<?php else : ?>
							<span class="plume-status--expired"><?php esc_html_e( 'Not connected — connects automatically the first time you use an AI feature', 'plume' ); ?></span>
						<?php endif; ?>
					</td>
				</tr>
				<?php if ( null !== $usage['limit'] ) : ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Credits used this month', 'plume' ); ?></th>
					<td>
						<?php
						echo esc_html(
							number_format_i18n( $usage['used'] ) . ' / ' . number_format_i18n( $usage['limit'] )
						);
						?>
						<br>
						<progress
							class="plume-usage-meter"
							max="<?php echo esc_attr( (string) $usage['limit'] ); ?>"
							value="<?php echo esc_attr( (string) $usage['used'] ); ?>">
						</progress>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Credits remaining', 'plume' ); ?></th>
					<td><?php echo esc_html( number_format_i18n( $usage['remaining'] ?? 0 ) ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Credits reset', 'plume' ); ?></th>
					<td><?php echo esc_html( UsageTracker::format_reset_sentence() ); ?></td>
				</tr>
				<?php else : ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Credit usage', 'plume' ); ?></th>
					<td><?php esc_html_e( 'No credit limit (your API key, your cost)', 'plume' ); ?></td>
				</tr>
				<?php endif; ?>
			</table>

			<?php if ( 'free' === $tier ) : ?>
			<div class="card plume-upgrade-card">
				<h2><?php esc_html_e( 'Upgrade your plan', 'plume' ); ?></h2>
				<p><?php esc_html_e( 'Pro Managed gives you 500 credits/month on the managed service and access to more models. Alternatively, enter your own API key in Settings — free on every plan — for no credit limit, billed directly by your provider.', 'plume' ); ?></p>
				<div class="plume-upgrade-actions">
					<a href="<?php echo esc_url( UpgradeRedirect::url( 'monthly' ) ); ?>" class="button button-primary">
						<?php esc_html_e( 'Pro Managed — Monthly', 'plume' ); ?>
					</a>
					<a href="<?php echo esc_url( UpgradeRedirect::url( 'annual' ) ); ?>" class="button button-primary">
						<?php esc_html_e( 'Pro Managed — Annual', 'plume' ); ?>
					</a>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=plume-settings' ) ); ?>" class="button">
						<?php esc_html_e( 'Use your own API key', 'plume' ); ?>
					</a>
				</div>
			</div>
			<?php endif; ?>
			<?php if ( 'free' !== $tier ) : ?>
			<p>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=plume-settings' ) ); ?>">
					<?php esc_html_e( 'Manage your API keys →', 'plume' ); ?>
				</a>
			</p>
			<?php endif; ?>
		</div>
		<?php
	}
}
