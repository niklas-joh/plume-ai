<?php
/**
 * Sends authenticated requests to the Cloudflare Worker AI proxy.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Proxy;

use WP_Error;
use Plume\Providers\HttpTimeout;
use Plume\Telemetry\Surface;
use Plume\Tiers\TierConfig;
use Plume\Tiers\UsageTracker;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends Bearer-token-authenticated requests to the Cloudflare Worker proxy.
 *
 * Free/Trial/Pro Managed users are routed through this class for all providers
 * (Claude, OpenAI, Gemini). The Pro BYOK tier bypasses this class entirely and
 * calls the provider's own API directly.
 *
 * The Worker may serve a request for a provider it has disabled with Claude (#1020);
 * the response then carries the model that really answered, and the plugin records it.
 *
 * @since 1.2.0
 */
class ProxyClient {

	/**
	 * Option holding whether the site shares usage statistics with the managed service.
	 *
	 * @since NEXT_VERSION
	 */
	public const OPTION_SHARE_USAGE_STATS = 'plume_share_usage_stats';

	/**
	 * Whether the site shares usage statistics with the managed service.
	 *
	 * Defaults to true when the option was never saved, so the option name and the
	 * default-true semantics live in exactly one place for every reader.
	 *
	 * @since NEXT_VERSION
	 * @return bool True when the site shares statistics (the default), false when it has opted out.
	 */
	public static function shares_usage_stats(): bool {
		return (bool) get_option( self::OPTION_SHARE_USAGE_STATS, true );
	}

	/**
	 * Request headers that tell the Worker not to record usage statistics.
	 *
	 * Only the statistics are skipped; the Worker still counts credits.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, string> The opt-out header when the site has opted out, otherwise empty.
	 */
	public static function stats_headers(): array {
		if ( self::shares_usage_stats() ) {
			return [];
		}
		return [ 'X-Plume-No-Stats' => '1' ];
	}

