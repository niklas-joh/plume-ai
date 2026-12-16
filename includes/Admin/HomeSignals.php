<?php
/**
 * The facts about the site that Plume's home screen ranks its next moves from.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Core\ModuleRegistry;
use Plume\Providers\ProviderFactory;
use Plume\Settings\ProviderSettings;
use Plume\Tiers\TierManager;
use Plume\Tiers\UsageBreakdown;
use Plume\Tiers\UsageTracker;
use Plume\Voice\SiteVoice;

/**
 * Collects cheap, local signals for the home screen.
 *
 * Nothing here calls an outside service: the post counts come from core's cached count,
 * the credit figures from the breakdown cache (never a fetch), and the site's image
 * provider is deliberately not asked about, because that check can cost a call to the
 * provider. How many posts lack SEO fields or a featured image comes from the content gaps
 * route the screen already reads. Ranking itself happens in the browser (homeMoves.js).
 *
 * @since NEXT_VERSION
 */
final class HomeSignals {

	/**
	 * Fewest recorded actions before a measured average is trusted.
	 *
	 * @since NEXT_VERSION
	 */
	public const MIN_ACTIONS = 3;

	/**
	 * Whether the action led home screen is on.
	 *
	 * On by default. Return false from the `plume_home_action_led` filter to bring back the
	 * earlier layout (content briefing and directory).
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function action_led(): bool {
		return (bool) \apply_filters( 'plume_home_action_led', true );
	}

	/**
	 * Signals for the current user.
	 *
	 * @since NEXT_VERSION
	 * @return array{canManage: bool, canAsk: bool, voiceSet: bool, posts: array{publish: int, draft: int, future: int, daysSincePublished: int|null}, meter: string, connected: bool, creditsLeft: int|null, resetAt: string, averages: array<string, float|null>, voiceUrl: string, proBox: array{upgradeUrl: string}|null}
	 */
	public static function data(): array {
		$can_manage = \current_user_can( 'manage_options' );
		$tier       = TierManager::get_user_tier();
		$factory    = new ProviderFactory( new ProviderSettings() );
		$meter      = self::meter( $tier, $factory );
		$usage      = UsageTracker::get_usage();

		return [
			'canManage'   => $can_manage,
			'canAsk'      => \current_user_can( 'edit_posts' ) && ( new ModuleRegistry() )->is_enabled( 'chat' ),
			'voiceSet'    => self::voice_is_set(),
			'posts'       => self::posts(),
			'meter'       => $meter,
			'connected'   => self::writes_through_connected_provider( $tier, $factory ),
			// Raw credit figures are for administrators, as on the Usage screen.
			'creditsLeft' => ( $can_manage && 'managed' === $meter && null !== $usage['remaining'] ) ? (int) $usage['remaining'] : null,
			'resetAt'     => 'managed' === $meter ? UsageTracker::get_reset_at_iso() : '',
			'averages'    => 'managed' === $meter ? self::averages( UsageBreakdown::get_cached() ) : [],
			'voiceUrl'    => $can_manage ? \esc_url_raw( \admin_url( 'admin.php?page=plume-settings&tab=voice' ) ) : '',
			'proBox'      => self::pro_box( $can_manage, $tier ),
		];
	}

	/**
	 * Whether Plume's own text route is metered ('managed') or runs on the site's own key ('own').
	 *
	 * The same test the low credits banner uses.
	 *
	 * @since NEXT_VERSION
	 * @param string               $tier    The site's stored tier.
	 * @param ProviderFactory|null $factory Factory to use; a new one is built when omitted.
	 * @return string 'managed' or 'own'.
	 */
	private static function meter( string $tier, ?ProviderFactory $factory = null ): string {
		$factory = $factory ?? new ProviderFactory( new ProviderSettings() );
		$slug    = (string) \get_option( 'plume_default_provider', 'claude' );

		return $factory->is_managed_route( '' === $slug ? 'claude' : $slug, $tier ) ? 'managed' : 'own';
	}

