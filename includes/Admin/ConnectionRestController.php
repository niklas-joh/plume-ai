<?php
/**
 * REST route that stores how Plume connects, and connects the site.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Admin;

use Plume\Core\Connection;
use Plume\Core\OwnKeyEnding;
use Plume\Core\RestApi;
use Plume\Extension\Hooks;
use Plume\Providers\ProviderFactory;
use Plume\Proxy\SiteRegistration;
use Plume\Settings\ProviderSettings;
use Plume\Telemetry\Consent;
use Plume\Telemetry\Telemetry;
use Plume\Tiers\TierManager;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `GET` and `POST /plume/v1/connection`, and `POST /plume/v1/connection/notice`, which dismisses
 * the notice that own keys are ending.
 *
 * Its own route because `/wp/v2/settings` cannot also register the site and report the result.
 *
 * @since 2.6.0
 */
class ConnectionRestController {

	/**
	 * Register the route.
	 *
	 * @since 2.6.0
	 * @return void
	 */
	public static function register_routes(): void {
		RestApi::register(
			'/connection',
			RestApi::require_cap( 'manage_options', __( 'You do not have permission to manage plugin settings.', 'plume' ) ),
			[
				[
					'methods'  => WP_REST_Server::READABLE,
					'callback' => [ self::class, 'read' ],
				],
				[
					'methods'  => WP_REST_Server::CREATABLE,
					'callback' => [ self::class, 'save' ],
					'args'     => [
						// No sanitize_callback: one without rest_validate_request_arg switches off the enum check.
						'route'       => [
							'type'     => 'string',
							'required' => true,
							'enum'     => array_merge( Connection::ROUTES, [ Connection::OWN_KEY ] ),
						],
						'share_usage' => [
							'type'     => 'boolean',
							'required' => false,
						],
					],
				],
			]
		);

		RestApi::register(
			'/connection/notice',
			RestApi::require_cap( 'manage_options', __( 'You do not have permission to manage plugin settings.', 'plume' ) ),
			[
				'methods'  => WP_REST_Server::CREATABLE,
				'callback' => [ self::class, 'dismiss_notice' ],
				'args'     => [
					'kind' => [
						'type'     => 'string',
						'required' => true,
					],
				],
			]
		);
	}

	/**
	 * Remember that this administrator dismissed the notice that own keys are ending.
	 *
	 * @since NEXT_VERSION
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return WP_REST_Response
	 */
	public static function dismiss_notice( WP_REST_Request $request ): WP_REST_Response {
		OwnKeyEnding::dismiss( (string) $request->get_param( 'kind' ) );
		return new WP_REST_Response( [ 'dismissed' => true ] );
	}

	/**
	 * How the site connects now, so a screen can follow a change without a page load.
	 * Reads options only, so nothing leaves the site.
	 *
	 * @since NEXT_VERSION
	 * @return WP_REST_Response ChatPage::connection_data().
	 */
	public static function read(): WP_REST_Response {
		return new WP_REST_Response( ChatPage::connection_data() );
	}

