<?php
/**
 * The site's monthly credit use, as the service counts it.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tiers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one monthly credit count: the figure the Worker reports for this site.
 *
 * The plugin counts nothing itself. The Worker counts, enforces the limit and
 * sends the total with its replies; this class keeps the latest one for the screens.
 *
 * @since 1.2.0
 * @since NEXT_VERSION The per-user counter in user meta is no longer written or read.
 */
class UsageTracker {

	/**
	 * Usage share, in percent, at which the low-credits warning appears.
	 *
	 * One threshold for every screen (Chat, editor sidebar, dashboards),
	 * compared with the floored percentage from CreditStatus, so they all agree at
	 * the boundary.
	 *
	 * @since 2.3.0
	 */
	public const LOW_CREDITS_THRESHOLD = 80;

	/**
	 * Option holding the site-wide credits used this month, as last reported by the Worker.
	 *
	 * Shape: `[ 'month' => 'YYYY-MM' (UTC), 'used' => int ]`; versions before NEXT_VERSION
	 * stored the month as `YYYY_MM`. Non-autoloaded. Written by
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
	 * The current month as the Worker names it: `YYYY-MM`, in UTC.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public static function current_month(): string {
		return gmdate( 'Y-m' );
	}

	/**
	 * The user meta key the plugin's own credit counter used.
	 *
	 * Nothing in Plume reads or writes that counter now. The method stays only
	 * because the separate private developer-tools plugin calls it.
	 *
	 * @since 1.11.0
	 * @deprecated NEXT_VERSION Use record_site_used() to set the figure the screens show.
	 * @return string Meta key in the form plume_credits_YYYY_MM.
	 */
	public static function get_current_month_key(): string {
		return 'plume_credits_' . str_replace( '-', '_', self::current_month() );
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
	 * Returns the current month's usage summary for the site.
	 *
	 * Display only: the Worker enforces the limit and refuses an exhausted request
	 * with a 429. Until it has reported a figure this month the count is 0.
	 *
	 * @since 1.2.0
	 * @since 1.11.0 limit now comes from get_cached_credit_limit() instead of
	 *                      the deleted TierManager::get_monthly_limit().
	 * @since 2.3.0 used includes the site-wide figure last reported by the
	 *                      Worker (#1107), since the Worker enforces the limit per site.
	 * @since 2.6.0 used is that site-wide figure whenever there is one for this
	 *                      month, even when the user's own counter is higher.
	 * @since NEXT_VERSION used is that figure alone. The `$user_id` argument and the
	 *                      `can_use` key, always true, are gone.
	 * @return array{tier: string, used: int, limit: int|null, remaining: int|null}
	 */
	public static function get_usage(): array {
		$tier  = TierManager::get_user_tier();
		$limit = self::get_cached_credit_limit( $tier );
		$used  = self::get_site_used() ?? 0;

		return [
			'tier'      => $tier,
			'used'      => $used,
			'limit'     => $limit,
			'remaining' => null === $limit ? null : max( 0, $limit - $used ),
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
	 * @since 2.6.0 A lower figure replaces the stored one.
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

		if ( self::current_month() !== $credits_month ) {
			return;
		}

		$stored = self::read_site_used_option();
		if ( null !== $stored && $stored['month'] === $credits_month && $used === $stored['used'] ) {
			return;
		}

		update_option(
			self::SITE_USED_OPTION,
			[
				'month' => $credits_month,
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
		if ( null === $stored || self::current_month() !== $stored['month'] ) {
			return null;
		}
		return $stored['used'];
	}

	/**
	 * Read and validate the site-wide figure option.
	 *
	 * The month is returned as `YYYY-MM` whichever way it was stored, so a figure
	 * recorded before an update in the same month is not lost.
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
			'month' => str_replace( '_', '-', $stored['month'] ),
			'used'  => $stored['used'],
		];
	}

	/**
	 * Returns the monthly credit limit for a tier.
	 *
	 * The Worker decides it; see WorkerConfig for what is used when it cannot be asked.
	 *
	 * @since 1.11.0
	 * @since 1.13.1 Fetches the live limit from the Worker on a cache miss
	 *                      instead of always falling through to a hardcoded value.
	 * @since 2.6.0 Reads WorkerConfig, which has no hardcoded value.
	 * @param string $tier Tier slug.
	 * @return int|null Monthly credit limit, or null for the unlimited pro_byok tier.
	 */
	public static function get_cached_credit_limit( string $tier ): ?int {
		return WorkerConfig::get( $tier )['credit_limit'];
	}
}