	/**
	 * Whether posts written from here would go through a provider connected in WordPress.
	 *
	 * True means writing a post spends no Plume credits. It says nothing about SEO fields, which can
	 * also read an image through the Plume service, or about images, so the screen uses it for the
	 * writing moves only. Reads the answer a real request last kept and never asks core, see
	 * ProviderFactory::text_route().
	 *
	 * @since NEXT_VERSION
	 * @param string               $tier    The site's stored tier.
	 * @param ProviderFactory|null $factory Factory to ask; a new one is built when omitted. Pass the
	 *                                      one from data() to avoid building a second instance.
	 * @return bool
	 */
	public static function writes_through_connected_provider( string $tier, ?ProviderFactory $factory = null ): bool {
		$factory = $factory ?? new ProviderFactory( new ProviderSettings() );

		return 'connected' === $factory->default_text_route( $tier );
	}

	/**
	 * Whether the site voice has any text.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	private static function voice_is_set(): bool {
		foreach ( SiteVoice::get() as $value ) {
			if ( '' !== trim( $value ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Post counts and the age of the newest published post.
	 *
	 * @since NEXT_VERSION
	 * @return array{publish: int, draft: int, future: int, daysSincePublished: int|null}
	 */
	private static function posts(): array {
		$counts = \wp_count_posts( 'post' );
		$latest = \get_posts(
			[
				'post_type'      => 'post',
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'no_found_rows'  => true,
			]
		);

		$days = null;
		if ( ! empty( $latest ) && ! empty( $latest[0]->post_date_gmt ) && '0000-00-00 00:00:00' !== $latest[0]->post_date_gmt ) {
			$then = strtotime( $latest[0]->post_date_gmt . ' UTC' );
			$days = false === $then ? null : max( 0, (int) floor( ( time() - $then ) / DAY_IN_SECONDS ) );
		}

		return [
			'publish'            => (int) ( $counts->publish ?? 0 ),
			'draft'              => (int) ( $counts->draft ?? 0 ),
			'future'             => (int) ( $counts->future ?? 0 ),
			'daysSincePublished' => $days,
		];
	}

	/**
	 * Credits per action measured on this site, for the features a move can start.
	 *
	 * Pooled over the months the breakdown holds. A feature with fewer than MIN_ACTIONS
	 * recorded actions is null, and the screen then says "uses credits" without a number
	 * rather than guess one.
	 *
	 * @since NEXT_VERSION
	 * @param array{months: list<array{features: array<string, array{credits: int, actions: int}>}>}|null $breakdown From UsageBreakdown::get_cached().
	 * @return array<string, float|null> Feature => credits per action, for `seo`, `images` and `generator`.
	 */
	public static function averages( ?array $breakdown ): array {
		$averages = [];
		foreach ( [ 'seo', 'images', 'generator' ] as $feature ) {
			$credits = 0;
			$actions = 0;
			foreach ( $breakdown['months'] ?? [] as $month ) {
				$credits += (int) ( $month['features'][ $feature ]['credits'] ?? 0 );
				$actions += (int) ( $month['features'][ $feature ]['actions'] ?? 0 );
			}
			$averages[ $feature ] = ( $actions >= self::MIN_ACTIONS && $credits > 0 ) ? round( $credits / $actions, 2 ) : null;
		}
		return $averages;
	}

	/**
	 * Data for the "More with Plume Pro" box, or null when it must not show.
	 *
	 * Administrators on the free plan only, the same rule as the Calendar box: the Upgrade
	 * screen needs `manage_options`, and a paid site already has Pro. The tier is read from
	 * the stored site option, with no request to the Worker.
	 *
	 * @since NEXT_VERSION
	 * @param bool   $can_manage Whether the current user may manage options.
	 * @param string $tier       The site's stored tier.
	 * @return array{upgradeUrl: string}|null
	 */
	private static function pro_box( bool $can_manage, string $tier ): ?array {
		if ( ! $can_manage || 'free' !== $tier ) {
			return null;
		}
		return [ 'upgradeUrl' => \esc_url_raw( \admin_url( 'admin.php?page=plume-upgrade' ) ) ];
	}
}
