<?php
/**
 * The credit state any Plume screen may show to the current user.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tiers;

use Plume\Providers\ProviderFactory;
use Plume\Settings\ProviderSettings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the `{ percent_used, is_low, reset_at }` shape sent to every screen.
 *
 * Deliberately limited to a percentage, a low flag and the reset moment: these
 * reach editors (edit_posts) on Chat/SEO/Images/editor, who must not
 * see the site's raw used/limit/plan (manage_options-only on the Usage screen).
 * The chat home is the one exception: its badge shows credits left of the
 * monthly allowance (see ChatPage), without the plan.
 *
 * The percentage comes from UsageTracker::get_usage(): the site-wide figure the
 * Worker last reported (#1107), since the Worker enforces the limit per site, or
 * the user's own counter until it has reported this month. The site figure is
 * only as fresh as the site's last managed call; the limit itself is always
 * enforced by the Worker's 429.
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
			'is_low'       => $percent >= UsageTracker::LOW_CREDITS_THRESHOLD && self::is_metered(),
			'reset_at'     => UsageTracker::get_reset_at_iso(),
		];
	}

	/**
	 * Whether the screen's requests go through the metered managed service.
	 *
	 * Calls ProviderFactory directly, not resolve_text_slug(): the Claude switch there
	 * can fetch the managed catalogue from the Worker on a cold cache (up to 3 s, on every screen
	 * that localises this status), and its remap to Claude only happens when the result here is
	 * already true.
	 *
	 * @since 2.3.0
	 * @return bool False for an own-key or Ollama default.
	 */
	private static function is_metered(): bool {
		$factory = new ProviderFactory( new ProviderSettings() );

		return $factory->is_managed_route( ProviderFactory::default_slug(), TierManager::get_user_tier() );
	}
}
