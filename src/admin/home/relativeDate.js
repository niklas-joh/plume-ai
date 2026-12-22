const DAY = 24 * 60 * 60 * 1000;

/**
 * How long ago a chat changed, in words: "today", "yesterday", "3 days ago".
 *
 * @param {?string} value  Date and time as stored, for example `2026-12-01 09:30:00`.
 * @param {number}  [now]  Current time, in milliseconds.
 * @param {string}  [lang] Language of the words. Defaults to the admin screen's.
 * @return {string} The words, or '' without a readable date.
 *
 * @example
 * relativeDate( '2026-12-01 09:30:00', Date.parse( '2026-12-02T12:00:00' ) ); // 'yesterday'
 */
export function relativeDate(
	value,
	now = Date.now(),
	lang = document.documentElement.lang || navigator.language
) {
	// Safari does not read a space between date and time.
	const then = new Date( String( value ?? '' ).replace( ' ', 'T' ) );
	if ( Number.isNaN( then.getTime() ) ) {
		return '';
	}
	const startOfDay = ( time ) => new Date( time ).setHours( 0, 0, 0, 0 );
	const days = Math.max(
		0,
		Math.round( ( startOfDay( now ) - startOfDay( then ) ) / DAY )
	);
	const words = new Intl.RelativeTimeFormat( lang, { numeric: 'auto' } );

	if ( days < 7 ) {
		return words.format( -days, 'day' );
	}
	if ( days < 30 ) {
		return words.format( -Math.round( days / 7 ), 'week' );
	}
	if ( days < 365 ) {
		return words.format( -Math.round( days / 30 ), 'month' );
	}
	return words.format( -Math.round( days / 365 ), 'year' );
}
