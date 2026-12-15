/**
 * Date helpers for the Calendar screen.
 *
 * All grid maths works on civil dates (`YYYY-MM-DD` strings): the browser's own
 * time zone is never used, and a site-local string is never parsed with
 * `new Date()`, so the site's zone (or a DST change) cannot move a post to the
 * wrong day. `date_gmt` is read only by isMissed(), where a real instant matters.
 */
import { dateI18n, getSettings } from '@wordpress/date';

/** Most pages of 100 posts fetched for one visible range. */
export const MAX_PAGES = 5;

/**
 * Locale data from WordPress (month and weekday names, start of week).
 *
 * @return {Object} `getSettings().l10n`, or an empty object when absent.
 */
export const getL10n = () => getSettings().l10n ?? {};

/**
 * First day of the week from the site's `start_of_week` option.
 *
 * @return {number} 0 (Sunday) to 6 (Saturday); 0 when WordPress gives none.
 */
export function getStartOfWeek() {
	const value = Number( getL10n().startOfWeek );
	return Number.isInteger( value ) && value >= 0 && value <= 6 ? value : 0;
}

/**
 * Add days to a civil date.
 *
 * @param {string} iso  `YYYY-MM-DD`.
 * @param {number} days Days to add (may be negative).
 * @return {string} `YYYY-MM-DD`.
 */
export function addDays( iso, days ) {
	const [ y, m, d ] = iso.split( '-' ).map( Number );
	return new Date( Date.UTC( y, m - 1, d + days ) )
		.toISOString()
		.slice( 0, 10 );
}

/**
 * Build the weeks a month touches.
 *
 * Adjacent-month days fill the first and last row, so there are 4 to 6 rows
 * and never an empty trailing one.
 *
 * @param {number} year        Full year.
 * @param {number} month0      Month, 0 (January) to 11.
 * @param {number} startOfWeek 0 (Sunday) to 6 (Saturday).
 * @return {Array<Array<{iso: string, day: number, inMonth: boolean}>>} Weeks of 7 days.
 */
export function buildMonthGrid( year, month0, startOfWeek ) {
	const firstDow = new Date( Date.UTC( year, month0, 1 ) ).getUTCDay();
	const leading = ( firstDow - startOfWeek + 7 ) % 7;
	const daysInMonth = new Date(
		Date.UTC( year, month0 + 1, 0 )
	).getUTCDate();
	const rows = Math.ceil( ( leading + daysInMonth ) / 7 );
	const start = new Date( Date.UTC( year, month0, 1 - leading ) );

	return Array.from( { length: rows }, ( _, row ) =>
		Array.from( { length: 7 }, ( __, col ) => {
			const date = new Date(
				Date.UTC(
					start.getUTCFullYear(),
					start.getUTCMonth(),
					start.getUTCDate() + row * 7 + col
				)
			);
			return {
				iso: date.toISOString().slice( 0, 10 ),
				day: date.getUTCDate(),
				inMonth: date.getUTCMonth() === month0,
			};
		} )
	);
}

/**
 * First and last date shown by a grid.
 *
 * @param {Array} weeks Result of buildMonthGrid().
 * @return {{first: string, last: string}} Civil dates.
 */
export function gridRange( weeks ) {
	return {
		first: weeks[ 0 ][ 0 ].iso,
		last: weeks[ weeks.length - 1 ][ 6 ].iso,
	};
}

/**
 * Weekday names in display order for the site's start of week.
 *
 * @param {number} startOfWeek 0 (Sunday) to 6 (Saturday).
 * @return {Array<{short: string, full: string}>} Seven names from WordPress's locale data.
 */
export function weekdayHeaders( startOfWeek ) {
	const { weekdays = [], weekdaysShort = [] } = getL10n();
	return Array.from( { length: 7 }, ( _, i ) => {
		const dow = ( startOfWeek + i ) % 7;
		return {
			short: weekdaysShort[ dow ] ?? '',
			full: weekdays[ dow ] ?? '',
		};
	} );
}

/**
 * Format a site-local date or date-time without any zone conversion.
 *
 * The value is read as UTC with a zero offset, so the clock reading in the
 * string is exactly what is printed.
 *
 * @param {string} value  `YYYY-MM-DD` or `YYYY-MM-DDTHH:mm:ss`.
 * @param {string} format PHP date format, e.g. the site's `formats.date`.
 * @return {string} Formatted in the user's language.
 */
export function formatCivil( value, format ) {
	const [ y, m, d ] = value.slice( 0, 10 ).split( '-' ).map( Number );
	// No time component: use noon to avoid any DST boundary issue on the site local date.
	const [ hh = 12, mm = 0 ] = value
		.slice( 11, 16 )
		.split( ':' )
		.map( Number );
	return dateI18n(
		format,
		new Date( Date.UTC( y, m - 1, d, hh, mm ) ),
		'+00:00'
	);
}

/**
 * Today in the site's time zone.
 *
 * @return {string} `YYYY-MM-DD`.
 */
export const todayIso = () => dateI18n( 'Y-m-d', Date.now() );

/**
 * Whether a scheduled post has passed its time without publishing.
 *
 * @param {Object} post  REST post with `status` and `date_gmt`.
 * @param {number} nowMs Current time in milliseconds.
 * @return {boolean} True for a `future` post whose time has gone.
 */
export const isMissed = ( post, nowMs ) =>
	'future' === post.status && Date.parse( `${ post.date_gmt }Z` ) <= nowMs;

/**
 * Group posts by their site-local day, ordered by time inside each day.
 *
 * @param {Object[]} posts REST posts with a site-local `date`.
 * @return {Map<string, Object[]>} Posts keyed by `YYYY-MM-DD`.
 */
export function bucketByDay( posts ) {
	const days = new Map();
	[ ...posts ]
		.sort( ( a, b ) =>
			( a.date_gmt ?? a.date ).localeCompare( b.date_gmt ?? b.date )
		)
		.forEach( ( post ) => {
			const key = post.date.slice( 0, 10 );
			if ( ! days.has( key ) ) {
				days.set( key, [] );
			}
			days.get( key ).push( post );
		} );
	return days;
}

/**
 * REST path for the posts shown between two civil dates.
 *
 * `after` and `before` carry no zone suffix: core compares them with the
 * site-local `post_date`, and a suffix would shift the range on a non-UTC
 * site. One day of padding each side is dropped again client-side.
 *
 * @param {string}  first         First civil date shown.
 * @param {string}  last          Last civil date shown.
 * @param {Object}  [options]
 * @param {boolean} [options.canEditOthers] Whether the user may edit others' posts.
 * @param {number}  [options.userId]        Current user, used when they may not.
 * @param {number}  [options.page]          Page of 100 posts.
 * @return {string} Path for apiFetch.
 */
export function rangePath(
	first,
	last,
	{ canEditOthers = true, userId = 0, page = 1 } = {}
) {
	const params = new URLSearchParams( {
		context: 'edit',
		status: 'publish,future,draft,pending,private',
		after: `${ addDays( first, -1 ) }T00:00:00`,
		before: `${ addDays( last, 1 ) }T23:59:59`,
		orderby: 'date',
		order: 'asc',
		per_page: '100',
		page: String( page ),
		_fields: 'id,title,status,date,date_gmt,modified,link',
	} );
	// The collection route does not filter by edit permission per item.
	if ( ! canEditOthers && userId ) {
		params.set( 'author', String( userId ) );
	}
	return `/wp/v2/posts?${ params.toString() }`;
}
