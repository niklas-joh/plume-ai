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
	 * 'connected' (Claude connected in WordPress).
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
	 * @since 2.7.0
	 */
	public const CONNECTION_CHOICE = 'plume_connection_choice';

	/**
	 * Filter that tells Plume AI where an add-on's own licence page is.
	 *
	 * An add-on that sells a licence returns the full address of its licence or account
	 * page inside wp-admin; Plume AI then shows a button to it in Settings, Plan and usage.
	 * Plume AI ignores an address outside the site's admin. Argument: `string $url`, which starts as an empty string.
	 * Capability: 'licence.account'.
	 *
	 * @since 2.5.0
	 */
	public const LICENCE_ACCOUNT_URL = 'plume_licence_account_url';

	/**
	 * Filter that lets an add-on put a notice, a card and starter rows on the chat home.
	 *
	 * Argument and return: `array{links: array, notice: array{text: string, url: string}|null, card?: array{title: string, text: string, url: string, image?: string}|null, starters?: array}`.
	 * One notice is shown, as a row that leads to its `url`. Text is plain text, and an address outside the site's
	 * admin is left out. Capability: 'home.links'.
	 *
	 * Since NEXT_VERSION, `links` is ignored: screens are reached from the Plume menu. It is still passed, empty,
	 * so that a callback written for it keeps working.
	 *
	 * Since NEXT_VERSION, one `card` is shown under the starters, with capability 'pages.make'. Its `url` follows
	 * the same rule as a link's. Its `image` is the address of a picture file inside this site's plugins folder;
	 * with any other address the card shows without a picture. Its `text` may be '', and then only the title shows.
	 *
	 * Since NEXT_VERSION, `starters` adds up to three rows to the home's lists, with capability 'content.words':
	 * `array<int,array{list: 'write'|'improve'|'check', label: string, text: string}>`. A row puts its `text` in
	 * the chat box for the person to finish and send. It never sends anything by itself.
	 *
	 * @since 2.6.0
	 */
	public const HOME_LINKS = 'plume_home_links';

	/**
	 * Filter that lets an add-on choose a layout for each section of a page, once, when the
	 * page has been written.
	 *
	 * Arguments: `array $sections` as written, checked by Plume, and `string $title`. An add-on sets
	 * `variant`, a name of lower case letters, numbers and hyphens, on a section and returns
	 * the list in the same order. Nothing else it changes is kept. Capability: 'pages.layouts'.
	 *
	 * @since NEXT_VERSION
	 */
	public const PAGE_LAYOUT_CHOICE = 'plume_page_section_layouts';

	/**
	 * Filter that draws a section in a layout an add-on chose.
	 *
	 * Arguments: `string $inner` (starts as ''), `string $variant`, `SectionCanvas $canvas` and
	 * `string $design`, the name of the page's design. Return the section's blocks, made from the
	 * canvas's parts, or '' for Plume's own layout. A variant must draw the same blocks in a design
	 * for as long as pages use it. Clear asks for every variant. The other designs ask for those of
	 * prices and quotes, and Magazine and Mosaic also for any whose name starts with `v2-`.
	 * Capability: 'pages.layouts'.
	 *
	 * @since NEXT_VERSION
	 */
	public const PAGE_LAYOUT = 'plume_page_section';
}
