<?php
/**
 * Names of the hooks that add-ons may rely on.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Extension;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hook name constants for the Extension API.
 *
 * Every hook listed here is part of the public contract in `manifest.json`. Removing
 * one or changing its arguments needs a new Api::VERSION_MAJOR.
 *
 * @since 2.4.0
 */
final class Hooks {

	/**
	 * Action fired once, after Plume has registered all its modules.
	 *
	 * Add-ons start here. Argument: `string $version`, the Plume version.
	 *
	 * @since 2.4.0
	 */
	public const LOADED = 'plume_loaded';

	/**
	 * Action fired when an administrator has chosen how Plume connects.
	 *
	 * Fired in the REST request that stores the choice, after the site has tried to
	 * register. Argument: `string $route`, 'managed' or, since NEXT_VERSION,
	 * 'connected' (a provider connected in WordPress).
	 * Capability: 'connection.chosen'.
	 *
	 * @since 2.6.0
	 */
	public const CONNECTION_CHOSEN = 'plume_connection_chosen';

	/**
	 * Action fired above the Settings screen when an administrator can change how Plume connects.
	 *
	 * An add-on prints a notice here when the change would affect work of its own that is
	 * under way. No arguments. Capability: 'connection.choice'.
	 *
	 * @since NEXT_VERSION
	 */
	public const CONNECTION_CHOICE = 'plume_connection_choice';

	/**
	 * Filter that tells Plume AI where an add-on's own licence page is.
	 *
	 * An add-on that sells a licence returns the full address of its licence or account
	 * page inside wp-admin; Plume AI then shows a button to it on the Plan and usage screen.
	 * Plume AI ignores an address outside the site's admin. Argument: `string $url`, which starts as an empty string.
	 * Capability: 'licence.account'.
	 *
	 * @since 2.5.0
	 */
	public const LICENCE_ACCOUNT_URL = 'plume_licence_account_url';

	/**
	 * Filter that lets an add-on put links on the chat home.
	 *
	 * Argument and return: `array{links: array<int,array{label: string, url: string}>, notice: array{text: string, url: string}|null}`.
	 * At most four links are shown, and one notice line. Text is plain text, and an address outside the site's
	 * admin is left out. Capability: 'home.links'.
	 *
	 * @since 2.6.0
	 */
	public const HOME_LINKS = 'plume_home_links';
}
