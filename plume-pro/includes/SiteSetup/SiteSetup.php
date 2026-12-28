<?php
/**
 * Setting up a new site: who may, when, and why not.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteSetup;

use Plume\Extension\Api;
use Plume\Extension\Pages;
use Plume\Pro\Admin\SiteSetupPage;
use Plume\Pro\Licensing\Freemius;
use Plume\Pro\Skills\PlanMyWeek;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The rules of the guided set-up of a site: a new one, or one whose pages get new versions.
 *
 * A reason against is `{code, message, url}`. The codes are those of Plume's Pages, and besides
 * them `licence`, `switched_off`, `not_empty` and `none`. `url` is where the person can put it right, or ''.
 *
 * @since NEXT_VERSION
 */
final class SiteSetup {

	/**
	 * The licence check in place of Freemius's, for tests.
	 *
	 * @var callable|null
	 */
	private static $licence_check = null;

	/**
	 * Hook the routes, the frame, the screen and the carrying on. Call once Plume AI has loaded and offers 'pages.make'.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register(): void {
		\add_action( 'rest_api_init', [ SetupRestController::class, 'register_routes' ] );
		\add_action( PageWriter::HOOK, [ PageWriter::class, 'carry_on' ] );
		\add_action( 'parse_request', [ FrameView::class, 'serve' ] );
		SiteSetupPage::register();
	}

	/**
	 * Replace the licence check. For tests only.
	 *
	 * @internal
	 * @since NEXT_VERSION
	 * @param callable|null $check Returns whether the licence is paid and active. Null restores Freemius's.
	 * @return void
	 */
	public static function check_licence_with( ?callable $check ): void {
		self::$licence_check = $check;
	}

