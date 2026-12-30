<?php
/**
 * The owner's choice of how Plume reaches an AI model.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Core;

use Plume\Providers\OllamaProvider;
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
 * @since 2.6.0
 */
final class Connection {

	/**
	 * Option holding the chosen route. Absent when nobody has chosen.
	 *
	 * @since 2.6.0
	 */
	public const OPTION = 'plume_connection';

	/**
	 * The managed service, paid for with Plume credits.
	 *
	 * @since 2.6.0
	 */
	public const MANAGED = 'managed';

	/**
	 * A provider connected in WordPress. Chat runs through the AI Client and nothing
	 * contacts the managed service; the provider bills the site owner.
	 *
	 * @since 2.7.0
	 */
	public const CONNECTED = 'connected';

	/**
	 * Every route that can be chosen.
	 *
	 * @since 2.6.0
	 * @since 2.7.0 Adds the `connected` route.
	 */
	public const ROUTES = [ self::MANAGED, self::CONNECTED ];

	/**
	 * Request value that goes back to the key or Ollama a choice set aside. Never stored as a route.
	 *
	 * @since 2.7.0
	 */
	public const OWN_KEY = 'own_key';

	/**
	 * Option set once the site is seen writing with its own key or Ollama. Only a choice clears it.
	 *
	 * @since 2.7.0
	 */
	public const OWN_WRITER_OPTION = 'plume_own_writer';

	/**
	 * Option naming the provider that last wrote with its own route, so that only its key or
	 * address can be put back while the site waits for a choice.
	 *
	 * @since 2.7.0
	 */
	public const OWN_WRITER_SLUG_OPTION = 'plume_own_writer_slug';

	/**
	 * Option holding what a choice set aside: `claude` or `ollama`. Either value silences a saved
	 * Claude key, and the key and the Ollama address stay saved.
	 *
	 * @since 2.7.0
	 */
	public const UNUSED_KEY_OPTION = 'plume_own_key_unused';

	/**
	 * Provider slugs that use their own route and are set aside by a choice.
	 *
	 * @since 2.7.0
	 */
	public const OWN_ROUTE_PROVIDERS = [ 'claude', 'ollama' ];

	/**
	 * The chosen route.
	 *
	 * @since 2.6.0
	 * @return string Route, or an empty string when unset or not one of ROUTES.
	 */
	public static function get(): string {
		$route = get_option( self::OPTION, '' );
		return in_array( $route, self::ROUTES, true ) ? (string) $route : '';
	}

	/**
	 * Store the chosen route.
	 *
	 * @since 2.6.0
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
	 * @since 2.6.0
	 * @since 2.7.0 Not while the site waits for a choice (see must_choose()).
	 * @return bool
	 */
	public static function allows_managed(): bool {
		return self::MANAGED === self::get() && ! self::must_choose();
	}

	/**
	 * Whether the first card has to be shown before chat can be used.
	 *
	 * A site whose default provider has its own key, or is Ollama, reaches a model
	 * without the service, so it is not asked. Reads options only, so it must not
	 * resolve the provider through the catalogue.
	 *
	 * @since 2.6.0
	 * @return bool
	 */
	public static function needs_choice(): bool {
		if ( self::must_choose() ) {
			return true;
		}

		if ( '' !== self::get() ) {
			return false;
		}

		return ( new ProviderFactory( new ProviderSettings() ) )->is_managed_route( ProviderFactory::default_slug(), TierManager::get_user_tier() );
	}

	/**
	 * The error for a call that was not made because nothing is chosen.
	 *
	 * @since 2.6.0
	 * @return WP_Error
	 */
	public static function refusal(): WP_Error {
		return new WP_Error( 'connection_not_chosen', self::refusal_message() );
	}

	/**
	 * What a person is told when a call was not made because nothing is chosen.
	 *
	 * @since 2.7.0
	 * @return string
	 */
	public static function refusal_message(): string {
		return self::must_choose()
			? __( 'An administrator needs to choose how Plume connects.', 'plume' )
			: __( 'Plume is not connected yet. An administrator can connect it from the Plume AI screen.', 'plume' );
	}

	/**
	 * Bring the stored connection up to date: a site that had already registered stays
	 * connected, and then how it writes is noted.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function catch_up(): void {
		self::adopt_existing();
		// After it, so that a site just taken as on Plume credits is noted as such.
		self::remember_own_route();
	}

	/**
	 * Run catch_up() on the `init` of requests that can change how the site writes, or write with it.
	 * A visitor's page view does neither, and this would cost it several database queries.
	 * Callers must register catch_up() separately on `rest_api_init` for REST requests.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function catch_up_on_init(): void {
		if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			self::catch_up();
		}
	}

	/**
	 * Store the managed route for a site that had already registered.
	 *
	 * Runs through catch_up(), before any REST callback. Such a site has been using the
	 * service, so nothing may change for it. The token and the secret are both
	 * checked: ProxyClient deletes the token when the service answers 401, but the
	 * secret survives, and that site must not be asked again.
	 *
	 * @since 2.6.0
	 * @return void
	 */
	public static function adopt_existing(): void {
		if ( '' !== self::get() || self::must_choose() ) {
			return;
		}
		if ( '' === (string) get_option( SiteRegistration::OPTION_TOKEN, '' )
			&& '' === (string) get_option( SiteRegistration::OPTION_SECRET, '' ) ) {
			return;
		}
		self::set( self::MANAGED );
	}

