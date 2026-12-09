<?php
/**
 * Redirect that records an upgrade click before sending the admin to checkout.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Telemetry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Payments\ProCheckout;
use Plume\Proxy\SiteRegistration;

/**
 * Handles admin-post.php?action=plume_upgrade&plan=monthly|annual|pro.
 *
 * PHP-rendered checkout links go through this handler so the click can be recorded
 * (only queued, never sent here). The Pro Managed checkout URL carries the site token, so the
 * handler requires manage_options, and the plan must be one of PLANS. The `pro` plan opens the
 * Plume Pro checkout, which carries nothing about the site, and only while that link is on.
 *
 * @since 2.3.0
 */
final class UpgradeRedirect {

	/**
	 * Admin-post action and nonce action.
	 *
	 * @since 2.3.0
	 */
	public const ACTION = 'plume_upgrade';

	/**
	 * Plans with a checkout URL.
	 *
	 * @since 2.3.0
	 * @since NEXT_VERSION Adds 'pro', the Plume Pro add-on.
	 * @var string[]
	 */
	public const PLANS = [ 'monthly', 'annual', 'pro' ];

	/**
	 * Hook the admin-post handler.
	 *
	 * @since 2.3.0
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, [ self::class, 'handle' ] );
	}

	/**
	 * Nonced admin-post URL for a plan.
	 *
	 * @since 2.3.0
	 * @param string $plan One of PLANS.
	 * @return string Unescaped URL; escape with esc_url() when printing.
	 */
	public static function url( string $plan ): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION . '&plan=' . rawurlencode( $plan ) ), self::ACTION );
	}

	/**
	 * Verify the request, record the click and redirect to checkout.
	 *
	 * @since 2.3.0
	 * @return void
	 */
	public static function handle(): void {
		check_admin_referer( self::ACTION );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'plume' ), '', [ 'response' => 403 ] );
		}

		// Nonce verified above by check_admin_referer().
		$plan = isset( $_GET['plan'] ) ? sanitize_key( wp_unslash( $_GET['plan'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $plan, self::PLANS, true ) || ( 'pro' === $plan && ! ProCheckout::is_enabled() ) ) {
			wp_die( esc_html__( 'Unknown plan.', 'plume' ), '', [ 'response' => 400 ] );
		}

		Telemetry::record(
			'upgrade_click',
			[
				'placement' => 'upgrade_page',
				'screen'    => 'upgrade',
				// The shared event list has 'pricing' for a link that is not one of the two
				// managed plans, which keeps the Worker's copy of the list unchanged.
				'plan'      => 'pro' === $plan ? 'pricing' : $plan,
			]
		);

		add_filter( 'allowed_redirect_hosts', [ self::class, 'allow_checkout_host' ] );
		$target = match ( $plan ) {
			'pro'     => ProCheckout::url(),
			'monthly' => SiteRegistration::checkout_url_pro_managed_monthly(),
			default   => SiteRegistration::checkout_url_pro_managed_annual(),
		};
		wp_safe_redirect( $target );
		// exit still runs the shutdown hooks, so Telemetry::persist() queues the click.
		exit;
	}

	/**
	 * Add the checkout hosts to the hosts wp_safe_redirect() accepts.
	 *
	 * @since 2.3.0
	 * @param string[] $hosts Allowed hosts.
	 * @return string[]
	 */
	public static function allow_checkout_host( array $hosts ): array {
		$hosts[] = SiteRegistration::CHECKOUT_HOST;
		$hosts[] = ProCheckout::HOST;
		return $hosts;
	}
}