	/**
	 * Send a chat request through the Cloudflare proxy.
	 *
	 * The Worker's KV store is the sole source of truth for credit enforcement —
	 * there is no local WordPress-side pre-check; a request that has exhausted
	 * its credits still reaches the Worker and is rejected there with a 429.
	 *
	 * @since 1.2.0
	 * @since NEXT_VERSION Sends the 'surface' option to the Worker.
	 * @since NEXT_VERSION Records the Worker's site-wide credits used (#1107).
	 * @param array<array{role: string, content: string}> $messages  Chat message history.
	 * @param string                                      $feature  Feature tag the Worker uses for credit-cost lookup: 'chat', 'generator', or 'seo'. Image generation routes through generate_image() → post() directly and never reaches chat().
	 * @param array<string, mixed>                        $options   Supports 'model', 'max_tokens', 'system', 'tools', 'timeout' (seconds; defaults to PLUME_HTTP_TIMEOUT), 'surface' (plugin screen, Surface::VALUES; statistics only).
	 * @param string                                      $provider  Provider slug: 'claude', 'openai', or 'gemini'. Defaults to 'claude'.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function chat( array $messages, string $feature, array $options = [], string $provider = 'claude' ): array|WP_Error {
		$token = SiteRegistration::get_site_token();
		if ( empty( $token ) ) {
			// Inline registration risks a loopback deadlock on single-worker setups because
			// the Worker's challenge callback is a fresh HTTP request that would queue behind
			// the in-flight request.
			if ( ! has_action( 'shutdown', [ SiteRegistration::class, 'maybe_register' ] ) ) {
				add_action( 'shutdown', [ SiteRegistration::class, 'maybe_register' ] );
			}
			// Routed through SiteRegistration so a permanent verification failure on
			// record (site_unreachable) takes precedence over the generic "still
			// connecting" not_registered message — the two call sites can't drift.
			// This code (or 'not_registered') is one of REGISTRATION_RETRY_CODES in
			// src/admin/components/Chat/ChatApp.jsx; site_unreachable is deliberately
			// NOT in that set, so it surfaces immediately instead of being retried.
			return SiteRegistration::get_unavailable_error();
		}

		$user_id = get_current_user_id();

		$payload = [
			'messages' => $messages,
			'provider' => $provider,
			'feature'  => $feature,
		];

		if ( isset( $options['model'] ) ) {
			$payload['model'] = $options['model'];
		}
		if ( isset( $options['max_tokens'] ) ) {
			$payload['max_tokens'] = $options['max_tokens'];
		}
		if ( isset( $options['system'] ) ) {
			$payload['system'] = $options['system'];
		}
		if ( ! empty( $options['tools'] ) ) {
			$payload['tools'] = $options['tools'];
		}
		// Used only for statistics, so it is left out when the site does not share them.
		$surface = Surface::normalise( $options['surface'] ?? '' );
		if ( '' !== $surface && self::shares_usage_stats() ) {
			$payload['surface'] = $surface;
		}

		$body_json = wp_json_encode( $payload );
		if ( false === $body_json ) {
			return new WP_Error( 'json_encode_failed', __( 'Failed to encode request payload.', 'plume' ) );
		}

		// A client-side setting: deliberately not part of the payload sent to the Worker.
		$timeout = HttpTimeout::resolve( (int) ( $options['timeout'] ?? 0 ), PLUME_HTTP_TIMEOUT );

		$response = wp_remote_post(
			TierConfig::get_proxy_url() . '/v1/chat',
			[
				'headers' => array_merge(
					[
						'Content-Type'  => 'application/json',
						'Authorization' => 'Bearer ' . $token,
					],
					self::stats_headers()
				),
				'body'    => $body_json,
				'timeout' => $timeout,
			]
		);

		if ( is_wp_error( $response ) ) {
			if ( HttpTimeout::is_timeout( $response ) ) {
				return new WP_Error( HttpTimeout::ERROR_CODE, HttpTimeout::message() );
			}
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true ) ?? [];

		if ( 429 === $code ) {
			// The Worker's site-wide total (#1107): a limit reached by another author shows here too.
			UsageTracker::record_site_used( $body['used'] ?? null, $body['credits_month'] ?? null );
			return new WP_Error( 'rate_limit_exceeded', __( 'Monthly usage limit reached.', 'plume' ) );
		}

		if ( 401 === $code ) {
			// Token may be stale — clear it so maybe_register() re-issues on the next proxy call.
			// Re-registration is async; the current request cannot be retried transparently.
			// TODO #326: inline register() + retry once to avoid user-visible auth errors.
			delete_option( SiteRegistration::OPTION_TOKEN );
			if ( ! has_action( 'shutdown', [ SiteRegistration::class, 'maybe_register' ] ) ) {
				add_action( 'shutdown', [ SiteRegistration::class, 'maybe_register' ] );
			}
			// This code is one of REGISTRATION_RETRY_CODES in src/admin/components/Chat/ChatApp.jsx,
			// which silently retries the request instead of surfacing this to the user immediately.
			return new WP_Error( 'auth_failed', __( 'Reconnecting this site to Plume AI - Write and Design. Please try sending your message again in a moment.', 'plume' ) );
		}

		// The Worker reports upstream provider failures (retired model, depleted provider
		// credit, overload) with a neutral code. A code-less 500 + 'Internal proxy error' pair
		// is what Workers deployed before that code existed return, so both are treated the
		// same. Current Workers tag their own faults with `internal_error`; those fall through
		// to service_error so a Worker bug is not misreported as a provider outage.
		if (
			( 503 === $code && 'provider_unavailable' === ( $body['code'] ?? '' ) )
			|| ( 500 === $code && 'Internal proxy error' === ( $body['error'] ?? '' ) && ! isset( $body['code'] ) )
		) {
			return new WP_Error( 'provider_unavailable', __( 'This AI model is temporarily unavailable. Please try again later or choose another model.', 'plume' ) );
		}

		// A fault in the Worker itself: keep the generic service_error code but never show the
		// Worker's non-localised, developer-facing text.
		if ( 500 === $code && 'internal_error' === ( $body['code'] ?? '' ) ) {
			return new WP_Error( 'service_error', __( 'Something went wrong on our side. Please try again in a moment.', 'plume' ) );
		}

		if ( $code < 200 || $code >= 300 ) {
			// translators: %d is the HTTP status code returned by the service.
			return new WP_Error( 'service_error', $body['error'] ?? sprintf( __( 'Plume AI - Write and Design returned HTTP %d', 'plume' ), $code ) );
		}

		// Chat credits are logged once, as an accumulated sum across all agentic-loop
		// iterations, by ChatRestController::send_message() after the loop completes
		// (each iteration is billed individually by the Worker; PHP sums what it reports).
		// The per-iteration ProxyClient call must not additionally log them here.
		if ( isset( $body['credits_charged'] ) && 'chat' !== $feature ) {
			UsageTracker::log_usage( (int) $body['credits_charged'], $user_id );
		}

		// Every managed feature goes through here, so this one call keeps the site-wide
		// figure current for all of them (#1107). Unlike log_usage() above it is a
		// running total, so recording it on every agentic-loop iteration is correct.
		if ( isset( $body['credits_used'] ) ) {
			UsageTracker::record_site_used( $body['credits_used'], $body['credits_month'] ?? null );
		}

		return $body;
	}
}
