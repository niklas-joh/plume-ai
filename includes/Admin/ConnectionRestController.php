<?php
/**
 * REST route that stores how Plume connects, and connects the site.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Admin;

use Plume\Core\Connection;
use Plume\Extension\Hooks;
use Plume\Providers\ProviderFactory;
use Plume\Providers\WordPressAi\Connectors;
use Plume\Proxy\SiteRegistration;
use Plume\Settings\ProviderSettings;
use Plume\Telemetry\Consent;
use Plume\Telemetry\Telemetry;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `POST /plume/v1/connection`.
 *
 * Its own route because `/wp/v2/settings` cannot also register the site and report the result.
 *
 * @since NEXT_VERSION
 */
class ConnectionRestController {

	/**
	 * Register the route.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_routes(): void {
		register_rest_route(
			'plume/v1',
			'/connection',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ self::class, 'save' ],
				'permission_callback' => [ self::class, 'check_permission' ],
				'args'                => [
					// No sanitize_callback: one without rest_validate_request_arg switches off the enum check.
					'route'       => [
						'type'     => 'string',
						'required' => true,
						'enum'     => Connection::ROUTES,
					],
					'share_usage' => [
						'type'     => 'boolean',
						'required' => false,
					],
				],
			]
		);
	}

	/**
	 * Only an administrator may connect the site.
	 *
	 * @since NEXT_VERSION
	 * @return bool|\WP_Error
	 */
	public static function check_permission(): bool|\WP_Error {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to manage plugin settings.', 'plume' ),
				[ 'status' => 403 ]
			);
		}
		return true;
	}

	/**
	 * Store the choice, record the usage answer and register the site.
	 *
	 * Plume credits are kept even when the site cannot be registered, so pressing again
	 * only tries the connection. A provider connected in WordPress is checked first and not
	 * stored unless it can write text; choosing it never contacts Plume's service.
	 *
	 * @since NEXT_VERSION
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return WP_REST_Response `route`, `status` (`ready`, `unreachable`, `retry` or `refused`) and `message`.
	 */
	public static function save( WP_REST_Request $request ): WP_REST_Response {
		$route     = (string) $request->get_param( 'route' );
		$connected = Connection::CONNECTED === $route;
		$factory   = null;

		if ( $connected ) {
			$factory = new ProviderFactory( new ProviderSettings() );
			if ( ! $factory->check_connected_provider() ) {
				return self::answer( $route, 'refused', __( 'No AI provider set up in WordPress can write text yet. Check Settings → Connectors in WordPress, then try again.', 'plume' ) );
			}
		}

		Connection::set( $route );

		// Absent means the question was not shown, so no answer is recorded.
		$share = $request->get_param( 'share_usage' );
		if ( null !== $share ) {
			Consent::set( rest_sanitize_boolean( $share ) ? Consent::YES : Consent::NO, 'onboarding' );
		}

		if ( ! $connected && ! SiteRegistration::is_registered() ) {
			// Like the retry button, this skips the backoff because a person pressed.
			SiteRegistration::record_registration_outcome( SiteRegistration::register() );
		}

		$status  = 'ready';
		$message = '';
		if ( $connected && $factory instanceof ProviderFactory ) {
			if ( ( new Connectors( $factory ) )->only_untested_providers() ) {
				$message = __( 'Plume has not been tested with this provider.', 'plume' );
			}
		} elseif ( ! SiteRegistration::is_registered() ) {
			$failure = SiteRegistration::get_permanent_failure();
			$status  = null === $failure ? 'retry' : 'unreachable';
			$message = null === $failure ? '' : $failure['message'];
		}

		// Only queued (no-op without consent): sent later by cron, never next to the
		// registration call above.
		Telemetry::record( 'onboarding_done', [ 'route' => $route ] );

		do_action( Hooks::CONNECTION_CHOSEN, $route ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Hooks::CONNECTION_CHOSEN is 'plume_connection_chosen'.

		return self::answer( $route, $status, $message );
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
