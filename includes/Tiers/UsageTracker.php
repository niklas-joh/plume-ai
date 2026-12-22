<?php
/**
 * Tracks per-user monthly API request consumption against tier limits.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tiers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tracks per-user monthly credit consumption.
 *
 * @since 1.2.0
 */
class UsageTracker {

	/**
	 * Monthly credit allowance for the free tier.
	 *
	 * Mirrors MONTHLY_CREDIT_LIMITS.free in plume-proxy/src/credits.ts.
	 *
	 * @since 1.11.0
	 */
	public const FREE_CREDITS = 100;

	/**
	 * Monthly credit allowance for the pro_managed tier.
	 *
	 * Mirrors MONTHLY_CREDIT_LIMITS.pro_managed in plume-proxy/src/credits.ts.
	 *
	 * @since 1.11.0
	 */
	public const PRO_MANAGED_CREDITS = 500;

	/**
	 * What one post drafted from the chat starter costs, in Plume credits.
	 *
	 * Mirrors GENERATOR_CREDITS in plume-proxy/src/credits.ts; a test pins it.
	 *
	 * @since NEXT_VERSION
	 */
	public const POST_DRAFT_CREDITS = 10;

	/**
	 * Fallback monthly credit limit used when the tier is unrecognised.
	 *
	 * @since 1.11.0
	 * @deprecated Use FREE_CREDITS or PRO_MANAGED_CREDITS directly.
	 */
	public const FALLBACK_LIMIT = self::FREE_CREDITS;

	/**
	 * Transient key prefix for the cached monthly credit limit; the tier slug is appended.
	 *
	 * @since 2.4.0
	 */
	public const CREDIT_LIMIT_TRANSIENT_PREFIX = 'plume_credit_limit_';

	/**
	 * Usage share, in percent, at which the low-credits warning appears.
	 *
	 * One threshold for every screen (Chat, Generator, editor sidebar, dashboards),
	 * compared with the floored percentage from CreditStatus, so they all agree at
	 * the boundary.
	 *
	 * @since 2.3.0
	 */
	public const LOW_CREDITS_THRESHOLD = 80;

	/**
	 * Option holding the site-wide credits used this month, as last reported by the Worker.
	 *
	 * Shape: `[ 'month' => 'Y_m' (UTC), 'used' => int ]`. Non-autoloaded. Written by
	 * record_site_used() from responses the plugin already receives; never fetched.
	 *
	 * @since 2.3.0
	 */
	public const SITE_USED_OPTION = 'plume_site_used';

	/**
	 * Largest site-wide figure accepted from the Worker.
	 *
	 * Far above any real monthly allowance. A higher value can only be corrupt, and
	 * would otherwise show as the month's usage until the Worker next reports.
	 *
	 * @since 2.3.0
	 */
	public const SITE_USED_MAX = 10_000_000;

	/**
	 * Returns the wp_usermeta key for the current calendar month's token counter.
	 *
	 * Centralises the key format so all consumers derive it from a single place —
	 * get_usage() and log_usage() here, plus the separate private developer-tools
	 * plugin, which writes this counter directly. Public for that reason: if the
	 * format ever changes, only this method needs updating, but external callers
	 * must resolve the key through it rather than rebuilding the string.
	 *
	 * @since 1.11.0
	 * @return string Meta key in the form plume_credits_YYYY_MM.
	 */
	public static function get_current_month_key(): string {
		return 'plume_credits_' . gmdate( 'Y_m' );
	}

	/**
	 * When this month's managed-service credits reset: 00:00 UTC on the 1st of next month.
	 *
	 * Mirrors the Worker, which keys usage by `usage:{siteToken}:{YYYY-MM}` using the
	 * Workers runtime's (always UTC) calendar month, so this is the moment the Worker
	 * starts a fresh counter. One place for the rule: payloads, Retry-After and the
	 * PHP-rendered screens all derive from it.
	 *
	 * @since 2.3.0
	 * @param \DateTimeImmutable|null $now Reference time (any timezone); defaults to now. Injected for tests.
	 * @return \DateTimeImmutable Reset moment in UTC.
	 */
	public static function get_reset_at( ?\DateTimeImmutable $now = null ): \DateTimeImmutable {
		// An explicit UTC zone, so the result never depends on date_default_timezone_get().
		$utc = new \DateTimeZone( 'UTC' );
		$now = $now ?? new \DateTimeImmutable( 'now', $utc );

		return $now->setTimezone( $utc )->modify( 'first day of next month' )->setTime( 0, 0, 0 );
	}

