<?php
/**
 * Handles site registration with the Cloudflare Worker AI proxy.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Proxy;

use WP_Error;
use Plume\Admin\ActivationVerifyRestController;
use Plume\Core\Connection;
use Plume\Payments\TierUpdateWebhookController;
use Plume\Tiers\TierConfig;
use Plume\Tiers\TierManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles auto-registration of this site with the Cloudflare Worker proxy.
 *
 * On first activation the site sends its home URL to the /register endpoint
 * and stores the returned token in wp_options. Subsequent requests use
 * this token for Bearer authentication.
 *
 * @since 1.2.0
 */
class SiteRegistration {

	public const OPTION_TOKEN = 'plume_site_token';

	/**
	 * Option key for the per-site HMAC secret used to authenticate Worker → WP
	 * tier-update pushes. Canonical definition lives in TierUpdateWebhookController;
	 * referenced here for symmetry with OPTION_TOKEN.
	 *
	 * @since 1.9.0
	 */
	public const OPTION_SECRET = TierUpdateWebhookController::OPTION_SECRET;

	/**
	 * Option key storing diagnostic details of a permanent (non-retryable)
	 * registration failure: `{ reason: string, message: string }`.
	 *
	 * Cleared automatically on the next successful (or merely transient-failing)
	 * registration attempt — see record_registration_outcome().
	 *
	 * @since 1.13.3
	 */
	public const OPTION_PERMANENT_FAILURE = 'plume_reg_permanent_failure';

	/**
	 * Backoff applied after a permanent verification failure — much longer than
	 * TRANSIENT_BACKOFF because retrying a structurally broken install (e.g.
	 * localhost, invalid TLS, a login wall) cannot succeed until the admin
	 * changes something, so there is no value in re-attempting every 5 minutes.
	 *
	 * @since 1.13.3
	 */
	public const PERMANENT_BACKOFF = 6 * HOUR_IN_SECONDS;

	/**
	 * Worker-reported verification-failure reasons treated as permanent —
	 * retrying will never succeed until the admin fixes the underlying
	 * condition. Mirrors plume-proxy/src/types.ts::VerificationFailureReason
	 * minus 'timeout' and 'http_error', which stay transient, plus
	 * 'site_blocked', the Worker's refusal in plume-proxy/src/blocklist.ts.
	 *
	 * @since 1.13.3
	 * @since 2.4.0 Added site_blocked.
	 * @var string[]
	 */
	public const PERMANENT_VERIFICATION_REASONS = [
		'network_error',
		'tls_error',
		'http_unauthorized',
		'http_forbidden',
		'site_blocked',
	];

	private const TRANSIENT_BACKOFF = 'plume_reg_backoff';

	/**
	 * Token of a site that connected for photo background removal only (connect_photos()).
	 * Nothing but that feature reads it, so the site's choice of how it writes is unchanged.
	 *
	 * @since NEXT_VERSION
	 */
	public const OPTION_PHOTO_TOKEN = 'plume_photo_token';

	/**
	 * The tier-sync secret the service sent with that token. Kept apart from OPTION_SECRET,
	 * which would mark the site as using Plume credits (Connection::adopt_existing()), and
	 * copied there if the site later does.
	 *
	 * @since NEXT_VERSION
	 */
	private const OPTION_PHOTO_SECRET = 'plume_photo_secret';

	/**
	 * Return the stored site token, or an empty string if not yet registered.
	 *
	 * The one place the token is read, so while the site uses its WordPress AI provider
	 * every caller sees "not registered" and nothing contacts the service. The stored
	 * token and plan stay, so switching back needs no new registration.
	 *
	 * @since 1.2.0
	 * @since 2.7.0 Empty while the route is `connected`, and while the site waits for a choice.
	 * @return string Stored site token, or empty string when not yet registered or not in use.
	 */
	public static function get_site_token(): string {
		if ( Connection::CONNECTED === Connection::get() || Connection::must_choose() ) {
			return '';
		}
		return (string) get_option( self::OPTION_TOKEN, '' );
	}

