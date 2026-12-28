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
 * Like the `used` headline since #1107, it is site-wide (keyed by the site token on
 * the Worker). It is display-only. Separate from WorkerConfig
 * because that class's tier guard and memo are specific to `/v1/config`.
 *
 * @since 2.3.0
 */
final class UsageBreakdown {

	/**
	 * Transient holding the normalised breakdown, or self::UNAVAILABLE after a failure.
	 *
	 * @since 2.3.0
	 */
	public const TRANSIENT = 'plume_usage_breakdown';

	/**
	 * Transient holding the last successful breakdown for a day (#1134).
	 *
	 * For PHP-rendered screens; written on success only, so a failure or an older
	 * Worker's 404 never erases good data; never fetched on read.
	 *
	 * @since 2.4.0
	 */
	public const LAST_GOOD_TRANSIENT = 'plume_usage_breakdown_last';

	/**
	 * Features reported per month, in display order.
	 *
	 * Mirrors the Worker's `VALID_FEATURES` (plume-proxy/src/usageBreakdown.ts), except
	 * `picture`: the plugin cannot request pictures yet and skips feature names it does not
	 * know, so `picture` is intentionally omitted here until the plugin gains that ability.
	 *
	 * @since 2.3.0
	 */
	public const FEATURES = [ 'chat', 'generator', 'seo', 'images' ];

	/**
	 * Months kept from the response: the current one plus the two before it.
	 *
	 * @since 2.3.0
	 */
	private const MAX_MONTHS = 3;

	/**
	 * Transient sentinel cached after a failed fetch.
	 *
	 * @since 2.3.0
	 */
	private const UNAVAILABLE = 'unavailable';

	/**
	 * Return the site's breakdown for the current month and the two before it.
	 *
	 * Cached for 5 minutes after a success. A failure, including a 404 from a Worker
	 * that does not have the endpoint yet, is cached for 60 seconds so a slow or old
	 * Worker cannot add the request timeout to every Usage screen load.
	 *
	 * @since 2.3.0
	 * @return array{months: list<array{month: string, recorded: bool, features: array<string, array{credits: int, actions: int}>, total: array{credits: int, actions: int}}>}|null
	 *         Newest month first, or null for BYOK sites, unregistered sites and any failure.
	 */
	public static function get(): ?array {
		$token = self::managed_site_token();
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
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			// Record the current month's site-wide `used` (#1107) separately from the
			// parse, so normalise() stays a pure validate/transform. UsageTracker ignores
			// any non-current month and any malformed figure.
			self::record_site_used( $body );
			$result = self::normalise( $body );
		}

		if ( null === $result ) {
			set_transient( self::TRANSIENT, self::UNAVAILABLE, MINUTE_IN_SECONDS );
			return null;
		}

		set_transient( self::TRANSIENT, $result, 5 * MINUTE_IN_SECONDS );
		set_transient( self::LAST_GOOD_TRANSIENT, $result, DAY_IN_SECONDS );
		return $result;
	}

	/**
	 * The last breakdown fetched for this site, from cache only. Never makes a request.
	 *
	 * For PHP-rendered screens (core dashboard widget, Upgrade page), which must not add
	 * the Worker's latency to the page load. Null unless the newest cached month is the
	 * current UTC month: the copy can be up to a day old and so can cross a month boundary.
	 * Stricter than JS getCurrentMonth() on purpose, whose data is at most 5 minutes old.
	 *
	 * @since 2.4.0
	 * @return array{months: list<array{month: string, recorded: bool, features: array<string, array{credits: int, actions: int}>, total: array{credits: int, actions: int}}>}|null
	 *         Same shape as get(), or null.
	 */
	public static function get_cached(): ?array {
		if ( '' === self::managed_site_token() ) {
			return null;
		}

		$cached = get_transient( self::LAST_GOOD_TRANSIENT );
		// The Worker keys months in UTC.
		if ( ! is_array( $cached ) || ! isset( $cached['months'][0]['month'] )
			|| UsageTracker::current_month() !== $cached['months'][0]['month'] ) {
			return null;
		}

		return $cached;
	}

	/**
	 * The site token when this site uses managed credits and is registered, else ''.
	 *
	 * BYOK sites never use managed credits, and an unregistered site has no token
	 * to key the breakdown by, so neither has a breakdown to fetch or show. Returning
	 * the token lets callers reuse it instead of reading the option a second time.
	 *
	 * @since 2.4.0
	 * @return string The managed site token, or '' when there is no breakdown to show.
	 */
	private static function managed_site_token(): string {
		if ( 'pro_byok' === TierManager::get_user_tier() ) {
			return '';
		}
		return SiteRegistration::get_site_token();
	}

	/**
	 * Validate and normalise the Worker's response, which is not trusted.
	 *
	 * Keeps at most three well-formed months and only the known features, zero-fills
	 * missing ones, and computes each month's total here (the Worker sends none). Pure:
	 * the current month's `used` is recorded separately by get(), not here (#1107).
	 *
	 * @since 2.3.0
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
	 * Record the current month's site-wide `used` from the raw Worker response.
	 *
	 * The write side-effect kept out of normalise() (#1107). Only the current month
	 * carries `used`; UsageTracker::record_site_used() validates the figure and the
	 * month and ignores anything that is not the current UTC month, so the untrusted
	 * body is forwarded as-is.
	 *
	 * @since 2.3.0
	 * @param mixed $body Decoded response body.
	 * @return void
	 */
	private static function record_site_used( mixed $body ): void {
		if ( ! is_array( $body ) || ! isset( $body['months'] ) || ! is_array( $body['months'] ) ) {
			return;
		}
		foreach ( $body['months'] as $entry ) {
			if ( is_array( $entry ) && isset( $entry['used'], $entry['month'] ) ) {
				UsageTracker::record_site_used( $entry['used'], $entry['month'] );
			}
		}
	}

	/**
	 * Coerce a remote count to a non-negative integer.
	 *
	 * Not absint(): that turns -5 into 5, which would make bad remote data look like
	 * real usage. Matches the Worker's own rule (negative or non-numeric becomes 0).
	 *
	 * @since 2.3.0
	 * @param mixed $value Remote value.
	 * @return int The value truncated to an integer, or 0 when negative or non-numeric.
	 */
	private static function non_negative_int( mixed $value ): int {
		return is_numeric( $value ) ? max( 0, (int) $value ) : 0;
	}
}