	/**
	 * The reset moment as the ISO 8601 UTC string sent in every payload.
	 *
	 * @since 2.3.0
	 * @param \DateTimeImmutable|null $now Reference time; defaults to now. Injected for tests.
	 * @return string For example `2026-12-01T00:00:00Z`.
	 */
	public static function get_reset_at_iso( ?\DateTimeImmutable $now = null ): string {
		return self::get_reset_at( $now )->format( 'Y-m-d\TH:i:s\Z' );
	}

	/**
	 * The "Credits reset on …" sentence, in the site's locale and timezone.
	 *
	 * Mirrors formatCreditsReset() in src/shared/credits.js (same rule, same msgids):
	 * the time is added only when the reset is not at local midnight (site not on UTC),
	 * because a site west of UTC would otherwise read "30 November" and still be
	 * blocked that morning.
	 *
	 * @since 2.3.0
	 * @param \DateTimeImmutable|null $now Reference time; defaults to now. Injected for tests.
	 * @return string Translated, unescaped sentence (callers escape).
	 */
	public static function format_reset_sentence( ?\DateTimeImmutable $now = null ): string {
		$ts = self::get_reset_at( $now )->getTimestamp();
		// wp_date() returns false only for an invalid timestamp; cast so the sentence is always a string.
		/* translators: PHP date format for the day credits reset, e.g. "1 December". See https://www.php.net/manual/datetime.format.php */
		$date = (string) wp_date( __( 'j F', 'plume' ), $ts );

		if ( '00:00' === (string) wp_date( 'H:i', $ts ) ) {
			/* translators: %s: date the monthly credits reset, e.g. "1 December". */
			return sprintf( __( 'Credits reset on %s.', 'plume' ), $date );
		}

		return sprintf(
			/* translators: 1: date the monthly credits reset, e.g. "30 November"; 2: local time, e.g. "4:00 pm". */
			__( 'Credits reset on %1$s at %2$s.', 'plume' ),
			$date,
			(string) wp_date( (string) get_option( 'time_format' ), $ts )
		);
	}

	/**
	 * Returns the current month's usage summary for a user.
	 *
	 * `can_use` is always true: the Cloudflare Worker's KV ledger is the sole
	 * source of truth for credit enforcement now (it rejects exhausted requests
	 * with a 429), so this local summary exists purely for dashboard display.
	 *
	 * @since 1.2.0
	 * @since 1.11.0 limit now comes from get_cached_credit_limit() instead of
	 *                      the deleted TierManager::get_monthly_limit(); can_use is
	 *                      hardcoded true rather than computed locally.
	 * @since 2.3.0 used includes the site-wide figure last reported by the
	 *                      Worker (#1107), since the Worker enforces the limit per site.
	 * @since NEXT_VERSION used is that site-wide figure whenever there is one for this
	 *                      month, even when the user's own counter is higher. The
	 *                      counter only fills in until the Worker has reported.
	 * @param int|null $user_id User ID; defaults to the current user.
	 * @return array{tier: string, used: int, limit: int|null, remaining: int|null, can_use: bool}
	 */
	public static function get_usage( ?int $user_id = null ): array {
		$user_id = $user_id ?? get_current_user_id();
		$tier    = TierManager::get_user_tier();
		$limit   = self::get_cached_credit_limit( $tier );

		// The Worker's figure wins, lower included: its count can go down (a new site
		// token, a reset), and the local counter would never follow it.
		$used = self::get_site_used() ?? (int) get_user_meta( $user_id, self::get_current_month_key(), true );

		if ( null === $limit ) {
			return [
				'tier'      => $tier,
				'used'      => $used,
				'limit'     => null,
				'remaining' => null,
				'can_use'   => true,
			];
		}

		return [
			'tier'      => $tier,
			'used'      => $used,
			'limit'     => $limit,
			'remaining' => max( 0, $limit - $used ),
			'can_use'   => true,
		];
	}

