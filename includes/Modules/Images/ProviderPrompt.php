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
	public const CONNECTORS_CAP = 'manage_options';

	/**
	 * What the two screens may show.
	 *
	 * `show` says whether to offer the link: the site has the AI Client, the person can open
	 * the Connectors screen, and the chosen image AI has neither a key nor a connection.
	 * With none chosen and a picture AI already connected, the person only has to choose
	 * one, so there is no link.
	 *
	 * @since 2.4.0
	 * @since NEXT_VERSION `automatic` is gone with the Automatic choice.
	 * @param ProviderFactory $factory Factory that resolves the image route.
	 * @return array{show: bool, url: string} `url` is '' unless `show`.
	 */
	public static function data( ProviderFactory $factory ): array {
		$show = $factory->ai_client_present()
			&& ! defined( 'PLUME_FORCE_LOCAL_KEY_STORAGE' )
			&& current_user_can( self::CONNECTORS_CAP )
			&& ! $factory->image_set_up()
			&& ( '' !== $factory->image_choice() || ! $factory->has_connected_picture_ai() );

		return [
			'show' => $show,
			'url'  => $show ? admin_url( self::CONNECTORS_PAGE ) : '',
		];
	}
}
