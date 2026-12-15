// Stub for @wordpress/date — a webpack external, not installed as an npm package.
// Formats in a fixed UTC offset (UTC by default) with English month names, so
// tests are deterministic. setSettings() mirrors the real API: a test simulates a
// non-UTC site with setSettings( { timezone: { offset: -8 } } ).

const MONTHS = [
	'January',
	'February',
	'March',
	'April',
	'May',
	'June',
	'July',
	'August',
	'September',
	'October',
	'November',
	'December',
];

const DAYS = [
	'Sunday',
	'Monday',
	'Tuesday',
	'Wednesday',
	'Thursday',
	'Friday',
	'Saturday',
];

const DEFAULT_SETTINGS = {
	formats: { time: 'H:i', date: 'j F Y' },
	timezone: { offset: 0 },
	l10n: {
		startOfWeek: 0,
		months: MONTHS,
		weekdays: DAYS,
		weekdaysShort: DAYS.map( ( d ) => d.slice( 0, 3 ) ),
	},
};

let settings = DEFAULT_SETTINGS;

const pad = ( n ) => String( n ).padStart( 2, '0' );

/**
 * Format a date with the PHP-style characters the plugin uses (j d m n l F Y H i g a).
 *
 * @param {string}                 format PHP date format.
 * @param {string|number|Date} value  Date to format.
 * @return {string} Formatted date in the configured offset.
 */
function dateI18n( format, value, timezone ) {
	// A "+00:00" style offset overrides the site's, as in the real package.
	const offset = /^[+-]\d\d:\d\d$/.test( timezone ?? '' )
		? Number( timezone.slice( 0, 3 ) )
		: settings.timezone.offset;
	const ms = new Date( value ).getTime() + offset * 3600000;
	const d = new Date( ms );
	const hours = d.getUTCHours();
	const map = {
		j: String( d.getUTCDate() ),
		d: pad( d.getUTCDate() ),
		m: pad( d.getUTCMonth() + 1 ),
		n: String( d.getUTCMonth() + 1 ),
		l: settings.l10n.weekdays[ d.getUTCDay() ],
		F: settings.l10n.months[ d.getUTCMonth() ],
		Y: String( d.getUTCFullYear() ),
		H: pad( hours ),
		i: pad( d.getUTCMinutes() ),
		g: String( hours % 12 || 12 ),
		a: hours < 12 ? 'am' : 'pm',
	};
	return String( format ).replace( /[jdmnlFYHiga]/g, ( c ) => map[ c ] );
}

module.exports = {
	dateI18n,
	getSettings: () => settings,
	setSettings: ( next = {} ) => {
		settings = {
			formats: { ...DEFAULT_SETTINGS.formats, ...( next.formats ?? {} ) },
			timezone: {
				...DEFAULT_SETTINGS.timezone,
				...( next.timezone ?? {} ),
			},
			// An explicit `l10n: undefined` models WordPress without locale data.
			l10n:
				'l10n' in next
					? next.l10n && { ...DEFAULT_SETTINGS.l10n, ...next.l10n }
					: DEFAULT_SETTINGS.l10n,
		};
	},
};