	/**
	 * Store the site-wide credits used this month, as reported by the Worker.
	 *
	 * Called with values taken straight from a Worker response, so both are
	 * validated here. Writes only when the figure belongs to the current UTC month
	 * and differs from the stored one. The latest report replaces the stored figure,
	 * lower included.
	 *
	 * Two concurrent responses can arrive out of order and leave the older figure
	 * stored. That is harmless, because the figure is display-only and the next
	 * managed call reports the Worker's total again and corrects it.
	 *
	 * @since 2.3.0
	 * @since NEXT_VERSION A lower figure replaces the stored one.
	 * @param mixed $used          Whole credits used site-wide (Worker `credits_used` or `used`).
	 * @param mixed $credits_month Month the figure belongs to, in the Worker's `YYYY-MM` form.
	 * @return void
	 */
	public static function record_site_used( mixed $used, mixed $credits_month ): void {
		$used = self::to_site_used( $used );
		if ( null === $used ) {
			return;
		}
		if ( ! is_string( $credits_month ) || 1 !== preg_match( WorkerConfig::MONTH_KEY_PATTERN, $credits_month ) ) {
			return;
		}

		// The Worker keys months as YYYY-MM; the plugin's month keys use gmdate( 'Y_m' ).
		$month = str_replace( '-', '_', $credits_month );
		if ( gmdate( 'Y_m' ) !== $month ) {
			return;
		}

		$stored = self::read_site_used_option();
		if ( null !== $stored && $stored['month'] === $month && $used === $stored['used'] ) {
			return;
		}

		update_option(
			self::SITE_USED_OPTION,
			[
				'month' => $month,
				'used'  => $used,
			],
			false
		);
	}

	/**
	 * Validate a site-wide figure from the Worker as a whole number within bounds.
	 *
	 * Accepts an int, or a float or numeric string with an integral value (what JSON
	 * decoding can yield for a whole number). Rejects fractions, negatives, values
	 * above SITE_USED_MAX (e.g. "1e30") and anything non-numeric.
	 *
	 * @since 2.3.0
	 * @param mixed $used Reported figure.
	 * @return int|null The figure as an int, or null when rejected.
	 */
	private static function to_site_used( mixed $used ): ?int {
		if ( is_int( $used ) ) {
			$number = $used;
		} elseif ( is_float( $used ) || ( is_string( $used ) && is_numeric( $used ) ) ) {
			$number = (float) $used;
			// Checked before any int cast, which is undefined for out-of-range floats.
			if ( ! is_finite( $number ) || floor( $number ) !== $number ) {
				return null;
			}
		} else {
			return null;
		}

		if ( $number < 0 || $number > self::SITE_USED_MAX ) {
			return null;
		}
		return (int) $number;
	}

	/**
	 * The stored site-wide figure for the current UTC month, if there is one.
	 *
	 * @since 2.3.0
	 * @return int|null Credits used site-wide, or null when missing, malformed or from another month.
	 */
	private static function get_site_used(): ?int {
		$stored = self::read_site_used_option();
		if ( null === $stored || gmdate( 'Y_m' ) !== $stored['month'] ) {
			return null;
		}
		return $stored['used'];
	}

	/**
	 * Read and validate the site-wide figure option.
	 *
	 * @since 2.3.0
	 * @return array{month: string, used: int}|null The stored record, or null when missing or malformed.
	 */
	private static function read_site_used_option(): ?array {
		$stored = get_option( self::SITE_USED_OPTION, [] );
		if ( ! is_array( $stored ) || ! isset( $stored['month'], $stored['used'] )
			|| ! is_string( $stored['month'] ) || ! is_int( $stored['used'] ) ) {
			return null;
		}
		return [
			'month' => $stored['month'],
			'used'  => $stored['used'],
		];
	}

