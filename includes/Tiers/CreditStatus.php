<?php
/**
 * The credit state any Plume screen may show to the current user.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tiers;

use Plume\Providers\ProviderFactory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the `{ percent_used, is_low, reset_at }` shape sent to every screen.
 *
 * Deliberately limited to a percentage, a low flag and the reset moment: these
 * reach editors (edit_posts) on Chat/Generator/SEO/Images/editor, who must not
 * see the site's raw used/limit/plan (manage_options-only on the Usage screen).
 *
 * The percentage comes from UsageTracker::get_usage(): the higher of the user's
 * own counter and the site-wide figure the Worker last reported (#1107), since
 * the Worker enforces the limit per site. The site figure is only as fresh as
 * the site's last managed call; the limit itself is always enforced by the
 * Worker's 429.
 *
 * @since 2.3.0
 */
final class CreditStatus {

	/**
	 * The credit status for a user, or null when the site has no credit limit.
	 *
	 * @since 2.3.0
	 * @param int|null $user_id Defaults to the current user.
	 * @return array{percent_used:int, is_low:bool, reset_at:string}|null Null when the site has no credit limit (pro_byok).
	 */
	public static function for_user( ?int $user_id = null ): ?array {
		return self::from_usage( UsageTracker::get_usage( $user_id ) );
	}

	/**
	 * The credit status for a usage summary the caller has already read.
	 *
	 * Lets a caller that also needs the raw summary (the Usage screen, the
	 * dashboards) read the user meta once instead of twice.
	 *
	 * @since 2.3.0
	 * @param array<string, mixed> $usage Summary from UsageTracker::get_usage(); reads `used` and `limit`.
	 * @return array{percent_used:int, is_low:bool, reset_at:string}|null Null when the site has no credit limit (pro_byok).
	 */
	public static function from_usage( array $usage ): ?array {
		$limit = isset( $usage['limit'] ) ? (int) $usage['limit'] : 0;
		if ( $limit <= 0 ) {
			return null;
		}

		// Floored, so 100% never shows before the counter really is at the limit.
		$percent = min( 100, (int) floor( ( (int) ( $usage['used'] ?? 0 ) ) * 100 / $limit ) );

		return [
			'percent_used' => $percent,
			'is_low'       => $percent >= UsageTracker::LOW_CREDITS_THRESHOLD && self::uses_managed_text_route(),
			'reset_at'     => UsageTracker::get_reset_at_iso(),
		];
	}

	/**
	 * Whether the site's default text provider goes through the metered managed service.
	 *
	 * Delegates to ProviderFactory::is_current_provider_managed(), which is the single
	 * source of truth for this check. Calling is_managed_route() directly (rather than
	 * resolve_text_slug()) avoids the TEMPORARY(#1020) catalogue fetch that can cost a
	 * Worker round trip on every screen that localises this status.
	 *
	 * @since 2.3.0
	 * @return bool False for an own-key or Ollama default.
	 */
	private static function uses_managed_text_route(): bool {
		return ProviderFactory::is_current_provider_managed();
	}
}
