<?php
/**
 * Tells the managed service which Freemius install this site is.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Proxy;

use Plume\Tiers\TierConfig;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Client for the Worker's `POST /v1/licence/link`.
 *
 * Plume Pro calls this through the Extension API (`Api::link_licence()`), never directly.
 * The Worker checks the install and licence with Freemius itself and trusts nothing it is
 * sent here, so the site token is the only secret that leaves the site, and it goes only
 * to the managed service.
 *
 * @since NEXT_VERSION
 */
final class LicenceLink {

	/**
	 * HTTP timeout in seconds. The Worker makes up to two calls to Freemius before it answers.
	 *
	 * @since NEXT_VERSION
	 */
	public const TIMEOUT = 15;

	/**
	 * Ask the Worker to link this site's Freemius install to the managed allowance.
	 *
	 * @since NEXT_VERSION
	 * @param string $install_id Freemius install id (digits only).
	 * @param string $license_id Freemius licence id (digits only), or '' when the install has none.
	 * @return array{linked: bool, tier: string, reason: string}|WP_Error The Worker's answer. `linked` is
	 *         false, with a `reason`, when the licence does not currently grant the Pro allowance.
	 *         `reason` is a machine code, not text to show an administrator.
	 */
	public static function link( string $install_id, string $license_id = '' ): array|WP_Error {
		if ( 1 !== preg_match( '/^[1-9]\d{0,19}$/', $install_id ) || ( '' !== $license_id && 1 !== preg_match( '/^[1-9]\d{0,19}$/', $license_id ) ) ) {
			return new WP_Error( 'invalid_install_id', __( 'The Freemius install or licence number is not valid.', 'plume' ) );
		}

		$token = SiteRegistration::get_site_token();
		if ( '' === $token ) {
			return new WP_Error( 'not_registered', __( 'This site is not connected to the Plume managed service yet.', 'plume' ) );
		}

		$payload = [ 'install_id' => $install_id ];
		if ( '' !== $license_id ) {
			$payload['license_id'] = $license_id;
		}

		$response = wp_remote_post(
			TierConfig::get_proxy_url() . '/v1/licence/link',
			[
				'headers' => [
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				],
				'body'    => wp_json_encode( $payload ),
				'timeout' => self::TIMEOUT,
			]
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( wp_remote_retrieve_body( $response ), true );
		$body   = is_array( $body ) ? $body : [];

		if ( 200 === $status ) {
			$tier = isset( $body['tier'] ) && is_string( $body['tier'] ) ? $body['tier'] : '';
			if ( ! array_key_exists( 'linked', $body ) || ! is_bool( $body['linked'] ) || ! in_array( $tier, TierConfig::get_valid_tiers(), true ) ) {
				return self::failure( 'bad_response' );
			}
			return [
				'linked' => $body['linked'],
				'tier'   => $tier,
				'reason' => isset( $body['reason'] ) && is_string( $body['reason'] ) ? $body['reason'] : '',
			];
		}

		return self::failure( isset( $body['error'] ) && is_string( $body['error'] ) ? $body['error'] : '' );
	}

	/**
	 * Turn a Worker error code into a WP_Error with a plain message.
	 *
	 * Any code not listed is reported as `link_failed`, so a new Worker code cannot put
	 * arbitrary text in front of an administrator.
	 *
	 * @param string $code Error code from the Worker's JSON body, or ''.
	 * @return WP_Error
	 */
	private static function failure( string $code ): WP_Error {
		$messages = [
			'too_soon'             => __( 'The licence was checked a moment ago. Try again in a minute.', 'plume' ),
			'not_enabled'          => __( 'The Plume managed service is not ready to link licences yet.', 'plume' ),
			'freemius_unavailable' => __( 'The licence service could not be reached. Try again later.', 'plume' ),
			'licence_unreadable'   => __( 'The licence could not be read. Try again later.', 'plume' ),
			'site_mismatch'        => __( 'This licence is registered for a different site address.', 'plume' ),
			'licence_mismatch'     => __( 'The licence details on this site are out of date. Refresh the licence and try again.', 'plume' ),
			'install_held'         => __( 'Another copy of this site is already using the licence. Contact support to move it.', 'plume' ),
			'invalid_install_id'   => __( 'The Freemius install or licence number is not valid.', 'plume' ),
			'bad_response'         => __( 'The Plume managed service gave an answer this version of Plume does not understand.', 'plume' ),
		];
		if ( ! isset( $messages[ $code ] ) ) {
			return new WP_Error( 'link_failed', __( 'The licence could not be linked. Try again later.', 'plume' ) );
		}
		return new WP_Error( $code, $messages[ $code ] );
	}
}
