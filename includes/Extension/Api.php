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
use Plume\Web\TiedRequest;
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
 * A capability can be withdrawn without a new VERSION_MAJOR: released add-ons compare
 * the major exactly and would switch off what they still can do if it changed, while
 * they ask supports() before they touch anything behind a capability. So a withdrawn
 * capability is the safe signal. A method that goes with it stays as a stub for two
 * releases.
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
		'background.allowance',
		'background.text',
		'connection.choice',
		'connection.chosen',
		'content.descriptions',
		'content.words',
		'home.links',
		'licence.account',
		'licence.link',
		'pages.layouts',
		'pages.make',
		'pages.replace',
		'posts.draft',
		'posts.schedule',
		'registration.ensure',
		'tier.sync',
		'web.request',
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
	 * Background runs moved to Plume Pro. Always returns an error.
	 *
	 * Kept for two releases so an add-on built against it does not fail. The capability 'background.skills' is
	 * no longer offered.
	 *
	 * @since 2.5.0
	 * @deprecated NEXT_VERSION
	 * @param string $skill   Unused.
	 * @param int    $user_id Unused.
	 * @param int    $budget  Unused.
	 * @param int    $delay   Unused.
	 * @return int|WP_Error Always an error with the code `background_runs_moved`.
	 * @phpstan-ignore return.unusedType (The released signature, kept for older add-ons.)
	 */
	public static function start_background_run( string $skill, int $user_id, int $budget, int $delay = 0 ): int|WP_Error { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The released signature.
		return new WP_Error( 'background_runs_moved', __( 'This version of Plume AI no longer runs background tasks.', 'plume' ) );
	}

	/**
	 * Whether this server can ask an outside address safely, which needs cURL and no proxy.
	 *
	 * Capability: 'web.request'.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function can_request_web(): bool {
		return TiedRequest::can();
	}

	/**
	 * Ask an address on the public internet once, connecting only to the address that was checked.
	 * Redirects are not followed, so each one is passed here again.
	 *
	 * Capability: 'web.request'.
	 *
	 * @since NEXT_VERSION
	 * @param string $url  A full http or https address.
	 * @param array  $args Optional `method` (GET or HEAD), `ports`, `timeout`, `bytes` and `agent`.
	 * @return array{found: string, url: string, response: array<string,mixed>|WP_Error|null} `found` is
	 *         `public` when it was asked, and otherwise `local`, `private`, `none`, `failed`, `untied`
	 *         or `refused`.
	 */
	public static function web_request( string $url, array $args = [] ): array {
		return TiedRequest::send( $url, $args );
	}
}
