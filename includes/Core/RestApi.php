<?php
/**
 * The one way the free plugin registers a REST route, with the rule for who may call it.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers Plume's REST routes.
 *
 * Controllers register through register(), so a route cannot be added without saying who
 * may call it, and the namespace (and a version bump, e.g. plume/v2) lives in one place.
 * PHPCS forbids calling register_rest_route() anywhere else in includes/.
 *
 * @since 1.9.0
 */
final class RestApi {

	public const API_NAMESPACE = 'plume/v1';

	/**
	 * Prevent instantiation: every member is static.
	 *
	 * @since 1.9.0
	 */
	private function __construct() {}

	/**
	 * Register a route under the Plume namespace with one permission rule for all its methods.
	 *
	 * The rule is set on the route, or on each endpoint when the route has several, and replaces
	 * any `permission_callback` already there. Named keys of a several-endpoint route, such as
	 * `schema`, are left alone. A route open to everyone has to say so with `__return_true`.
	 *
	 * @since 2.7.0
	 * @param string   $route      Route below the namespace, e.g. '/settings'.
	 * @param callable $permission Who may call the route, as core's `permission_callback`.
	 * @param array    $args       Route arguments, as register_rest_route() takes them.
	 * @param string   $space      Namespace, for the sign-in routes that sit beside the MCP address.
	 * @return void
	 */
	public static function register( string $route, callable $permission, array $args, string $space = self::API_NAMESPACE ): void {
		$endpoints = \array_filter( \array_keys( $args ), 'is_int' );
		if ( [] === $endpoints ) {
			$args['permission_callback'] = $permission;
		}
		foreach ( $endpoints as $key ) {
			$args[ $key ]['permission_callback'] = $permission;
		}

		\register_rest_route( $space, $route, $args );
	}

	/**
	 * A permission rule that lets through whoever holds a capability and answers 403 to everyone else.
	 *
	 * @since 2.7.0
	 * @param string $cap     Capability the person must hold.
	 * @param string $message Translated refusal. Empty gives "Insufficient permissions.".
	 * @return \Closure Returns true, or a WP_Error with status 403.
	 */
	public static function require_cap( string $cap, string $message = '' ): \Closure {
		return static function () use ( $cap, $message ): bool|\WP_Error {
			if ( \current_user_can( $cap ) ) {
				return true;
			}

			return new \WP_Error(
				'rest_forbidden',
				'' === $message ? \__( 'Insufficient permissions.', 'plume' ) : $message,
				[ 'status' => 403 ]
			);
		};
	}
}
