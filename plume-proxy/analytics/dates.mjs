// @ts-check
/**
 * Date range resolution for the export. Pure functions: `today` is injected.
 *
 * All days are UTC calendar days written as `YYYY-MM-DD`.
 */

/** Analytics Engine keeps about three months, so older days cannot be copied. */
export const AE_RETENTION_DAYS = 90;
/** Days re-copied by every scheduled run (covers missed runs and late writes). */
export const DEFAULT_DAYS = 3;
/** Days copied by the first run (everything Analytics Engine still holds). */
export const FIRST_RUN_DAYS = 90;
/** Largest `--days` value accepted. */
export const MAX_DAYS = 90;

/** Milliseconds in one UTC day. */
export const DAY_MS = 24 * 60 * 60 * 1000;

/**
 * Validate a `YYYY-MM-DD` string and return its UTC midnight in milliseconds.
 *
 * @param {string} value Input.
 * @param {string} label Name used in the error message.
 * @return {number} Milliseconds since the epoch.
 */
export function parseDay( value, label ) {
	if ( typeof value !== 'string' || ! /^\d{4}-\d{2}-\d{2}$/.test( value ) ) {
		throw new Error( `${ label } must be a date in the form YYYY-MM-DD.` );
	}
	const ms = Date.parse( `${ value }T00:00:00Z` );
	if ( Number.isNaN( ms ) || new Date( ms ).toISOString().slice( 0, 10 ) !== value ) {
		throw new Error( `${ label } is not a real calendar date.` );
	}
	return ms;
}

/**
 * Format UTC milliseconds as `YYYY-MM-DD`.
 *
 * @param {number} ms Milliseconds since the epoch.
 * @return {string} Day.
 */
export function formatDay( ms ) {
	return new Date( ms ).toISOString().slice( 0, 10 );
}

/**
 * Add whole days to a `YYYY-MM-DD` day.
 *
 * @param {string} day Day.
 * @param {number} n   Days to add (negative to subtract).
 * @return {string} Day.
 */
export function addDays( day, n ) {
	return formatDay( parseDay( day, 'day' ) + n * DAY_MS );
}

/**
 * Validate the number of days to copy.
 *
 * @param {string} value Input (digits only).
 * @return {number} 1 to MAX_DAYS.
 */
function parseDays( value ) {
	if ( ! /^\d+$/.test( value ) ) {
		throw new Error( `Number of days must be a whole number from 1 to ${ MAX_DAYS }.` );
	}
	const n = Number( value );
	if ( n < 1 || n > MAX_DAYS ) {
		throw new Error( `Number of days must be a whole number from 1 to ${ MAX_DAYS }.` );
	}
	return n;
}

/**
 * Work out which UTC days to copy.
 *
 * @param {Object}  args
 * @param {Date}    args.today      Current time (only its UTC date is used).
 * @param {string}  [args.endInput] Last day to copy; default yesterday. Must be before today.
 * @param {string}  [args.daysInput] Number of days ending at `end` (1 to 90).
 * @param {boolean} [args.firstRun] When true and no `daysInput`, copy 90 days.
 * @param {string}  args.earliest   Hard lower bound (ANALYTICS_EARLIEST_DATE). Required.
 * @return {{ start: string|null, end: string, days: string[], notices: string[] }} Range, ascending.
 */
export function resolveRange( { today, endInput, daysInput, firstRun, earliest } ) {
	const todayDay = formatDay( today.getTime() );
	const todayMs = parseDay( todayDay, 'today' );
	/** @type {string[]} */
	const notices = [];

	if ( ! earliest ) {
		throw new Error( 'The earliest date (ANALYTICS_EARLIEST_DATE) is required.' );
	}
	const earliestMs = parseDay( earliest, 'The earliest date (ANALYTICS_EARLIEST_DATE)' );

	const explicitEnd = typeof endInput === 'string' && endInput !== '';
	const endMs = explicitEnd ? parseDay( endInput, 'The end date' ) : todayMs - DAY_MS;
	if ( endMs >= todayMs ) {
		throw new Error( 'The end date must be before today (UTC); today is not complete yet.' );
	}

	let count = firstRun ? FIRST_RUN_DAYS : DEFAULT_DAYS;
	if ( typeof daysInput === 'string' && daysInput !== '' ) {
		count = parseDays( daysInput );
	}

	const aeBoundMs = todayMs - AE_RETENTION_DAYS * DAY_MS;
	const lowerMs = Math.max( aeBoundMs, earliestMs );
	const lowerReason = earliestMs >= aeBoundMs ? `the earliest date ${ earliest }` : 'Analytics Engine retention (about three months)';

	if ( endMs < lowerMs ) {
		if ( explicitEnd ) {
			throw new Error( `The end date is before ${ lowerReason }.` );
		}
		notices.push( `Nothing to copy yet: yesterday is before ${ lowerReason }.` );
		return { start: null, end: formatDay( endMs ), days: [], notices };
	}

	let startMs = endMs - ( count - 1 ) * DAY_MS;
	if ( startMs < lowerMs ) {
		startMs = lowerMs;
		notices.push( `Range starts at ${ formatDay( startMs ) } because of ${ lowerReason }.` );
	}
	if ( startMs === aeBoundMs ) {
		notices.push( `The oldest day (${ formatDay( startMs ) }) may already be partly expired in Analytics Engine.` );
	}

	/** @type {string[]} */
	const days = [];
	for ( let ms = startMs; ms <= endMs; ms += DAY_MS ) {
		days.push( formatDay( ms ) );
	}
	return { start: days[ 0 ], end: formatDay( endMs ), days, notices };
}