	/**
	 * The token to remove photo backgrounds with: the site's own where it has one, else the
	 * one from connect_photos().
	 *
	 * @since NEXT_VERSION
	 * @return string Token, or empty string when the site has not connected.
	 */
	public static function get_photo_token(): string {
		if ( Connection::must_choose() ) {
			return '';
		}
		$token = self::get_site_token();
		return '' !== $token ? $token : (string) get_option( self::OPTION_PHOTO_TOKEN, '' );
	}

	/**
	 * Drop a photo token the service no longer accepts.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function forget_photo_token(): void {
		delete_option( self::OPTION_PHOTO_TOKEN );
	}

	/**
	 * Connect for photo background removal only, on a site that does not use Plume credits.
	 *
	 * It sends the site address, so the only caller is the request in which an administrator
	 * chose to connect. It leaves the chosen route, the plan and the site token alone.
	 *
	 * @since NEXT_VERSION
	 * @return WP_Error|null Null when connected, otherwise the reason it is not.
	 */
	public static function connect_photos(): ?WP_Error {
		if ( Connection::must_choose() ) {
			return Connection::refusal();
		}

		$body = self::handshake();
		if ( $body instanceof WP_Error ) {
			return $body;
		}

		update_option( self::OPTION_PHOTO_TOKEN, sanitize_text_field( $body['token'] ), false );
		if ( ! empty( $body['tier_sync_secret'] ) && is_string( $body['tier_sync_secret'] ) ) {
			update_option( self::OPTION_PHOTO_SECRET, sanitize_text_field( $body['tier_sync_secret'] ), false );
		}

		return null;
	}

	/**
	 * Drop a token the service no longer accepts, and register again once this request ends.
	 *
	 * Registering at shutdown keeps the caller from waiting for it, so the current request
	 * still fails and the next one uses the new token.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function forget_token(): void {
		delete_option( self::OPTION_TOKEN );
		// A late priority: the refusal can arrive during a shutdown task, and WordPress only runs a
		// callback added at a later priority than the one that is running.
		add_action( 'shutdown', [ self::class, 'maybe_register' ], 200 );
	}

	/**
	 * Return true when a site token is present.
	 *
	 * @since 1.2.0
	 * @return bool True when a site token is stored in wp_options.
	 */
	public static function is_registered(): bool {
		return '' !== self::get_site_token();
	}

	/**
	 * Return the standard WP_Error for callers that require the site to be registered.
	 *
	 * Shared by LicenceLink and TierSync so the error code and message cannot drift apart.
	 *
	 * @since 2.4.0
	 * @return WP_Error
	 */
	public static function not_registered_error(): WP_Error {
		return new WP_Error( 'not_registered', __( 'This site is not connected to the Plume managed service yet.', 'plume' ) );
	}

	/**
	 * Register with the proxy Worker if not already registered.
	 *
	 * Idempotent — skips silently if a token is already stored.
	 *
	 * Not hooked eagerly anywhere: ProxyClient and ChatRestController schedule
	 * this on `shutdown` when a user-initiated proxy request finds no site
	 * token, so the site URL is only transmitted after the admin has actually
	 * used an AI feature (WP.org Guideline 7 — no phoning home without consent).
	 *
	 * @since 1.2.0
	 * @since 1.12.0 No longer hooked to admin_init; registration is lazy,
	 *                      scheduled on shutdown of the first proxy-backed request.
	 * @since 1.13.3 Delegates outcome handling (backoff + permanent-failure
	 *                      bookkeeping) to record_registration_outcome().
	 * @since 2.6.0 Does nothing until an administrator has chosen Plume credits.
	 * @return void
	 */
	public static function maybe_register(): void {
		if ( self::is_registered() || ! Connection::allows_managed() ) {
			return;
		}

		if ( get_transient( self::TRANSIENT_BACKOFF ) ) {
			return;
		}

		self::record_registration_outcome( self::register() );
	}

