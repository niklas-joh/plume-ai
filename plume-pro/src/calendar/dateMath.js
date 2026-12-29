/**
 * Date helpers for the Calendar screen.
 *
 * All grid maths works on civil dates (`YYYY-MM-DD` strings): the browser's own
 * time zone is never used, and a site-local string is never parsed with
 * `new Date()`, so the site's zone (or a DST change) cannot move a post to the
 * wrong day. `date_gmt` is read only by isMissed(), where a real instant matters.
 */
import { dateI18n, getSettings } from '@wordpress/date';
import { __, sprintf } from '@wordpress/i18n';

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

	return Array.from( { length: rows }, ( _row, row ) =>
		Array.from( { length: 7 }, ( _col, col ) => {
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

/** Most seconds core can put between a floating draft's `date` and `modified`. */
const UNDATED_TOLERANCE_MS = 2000;

/**
 * Milliseconds for a site-local `YYYY-MM-DDTHH:mm:ss` read as if it were UTC.
 *
 * Only differences between two such values, or a deliberate offset, mean
 * anything: no browser time zone is involved.
 *
 * @param {string} local Site-local date and time.
 * @return {number} Milliseconds, `NaN` when the value cannot be read.
 */
const civilMs = ( local ) => {
	const [ y, m, d ] = String( local )
		.slice( 0, 10 )
		.split( '-' )
		.map( Number );
	const [ hh = 0, mm = 0, ss = 0 ] = String( local )
		.slice( 11, 19 )
		.split( ':' )
		.map( Number );
	return Date.UTC( y, m - 1, d, hh, mm, ss );
};

/**
 * Whether a post is a draft or pending post that was never given a date.
 *
 * The rule the block editor itself uses (`isEditedPostDateFloating`): core keeps no
 * date of its own for such a post, so its `date` is the time it was last saved and
 * equals `modified`. Core sets the two with separate clock reads, so they can differ
 * by a second; the rule allows two seconds. A `null` date counts too. `date_gmt` is
 * not used because REST fills it in. A draft with its own date is dated and sits on
 * its day.
 *
 * @param {Object} post REST post with `status`, `date` and `modified`.
 * @return {boolean} True for a draft or pending post with no date of its own.
 */
export const isUndatedDraft = ( post ) =>
	( 'draft' === post.status || 'pending' === post.status ) &&
	( null === post.date ||
		Math.abs( civilMs( post.date ) - civilMs( post.modified ) ) <=
			UNDATED_TOLERANCE_MS );

/**
 * The instant a site-local date and time stands for.
 *
 * Uses the site's current UTC offset, so it is off by an hour only for a time that
 * straddles a daylight saving change within about an hour of now. That is far inside
 * the margin of the five minute lead rule, and the server converts the real value.
 *
 * @param {string} local `YYYY-MM-DDTHH:mm:ss` on the site clock.
 * @return {number} Milliseconds since the epoch.
 */
export const localToMs = ( local ) =>
	civilMs( local ) -
	( Number( getSettings().timezone.offset ) || 0 ) * 3600000;

/**
 * Whether a site-local time is far enough ahead to stay scheduled.
 *
 * Core publishes a post whose date is less than a minute ahead, so the guard runs
 * before any write.
 *
 * @param {string} local       `YYYY-MM-DDTHH:mm:ss` on the site clock.
 * @param {number} nowMs       Current time in milliseconds.
 * @param {number} leadMinutes Minimum minutes ahead (from the server).
 * @return {boolean} True when the time is at least `leadMinutes` away.
 */
export const isAheadEnough = ( local, nowMs, leadMinutes ) =>
	localToMs( local ) - nowMs >= leadMinutes * 60000;

/**
 * Minutes since midnight on the site clock.
 *
 * @param {number} nowMs Current time in milliseconds.
 * @return {number} 0 to 1439.
 */
const siteMinutes = ( nowMs ) =>
	Number( dateI18n( 'H', nowMs ) ) * 60 + Number( dateI18n( 'i', nowMs ) );

/** Local time offered for "Write a post" on a future day, and given to an undated draft dropped on a day. */
export const DEFAULT_WRITE_TIME = '09:00';

/** Minutes ahead of now that a same-day time must be, so the server accepts it. */
const WRITE_LEAD_MINUTES = 10;

/**
 * Time to pre-fill when writing a post for a day.
 *
 * A future day gets 09:00. Today gets 09:00 while that is still far enough away,
 * otherwise the next quarter hour at least ten minutes from now, or nothing when
 * that would fall into tomorrow. Past days get nothing.
 *
 * @param {string} iso   Civil date of the cell.
 * @param {string} today Today's civil date (site zone).
 * @param {number} nowMs Current time in milliseconds.
 * @return {string} `HH:mm` on the site clock, or `''` when no link is offered.
 */
export function nextWriteTime( iso, today, nowMs ) {
	if ( iso > today ) {
		return DEFAULT_WRITE_TIME;
	}
	if ( iso < today ) {
		return '';
	}
	const earliest = siteMinutes( nowMs ) + WRITE_LEAD_MINUTES;
	if ( earliest <= 9 * 60 ) {
		return DEFAULT_WRITE_TIME;
	}
	const slot = Math.ceil( earliest / 15 ) * 15;
	if ( slot >= 24 * 60 ) {
		return '';
	}
	const pad = ( n ) => String( n ).padStart( 2, '0' );
	return `${ pad( Math.floor( slot / 60 ) ) }:${ pad( slot % 60 ) }`;
}

/**
 * Say when a draft was last edited, as a whole translatable sentence.
 *
 * @param {string} iso   Civil date (`YYYY-MM-DD`).
 * @param {string} today Today's civil date.
 * @return {string} "edited today", "edited yesterday", or "edited" plus the date in the site's own format.
 */
export function editedLabel( iso, today ) {
	if ( iso === today ) {
		return __( 'edited today', 'plume-pro' );
	}
	if ( iso === addDays( today, -1 ) ) {
		return __( 'edited yesterday', 'plume-pro' );
	}
	return sprintf(
		/* translators: %s: the date a draft was last edited, in the site's date format. */
		__( 'edited %s', 'plume-pro' ),
		formatCivil( iso, getSettings().formats.date )
	);
}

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

/** Fields read for a post. `plume_planned` marks a draft a background run saved for its day. */
export const POST_FIELDS =
	'id,title,status,date,date_gmt,modified,link,plume_planned';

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
		_fields: POST_FIELDS,
	} );
	// The collection route does not filter by edit permission per item.
	if ( ! canEditOthers && userId ) {
		params.set( 'author', String( userId ) );
	}
	return `/wp/v2/posts?${ params.toString() }`;
}

/** Most pages of 100 drafts read for the tray. */
export const TRAY_MAX_PAGES = 3;

/**
 * REST path for the drafts tray: drafts and pending posts, most recently edited first.
 *
 * No date filter is possible for a post that has no date, so the client keeps the
 * undated ones with isUndatedDraft().
 *
 * @param {Object}  [options]
 * @param {boolean} [options.canEditOthers] Whether the user may edit others' posts.
 * @param {number}  [options.userId]        Current user, used when they may not.
 * @param {number}  [options.page]          Page of 100 posts.
 * @return {string} Path for apiFetch.
 */
export function trayPath( {
	canEditOthers = true,
	userId = 0,
	page = 1,
} = {} ) {
	const params = new URLSearchParams( {
		context: 'edit',
		status: 'draft,pending',
		orderby: 'modified',
		order: 'desc',
		per_page: '100',
		page: String( page ),
		_fields: POST_FIELDS,
	} );
	if ( ! canEditOthers && userId ) {
		params.set( 'author', String( userId ) );
	}
	return `/wp/v2/posts?${ params.toString() }`;
}
