import { dateI18n } from '@wordpress/date';
import { __, _n, _x, sprintf } from '@wordpress/i18n';

/**
 * Pure, null-safe readers and formatters for the per-feature usage breakdown
 * that `GET /plume/v1/usage` returns as `breakdown`.
 *
 * Why "on this site": the breakdown is counted per site (the site token), like
 * the `used` headline since #1107, so the copy makes clear it covers every
 * user. The figures are display-only, may under-count and omit hidden
 * features, so nothing here claims they match the headline exactly.
 *
 * Shape: `null | { months: [ { month: 'YYYY-MM', recorded: boolean,
 * features: { chat|generator|seo|images|picture: { credits, actions } },
 * total: { credits, actions } } ] }`, newest month first.
 */

/**
 * Every feature the breakdown carries, in display order (most tangible
 * output first). Same set as `UsageBreakdown::FEATURES` in PHP.
 *
 * @type {string[]}
 */
export const BREAKDOWN_FEATURES = [
	'generator',
	'picture',
	'seo',
	'images',
	'chat',
];

/**
 * Features left out of the table and the produced line. `images` counts the
 * descriptions written for pictures, not pictures, so it stays hidden.
 *
 * @type {string[]}
 */
export const HIDDEN_FEATURES = [ 'images' ];

/**
 * Features shown to the user, in display order.
 *
 * @type {string[]}
 */
export const SHOWN_FEATURES = BREAKDOWN_FEATURES.filter(
	( feature ) => ! HIDDEN_FEATURES.includes( feature )
);

const MONTH_PATTERN = /^\d{4}-(0[1-9]|1[0-2])$/;

/**
 * A finite, non-negative number, or 0.
 *
 * @param {unknown} value Raw value from the REST response.
 * @return {number} Safe count.
 */
function toCount( value ) {
	return Number.isFinite( value ) && value > 0 ? value : 0;
}

/**
 * The breakdown's months, newest first.
 *
 * @param {Object|null|undefined} breakdown `breakdown` from `/plume/v1/usage`.
 * @return {Object[]} Months with a valid `month` key; `[]` for null or malformed input.
 */
export function getMonths( breakdown ) {
	const months = breakdown?.months;
	if ( ! Array.isArray( months ) ) {
		return [];
	}
	return months.filter(
		( entry ) =>
			entry &&
			'object' === typeof entry &&
			MONTH_PATTERN.test( String( entry.month ) )
	);
}

/**
 * The current month, when it was recorded.
 *
 * @param {Object|null|undefined} breakdown `breakdown` from `/plume/v1/usage`.
 * @return {Object|null} The newest month, or null when absent or not recorded.
 */
export function getCurrentMonth( breakdown ) {
	const [ current ] = getMonths( breakdown );
	return current && true === current.recorded ? current : null;
}

/**
 * Credits and actions for one feature in one month.
 *
 * @param {Object|null|undefined} month   One entry of `breakdown.months`.
 * @param {string}                feature Feature key.
 * @return {{credits: number, actions: number}} Counts, zero when missing or malformed.
 */
export function getFeatureUsage( month, feature ) {
	const entry = month?.features?.[ feature ];
	return {
		credits: toCount( entry?.credits ),
		actions: toCount( entry?.actions ),
	};
}

/**
 * Credits used by the shown features in one month.
 *
 * Summed from the shown rows rather than read from `total`, so the table's
 * Total row always equals the rows above it while a feature is hidden.
 *
 * @param {Object|null|undefined} month One entry of `breakdown.months`.
 * @return {number} Credits total, 0 for null or malformed input.
 */
export function getShownCreditsTotal( month ) {
	return SHOWN_FEATURES.reduce(
		( sum, feature ) => sum + getFeatureUsage( month, feature ).credits,
		0
	);
}

/**
 * Display name of a feature.
 *
 * @param {string} feature Feature key.
 * @return {string} Translated name, or `''` for an unknown key.
 */
