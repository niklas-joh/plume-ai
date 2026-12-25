<?php
/**
 * Admin page displaying the site's plan and usage status.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Admin;

use Plume\Core\Connection;
use Plume\Core\ModuleRegistry;
use Plume\Core\OwnKeyEnding;
use Plume\Payments\ProCheckout;
use Plume\Providers\ProviderFactory;
use Plume\Settings\ProviderSettings;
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
 * The plan, connection and licence sections of the "Plan and usage" screen.
 *
 * @since 1.2.0
 * @since 2.6.0 Part of "Plan and usage" instead of a page of its own.
 */
class TierStatusPage {

	/**
	 * End of the "Plan and usage" page's hook suffix. WordPress builds the prefix from
	 * the (translated) parent menu title, so only the slug part is stable.
	 */
	private const HOOK_SUFFIX = '_page_plume-usage';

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
	 * Enqueue the usage stylesheet on "Plan and usage" only.
	 *
	 * Only the stylesheet: these sections are rendered in PHP. It is asked for
	 * here as well as by the Usage module, which may be off.
	 *
	 * @since 1.2.0
	 * @since 2.3.0 Matches the hook by page slug; enqueues the shared admin stylesheet.
	 * @since NEXT_VERSION Enqueues the usage stylesheet instead.
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public static function enqueue_styles( string $hook ): void {
		if ( ! str_ends_with( $hook, self::HOOK_SUFFIX ) ) {
			return;
		}
		ScreenAssets::enqueue_style( 'usage' );
	}

