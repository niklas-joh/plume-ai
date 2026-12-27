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
 * monthly allowance (see left()), without the plan.
 *
 * The percentage comes from UsageTracker::get_usage(): the site-wide figure the
 * Worker last reported (#1107), since the Worker enforces the limit per site. It is
 * only as fresh as the site's last managed call; the limit itself is always
 * enforced by the Worker's 429.
 *
 * @since 2.3.0
 */
final class CreditStatus {

	/**
	 * The credit status shown to the current user, or null when the site has no credit limit.
	 *
	 * @since 2.3.0
	 * @since 2.7.0 Takes no user: the count is the site's.
	 * @return array{percent_used:int, is_low:bool, reset_at:string}|null Null when the site has no credit limit (pro_byok).
	 */
	public static function for_user(): ?array {
		return self::from_usage( UsageTracker::get_usage() );
	}

	/**
	 * The credit status for a usage summary the caller has already read.
	 *
	 * Lets a caller that also needs the raw summary (the Usage screen, the
	 * dashboards) read it once instead of twice.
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
	 * Credits left of the monthly allowance. Callers decide whether to show them: it says nothing
	 * about which connection is in use.
	 *
	 * @since NEXT_VERSION
	 * @return array{left:int, limit:int}|null Null when the site has no credit limit.
	 */
	public static function left(): ?array {
		$usage = UsageTracker::get_usage();
		$limit = (int) ( $usage['limit'] ?? 0 );

		return $limit > 0
			? [
				'left'  => (int) $usage['remaining'],
				'limit' => $limit,
			]
			: null;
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
	 * @since 2.7.0 Not metered while the site runs on its WordPress AI provider.
	 * @return bool False for an own-key or Ollama default, and while Claude connected in WordPress answers.
	 */
	public static function is_metered(): bool {
		$factory = new ProviderFactory( new ProviderSettings() );

		if ( $factory->uses_connected_provider() ) {
			return false;
		}

		return $factory->is_managed_route( ProviderFactory::default_slug(), TierManager::get_user_tier() );
	}
}
