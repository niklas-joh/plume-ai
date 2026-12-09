<?php
/**
 * Link to the hosted Freemius checkout for Plume Pro.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Payments;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the checkout link for Plume Pro and says whether the link is on.
 *
 * Plume Pro is a separate add-on that Freemius sells and delivers. The free plugin never
 * loads the Freemius software: it only links to the hosted checkout page, so free users are
 * never shown a Freemius sign-up screen. The link carries nothing about the site or the
 * person, and the checkout page is reached only when an administrator follows it.
 *
 * @since NEXT_VERSION
 */
final class ProCheckout {

	/**
	 * Host of the Freemius checkout. UpgradeRedirect allows exactly this host for
	 * wp_safe_redirect().
	 *
	 * @since NEXT_VERSION
	 */
	public const HOST = 'checkout.freemius.com';

	/**
	 * Whether the link is shown, unless PLUME_PRO_CHECKOUT says otherwise.
	 *
	 * On, since the owner chose to sell Plume Pro now. It stays a switch so that the link can
	 * be taken down quickly, by a release or by a site, without touching the Upgrade screen.
	 *
	 * @since NEXT_VERSION
	 */
	public const ENABLED = true;

	/**
	 * Plume Pro's Freemius product id and the id of its plan, as they appear in a
	 * checkout link. The link is used as Freemius gives it, with a single licence preselected.
	 */
	private const PRODUCT_ID = 47394;
	private const PLAN_ID    = 83414;

	/** URL path segment after the plan ID. */
	private const PATH_LICENSES = '/licenses/1/';

	/** URL path segment appended when the site locale is in the euro area. */
	private const PATH_CURRENCY_EUR = 'currency/eur/';

	/** Query string appended when the sandbox mode is active. */
	private const QUERY_SANDBOX = '?sandbox=true';

	/**
	 * Countries that pay in euro, for picking the euro checkout. The prices are the same in
	 * euro and US dollars; this only decides which currency the page opens in.
	 */
	private const EURO_REGIONS = [ 'AT', 'BE', 'BG', 'CY', 'DE', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PT', 'SI', 'SK' ];

	/**
	 * Whether the Plume Pro link should be shown and followed.
	 *
	 * A site can turn it off by defining PLUME_PRO_CHECKOUT as false in wp-config.php, or with
	 * the `plume_checkout_pro_enabled` filter. The constant is read first so that the filter
	 * still has the last word.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function is_enabled(): bool {
		$default = defined( 'PLUME_PRO_CHECKOUT' ) ? (bool) PLUME_PRO_CHECKOUT : self::ENABLED;
		return (bool) apply_filters( 'plume_checkout_pro_enabled', $default );
	}

	/**
	 * The checkout URL for Plume Pro.
	 *
	 * Opens in euro for sites in the euro area and in US dollars elsewhere. Defining
	 * PLUME_PRO_CHECKOUT_SANDBOX as true in wp-config.php (or returning true from the
	 * `plume_checkout_pro_sandbox` filter) opens Freemius's test checkout, which takes no
	 * real payment.
	 *
	 * @since NEXT_VERSION
	 * @return string Unescaped URL; escape with esc_url() when printing.
	 */
	public static function url(): string {
		$url = 'https://' . self::HOST . '/plugin/' . self::PRODUCT_ID . '/plan/' . self::PLAN_ID . self::PATH_LICENSES;
		if ( self::prefers_euro( (string) get_locale() ) ) {
			$url .= self::PATH_CURRENCY_EUR;
		}
		$sandbox = defined( 'PLUME_PRO_CHECKOUT_SANDBOX' ) && PLUME_PRO_CHECKOUT_SANDBOX;
		if ( (bool) apply_filters( 'plume_checkout_pro_sandbox', $sandbox ) ) {
			$url .= self::QUERY_SANDBOX;
		}
		return $url;
	}

	/**
	 * Whether a locale such as `de_DE` or `fr_BE` belongs to a euro country.
	 *
	 * Only a locale with a region says anything about the country, so `de` alone, `en_US`
	 * and `sv_SE` all open in US dollars.
	 *
	 * @since NEXT_VERSION
	 * @param string $locale WordPress locale.
	 * @return bool
	 */
	private static function prefers_euro( string $locale ): bool {
		if ( 1 !== preg_match( '/^[a-z]{2,3}_([A-Z]{2})/', $locale, $m ) ) {
			return false;
		}
		return in_array( $m[1], self::EURO_REGIONS, true );
	}
}