	/**
	 * Register now when the site has no token yet, and report the outcome.
	 *
	 * Like maybe_register(), but for callers that must know whether the site is
	 * registered afterwards (for example an add-on that links a licence to the site
	 * token). Respects the same backoff, so repeated calls never hammer the Worker.
	 *
	 * @since 2.4.0
	 * @since 2.6.0 Returns Connection::refusal() until Plume credits are chosen.
	 * @since 2.7.0 On the `connected` route, the same code with a message about the allowance.
	 * @return WP_Error|null Null when the site is registered, otherwise the reason it is not.
	 */
	public static function ensure_registered(): ?WP_Error {
		if ( self::is_registered() ) {
			return null;
		}

		// Add-ons ask this to link a licence, which would change nothing on this route.
		if ( Connection::CONNECTED === Connection::get() ) {
			return new WP_Error( 'connection_not_chosen', __( 'Switch to Plume credits to use the larger allowance.', 'plume' ) );
		}

		if ( ! Connection::allows_managed() ) {
			// Returned, never recorded: a recorded outcome would set a backoff that
			// delays the first real attempt.
			return Connection::refusal();
		}

		if ( get_transient( self::TRANSIENT_BACKOFF ) ) {
			return self::get_unavailable_error();
		}

		$result = self::register();
		self::record_registration_outcome( $result );

		return is_wp_error( $result ) ? $result : null;
	}

	/**
	 * Register this site for Plume credits and store its token.
	 *
	 * @since 1.2.0
	 * @since 2.6.0 Refuses to send anything until Plume credits are chosen.
	 * @return string|WP_Error The stored site token on success, or a WP_Error on failure.
	 */
	public static function register(): string|WP_Error {
		// Last line of defence: no caller can send the site address without a choice.
		if ( ! Connection::allows_managed() ) {
			return Connection::refusal();
		}

		$body = self::handshake();
		if ( $body instanceof WP_Error ) {
			return $body;
		}

		$token = sanitize_text_field( $body['token'] );
		update_option( self::OPTION_TOKEN, $token );

		self::store_worker_tier_state( $body );

		// The service sends the secret to a new site only, and connect_photos() may have been first.
		// Only for the same token: the record it belongs to may have been replaced since.
		$photo_secret = (string) get_option( self::OPTION_PHOTO_SECRET, '' );
		if ( '' !== $photo_secret && hash_equals( (string) get_option( self::OPTION_PHOTO_TOKEN, '' ), $token ) && '' === (string) get_option( self::OPTION_SECRET, '' ) ) {
			update_option( self::OPTION_SECRET, $photo_secret, false );
		}

		return $token;
	}

	/**
	 * Ask the Worker for this site's token. Sends the site address: callers hold the consent.
	 *
	 * Performs a two-step challenge handshake: fetches a single-use challenge
	 * token from the Worker, stores it as a transient so the Worker callback
	 * can verify it, then sends the challenge alongside the site URL.
	 *
	 * @since NEXT_VERSION Taken out of register().
	 * @return array<string, mixed>|WP_Error The Worker's answer, with a `token`, or a WP_Error.
	 */
	private static function handshake(): array|WP_Error {
		$proxy_url = TierConfig::get_proxy_url();

		// Step 1 — fetch a single-use challenge from the Worker.
		$challenge_response = wp_remote_get(
			$proxy_url . '/activation-challenge',
			[ 'timeout' => 10 ]
		);

		if ( is_wp_error( $challenge_response ) ) {
			return $challenge_response;
		}

		$challenge_code = (int) wp_remote_retrieve_response_code( $challenge_response );
		$challenge_body = json_decode( wp_remote_retrieve_body( $challenge_response ), true ) ?? [];

		if ( 200 !== $challenge_code || empty( $challenge_body['challenge'] ) ) {
			return new WP_Error( 'challenge_failed', "Could not obtain activation challenge (HTTP {$challenge_code})" );
		}

		$challenge = sanitize_text_field( $challenge_body['challenge'] );

		// Step 2 — store the challenge locally so the Worker callback succeeds.
		ActivationVerifyRestController::store_challenge( $challenge );

		// Step 3 — register with the Worker, sending the challenge token.
		$response = wp_remote_post(
			$proxy_url . '/register',
			[
				'headers' => array_merge( [ 'Content-Type' => 'application/json' ], ProxyClient::stats_headers() ),
				'body'    => wp_json_encode(
					[
						'site_url'        => home_url(),
						'challenge_token' => $challenge,
					]
				),
				// Increased timeout: Worker makes a callback to this site before responding.
				'timeout' => 20,
			]
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true ) ?? [];

		if ( ( 200 !== $code && 201 !== $code ) || empty( $body['token'] ) ) {
			$reason = $body['reason'] ?? '';
			if ( 403 === $code && in_array( $reason, self::PERMANENT_VERIFICATION_REASONS, true ) ) {
				return new WP_Error(
					'site_unreachable',
					self::permanent_failure_message( $reason ),
					[
						'permanent' => true,
						'reason'    => $reason,
						'status'    => $body['status'] ?? null,
					]
				);
			}
			return new WP_Error( 'registration_failed', "Proxy registration returned HTTP {$code}" );
		}

		return $body;
	}

