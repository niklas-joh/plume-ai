/**
 * Pre-fill the Generator's "Schedule for a date and time" choice from a link.
 *
 * The Calendar links an empty day to the Generator with `schedule_at` set to a
 * site-local `YYYY-MM-DDTHH:mm`, the same text the Generator's date field holds
 * and `ScheduleDate::parse()` accepts on the server. The value comes from a URL,
 * so it is checked before it is used; the server checks it again on submit.
 *
 * "Suggest posts" adds a `topic` too, which only pre-fills the title field: nothing
 * is generated until the person presses Generate.
 */

/** Query arg that carries the site-local date and time. */
export const SCHEDULE_PARAM = 'schedule_at';

/** Query arg that carries a suggested post title. */
export const TOPIC_PARAM = 'topic';

/** Longest topic taken from a link, in characters. */
export const TOPIC_MAX = 200;

const SHAPE = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/;

/**
 * Whether a value is a real site-local `YYYY-MM-DDTHH:mm`.
 *
 * The shape alone would let `2026-13-40T99:99` through, so the parts are also
 * checked against the calendar.
 *
 * @param {string|null} value Candidate value.
 * @return {boolean} True for a well-formed, existing date and time.
 */
function isLocalDateTime( value ) {
	if ( typeof value !== 'string' || ! SHAPE.test( value ) ) {
		return false;
	}
	const [ y, m, d, hh, mm ] = value.split( /[-T:]/ ).map( Number );
	const date = new Date( Date.UTC( y, m - 1, d, hh, mm ) );
	return (
		date.getUTCFullYear() === y &&
		date.getUTCMonth() === m - 1 &&
		date.getUTCDate() === d &&
		date.getUTCHours() === hh &&
		date.getUTCMinutes() === mm
	);
}

/**
 * A topic as plain, single line text of a sensible length.
 *
 * @param {string|null|undefined} value Candidate topic.
 * @return {string} Trimmed text without control characters, at most TOPIC_MAX characters, or `''`.
 */
function cleanTopic( value ) {
	if ( typeof value !== 'string' ) {
		return '';
	}

	return value
		.replace( /[\u0000-\u001f\u007f]+/g, ' ' )
		.trim()
		.slice( 0, TOPIC_MAX );
}

/**
 * Add the schedule arg to a screen URL.
 *
 * @param {string} base          Screen URL, e.g. `plumeData.calendar.writeUrl`.
 * @param {string} localDateTime Site-local `YYYY-MM-DDTHH:mm`.
 * @param {string} [topic]       Suggested post title, added as `topic` when not empty.
 * @return {string} The URL with `schedule_at`, or `base` unchanged when the value is not valid.
 *
 * @example
 * buildScheduleUrl( 'https://example.test/wp-admin/admin.php?page=plume-generator', '2026-12-24T09:00' );
 * // => 'https://example.test/wp-admin/admin.php?page=plume-generator&schedule_at=2026-12-24T09%3A00'
 */
export function buildScheduleUrl( base, localDateTime, topic = '' ) {
	if ( ! base || ! isLocalDateTime( localDateTime ) ) {
		return base;
	}
	const glue = base.includes( '?' ) ? '&' : '?';
	const url = `${ base }${ glue }${ SCHEDULE_PARAM }=${ encodeURIComponent(
		localDateTime
	) }`;
	const clean = cleanTopic( topic );
	return clean
		? `${ url }&${ TOPIC_PARAM }=${ encodeURIComponent( clean ) }`
		: url;
}

/**
 * Read the schedule arg from the current page address.
 *
 * @param {string} [search] Query string; defaults to `window.location.search`.
 * @return {string} A valid `YYYY-MM-DDTHH:mm`, or `''` when absent or malformed.
 *
 * @example
 * readScheduleParam( '?page=plume-generator&schedule_at=2026-12-24T09%3A00' ); // '2026-12-24T09:00'
 */
export function readScheduleParam( search = window.location.search ) {
	const value = new URLSearchParams( search ).get( SCHEDULE_PARAM );
	return isLocalDateTime( value ) ? value : '';
}

/**
 * Read the suggested title from the current page address.
 *
 * @param {string} [search] Query string; defaults to `window.location.search`.
 * @return {string} Plain text of at most TOPIC_MAX characters, or `''` when absent.
 *
 * @example
 * readTopicParam( '?topic=Five%20autumn%20soups' ); // 'Five autumn soups'
 */
export function readTopicParam( search = window.location.search ) {
	return cleanTopic( new URLSearchParams( search ).get( TOPIC_PARAM ) );
}
