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
use Plume\Runs\RunEngine;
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
 * @since 2.4.0
 */
final class Api {

	/**
	 * Major version of the Extension API.
	 *
	 * @since 2.4.0
	 */
	public const VERSION_MAJOR = 1;

	/**
	 * Capabilities this version of Plume provides.
	 *
	 * @since 2.4.0
	 * @var string[]
	 */
	public const CAPABILITIES = [
		'background.batch',
		'background.drafting',
		'background.skills',
		'connection.chosen',
		'licence.account',
		'licence.link',
		'registration.ensure',
		'tier.sync',
	];

	/**
	 * Whether this version of Plume provides a capability.
	 *
	 * @since 2.4.0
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
	 * @since 2.4.0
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
	 * @since 2.4.0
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
	 * @since 2.4.0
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
	 * @since 2.4.0
	 * @param string $install_id Freemius install id, digits only.
	 * @param string $license_id Freemius licence id, digits only, or '' when the install has none.
	 * @return array{linked: bool, tier: string, reason: string}|WP_Error The service's answer: `linked` is
	 *         false, with a `reason`, when the licence does not currently grant the Pro allowance.
	 *         `reason` is a machine code, not text to show an administrator.
	 */
	public static function link_licence( string $install_id, string $license_id = '' ): array|WP_Error {
		return LicenceLink::link( $install_id, $license_id );
	}

	/**
	 * Start a background run of a skill an add-on registered with `Hooks::BACKGROUND_SKILLS`.
	 *
	 * Capability: 'background.skills'. This checks that the skill exists and that the user may run
	 * it. It does not check who is asking: the add-on must call it only from a request that
	 * already passed its own permission check, or from its own schedule, and must pass a user id
	 * it chose, never one the request supplied. It does not limit how many runs an add-on starts.
	 *
	 * `$budget` is a limit the skill reports its spending against with `RunContext::charge()`; Plume
	 * does not measure spending itself. Only calls a skill sends through the Plume managed
	 * service's background lane are capped by that service. A skill that uses the site's own key
	 * or a provider connected in WordPress is bounded by the step cap and the budget it reports.
	 * A negative budget or delay counts as 0. An add-on is trusted code on the site.
	 *
	 * @since 2.5.0
	 * @param string $skill   Skill slug, as registered with the filter.
	 * @param int    $user_id The user the run acts as. Must hold the skill's capability.
	 * @param int    $budget  Most credits the run may spend. 0 for a run that spends none.
	 * @param int    $delay   Seconds to wait before the first step. 0 starts it straight away.
	 * @return int|WP_Error The run id, or an error whose code is one of unknown_skill, forbidden,
	 *                      queue_unavailable or run_not_saved.
	 */
	public static function start_background_run( string $skill, int $user_id, int $budget, int $delay = 0 ): int|WP_Error {
		return ( new RunEngine() )->start( $skill, $user_id, $budget, $delay > 0 ? 'at' : 'now', '', $delay );
	}
}