	/**
	 * Return the plugin's own fixed, translatable copy for a permanent
	 * verification-failure reason.
	 *
	 * Deliberately never echoes the Worker's raw `reason`/error text — the
	 * displayed message is always this plugin's own canned copy, so wording
	 * stays under the plugin's control regardless of what the Worker sends.
	 *
	 * @since 1.13.3
	 * @param string $reason One of PERMANENT_VERIFICATION_REASONS, or an unrecognised value.
	 * @return string Translatable, user-facing diagnostic message.
	 */
	public static function permanent_failure_message( string $reason ): string {
		switch ( $reason ) {
			case 'network_error':
				return __( 'Plume AI could not reach this site from the internet. This usually means the site is only available locally (e.g. localhost or a development environment) and has no public address.', 'plume' );
			case 'tls_error':
				return __( 'Plume AI could not verify this site\'s security certificate. Please check that the site has a valid, trusted SSL/TLS certificate.', 'plume' );
			case 'http_unauthorized':
				return __( 'Plume AI could not reach this site because it is protected by a login wall (HTTP Basic Auth). Please allow public access to the verification endpoint, or remove the login wall.', 'plume' );
			case 'http_forbidden':
				return __( 'Plume AI could not reach this site because it appears to be blocked by a firewall, VPN, IP allow-list, or security plugin. Please allow outside access to the verification endpoint.', 'plume' );
			case 'site_blocked':
				return __( 'Plume AI is not available for this site. If you think this is a mistake, please contact Plume support.', 'plume' );
			default:
				return __( 'Plume AI could not verify that this site is publicly reachable, and this issue is unlikely to resolve on its own.', 'plume' );
		}
	}

	/**
	 * Return the stored permanent-failure diagnostic, if one is on record.
	 *
	 * @since 1.13.3
	 * @return array{reason: string, message: string}|null The stored diagnostic, or null when none is recorded.
	 */
	public static function get_permanent_failure(): ?array {
		$stored = get_option( self::OPTION_PERMANENT_FAILURE, null );
		if ( ! is_array( $stored ) || empty( $stored['reason'] ) || empty( $stored['message'] ) ) {
			return null;
		}
		return $stored;
	}

	/**
	 * Clear any stored permanent-failure diagnostic.
	 *
	 * @since 1.13.3
	 * @return void
	 */
	public static function clear_permanent_failure(): void {
		delete_option( self::OPTION_PERMANENT_FAILURE );
	}

	/**
	 * Single source of truth for the "site not yet usable" error surfaced to
	 * callers (ProxyClient::chat(), ChatRestController::send_message()) when
	 * no site token is available.
	 *
	 * Both call sites use this so their error codes/messages cannot drift
	 * apart: a permanent verification failure on record always wins over the
	 * generic "still connecting" message.
	 *
	 * @since 1.13.3
	 * @since 2.6.0 Returns Connection::refusal() first when nothing is chosen.
	 * @return WP_Error `connection_not_chosen` until Plume credits are chosen; `site_unreachable`
	 *                   when a permanent failure is stored; otherwise the existing generic
	 *                   `not_registered` "connecting…" error.
	 */
	public static function get_unavailable_error(): WP_Error {
		if ( ! Connection::allows_managed() ) {
			return Connection::refusal();
		}

		$permanent_failure = self::get_permanent_failure();
		if ( null !== $permanent_failure ) {
			return new WP_Error(
				'site_unreachable',
				$permanent_failure['message'],
				[
					'permanent' => true,
					'reason'    => $permanent_failure['reason'],
				]
			);
		}

		// This code is one of REGISTRATION_RETRY_CODES in src/admin/components/Chat/ChatApp.jsx,
		// which silently retries the request instead of surfacing this to the user immediately.
		return new WP_Error( 'not_registered', __( 'Connecting this site to Plume AI. Please try sending your message again in a moment.', 'plume' ) );
	}