	/**
	 * Returns the monthly credit limit for a tier, cached in a transient.
	 *
	 * On a cache miss, fetches the live value from the Worker's `GET /v1/config`
	 * endpoint (the Worker's `MONTHLY_CREDIT_LIMITS` is authoritative — this
	 * avoids drift between the two). This adds a short, timeout-bounded HTTP
	 * round trip on a cache miss only (at most once per tier per day, per the
	 * transient TTL); on any failure (unregistered site, network error,
	 * non-200, malformed body) this falls back to the hardcoded constants
	 * below and still caches that fallback, so a slow/unreachable Worker never
	 * causes a miss on every subsequent call.
	 *
	 * @since 1.11.0
	 * @since 1.13.1 Fetches the live limit from the Worker on a cache miss
	 *                      instead of always falling through to a hardcoded value.
	 * @param string $tier Tier slug.
	 * @return int|null Monthly credit limit, or null for the unlimited pro_byok tier.
	 */
	public static function get_cached_credit_limit( string $tier ): ?int {
		if ( 'pro_byok' === $tier ) {
			return null;
		}

		$transient_key = self::CREDIT_LIMIT_TRANSIENT_PREFIX . $tier;
		$cached        = get_transient( $transient_key );
		if ( false !== $cached ) {
			return (int) $cached;
		}

		$limit = self::fetch_live_credit_limit( $tier );
		if ( null === $limit ) {
			$tier_limits = [
				'free'        => self::FREE_CREDITS,
				'pro_managed' => self::PRO_MANAGED_CREDITS,
			];
			$limit       = $tier_limits[ $tier ] ?? self::FALLBACK_LIMIT;
		}

		set_transient( $transient_key, $limit, DAY_IN_SECONDS );
		return $limit;
	}

	/**
	 * Fetch this site's live credit limit from the Worker's GET /v1/config endpoint.
	 *
	 * Transport, authentication and the tier-mismatch guard live in
	 * WorkerConfig::fetch(); this only validates the `credit_limit` field. Any
	 * failure (including a tier mismatch) returns null so the caller falls back to
	 * the hardcoded constant for $tier.
	 *
	 * @since 1.13.1
	 * @since 2.0.0 Delegates the HTTP call to WorkerConfig::fetch().
	 * @param string $tier Tier slug the result will be cached under; validated against
	 *                     the Worker's own view of the tier before the limit is trusted.
	 * @return int|null Live limit from the Worker, or null on any failure.
	 */
	private static function fetch_live_credit_limit( string $tier ): ?int {
		$body = WorkerConfig::fetch( $tier );
		if ( null === $body || ! isset( $body['credit_limit'] ) || ! is_numeric( $body['credit_limit'] ) ) {
			return null;
		}

		return (int) $body['credit_limit'];
	}

	/**
	 * Increments the current month's credit counter for a user.
	 *
	 * Uses an atomic SQL UPDATE to avoid a read-modify-write race condition under concurrency.
	 *
	 * @since 1.2.0
	 * @since 2.3.0 Clears the user-meta cache after the direct increment.
	 * @param int      $credits Number of credits to add.
	 * @param int|null $user_id User ID; defaults to the current user.
	 * @return void
	 */
	public static function log_usage( int $credits, ?int $user_id = null ): void {
		// BYOK users bypass the Worker entirely and have no credit limit; credits_charged is
		// always 0 for them. Skip the DB write to avoid a no-op UPDATE on every chat message.
		if ( $credits <= 0 ) {
			return;
		}
		global $wpdb;
		$user_id = $user_id ?? get_current_user_id();
		$key     = self::get_current_month_key();
		// Atomic increment avoids the read-modify-write race condition that occurs when two
		// concurrent requests read the same value and each overwrites it. $wpdb->update()
		// cannot express SET meta_value = meta_value + %d, so a direct query is required.
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"UPDATE {$wpdb->usermeta} SET meta_value = meta_value + %d WHERE user_id = %d AND meta_key = %s",
				$credits,
				$user_id,
				$key
			)
		);
		if ( ! $wpdb->rows_affected ) {
			add_user_meta( $user_id, $key, $credits, true );
			return;
		}
		// The direct query bypasses the meta API, so the user-meta cache (primed by
		// current_user_can() loading caps, among others) would still hold the
		// pre-increment value for the credit_status returned in this same request,
		// and for later requests under a persistent object cache.
		wp_cache_delete( $user_id, 'user_meta' );
	}
}