	/**
	 * Store the choice, record the usage answer and register the site.
	 *
	 * Plume credits are kept even when the site cannot be registered, so pressing again
	 * only tries the connection. A provider connected in WordPress is checked first and not
	 * stored unless it can write text; choosing it never contacts Plume's service.
	 *
	 * Where the site writes with a Claude key or Ollama, the choice takes over only once it
	 * is ready: until then nothing changes and the saved key stays in use. A site waiting
	 * because that key or Ollama has gone has nothing to protect, so its choice is kept at once.
	 *
	 * @since 2.6.0
	 * @since NEXT_VERSION Takes over from a Claude key or Ollama, and accepts `own_key` to go back.
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return WP_REST_Response `route`, `status` (`ready`, `unreachable`, `retry` or `refused`) and `message`.
	 */
	public static function save( WP_REST_Request $request ): WP_REST_Response {
		$route = (string) $request->get_param( 'route' );
		if ( Connection::OWN_KEY === $route ) {
			return self::use_saved_key( $request );
		}

		$connected = Connection::CONNECTED === $route;
		$waiting   = Connection::must_choose();
		// Only a Claude key and Ollama are taken over. OpenAI and Gemini keys keep writing.
		$takes_over = ! $waiting
			&& in_array( ProviderFactory::default_slug(), Connection::OWN_ROUTE_PROVIDERS, true )
			&& Connection::writes_own_route();

		if ( ! $connected && ( $waiting || $takes_over ) && 'pro_byok' === TierManager::get_user_tier() ) {
			return self::answer( $route, 'refused', __( 'Your plan cannot use Plume credits. Connect Claude in WordPress instead.', 'plume' ) );
		}

		if ( $connected && ! ( new ProviderFactory( new ProviderSettings() ) )->check_connected_provider() ) {
			return self::answer( $route, 'refused', __( 'Claude is not ready to use through WordPress yet. Check Settings → Connectors in WordPress, then try again.', 'plume' ) );
		}

		// Before the route is stored and anything is sent: a waiting site may send nothing until
		// it no longer counts as waiting.
		if ( $waiting ) {
			self::leave_own_route();
		}

		$previous = Connection::get();
		Connection::set( $route );
		// The kept answer was about the other route: Claude alone there, any provider on Plume credits.
		delete_option( ProviderFactory::AI_CLIENT_TEXT_OPTION );

		self::record_share_answer( $request );

		if ( ! $connected && ! SiteRegistration::is_registered() ) {
			// Like the retry button, this skips the backoff because a person pressed.
			SiteRegistration::record_registration_outcome( SiteRegistration::register() );
		}

		$status  = 'ready';
		$message = '';
		if ( ! $connected && ! SiteRegistration::is_registered() ) {
			$failure = SiteRegistration::get_permanent_failure();
			$status  = null === $failure ? 'retry' : 'unreachable';
			$message = null === $failure ? '' : $failure['message'];
		}

		if ( $takes_over ) {
			if ( 'ready' !== $status ) {
				self::restore( $previous );
				$kept = 'ollama' === ProviderFactory::default_slug()
					? __( 'Plume could not connect just now, so it keeps using your Ollama server.', 'plume' )
					: __( 'Plume could not connect just now, so it keeps using your saved key.', 'plume' );
				return self::answer( $route, $status, trim( $message . ' ' . $kept ) );
			}
			self::leave_own_route();
		} elseif ( ! $waiting && ( Connection::writes_own_route() || ( new ProviderSettings() )->has_any_key() ) ) {
			Connection::keep_text_off_connected_providers();
			Connection::set_own_key_aside();
		}

		// Only queued (no-op without consent): sent later by cron, never next to the
		// registration call above.
		Telemetry::record( 'onboarding_done', [ 'route' => $route ] );

		do_action( Hooks::CONNECTION_CHOSEN, $route ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Hooks::CONNECTION_CHOSEN is 'plume_connection_chosen'.

		return self::answer( $route, $status, $message );
	}

	/**
	 * Stop writing with the site's own route.
	 *
	 * The order matters: text is kept off other connected providers before the own route is
	 * forgotten, and the key is set aside before the default provider changes.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	private static function leave_own_route(): void {
		Connection::keep_text_off_connected_providers();
		Connection::set_own_key_aside();
		Connection::stop_own_route();
	}

	/**
	 * Put back the route stored before a choice that did not get ready.
	 *
	 * @since NEXT_VERSION
	 * @param string $route Earlier route, or '' when none was stored.
	 * @return void
	 */
	private static function restore( string $route ): void {
		if ( '' === $route ) {
			delete_option( Connection::OPTION );
			return;
		}
		Connection::set( $route );
	}

	/**
	 * Record the answer about usage statistics. Absent means the question was not shown, so
	 * nothing is recorded.
	 *
	 * @since NEXT_VERSION
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return void
	 */
	private static function record_share_answer( WP_REST_Request $request ): void {
		$share = $request->get_param( 'share_usage' );
		if ( null !== $share ) {
			Consent::set( rest_sanitize_boolean( $share ) ? Consent::YES : Consent::NO, 'onboarding' );
		}
	}

	/**
	 * Go back to the key or Ollama a choice set aside, or keep it where nothing has been set
	 * aside yet. Nothing is sent.
	 *
	 * @since NEXT_VERSION
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return WP_REST_Response
	 */
	private static function use_saved_key( WP_REST_Request $request ): WP_REST_Response {
		$keeps = '' === Connection::unused_key() && Connection::writes_own_route();
		if ( ! $keeps && ! Connection::use_saved_key() ) {
			return self::answer( Connection::OWN_KEY, 'refused', __( 'There is no saved key to use.', 'plume' ) );
		}
		self::record_share_answer( $request );
		delete_option( ProviderFactory::AI_CLIENT_TEXT_OPTION );
		Telemetry::record( 'onboarding_done', [ 'route' => Connection::OWN_KEY ] );

		return self::answer( Connection::OWN_KEY, 'ready', '' );
	}

	/**
	 * The response body.
	 *
	 * @since NEXT_VERSION
	 * @param string $route   Route asked for.
	 * @param string $status  Outcome.
	 * @param string $message Translated explanation, or ''.
	 * @return WP_REST_Response
	 */
	private static function answer( string $route, string $status, string $message ): WP_REST_Response {
		return new WP_REST_Response(
			[
				'route'   => $route,
				'status'  => $status,
				'message' => $message,
			],
			200
		);
	}
}
