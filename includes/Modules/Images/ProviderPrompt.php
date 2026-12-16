<?php
/**
 * What the Images and Settings screens need to offer "set up an AI provider".
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Modules\Images;

use Plume\Providers\ProviderFactory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decides whether to point a site owner at WordPress's own Connectors screen.
 *
 * Plume installs nothing and holds no credential for this. Core's Connectors screen
 * (Settings, Connectors, `options-connectors.php`, `manage_options`) lists the AI
 * providers and sets one up, so all Plume does is link to it, and only where the person
 * is actually stuck.
 *
 * @since 2.4.0
 */
final class ProviderPrompt {

	/**
	 * Core's Connectors screen, relative to the admin URL.
	 *
	 * Read from WordPress 7.0: `wp-admin/options-connectors.php`, registered under
	 * Settings with the `manage_options` capability. Public so the region notice
	 * (RegionRefusal) links to the same screen.
	 *
	 * @since 2.4.0
	 */
	public const CONNECTORS_PAGE = 'options-connectors.php';

	/**
	 * Capability required to access the Connectors screen (matches how core registers the page).
	 */
	private const CONNECTORS_CAP = 'manage_options';

	/**
	 * What the two screens may show.
	 *
	 * `automatic` says whether "Automatic" is worth offering as the Image Provider: the
	 * site has the AI Client and does not pin image keys to local storage, which makes
	 * Automatic resolve to Gemini whatever is connected. `show` says whether to offer
	 * the link now: Automatic is possible, the person can open the Connectors screen,
	 * and the route is not already served by a provider.
	 * It does not say where the link belongs. That is for each screen: Images shows it
	 * only beside its missing key notice, and Settings only while Automatic is chosen.
	 *
	 * Cheap by construction. `resolve_image_slug()` asks core whether it can generate an
	 * image only when the stored choice is Automatic, and that answer is already kept for
	 * five minutes, so this adds no provider request of its own. It is asked last, so a
	 * person who cannot use the link never triggers it.
	 *
	 * @since 2.4.0
	 * @param ProviderFactory $factory Factory that resolves the image route.
	 * @return array{automatic: bool, show: bool, url: string} `url` is '' unless `show`.
	 */
	public static function data( ProviderFactory $factory ): array {
		$automatic = $factory->ai_client_present() && ! defined( 'PLUME_FORCE_LOCAL_KEY_STORAGE' );

		$show = $automatic
			&& current_user_can( self::CONNECTORS_CAP )
			&& ProviderFactory::AI_CLIENT_SLUG !== $factory->resolve_image_slug();

		return [
			'automatic' => $automatic,
			'show'      => $show,
			'url'       => $show ? admin_url( self::CONNECTORS_PAGE ) : '',
		];
	}
}
