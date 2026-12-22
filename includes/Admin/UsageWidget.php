<?php
/**
 * WordPress admin dashboard widget showing the site's plan and credit usage.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Admin;

use Plume\Providers\ProviderFactory;
use Plume\Settings\ProviderSettings;
use Plume\Tiers\CreditStatus;
use Plume\Tiers\TierConfig;
use Plume\Tiers\UsageBreakdown;
use Plume\Tiers\UsageBreakdownFormatter;
use Plume\Tiers\UsageTracker;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Dashboard widget showing the site's plan and credit usage.
 *
 * @since 1.2.0
 */
class UsageWidget {

	/**
	 * Register WordPress hooks for this widget.
	 *
	 * @since 1.2.0
	 * @return void
	 */
	public static function register_hooks(): void {
		add_action( 'wp_dashboard_setup', [ self::class, 'add_dashboard_widget' ] );
		add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue_styles' ] );
	}

	/**
	 * Enqueue the widget stylesheet on the dashboard only.
	 *
	 * @since 1.2.0
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public static function enqueue_styles( string $hook ): void {
		if ( 'index.php' !== $hook ) {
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
	 * Register the Plume Usage dashboard widget.
	 *
	 * @since 1.2.0
	 * @return void
	 */
	public static function add_dashboard_widget(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_add_dashboard_widget(
			'plume_usage',
			__( 'Plume Usage', 'plume' ),
			[ self::class, 'render' ]
		);
	}

	/**
	 * Render the widget HTML showing tier label, progress bar, and credit counts.
	 *
	 * @since 1.2.0
	 * @since 2.3.0 Shows the reset date; the warning follows CreditStatus.
	 * @since 2.4.0 Shows what this month produced on this site.
	 * @since NEXT_VERSION Shows no credits while the site uses its WordPress AI provider.
	 * @return void
	 */
	public static function render(): void {
		if ( ( new ProviderFactory( new ProviderSettings() ) )->uses_connected_provider() ) {
			echo '<div class="plume-usage-widget"><p>' . esc_html__( 'Using Claude through your WordPress connection. Anthropic bills you, and no Plume credits are used.', 'plume' ) . '</p></div>';
			return;
		}

		$user_id = get_current_user_id();
		$usage   = UsageTracker::get_usage( $user_id );
		$tier    = $usage['tier'];

		$tier_labels = TierConfig::get_tier_labels();
		$tier_label  = $tier_labels[ $tier ] ?? TierConfig::tier_label( $tier );

		echo '<div class="plume-usage-widget">';
		echo '<p><strong>' . esc_html( $tier_label ) . ' ' . esc_html__( 'Plan', 'plume' ) . '</strong></p>';

		if ( null !== $usage['limit'] && $usage['limit'] > 0 ) {
			// Floored and thresholded on LOW_CREDITS_THRESHOLD like CreditStatus,
			// so the danger band and the low-credits warning agree at the boundary.
			$pct = min( 100, (int) floor( ( $usage['used'] / $usage['limit'] ) * 100 ) );

			if ( $pct >= UsageTracker::LOW_CREDITS_THRESHOLD ) {
				$bar_modifier = 'danger';
			} elseif ( $pct > 60 ) {
				$bar_modifier = 'warning';
			} else {
				$bar_modifier = 'success';
			}

			printf(
				'<div class="plume-progress-track"><div class="plume-progress-bar plume-progress-bar--%s" style="width:%d%%"></div></div>',
				esc_attr( $bar_modifier ),
				absint( $pct )
			);
			printf(
				'<p class="plume-meta-text">%s / %s %s (%s %s)</p>',
				esc_html( number_format_i18n( (int) $usage['used'] ) ),
				esc_html( number_format_i18n( (int) $usage['limit'] ) ),
				esc_html__( 'credits', 'plume' ),
				esc_html( number_format_i18n( (int) $usage['remaining'] ) ),
				esc_html__( 'remaining', 'plume' )
			);
			echo '<p class="plume-meta-text">' . esc_html( UsageTracker::format_reset_sentence() ) . '</p>';

			// Cache only: the core dashboard must not wait on the Worker.
			$produced = UsageBreakdownFormatter::format_produced_line( UsageBreakdown::get_cached() );
			if ( '' !== $produced ) {
				echo '<p class="plume-meta-text">' . esc_html( $produced ) . '</p>';
			}

			// Same floored percentage and threshold as every other screen, so the widget
			// and the in-app hint agree at the boundary.
			$status = CreditStatus::from_usage( $usage );
			if ( null !== $status && $status['is_low'] ) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html(
					sprintf(
						/* translators: %d: percentage of this month's credits used. */
						__( 'You’ve used %d%% of this month’s credits. Add your own API key in Plume Settings, or get more credits.', 'plume' ),
						$status['percent_used']
					)
				) . '</p></div>';
			}
		} else {
			echo '<p>' . esc_html__( 'No credit limit — using your own API key.', 'plume' ) . '</p>';
		}

		echo '</div>';
	}
}