	/**
	 * Record the outcome of a registration attempt and set the appropriate backoff.
	 *
	 * On success or a transient failure: clears any stored permanent-failure
	 * diagnostic and sets the existing 5-minute backoff transient so
	 * maybe_register() doesn't hammer the Worker on every request. On a
	 * permanent failure: stores the diagnostic (so get_unavailable_error() and
	 * the admin notice can surface it) and sets a much longer 6-hour backoff —
	 * there's no value in retrying a structurally broken install every 5 minutes.
	 *
	 * @since 1.13.3
	 * @param string|WP_Error $result The return value of register().
	 * @return void
	 */
	public static function record_registration_outcome( string|WP_Error $result ): void {
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			if ( is_array( $data ) && ! empty( $data['permanent'] ) ) {
				update_option(
					self::OPTION_PERMANENT_FAILURE,
					[
						'reason'  => $data['reason'] ?? '',
						'message' => $result->get_error_message(),
					],
					false
				);
				set_transient( self::TRANSIENT_BACKOFF, 1, self::PERMANENT_BACKOFF );
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( '[Plume] Site registration permanently failed: ' . $result->get_error_message() );
				return;
			}

			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( '[Plume] Site registration failed: ' . $result->get_error_message() );
		}

		// Success, or a transient (non-permanent) failure: clear any stale
		// permanent-failure diagnostic and fall back to the short backoff.
		self::clear_permanent_failure();
		set_transient( self::TRANSIENT_BACKOFF, 1, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Retrieve the existing tier-sync secret from the Worker.
	 *
	 * Used by the backfill admin notice for sites registered before the
	 * tier-sync handshake existed. Returns the already-stored secret; a new one
	 * is generated and stored only the first time, for sites that have none.
	 * Bearer-authenticated using the existing site token.
	 *
	 * @since 1.9.0
	 * @return string|WP_Error The secret on success, or a WP_Error on failure.
	 */
	public static function rotate_secret(): string|WP_Error {
		$token = self::get_site_token();
		if ( '' === $token ) {
			return new WP_Error( 'not_registered', __( 'This site is not registered with Plume AI.', 'plume' ) );
		}

		$response = wp_remote_post(
			TierConfig::get_proxy_url() . '/rotate-secret',
			[
				'headers' => [
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				],
				'body'    => wp_json_encode( new \stdClass() ),
				'timeout' => 10,
			]
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true ) ?? [];

		if ( 200 !== $code || empty( $body['tier_sync_secret'] ) ) {
			return new WP_Error( 'rotate_failed', "Proxy /rotate-secret returned HTTP {$code}" );
		}

		$secret = sanitize_text_field( $body['tier_sync_secret'] );
		update_option( self::OPTION_SECRET, $secret, false );

		if ( isset( $body['tier'] ) && is_string( $body['tier'] ) ) {
			TierManager::set_site_tier( sanitize_text_field( $body['tier'] ) );
		}

		return $secret;
	}

	/**
	 * Persist Worker-supplied tier-sync state (secret + initial tier).
	 *
	 * Extracted so /register and /rotate-secret share identical handling.
	 * Silently skips fields the Worker omits (legacy compat: pre-1.9 Workers
	 * return only `{ token, tier }`; older still return just `{ token }`).
	 *
	 * @since 1.9.0
	 * @param array<string, mixed> $body Decoded Worker response body.
	 * @return void
	 */
	private static function store_worker_tier_state( array $body ): void {
		if ( ! empty( $body['tier_sync_secret'] ) && is_string( $body['tier_sync_secret'] ) ) {
			$secret = sanitize_text_field( $body['tier_sync_secret'] );
			// autoload=false: only consulted by the tier-update webhook receiver.
			update_option( self::OPTION_SECRET, $secret, false );
		}
		if ( isset( $body['tier'] ) && is_string( $body['tier'] ) ) {
			TierManager::set_site_tier( sanitize_text_field( $body['tier'] ) );
		}
	}
}
