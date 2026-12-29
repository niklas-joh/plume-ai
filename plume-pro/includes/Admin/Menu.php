<?php
/**
 * The Calendar menu entry and Plume Pro's links on the Plume home.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Admin;

use Plume\Extension\Api;
use Plume\Extension\Hooks;
use Plume\Pro\Licensing\Freemius;
use Plume\Pro\Runs\Inbox;
use Plume\Pro\Runs\Setup;
use Plume\Pro\SiteCheck\CheckNews;
use Plume\Pro\SiteCheck\SiteCheck;
use Plume\Pro\SiteSetup\SiteSetup;
use Plume\Pro\SiteWords\SiteWords;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lists the Calendar under the Plume menu, with a count of changes waiting for review.
 *
 * Plume Pro takes one place in the menu. Plan my week and Activity are tabs of the Calendar, and the licence
 * account opens from Settings, so those pages have no menu entry.
 *
 * @since 2.6.0
 */
final class Menu {

	/**
	 * Pages without a menu entry, and the entry to highlight while each is open.
	 *
	 * @since NEXT_VERSION
	 */
	private const UNLISTED = [
		'plume-activity'       => 'plume-calendar',
		PlanMyWeekPage::SLUG   => 'plume-calendar',
		Freemius::ACCOUNT_PAGE => 'plume-settings',
		SiteSetupPage::SLUG    => 'plume',
		SiteWordsPage::SLUG    => 'plume',
		SiteCheckPage::SLUG    => 'plume',
	];

	/**
	 * Hook the pages and the home links.
	 *
	 * @since 2.6.0
	 * @return void
	 */
	public static function register(): void {
		// After Plume AI's own entries, so the Calendar can take its place among them.
		add_action( 'admin_menu', [ self::class, 'add_pages' ], 30 );
		add_filter( 'submenu_file', [ self::class, 'hide_unlisted' ] );
		add_filter( Hooks::HOME_LINKS, [ self::class, 'home_links' ] );
	}

	/**
	 * Add the Calendar straight after Chat, and the Activity page.
	 *
	 * @since 2.6.0
	 * @return void
	 */
	public static function add_pages(): void {
		$listed  = self::activity_listed();
		$waiting = $listed ? Inbox::waiting_count( get_current_user_id() ) : 0;
		$title   = __( 'Calendar', 'plume-pro' );

		add_submenu_page( 'plume', $title, $waiting > 0 ? self::title_with_count( $waiting ) : $title, 'edit_posts', 'plume-calendar', [ CalendarPage::class, 'render' ], 1 );

		if ( $listed ) {
			add_submenu_page( 'plume', __( 'Activity', 'plume-pro' ), __( 'Activity', 'plume-pro' ), 'edit_posts', 'plume-activity', [ ActivityPage::class, 'render' ] );
		}
	}

	/**
	 * Take the pages without an entry out of the visible menu, and highlight the entry they belong to.
	 *
	 * This late, WordPress has already checked who may open them, so the pages keep working.
	 *
	 * @since NEXT_VERSION
	 * @param string|null $submenu_file The submenu file WordPress will highlight.
	 * @return string|null
	 */
	public static function hide_unlisted( $submenu_file ) {
		global $plugin_page;

		foreach ( array_keys( self::UNLISTED ) as $page ) {
			remove_submenu_page( 'plume', $page );
		}

		return self::UNLISTED[ (string) $plugin_page ] ?? $submenu_file;
	}

	/**
	 * Add the Calendar and Activity links, say how many changes wait, and offer the set-up of a new site.
	 *
	 * @since 2.6.0
	 * @param mixed $home `[ 'links' => [], 'notice' => null, 'card' => null ]`, as Plume AI passes it.
	 * @return array<string,mixed>
	 */
	public static function home_links( $home ): array {
		$home          = is_array( $home ) ? $home : [];
		$home['links'] = (array) ( $home['links'] ?? [] );

		$card = Api::supports( 'pages.make' ) ? SiteSetup::card() : null;
		if ( null !== $card ) {
			$home['card'] = $card + [
				'url'   => SiteSetupPage::url(),
				'image' => plugins_url( 'assets/img/site-setup-card.webp', PLUME_PRO_FILE ),
			];
		}
		if ( Api::supports( 'content.words' ) ) {
			// The site check runs in the background, so it also needs the run engine.
			$checks = Setup::available() && Api::supports( 'content.descriptions' );
			// A change half finished comes first, then a set-up under way, then what the month's check
			// found, then the offer of a set-up.
			$change = SiteWords::card();
			$news   = $checks && ( null === $card || ! empty( $card['offer'] ) ) ? CheckNews::card() : null;
			if ( null !== ( $change ?? $news ) ) {
				$home['card'] = $change ?? $news;
			}
			$check            = $checks ? SiteCheck::starters() : [];
			$home['starters'] = array_merge( (array) ( $home['starters'] ?? [] ), SiteWords::starters(), $check );
		}
		if ( ! current_user_can( 'edit_posts' ) ) {
			return $home;
		}

		$home['links'][] = [
			'label' => __( 'Calendar', 'plume-pro' ),
			'url'   => admin_url( 'admin.php?page=plume-calendar' ),
		];

		if ( ! self::activity_listed() ) {
			return $home;
		}

		$activity        = admin_url( 'admin.php?page=plume-activity' );
		$home['links'][] = [
			'label' => __( 'Activity', 'plume-pro' ),
			'url'   => $activity,
		];
		$waiting         = Inbox::waiting_count( get_current_user_id() );
		if ( $waiting > 0 ) {
			$home['notice'] = [
				'text' => self::waiting_sentence( $waiting ),
				'url'  => $activity,
			];
		}

		return $home;
	}

	/**
	 * Whether the current person has an Activity screen.
	 *
	 * @return bool
	 */
	private static function activity_listed(): bool {
		return current_user_can( 'edit_posts' ) && Inbox::listed();
	}

	/**
	 * "3 changes waiting for your review".
	 *
	 * @param int $waiting How many.
	 * @return string
	 */
	private static function waiting_sentence( int $waiting ): string {
		/* translators: %s: number of changes. */
		return sprintf( _n( '%s change waiting for your review', '%s changes waiting for your review', $waiting, 'plume-pro' ), number_format_i18n( $waiting ) );
	}

	/**
	 * The Calendar menu title with WordPress's own count bubble.
	 *
	 * @param int $waiting How many changes wait.
	 * @return string
	 */
	private static function title_with_count( int $waiting ): string {
		return esc_html__( 'Calendar', 'plume-pro' ) . sprintf(
			' <span class="update-plugins count-%1$d"><span class="plugin-count" aria-hidden="true">%2$s</span><span class="screen-reader-text">%3$s</span></span>',
			$waiting,
			esc_html( number_format_i18n( $waiting ) ),
			esc_html( self::waiting_sentence( $waiting ) )
		);
	}
}
