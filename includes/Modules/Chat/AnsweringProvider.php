<?php
/**
 * Which provider and model answer a person's request.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Modules\Chat;

use Plume\Core\Connection;
use Plume\Proxy\SiteRegistration;
use Plume\Providers\ManagedCatalogue;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderFactory;
use Plume\Providers\WordPressAi\ModelChoice;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one choice of provider that chat and the page editor's change box share.
 *
 * @since NEXT_VERSION
 */
final class AnsweringProvider {

	/**
	 * Error code for a provider with no key or address set.
	 *
	 * @since NEXT_VERSION
	 */
	public const NO_KEY = 'plume_provider_not_set_up';

	/**
	 * The provider that answers, its slug and the model to ask for.
	 *
	 * @since NEXT_VERSION
	 * @param ProviderFactory $factory        Provider factory.
	 * @param string          $tier           Current site tier slug.
	 * @param string          $provider_param Requested provider slug, or '' for the site default.
	 * @param string          $model          Requested model id, or ''.
	 * @return array{0: \Plume\Providers\ProviderInterface, 1: string, 2: string}|\WP_Error Provider, slug and model.
	 *         The error carries an HTTP `status`.
	 */
	public static function choose( ProviderFactory $factory, string $tier, string $provider_param, string $model ): array|\WP_Error {
		// Asked before anything else, so that a site waiting for a choice is told so and not
		// that a key or a registration is missing.
		if ( Connection::must_choose() ) {
			return new \WP_Error( 'connection_not_chosen', Connection::refusal_message(), [ 'status' => 422 ] );
		}

		$requested_slug = '' !== $provider_param ? $provider_param : (string) \get_option( 'plume_default_provider', 'claude' );

		// A tab opened before Ollama was set aside still names it, with one of its models.
		if ( 'ollama' === $requested_slug && 'ollama' === Connection::unused_key() && 'ollama' !== ProviderFactory::default_slug() ) {
			$requested_slug = ProviderFactory::default_slug();
			$model          = '';
		}

		// On the connected route the chosen provider means nothing: Claude, connected in WordPress,
		// answers. Nothing below that concerns the service runs.
		$connected = $factory->uses_connected_provider();
		if ( $connected ) {
			$provider_slug = ProviderFactory::AI_CLIENT_SLUG;
			// A model saved for another route stays saved and is not sent.
			$wanted = '' !== $model ? $model : (string) \get_option( 'plume_chat_model', '' );
			$model  = isset( ModelChoice::offered()[ $wanted ] ) ? $wanted : '';
			try {
				$provider = $factory->make_connected_provider();
			} catch ( ProviderException $e ) {
				return new \WP_Error( $e->get_error_code(), $e->getMessage(), [ 'status' => 422 ] );
			}
		} else {
			// Checked before persisting the user turn, like the availability check below:
			// an own-key site asking for a provider it has no key for (and the managed
			// service no longer serves) is told so instead of being switched silently.
			if ( $factory->missing_key_for( $requested_slug, $tier ) ) {
				return new \WP_Error( 'provider_key_missing', $factory->missing_key_message( $requested_slug ), [ 'status' => 422 ] );
			}

			$provider_slug = $factory->resolve_text_slug( $requested_slug, $tier );
			if ( $provider_slug !== $requested_slug ) {
				// A model id of the requested provider means nothing to the one that answers
				// (for example gpt-6-sol sent to Claude), so use its default
				// (CompletionRequest treats an empty model as "provider default").
				$model = '';
			}

			$provider = $factory->make( $provider_slug );
		}

		// Checked before persisting the user turn: a client-side retry (e.g. while site
		// registration is still completing in the background) re-sends the same content,
		// and persisting unconditionally here would duplicate the user message on every
		// such retry rather than only once the provider actually completes it.
		// The connected provider was checked when it was built.
		if ( ! $connected && ! $provider->is_available() ) {
			// Proxy-capable providers are only unavailable when the site has
			// neither an API key nor a proxy registration, so scheduling a
			// registration is the fix; Ollama has no proxy path and needs a URL.
			$proxy_capable = in_array( $provider_slug, ProviderFactory::PROXY_CAPABLE, true );

			if ( $proxy_capable ) {
				// Site token absent — schedule re-registration so the next page load succeeds.
				// Guard against double-scheduling: add_action does not deduplicate identical callbacks on the same hook.
				if ( ! has_action( 'shutdown', [ SiteRegistration::class, 'maybe_register' ] ) ) {
					add_action( 'shutdown', [ SiteRegistration::class, 'maybe_register' ] );
				}

				// Routed through SiteRegistration so a permanent verification failure on
				// record wins over the generic "still connecting" message. 422 (not 503)
				// for site_unreachable: 503 conventionally implies "temporary, retry
				// later" — the opposite of what a permanent failure represents. 'code' is
				// load-bearing: ChatApp.jsx's REGISTRATION_RETRY_CODES matches on it, and
				// deliberately excludes 'site_unreachable' so it surfaces immediately
				// instead of being silently retried.
				$error = SiteRegistration::get_unavailable_error();
				if ( 'site_unreachable' === $error->get_error_code() ) {
					return new \WP_Error( 'site_unreachable', $error->get_error_message(), [ 'status' => 422 ] );
				}

				return new \WP_Error( 'not_registered', $error->get_error_message(), [ 'status' => 503 ] );
			}

			return new \WP_Error(
				self::NO_KEY,
				sprintf(
					/* translators: %s: provider slug */
					__( 'No API key configured for "%s". Please add one in Plume → Settings.', 'plume' ),
					$provider_slug
				),
				[ 'status' => 422 ]
			);
		}

		return [ $provider, $provider_slug, $model ];
	}

	/**
	 * The models chat may ask a provider for, as `GET /providers` lists them.
	 *
	 * A saved model that is no longer on the list stays saved and is not sent.
	 *
	 * @since NEXT_VERSION
	 * @param string          $slug    Provider slug.
	 * @param ProviderFactory $factory Provider factory.
	 * @param string          $tier    Current site tier slug.
	 * @return array<string, string> Model id => label. Empty when no model is saved.
	 */
	public static function offered_models( string $slug, ProviderFactory $factory, string $tier ): array {
		if ( '' === (string) \get_option( 'plume_chat_model', '' ) ) {
			return [];
		}

		try {
			$models = $factory->make( $slug )->get_models();
			if ( ! $factory->is_managed_route( $slug, $tier ) ) {
				return $models;
			}
			return ManagedCatalogue::is_enabled( $slug, $tier )
				? ManagedCatalogue::labelled_models( $slug, $tier, $models )
				: [];
		} catch ( \Throwable $e ) {
			return [];
		}
	}
}
