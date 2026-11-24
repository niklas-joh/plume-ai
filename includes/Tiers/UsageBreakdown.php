<?php
/**
 * Thin client for the managed Worker's GET /v1/usage-breakdown endpoint.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tiers;

use Plume\Proxy\SiteRegistration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fetches and caches the site's per-feature monthly usage breakdown (#860).
 *
 * The data is site-wide (keyed by the site token on the Worker), unlike the per-user
 * `used` figure from UsageTracker. It is display-only. Separate from WorkerConfig
 * because that class's tier guard and memo are specific to `/v1/config`.
 *
 * @since NEXT_VERSION
 */
final class UsageBreakdown {

	/**
	 * Transient holding the normalised breakdown, or self::UNAVAILABLE after a failure.
	 *
	 * @since NEXT_VERSION
	 */
	public const TRANSIENT = 'plume_usage_breakdown';

	/**
	 * Features reported per month, in display order.
	 *
	 * The PHP mirror of the Worker's `VALID_FEATURES` (plume-proxy/src/usageBreakdown.ts);
	 * both sides pin this literal in their tests.
	 *
	 * @since NEXT_VERSION
	 */
	public const FEATURES = [ 'chat', 'generator', 'seo', 'images' ];

	/**
	 * Months kept from the response: the current one plus the two before it.
	 *
	 * @since NEXT_VERSION
	 */
	private const MAX_MONTHS = 3;

	/**
	 * Transient sentinel cached after a failed fetch.
	 *
	 * @since NEXT_VERSION
	 */
	private const UNAVAILABLE = 'unavailable';

	/**
	 * Return the site's breakdown for the current month and the two before it.
	 *
	 * Cached for 5 minutes after a success. A failure, including a 404 from a Worker
	 * that does not have the endpoint yet, is cached for 60 seconds so a slow or old
	 * Worker cannot add the request timeout to every Usage screen load.
	 *
	 * @since NEXT_VERSION
	 * @return array{months: list<array{month: string, recorded: bool, features: array<string, array{credits: int, actions: int}>, total: array{credits: int, actions: int}}>}|null
	 *         Newest month first, or null for BYOK sites, unregistered sites and any failure.
	 */
	public static function get(): ?array {
		// BYOK sites never use managed credits, so there is nothing to show.
		if ( 'pro_byok' === TierManager::get_user_tier() ) {
			return null;
		}

		$token = SiteRegistration::get_site_token();
		if ( '' === $token ) {
			return null;
		}

		$cached = get_transient( self::TRANSIENT );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		if ( self::UNAVAILABLE === $cached ) {
			return null;
		}

		$response = wp_remote_get(
			TierConfig::get_proxy_url() . '/v1/usage-breakdown',
			[
				'headers' => [ 'Authorization' => 'Bearer ' . $token ],
				'timeout' => WorkerConfig::TIMEOUT,
			]
		);

		$result = null;
		if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$result = self::normalise( json_decode( wp_remote_retrieve_body( $response ), true ) );
		}

		if ( null === $result ) {
			set_transient( self::TRANSIENT, self::UNAVAILABLE, MINUTE_IN_SECONDS );
			return null;
		}

		set_transient( self::TRANSIENT, $result, 5 * MINUTE_IN_SECONDS );
		return $result;
	}

	/**
	 * Validate and normalise the Worker's response, which is not trusted.
	 *
	 * Keeps at most three well-formed months and only the known features, zero-fills
	 * missing ones, and computes each month's total here (the Worker sends none).
	 * The current month's site-wide `used` is recorded through UsageTracker, not
	 * returned (#1107).
	 *
	 * @since NEXT_VERSION
	 * @param mixed $body Decoded response body.
	 * @return array{months: list<array{month: string, recorded: bool, features: array<string, array{credits: int, actions: int}>, total: array{credits: int, actions: int}}>}|null
	 *         Normalised breakdown, or null when no valid month remains.
	 */
	private static function normalise( mixed $body ): ?array {
		if ( ! is_array( $body ) || ! isset( $body['months'] ) || ! is_array( $body['months'] ) || array_values( $body['months'] ) !== $body['months'] ) {
			return null;
		}

		$months = [];
		foreach ( $body['months'] as $entry ) {
			if ( count( $months ) >= self::MAX_MONTHS ) {
				break;
			}
			if ( ! is_array( $entry ) || ! isset( $entry['month'] ) || ! is_string( $entry['month'] )
				|| 1 !== preg_match( WorkerConfig::MONTH_KEY_PATTERN, $entry['month'] ) ) {
				continue;
			}

			$raw_features = isset( $entry['features'] ) && is_array( $entry['features'] ) ? $entry['features'] : [];
			$features     = [];
			$total        = [
				'credits' => 0,
				'actions' => 0,
			];
			foreach ( self::FEATURES as $feature ) {
				$tally   = isset( $raw_features[ $feature ] ) && is_array( $raw_features[ $feature ] ) ? $raw_features[ $feature ] : [];
				$credits = self::non_negative_int( $tally['credits'] ?? 0 );
				$actions = self::non_negative_int( $tally['actions'] ?? 0 );

				$features[ $feature ] = [
					'credits' => $credits,
					'actions' => $actions,
				];

				$total['credits'] += $credits;
				$total['actions'] += $actions;
			}

			// Only the current month carries `used`; record_site_used() ignores any other month.
			if ( isset( $entry['used'] ) ) {
				UsageTracker::record_site_used( $entry['used'], $entry['month'] );
			}

			$months[] = [
				'month'    => $entry['month'],
				'recorded' => (bool) ( $entry['recorded'] ?? false ),
				'features' => $features,
				'total'    => $total,
			];
		}

		return [] === $months ? null : [ 'months' => $months ];
	}

	/**
	 * Coerce a remote count to a non-negative integer.
	 *
	 * Not absint(): that turns -5 into 5, which would make bad remote data look like
	 * real usage. Matches the Worker's own rule (negative or non-numeric becomes 0).
	 *
	 * @since NEXT_VERSION
	 * @param mixed $value Remote value.
	 * @return int The value truncated to an integer, or 0 when negative or non-numeric.
	 */
	private static function non_negative_int( mixed $value ): int {
		return is_numeric( $value ) ? max( 0, (int) $value ) : 0;
	}
}