	/**
	 * Print the plan sections for administrators.
	 *
	 * No `.wrap`: as on the React screens, core notices then stay above the
	 * header instead of being moved under the first `.wrap h1`. The header and the
	 * credit rows are printed only while the Usage module is off; otherwise the
	 * usage screen above shows them.
	 *
	 * @since 1.2.0
	 * @since 2.3.0 Uses the shared page header and screen layout, and adds a "Credits reset" row.
	 * @since 2.4.0 Shows what this month produced on this site under the credits meter.
	 * @since 2.4.0 Offers Plume Pro, through Freemius, in place of the two Pro Managed checkout buttons.
	 * @since 2.5.0 Adds the "Already bought Plume Pro?" card.
	 * @since 2.6.0 Renamed from render(); the upgrade card follows the plan and the connection is offered.
	 * @since NEXT_VERSION On the WordPress AI provider route it says so and shows no credit rows,
	 *                     and a site waiting for a choice of connection is sent to make it.
	 * @since NEXT_VERSION Offers Claude through WordPress in place of an own key where new keys are
	 *                     not taken, and says Plume Pro will need a newer WordPress on an old one.
	 * @return void
	 */
	public static function render_sections(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tier       = TierManager::get_user_tier();
		$has_screen = ( new ModuleRegistry() )->is_enabled( 'usage' );
		$pro_active = LicencePanel::pro_is_active();
		$connected  = ( new ProviderFactory( new ProviderSettings() ) )->uses_connected_provider();

		// The allowance is Plume credits, so it does nothing for text that goes another way.
		$allowance_note = Connection::CONNECTED === Connection::get() || Connection::writes_own_route() || Connection::must_choose()
			? __( 'The larger allowance applies when Plume uses Plume credits. Plan my week works with either.', 'plume' )
			: '';

		$ending = OwnKeyEnding::for_credit_actions();

		$tier_labels = TierConfig::get_tier_labels();
		$tier_label  = $tier_labels[ $tier ] ?? TierConfig::tier_label( $tier );
		?>
		<div id="plume-upgrade" class="plume-page">
			<div class="plume-screen plume-screen--page plume-upgrade">
				<?php
				if ( ! $has_screen ) {
					PageHeader::render(
						get_admin_page_title(),
						__( 'Your plan, credits and connection to the Plume service.', 'plume' )
					);
				}
				?>
				<div class="plume-screen__body">
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Current plan', 'plume' ); ?></th>
							<td><strong><?php echo esc_html( $tier_label ); ?></strong></td>
						</tr>
					</table>

					<?php if ( 'free' === $tier && ! $pro_active ) : ?>
					<div class="card plume-upgrade-card">
						<h2><?php esc_html_e( 'Upgrade your plan', 'plume' ); ?></h2>
						<p><?php esc_html_e( 'Plume Pro adds a calendar for your posts, Plan my week, which drafts posts for your free days and waits for your approval, and a larger monthly allowance.', 'plume' ); ?> <?php echo esc_html( $ending['useConnector'] ? __( 'Plume AI stays free either way, and your own Claude account, connected in WordPress, uses no Plume credits.', 'plume' ) : __( 'Plume AI stays free either way, and your own API key has no credit limit.', 'plume' ) ); ?></p>
						<?php if ( '' !== $allowance_note ) : ?>
						<p><?php echo esc_html( $allowance_note ); ?></p>
						<?php endif; ?>
						<div class="plume-upgrade-actions">
							<?php if ( '' !== $ending['needsUpdate'] ) : ?>
							<span>
								<?php
								printf(
									/* translators: 1: WordPress version, e.g. "7.0". 2: Plume version, e.g. "3.0". */
									esc_html__( 'Plume Pro will require WordPress %1$s from version %2$s, which is still to come.', 'plume' ),
									esc_html( OwnKeyEnding::MINIMUM_WP ),
									esc_html( OwnKeyEnding::VERSION )
								);
								?>
							</span>
							<?php elseif ( ProCheckout::is_enabled() ) : ?>
							<a href="<?php echo esc_url( UpgradeRedirect::url( 'pro' ) ); ?>" class="button button-primary">
								<?php esc_html_e( 'Get Plume Pro', 'plume' ); ?>
							</a>
							<?php endif; ?>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=plume-settings' ) ); ?>" class="button">
								<?php
								echo esc_html(
									$ending['useConnector']
										? __( 'Use your own Claude account', 'plume' )
										: __( 'Use your own API key', 'plume' )
								);
								?>
							</a>
						</div>
					</div>
					<?php endif; ?>

					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Service connection', 'plume' ); ?></th>
							<td>
								<?php if ( Connection::must_choose() ) : ?>
									<span class="plume-status--expired"><?php esc_html_e( 'Waiting for a choice of connection', 'plume' ); ?></span>
									<p>
										<a href="<?php echo esc_url( admin_url( 'admin.php?page=plume' ) ); ?>">
											<?php esc_html_e( 'Choose how Plume connects', 'plume' ); ?>
										</a>
									</p>
								<?php elseif ( $connected ) : ?>
									<span class="plume-status--active">&#10003; <?php esc_html_e( 'Using Claude through your WordPress connection. Anthropic bills you, and no Plume credits are used.', 'plume' ); ?></span>
									<p>
										<a href="<?php echo esc_url( admin_url( 'admin.php?page=plume-settings' ) ); ?>">
											<?php esc_html_e( 'Change how Plume connects', 'plume' ); ?>
										</a>
									</p>
								<?php elseif ( Connection::CONNECTED === Connection::get() ) : ?>
									<span class="plume-status--active">&#10003; <?php esc_html_e( 'Using your own API key or Ollama, as set up in Settings. No Plume credits are used.', 'plume' ); ?></span>
								<?php elseif ( SiteRegistration::is_registered() ) : ?>
									<span class="plume-status--active">&#10003; <?php esc_html_e( 'Connected', 'plume' ); ?></span>
								<?php else : ?>
									<span class="plume-status--expired"><?php esc_html_e( 'Not connected yet', 'plume' ); ?></span>
									<?php if ( '' === Connection::get() ) : ?>
										<p>
											<a class="plume-upgrade-connect" href="<?php echo esc_url( admin_url( 'admin.php?page=plume&connect=1' ) ); ?>">
												<?php
												// A bought licence can only be linked once the site is connected.
												echo esc_html(
													$pro_active
														? __( 'Choose Plume credits to use your Plume Pro allowance', 'plume' )
														: __( 'Connect to Plume', 'plume' )
												);
												?>
											</a>
										</p>
									<?php endif; ?>
								<?php endif; ?>
							</td>
						</tr>
						<?php
						if ( ! $has_screen && ! $connected ) {
							self::render_credit_rows();
						}
						?>
					</table>

					<?php if ( 'free' !== $tier ) : ?>
					<p>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=plume-settings' ) ); ?>">
							<?php esc_html_e( 'Manage your API keys →', 'plume' ); ?>
						</a>
					</p>
					<?php endif; ?>
					<?php if ( $pro_active && '' !== $allowance_note ) : ?>
					<p>
						<?php echo esc_html( $allowance_note ); ?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=plume-settings' ) ); ?>">
							<?php esc_html_e( 'Switch to Plume credits to use the larger allowance', 'plume' ); ?>
						</a>
					</p>
					<?php endif; ?>
					<?php LicencePanel::render(); ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Print the credit rows of the plan table.
	 *
	 * @since 2.6.0
	 * @return void
	 */
	private static function render_credit_rows(): void {
		$usage = UsageTracker::get_usage();
		if ( null === $usage['limit'] ) :
			?>
			<tr>
				<th scope="row"><?php esc_html_e( 'Credit usage', 'plume' ); ?></th>
				<td><?php esc_html_e( 'No credit limit (your API key, your cost)', 'plume' ); ?></td>
			</tr>
			<?php
			return;
		endif;
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Credits used this month', 'plume' ); ?></th>
			<td>
				<?php echo esc_html( number_format_i18n( $usage['used'] ) . ' / ' . number_format_i18n( $usage['limit'] ) ); ?>
				<?php CreditMeter::render( (int) $usage['used'], (int) $usage['limit'] ); ?>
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
		<?php
	}
}
