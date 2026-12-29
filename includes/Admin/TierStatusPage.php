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
 * The plan, connection and licence sections of Plan and usage, a tab in Settings.
 *
 * @since 1.2.0
 * @since 2.6.0 Part of "Plan and usage" instead of a page of its own.
 */
class TierStatusPage {

	/**
	 * Print the plan sections for administrators.
	 *
	 * The credit rows are printed only while the Usage module is off; otherwise the
	 * usage figures above show them.
	 *
	 * @since 1.2.0
	 * @since 2.3.0 Uses the shared page header and screen layout, and adds a "Credits reset" row.
	 * @since 2.4.0 Shows what this month produced on this site under the credits meter.
	 * @since 2.4.0 Offers Plume Pro, through Freemius, in place of the two Pro Managed checkout buttons.
	 * @since 2.5.0 Adds the "Already bought Plume Pro?" card.
	 * @since 2.6.0 Renamed from render(); the upgrade card follows the plan and the connection is offered.
	 * @since 2.7.0 On the WordPress AI provider route it says so and shows no credit rows,
	 *                     and a site waiting for a choice of connection is sent to make it.
	 * @since 2.7.0 Offers Claude through WordPress in place of an own key where new keys are
	 *                     not taken, and says Plume Pro will need a newer WordPress on an old one.
	 * @since NEXT_VERSION Part of Settings, so without a header and the link to the API keys.
	 * @since NEXT_VERSION The upgrade card shows the set-up of a site: a new one, or a new look for one
	 *                     that has pages.
	 * @return void
	 */
	public static function render_sections(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tier       = TierManager::get_user_tier();
		$has_usage  = ( new ModuleRegistry() )->is_enabled( 'usage' );
		$pro_active = LicencePanel::pro_is_active();
		$connected  = ( new ProviderFactory( new ProviderSettings() ) )->uses_connected_provider();

		// The allowance is Plume credits, so it does nothing for text that goes another way.
		$allowance_note = Connection::CONNECTED === Connection::get() || Connection::writes_own_route() || Connection::must_choose()
			? __( 'The larger allowance applies when Plume uses Plume credits.', 'plume' )
			: '';
		if ( Connection::writes_own_route() && 'ollama' === ProviderFactory::default_slug() ) {
			$allowance_note .= ' ' . __( 'A new look and a new site cannot be written with Ollama.', 'plume' );
		}

		$ending = OwnKeyEnding::for_credit_actions();

		$tier_labels = TierConfig::get_tier_labels();
		$tier_label  = $tier_labels[ $tier ] ?? TierConfig::tier_label( $tier );
		?>
		<div class="plume-upgrade">
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Current plan', 'plume' ); ?></th>
					<td><strong><?php echo esc_html( $tier_label ); ?></strong></td>
				</tr>
			</table>

			<?php if ( 'free' === $tier && ! $pro_active ) : ?>
			<div class="card plume-upgrade-card">
				<h2><?php esc_html_e( 'Upgrade your plan', 'plume' ); ?></h2>
				<div class="plume-upgrade-feature">
					<img src="<?php echo esc_url( PLUME_URL . 'assets/samples/site-setup.webp' ); ?>" alt="<?php echo esc_attr__( 'A café homepage before and after: plain text with a small photo, then the new version with a large photo, a headline and a button to book a table.', 'plume' ); ?>" width="560" height="315">
					<p><strong><?php esc_html_e( 'Give your site a new look', 'plume' ); ?></strong><br><?php esc_html_e( 'Compare it with today’s pages, publish it in one go, and put everything back with one press.', 'plume' ); ?></p>
					<p class="plume-upgrade-limits"><?php esc_html_e( 'Up to eight pages, once per site. Not for Elementor, Divi or other page builders.', 'plume' ); ?></p>
				</div>
				<div class="plume-upgrade-feature">
					<p><strong><?php esc_html_e( 'Moved, or changed your number?', 'plume' ); ?></strong><br><?php esc_html_e( 'Say it once, check each change, and put everything back with one press.', 'plume' ); ?></p>
					<p class="plume-upgrade-limits"><?php esc_html_e( 'Page builder pages, classic menus and theme settings are listed for you to change. Products are not looked through.', 'plume' ); ?></p>
				</div>
				<div class="plume-upgrade-feature">
					<p><strong><?php esc_html_e( 'Check your site every month', 'plume' ); ?></strong><br><?php esc_html_e( 'Once a month, see the links that lead nowhere and the pages without a search description. Put them right together.', 'plume' ); ?></p>
					<p class="plume-upgrade-limits"><?php esc_html_e( 'Links in classic menus and widgets, and on pages made with Elementor, Divi or another page builder, are listed for you to change.', 'plume' ); ?></p>
				</div>
				<p><?php esc_html_e( 'Also in Plume Pro: a guided start for a new site, more page layouts, a calendar for your posts, Plan my week and a larger monthly allowance.', 'plume' ); ?></p>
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
				if ( ! $has_usage && ! $connected ) {
					self::render_credit_rows();
				}
				?>
			</table>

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