	/**
	 * Whether the site writes with its own route now: Ollama with an address, or a default
	 * provider with a key in use.
	 *
	 * @since 2.7.0
	 * @return bool
	 */
	public static function writes_own_route(): bool {
		$slug = ProviderFactory::default_slug();
		return 'ollama' === $slug ? self::has_ollama_address() : ( new ProviderSettings() )->has_key( $slug );
	}

	/**
	 * Whether Ollama has somewhere to go. An address that was never saved means the local default,
	 * an emptied one means none.
	 *
	 * @since 2.7.0
	 * @return bool
	 */
	public static function has_ollama_address(): bool {
		return '' !== (string) get_option( 'plume_ollama_url', OllamaProvider::DEFAULT_BASE_URL );
	}

	/**
	 * Whether the key or Ollama that wrote the site's text has gone and nobody has chosen since.
	 *
	 * Worked out each time and never stored, so putting the key back ends the wait, as does
	 * picking another provider that has its own key. Until then nothing is sent to any AI service.
	 *
	 * @since 2.7.0
	 * @return bool
	 */
	public static function must_choose(): bool {
		return 1 === (int) get_option( self::OWN_WRITER_OPTION, 0 ) && ! self::writes_own_route();
	}

	/**
	 * The provider that last wrote with its own route. A site that was already waiting when
	 * this was first recorded answers with its default provider.
	 *
	 * @since 2.7.0
	 * @return string Provider slug.
	 */
	public static function own_writer_slug(): string {
		return (string) get_option( self::OWN_WRITER_SLUG_OPTION, ProviderFactory::default_slug() );
	}

	/**
	 * Note how the site writes, so that a key that later goes is asked about and not silently
	 * replaced. Runs through catch_up(), after adopt_existing(), and after the settings are saved.
	 *
	 * @since 2.7.0
	 * @return void
	 */
	public static function remember_own_route(): void {
		if ( self::writes_own_route() ) {
			if ( 1 !== (int) get_option( self::OWN_WRITER_OPTION, 0 ) ) {
				update_option( self::OWN_WRITER_OPTION, 1 );
			}
			$writer = ProviderFactory::default_slug();
			if ( get_option( self::OWN_WRITER_SLUG_OPTION, '' ) !== $writer ) {
				update_option( self::OWN_WRITER_SLUG_OPTION, $writer );
			}
			// The default address is never saved by itself. Saving it keeps Ollama among what the
			// site has once another provider is picked.
			if ( 'ollama' === $writer && false === get_option( 'plume_ollama_url', false ) ) {
				update_option( 'plume_ollama_url', OllamaProvider::DEFAULT_BASE_URL );
			}
			// Ollama picked again as the default provider is in use, so nothing is set aside.
			if ( 'ollama' === ProviderFactory::default_slug() && 'ollama' === self::unused_key() ) {
				delete_option( self::UNUSED_KEY_OPTION );
			}
		}
	}

	/**
	 * What a choice set aside, or '' when nothing is.
	 *
	 * An Ollama with no address is nothing to go back to, but a Claude key set aside with it
	 * stays unused until it is asked for.
	 *
	 * @since 2.7.0
	 * @return string 'claude', 'ollama' or ''.
	 */
	public static function unused_key(): string {
		$unused = get_option( self::UNUSED_KEY_OPTION, '' );
		if ( 'ollama' === $unused && ! self::has_ollama_address() ) {
			return 'claude';
		}
		return in_array( $unused, self::OWN_ROUTE_PROVIDERS, true ) ? $unused : '';
	}

	/**
	 * Set the site's Ollama, or its saved Claude key, aside. It stays saved.
	 *
	 * Call before stop_own_route(), which changes the default provider this reads.
	 *
	 * @since 2.7.0
	 * @return void
	 */
	public static function set_own_key_aside(): void {
		if ( 'ollama' === ProviderFactory::default_slug() ) {
			// Off Ollama first: a request arriving in between would read the note as out of date.
			self::set_default_provider( 'claude' );
			update_option( self::UNUSED_KEY_OPTION, 'ollama' );
		} elseif ( '' === self::unused_key() && '' !== ( new ProviderSettings() )->key_source( 'claude' ) ) {
			update_option( self::UNUSED_KEY_OPTION, 'claude' );
		}
	}

	/**
	 * Forget that the site wrote with its own route, because an administrator chose another.
	 *
	 * @since 2.7.0
	 * @return void
	 */
	public static function stop_own_route(): void {
		delete_option( self::OWN_WRITER_OPTION );
		self::set_default_provider( 'claude' );
	}

	/**
	 * Go back to the key or Ollama a choice set aside.
	 *
	 * @since 2.7.0
	 * @return bool False when there is nothing to go back to.
	 */
	public static function use_saved_key(): bool {
		$unused = self::unused_key();
		if ( '' === $unused || ( 'claude' === $unused && '' === ( new ProviderSettings() )->key_source( 'claude' ) ) ) {
			return false;
		}

		delete_option( self::UNUSED_KEY_OPTION );
		if ( 'ollama' === $unused ) {
			self::set_default_provider( 'ollama' );
		} elseif ( ! self::writes_own_route() ) {
			// A spare key does not take over from another provider that writes with its own.
			self::set_default_provider( 'claude' );
		}
		self::remember_own_route();
		return true;
	}

	/**
	 * Change the default provider. A model belongs to one provider, so another starts from its own.
	 *
	 * @since 2.7.0
	 * @param string $slug Provider slug.
	 * @return void
	 */
	private static function set_default_provider( string $slug ): void {
		if ( ProviderFactory::default_slug() === $slug ) {
			return;
		}
		update_option( 'plume_default_provider', $slug );
		update_option( 'plume_chat_model', '' );
	}
}
