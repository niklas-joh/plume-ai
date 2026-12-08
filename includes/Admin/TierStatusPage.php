<?php
/**
 * Admin page displaying the site's plan and usage status.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Admin;

use Plume\Payments\ProCheckout;
use Plume\Proxy\SiteRegistration;
use Plume\Telemetry\UpgradeRedirect;
use Plume\Tiers\TierConfig;
use Plume\Tiers\TierManager;
use Plume\Tiers\UsageBreakdown;
use Plume\Tiers\UsageBreakdownFormatter;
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

	/**
	 * End of the Upgrade page's hook suffix. WordPress builds the prefix from
	 * the (translated) parent menu title, so only the slug part is stable.
	 */
	private const HOOK_SUFFIX = '_page_plume-upgrade';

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
	 * Enqueue the shared admin stylesheet on the upgrade page only.
	 *
	 * Only the stylesheet: the page is rendered in PHP, so the admin script
	 * bundle is not needed.
	 *
	 * @since 1.2.0
	 * @since 2.3.0 Matches the hook by page slug; enqueues the shared admin stylesheet.
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public static function enqueue_styles( string $hook ): void {
		if ( ! str_ends_with( $hook, self::HOOK_SUFFIX ) ) {
			return;
		}
		$asset_file = PLUME_DIR . 'assets/admin/index.asset.php';
		$asset      = file_exists( $asset_file )
			? require $asset_file
			: [ 'version' => PLUME_VERSION ];

		wp_enqueue_style(
			'plume-admin',
			PLUME_URL . 'assets/admin/index.css',
			[],
			$asset['version']
		);
	}

	/**
	 * Render the Plan & Usage page for administrators.
	 *
	 * No `.wrap`: as on the React screens, core notices then stay above the
	 * header instead of being moved under the first `.wrap h1`.
	 *
	 * @since 1.2.0
	 * @since 2.3.0 Uses the shared page header and screen layout, and adds a "Credits reset" row.
	 * @since NEXT_VERSION Shows what this month produced on this site under the credits meter.
	 * @since NEXT_VERSION Offers the Plume Pro add-on once its checkout link is on.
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
		<div id="plume-upgrade" class="plume-page">
			<div class="plume-screen plume-screen--page plume-upgrade">
				<?php
				PageHeader::render(
					get_admin_page_title(),
					__( 'Your plan, credits and connection to the Plume service.', 'plume' )
				);
				?>
				<div class="plume-screen__body">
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
								<?php
								// Cache only: the page must not wait on the Worker.
								$produced = UsageBreakdownFormatter::format_produced_line( UsageBreakdown::get_cached() );
								if ( '' !== $produced ) :
									?>
									<p class="description"><?php echo esc_html( $produced ); ?></p>
								<?php endif; ?>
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
					<?php if ( ProCheckout::is_enabled() ) : ?>
					<div class="card plume-upgrade-card plume-upgrade-card--pro">
						<h2><?php esc_html_e( 'Plume Pro add-on', 'plume' ); ?></h2>
						<p><?php esc_html_e( 'Plume Pro is a separate plugin that you install next to Plume AI. After you buy it, your licence and the download arrive by email, and Plume Pro then updates itself. Everything in Plume AI stays free and keeps working either way.', 'plume' ); ?></p>
						<div class="plume-upgrade-actions">
							<a href="<?php echo esc_url( UpgradeRedirect::url( 'pro' ) ); ?>" class="button">
								<?php esc_html_e( 'Get Plume Pro', 'plume' ); ?>
							</a>
						</div>
					</div>
					<?php endif; ?>
					<?php endif; ?>
					<?php if ( 'free' !== $tier ) : ?>
					<p>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=plume-settings' ) ); ?>">
							<?php esc_html_e( 'Manage your API keys →', 'plume' ); ?>
						</a>
					</p>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}
}