export function featureLabel( feature ) {
	switch ( feature ) {
		case 'chat':
			return __( 'Chat', 'plume' );
		case 'generator':
			return __( 'Post drafts', 'plume' );
		case 'seo':
			return __( 'SEO', 'plume' );
		case 'images':
			return __( 'Images', 'plume' );
		case 'picture':
			return __( 'Pictures', 'plume' );
		default:
			return '';
	}
}

/**
 * What a feature's actions produced, e.g. "12 drafts".
 *
 * An SEO action is one suggestion run, which may not have been applied, so it
 * reads "SEO suggestions". A chat action is one message the user sent.
 *
 * @param {string} feature Feature key.
 * @param {number} count   Number of actions.
 * @return {string} Translated phrase, or `''` for an unknown key.
 */
export function formatActions( feature, count ) {
	const raw = toCount( count );
	const formatted = raw.toLocaleString();

	switch ( feature ) {
		case 'generator':
			return sprintf(
				/* translators: %s: number of post drafts written. */
				_n( '%s draft', '%s drafts', raw, 'plume' ),
				formatted
			);
		case 'seo':
			return sprintf(
				/* translators: %s: number of SEO suggestion runs. */
				_n( '%s SEO suggestion', '%s SEO suggestions', raw, 'plume' ),
				formatted
			);
		case 'images':
			return sprintf(
				/* translators: %s: number of images generated. */
				_n( '%s image', '%s images', raw, 'plume' ),
				formatted
			);
		case 'picture':
			return sprintf(
				/* translators: %s: number of pictures made. */
				_n( '%s picture', '%s pictures', raw, 'plume' ),
				formatted
			);
		case 'chat':
			return sprintf(
				/* translators: %s: number of chat messages sent. */
				_n( '%s chat message', '%s chat messages', raw, 'plume' ),
				formatted
			);
		default:
			return '';
	}
}

/**
 * What one month produced, e.g. "12 drafts, 30 SEO suggestions".
 *
 * Hidden and zero features are left out. No "and" before the last item, so
 * no locale needs its own list grammar.
 *
 * @param {Object|null|undefined} month One entry of `breakdown.months`.
 * @return {string} The list, or `''` when nothing was produced or the month was not recorded.
 */
export function formatProducedList( month ) {
	if ( ! month || true !== month.recorded ) {
		return '';
	}
	const items = SHOWN_FEATURES.map( ( feature ) => {
		const { actions } = getFeatureUsage( month, feature );
		return actions > 0 ? formatActions( feature, actions ) : '';
	} ).filter( Boolean );
	if ( 0 === items.length ) {
		return '';
	}
	return items.reduce( ( list, item ) =>
		sprintf(
			/* translators: Joins a list of produced items. 1: the items so far, 2: the next item. */
			_x( '%1$s, %2$s', 'list separator', 'plume' ),
			list,
			item
		)
	);
}

/**
 * The "This month on this site: …" line.
 *
 * @param {Object|null|undefined} breakdown `breakdown` from `/plume/v1/usage`.
 * @return {string} The sentence, or `''` when there is nothing to say (callers then render nothing).
 */
export function formatProducedLine( breakdown ) {
	const list = formatProducedList( getCurrentMonth( breakdown ) );
	if ( ! list ) {
		return '';
	}
	return sprintf(
		/* translators: %s: list of what was produced, e.g. "12 drafts, 30 SEO suggestions". */
		__( 'This month on this site: %s.', 'plume' ),
		list
	);
}

/**
 * Month and year of a breakdown month, e.g. "November 2026".
 *
 * Formats the 15th at noon UTC so no site timezone can shift the label into
 * the adjacent month.
 *
 * @param {string} month `YYYY-MM`.
 * @return {string} Localised label, or `''` for a malformed key.
 */
export function formatMonthLabel( month ) {
	if ( ! MONTH_PATTERN.test( String( month ) ) ) {
		return '';
	}
	return dateI18n(
		/* translators: PHP date format for a month and year, e.g. "November 2026". See https://www.php.net/manual/datetime.format.php */
		_x( 'F Y', 'month and year', 'plume' ),
		`${ month }-15T12:00:00Z`
	);
}