	/**
	 * Whether the feature is switched on.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function enabled(): bool {
		/**
		 * Filters whether a new site can be set up from a few questions.
		 *
		 * Return false to switch off the card, planning, writing and publishing. Putting a published
		 * set of pages back stays.
		 *
		 * @since NEXT_VERSION
		 * @param bool $enabled Default true.
		 */
		return (bool) \apply_filters( 'plume_pro_site_setup_enabled', true );
	}

	/**
	 * Whether the Plume Pro licence is paid and active.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function licensed(): bool {
		return null !== self::$licence_check ? (bool) ( self::$licence_check )() : PlanMyWeek::has_licence();
	}

	/**
	 * Whether this person may set up the site's pages.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function may_use(): bool {
		return \current_user_can( 'edit_pages' ) && \current_user_can( 'publish_pages' );
	}

	/**
	 * The refusal for a request to the AI that threw.
	 *
	 * @since NEXT_VERSION
	 * @return array{code: string, message: string}
	 */
	public static function unreachable(): array {
		return [
			'code'    => 'connection_failed',
			'message' => \__( 'The AI could not be reached. Please try again.', 'plume-pro' ),
		];
	}

	/**
	 * Whether a failed request may have used credits that nobody was told of: it timed out, threw
	 * or met a fault of the service.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $got What Pages returned.
	 * @return bool
	 */
	public static function may_have_charged( array $got ): bool {
		return \in_array( $got['code'] ?? '', [ 'connection_failed', 'service_fault' ], true );
	}

	/**
	 * Why nothing can be planned or written now. A set-up already made stays reachable all the same.
	 *
	 * @since NEXT_VERSION
	 * @return array{code: string, message: string, url: string}|null Null when it can.
	 */
	public static function blocked(): ?array {
		if ( ! self::enabled() ) {
			return self::reason( 'switched_off', \__( 'Setting up your site is switched off on this site.', 'plume-pro' ) );
		}
		if ( ! self::licensed() ) {
			return self::reason( 'licence', \__( 'Your Plume Pro licence has ended. You can finish and publish the pages you have.', 'plume-pro' ), Freemius::licence_page_url() );
		}
		// Nobody should pay for pages that cannot then be published.
		$refusal = Pages::refusal() ?? Pages::writing_refusal() ?? Pages::publish_refusal();

		return null === $refusal ? null : self::with_url( $refusal );
	}

	/**
	 * Why a new set-up cannot be started on this site.
	 *
	 * @since NEXT_VERSION
	 * @return array{code: string, message: string, url: string}|null Null when it can.
	 */
	public static function start_refusal(): ?array {
		$kind = SiteReader::kind();
		if ( 'none' !== $kind ) {
			// The way back holds one set of pages, so it is put back before pages are written over again.
			return self::blocked() ?? ( 'existing' === $kind && null !== SetupStore::read_record() ? self::with_url( self::one_at_a_time() ) : null );
		}
		$chat = \admin_url( 'admin.php?page=plume' );
		// An older Plume AI beside this one can only set up a new site.
		if ( ! Api::supports( 'pages.replace' ) ) {
			return self::reason( 'not_empty', \__( 'For now this sets up sites that have no pages of their own yet.', 'plume-pro' ), $chat );
		}

		// Switched off or without a licence, no page passes, and that reason comes first.
		return self::blocked() ?? self::reason( 'none', SiteReader::none_reason(), $chat );
	}

	/**
	 * Why a site with something to put back gets no further set-up of its pages.
	 *
	 * @since NEXT_VERSION
	 * @return array{code: string, message: string}
	 */
	public static function one_at_a_time(): array {
		return [
			'code'    => 'not_put_back',
			'message' => \__( 'Put everything back before you give your site another new look. Single pages can be changed in chat.', 'plume-pro' ),
		];
	}

	/**
	 * A refusal from Plume, with the address where the person can put it right.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $refusal As Pages returns it.
	 * @return array{code: string, message: string, url: string}
	 */
	public static function with_url( array $refusal ): array {
		$settings = \in_array( $refusal['code'], [ 'no_connection', 'no_tools', 'writes_off' ], true ) && \current_user_can( 'manage_options' );

		return self::reason( (string) $refusal['code'], (string) $refusal['message'], $settings ? \admin_url( 'admin.php?page=plume-settings' ) : '' );
	}

	/**
	 * Whether the site has no published page of its own. WordPress's Sample Page, the privacy policy
	 * page and WooCommerce's own pages do not count. A front page or posts page somebody chose does.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function site_is_empty(): bool {
		if ( 'page' === \get_option( 'show_on_front' ) && ( \get_option( 'page_on_front' ) || \get_option( 'page_for_posts' ) ) ) {
			return false;
		}
		$not_counted = [ self::sample_page_id(), (int) \get_option( 'wp_page_for_privacy_policy' ) ];
		foreach ( [ 'shop', 'cart', 'checkout', 'myaccount', 'terms', 'refund_returns' ] as $page ) {
			$not_counted[] = (int) \get_option( "woocommerce_{$page}_page_id" );
		}

		return [] === \get_posts(
			[
				'post_type'   => 'page',
				'post_status' => 'publish',
				'numberposts' => 1,
				'fields'      => 'ids',
				'exclude'     => array_filter( $not_counted ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- A handful of IDs, for one page.
			]
		);
	}

	/**
	 * WordPress's own Sample Page, still published and never changed.
	 *
	 * @since NEXT_VERSION
	 * @return int Its ID, or 0.
	 */
	public static function sample_page_id(): int {
		foreach ( [ \get_page_by_path( 'sample-page' ), \get_post( 2 ) ] as $page ) {
			// Installed as page 2, under a translated name, and never saved since.
			if ( null !== $page && 'page' === $page->post_type && 'publish' === $page->post_status && $page->post_modified_gmt === $page->post_date_gmt
				// Under another name only its words tell it apart: in every language they link to the dashboard.
				&& ( 'sample-page' === $page->post_name || ( 2 === $page->ID && \str_contains( $page->post_content, '/wp-admin/' ) ) )
			) {
				return (int) $page->ID;
			}
		}

		return 0;
	}

	/**
	 * Days the card about a newly published site stays.
	 */
	private const LIVE_CARD_DAYS = 14;

	/**
	 * The card for the chat home and elsewhere, as this person should see it now.
	 *
	 * @since NEXT_VERSION
	 * @return array{title: string, text: string, offer?: bool}|null Null for no card. `text` is '' where the title says it all. `offer` marks a set-up not yet begun, which news about the site may stand in front of.
	 */
	public static function card(): ?array {
		if ( ! self::may_use() ) {
			return null;
		}
		$setup   = SetupStore::read();
		$record  = SetupStore::read_record();
		$looks   = 'existing' === ( $setup['kind'] ?? $record['kind'] ?? '' );
		$undoing = $record && ! empty( $record['undoing'] );
		// A set-up that was published in part, and then put back in part, has nothing left to set up.
		if ( null !== $setup && 'live' !== $setup['step'] && ! ( $undoing && $record['setup'] === $setup['id'] ) ) {
			return \get_current_user_id() === (int) $setup['user']
				? [
					'title' => $looks ? \__( 'Finish your new look', 'plume-pro' ) : \__( 'Finish setting up your site', 'plume-pro' ),
					'text'  => '',
				]
				: null;
		}

		// Something is still to be seen to: the card leads there until it is.
		if ( $record && ( $undoing || ( ! $record['done'] && null === $setup ) ) && Publisher::may_undo( $record ) ) {
			return [
				'title' => $undoing ? \__( 'Not everything is back yet', 'plume-pro' ) : \__( 'Publishing did not finish', 'plume-pro' ),
				'text'  => \__( 'See what is left.', 'plume-pro' ),
			];
		}
		if ( $record && $record['done'] && ! $undoing && ! $record['hidden'] && $record['at'] > \time() - self::LIVE_CARD_DAYS * DAY_IN_SECONDS ) {
			return [
				'title' => 'existing' === $record['kind'] ? \__( 'Your new look is live', 'plume-pro' ) : \__( 'Your new site is live', 'plume-pro' ),
				'text'  => \__( 'View it, or put everything back.', 'plume-pro' ),
			];
		}

		if ( null !== $setup ) {
			return null;
		}
		$empty = self::site_is_empty();
		// A site with pages that has had a set-up gets no second card.
		if ( ( ! $empty && $record ) || null !== self::start_refusal() ) {
			return null;
		}

		return [
			'title' => $empty ? \__( 'Set up my new site', 'plume-pro' ) : \__( 'A new look for my site', 'plume-pro' ),
			'text'  => '',
			'offer' => true,
		];
	}

	/**
	 * Let a request wait for the AI: up to three calls of two minutes, then a wait for the lock. The
	 * work is finished even if the browser goes away, because the person has paid for it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function allow_time(): void {
		\ignore_user_abort( true );
		if ( \function_exists( 'set_time_limit' ) ) {
			\set_time_limit( 720 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- One AI request outlasts the usual limit.
		}
	}

	/**
	 * A reason against.
	 *
	 * @param string $code    Code.
	 * @param string $message Plain sentence.
	 * @param string $url     Where to put it right.
	 * @return array{code: string, message: string, url: string}
	 */
	private static function reason( string $code, string $message, string $url = '' ): array {
		return [
			'code'    => $code,
			'message' => $message,
			'url'     => $url,
		];
	}
}
