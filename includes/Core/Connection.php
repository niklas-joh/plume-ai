<?php
/**
 * The owner's choice of how Plume reaches an AI model.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Core;

use Plume\Providers\ProviderFactory;
use Plume\Proxy\SiteRegistration;
use Plume\Settings\ProviderSettings;
use Plume\Tiers\TierManager;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Says whether the site may contact Plume's service.
 *
 * Nothing is sent to the service until an administrator chooses Plume credits.
 * This class reads options only: it never makes a request and never asks the AI Client.
 *
 * @since NEXT_VERSION
 */
final class Connection {

	/**
	 * Option holding the chosen route. Absent when nobody has chosen.
	 *
	 * @since NEXT_VERSION
	 */
	public const OPTION = 'plume_connection';

	/**
	 * The managed service, paid for with Plume credits.
	 *
	 * @since NEXT_VERSION
	 */
	public const MANAGED = 'managed';

	/**
	 * A provider connected in WordPress. Chat runs through the AI Client and nothing
	 * contacts the managed service; the provider bills the site owner.
	 *
	 * @since NEXT_VERSION
	 */
	public const CONNECTED = 'connected';

	/**
	 * Every route that can be chosen.
	 *
	 * @since NEXT_VERSION
	 */
	public const ROUTES = [ self::MANAGED, self::CONNECTED ];

	/**
	 * The chosen route.
	 *
	 * @since NEXT_VERSION
	 * @return string Route, or an empty string when unset or not one of ROUTES.
	 */
	public static function get(): string {
		$route = get_option( self::OPTION, '' );
		return in_array( $route, self::ROUTES, true ) ? (string) $route : '';
	}

	/**
	 * Store the chosen route.
	 *
	 * @since NEXT_VERSION
	 * @param string $route One of ROUTES.
	 * @return bool False for an unknown value.
	 */
	public static function set( string $route ): bool {
		if ( ! in_array( $route, self::ROUTES, true ) ) {
			return false;
		}
		update_option( self::OPTION, $route );
		return true;
	}

	/**
	 * Whether the site may contact the managed service.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function allows_managed(): bool {
		return self::MANAGED === self::get();
	}

	/**
	 * Whether the first card has to be shown before chat can be used.
	 *
	 * A site whose default provider has its own key, or is Ollama, reaches a model
	 * without the service, so it is not asked. Reads options only, so it must not
	 * resolve the provider through the catalogue.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function needs_choice(): bool {
		if ( '' !== self::get() ) {
			return false;
		}

		return ( new ProviderFactory( new ProviderSettings() ) )->is_managed_route( ProviderFactory::default_slug(), TierManager::get_user_tier() );
	}

	/**
	 * The error for a call that was not made because nothing is chosen.
	 *
	 * @since NEXT_VERSION
	 * @return WP_Error
	 */
	public static function refusal(): WP_Error {
		return new WP_Error(
			'connection_not_chosen',
			__( 'Plume is not connected yet. An administrator can connect it from the Plume AI screen.', 'plume' )
		);
	}

	/**
	 * Store the managed route for a site that had already registered.
	 *
	 * Runs on `init`, before any REST callback. Such a site has been using the
	 * service, so nothing may change for it. The token and the secret are both
	 * checked: ProxyClient deletes the token when the service answers 401, but the
	 * secret survives, and that site must not be asked again.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function adopt_existing(): void {
		if ( '' !== self::get() ) {
			return;
		}
		if ( '' === (string) get_option( SiteRegistration::OPTION_TOKEN, '' )
			&& '' === (string) get_option( SiteRegistration::OPTION_SECRET, '' ) ) {
			return;
		}
		self::set( self::MANAGED );
	}
}
