<?php
/**
 * Plain-text formatter for the "This month on this site: …" line on PHP screens.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tiers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * PHP twin of formatActions(), formatProducedList() and formatProducedLine() in
 * src/shared/usageBreakdown.js (#1134).
 *
 * A copy because the PHP-rendered screens (the core dashboard widget and the
 * Upgrade page) cannot run the JS. The msgids, plural forms, contexts and
 * translator comments are byte-identical to the JS, so one translation serves
 * both; UsageBreakdownFormatterTest::test_msgids_match_the_js_formatter reads
 * both files and fails on drift.
 *
 * Every method returns unescaped plain text, like UsageTracker::format_reset_sentence():
 * callers escape at output.
 *
 * @since 2.4.0
 */
final class UsageBreakdownFormatter {

	/**
	 * Features in display order, most tangible output first.
	 *
	 * Mirrors BREAKDOWN_FEATURES in src/shared/usageBreakdown.js. Not
	 * UsageBreakdown::FEATURES, which is in the Worker's order.
	 *
	 * @since 2.4.0
	 */
	public const DISPLAY_ORDER = [ 'generator', 'picture', 'seo', 'images', 'chat' ];

	/**
	 * Features left out of the produced line. `images` counts the descriptions written
	 * for pictures, not pictures, so it stays hidden.
	 * Keep in step with HIDDEN_FEATURES in src/shared/usageBreakdown.js (and the
	 * visual fixture in tests/E2E/playwright/visual/mu-plugins/plume-visual-state.php).
	 *
	 * @since 2.4.0
	 */
	public const HIDDEN_FEATURES = [ 'images' ];

	/**
	 * What a feature's actions produced, e.g. "12 drafts".
	 *
	 * @since 2.4.0
	 * @param string $feature Feature key.
	 * @param int    $count   Number of actions; negative counts read as 0.
	 * @return string Translated plain text, or '' for an unknown key.
	 */
	public static function format_actions( string $feature, int $count ): string {
		$count     = max( 0, $count );
		$formatted = number_format_i18n( $count );

		switch ( $feature ) {
			case 'generator':
				return sprintf(
					/* translators: %s: number of post drafts written. */
					_n( '%s draft', '%s drafts', $count, 'plume' ),
					$formatted
				);
			case 'seo':
				return sprintf(
					/* translators: %s: number of SEO suggestion runs. */
					_n( '%s SEO suggestion', '%s SEO suggestions', $count, 'plume' ),
					$formatted
				);
			case 'images':
				// Kept while hidden, so the msgids match the JS and un-hiding is one edit.
				return sprintf(
					/* translators: %s: number of images generated. */
					_n( '%s image', '%s images', $count, 'plume' ),
					$formatted
				);
			case 'picture':
				return sprintf(
					/* translators: %s: number of pictures made. */
					_n( '%s picture', '%s pictures', $count, 'plume' ),
					$formatted
				);
			case 'chat':
				return sprintf(
					/* translators: %s: number of chat messages sent. */
					_n( '%s chat message', '%s chat messages', $count, 'plume' ),
					$formatted
				);
			default:
				return '';
		}
	}

	/**
	 * What one month produced, e.g. "12 drafts, 30 SEO suggestions".
	 *
	 * Hidden and zero features are left out. No "and" before the last item, so no
	 * locale needs its own list grammar.
	 *
	 * @since 2.4.0
	 * @param mixed $month One entry of the breakdown's `months`.
	 * @return string The list, or '' when nothing was produced or the month was not recorded.
	 */
	public static function format_produced_list( mixed $month ): string {
		if ( ! is_array( $month ) || true !== ( $month['recorded'] ?? null ) ) {
			return '';
		}

		$items = [];
		foreach ( self::shown_features() as $feature ) {
			$actions = self::to_count( $month['features'][ $feature ]['actions'] ?? 0 );
			if ( $actions > 0 ) {
				$items[] = self::format_actions( $feature, $actions );
			}
		}
		if ( [] === $items ) {
			return '';
		}

		// Left fold, as the JS reduce() does, so translators see the same pairs.
		$list = array_shift( $items );
		foreach ( $items as $item ) {
			$list = sprintf(
				/* translators: Joins a list of produced items. 1: the items so far, 2: the next item. */
				_x( '%1$s, %2$s', 'list separator', 'plume' ),
				$list,
				$item
			);
		}
		return $list;
	}

	/**
	 * The "This month on this site: …" line for the newest month.
	 *
	 * @since 2.4.0
	 * @param array<string, mixed>|null $breakdown UsageBreakdown::get_cached() or get().
	 * @return string The sentence, or '' when there is nothing to say (callers then render nothing).
	 */
	public static function format_produced_line( ?array $breakdown ): string {
		// Before any gettext call: render tests without _n/_x stubs rely on it.
		if ( null === $breakdown || ! isset( $breakdown['months'] ) || ! is_array( $breakdown['months'] )
			|| ! array_key_exists( 0, $breakdown['months'] ) ) {
			return '';
		}

		$list = self::format_produced_list( $breakdown['months'][0] );
		if ( '' === $list ) {
			return '';
		}

		return sprintf(
			/* translators: %s: list of what was produced, e.g. "12 drafts, 30 SEO suggestions". */
			__( 'This month on this site: %s.', 'plume' ),
			$list
		);
	}

	/**
	 * Features shown to the user, in display order.
	 *
	 * @since 2.4.0
	 * @return list<string>
	 */
	private static function shown_features(): array {
		return array_values( array_diff( self::DISPLAY_ORDER, self::HIDDEN_FEATURES ) );
	}

	/**
	 * A finite, non-negative count, or 0. Mirrors JS toCount(): numeric strings
	 * read as 0, as Number.isFinite( '5' ) is false.
	 *
	 * @since 2.4.0
	 * @param mixed $value Cached value; already an int unless the cache was tampered with.
	 * @return int
	 */
	private static function to_count( mixed $value ): int {
		return ( is_int( $value ) || ( is_float( $value ) && is_finite( $value ) ) ) ? max( 0, (int) $value ) : 0;
	}
}
