<?php
/**
 * Stable entry point for add-ons.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Extension;

use Plume\Proxy\LicenceLink;
use Plume\Proxy\SiteRegistration;
use Plume\Tiers\TierSync;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Extension API facade.
 *
 * Add-ons use only this class, Hooks and the names in `manifest.json`, never Plume's
 * internal classes. Plume and an add-on can update on separate schedules, so an
 * add-on checks VERSION_MAJOR and supports() before it relies on anything here.
 *
 * Adding a method adds a capability. Removing a method or changing its signature
 * needs a new VERSION_MAJOR, after a two-release deprecation window.
 *
 * @since NEXT_VERSION
 */
final class Api {

	/**
	 * Major version of the Extension API.
	 *
	 * @since NEXT_VERSION
	 */
	public const VERSION_MAJOR = 1;

	/**
	 * Capabilities this version of Plume provides.
	 *
	 * @since NEXT_VERSION
	 * @var string[]
	 */
	public const CAPABILITIES = [
		'licence.link',
		'registration.ensure',
		'tier.sync',
	];

	/**
	 * Whether this version of Plume provides a capability.
	 *
	 * @since NEXT_VERSION
	 * @param string $capability Capability name, for example 'tier.sync'.
	 * @return bool True when the capability is available.
	 */
	public static function supports( string $capability ): bool {
		return in_array( $capability, self::CAPABILITIES, true );
	}

	/**
	 * The site's token for the Plume managed service.
	 *
	 * This is a secret. Send it only to the Plume managed service, and never print,
	 * log or store it anywhere else.
	 *
	 * @since NEXT_VERSION
	 * @return string The token, or an empty string when the site is not registered.
	 */
	public static function site_token(): string {
		return SiteRegistration::get_site_token();
	}

	/**
	 * Register the site with the Plume managed service if it is not registered yet.
	 *
	 * Capability: 'registration.ensure'.
	 *
	 * @since NEXT_VERSION
	 * @return WP_Error|null Null when the site is registered, otherwise the reason it is not.
	 */
	public static function ensure_registered(): ?WP_Error {
		return SiteRegistration::ensure_registered();
	}

	/**
	 * Adopt the plan the Plume managed service holds for this site.
	 *
	 * Capability: 'tier.sync'.
	 *
	 * @since NEXT_VERSION
	 * @return string|WP_Error The tier the site now holds, or an error.
	 */
	public static function sync_tier(): string|WP_Error {
		return TierSync::sync();
	}

	/**
	 * Tell the Plume managed service which Freemius install this site is, so a valid
	 * licence gives the site the Pro allowance.
	 *
	 * Capability: 'licence.link'. The site must be registered first (see ensure_registered()).
	 * The service checks the install and licence with Freemius itself. Afterwards call
	 * sync_tier() to adopt the plan the service now holds.
	 *
	 * @since NEXT_VERSION
	 * @param string $install_id Freemius install id, digits only.
	 * @param string $license_id Freemius licence id, digits only, or '' when the install has none.
	 * @return array{linked: bool, tier: string, reason: string}|WP_Error The service's answer: `linked` is
	 *         false, with a `reason`, when the licence does not currently grant the Pro allowance.
	 *         `reason` is a machine code, not text to show an administrator.
	 */
	public static function link_licence( string $install_id, string $license_id = '' ): array|WP_Error {
		return LicenceLink::link( $install_id, $license_id );
	}
}
