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

const DEFAULT_SETTINGS = {
	formats: { time: 'H:i' },
	timezone: { offset: 0 },
};

let settings = DEFAULT_SETTINGS;

const pad = ( n ) => String( n ).padStart( 2, '0' );

/**
 * Format a date with the PHP-style characters the plugin uses (j F Y H i g a).
 *
 * @param {string}                 format PHP date format.
 * @param {string|number|Date} value  Date to format.
 * @return {string} Formatted date in the configured offset.
 */
function dateI18n( format, value ) {
	const ms = new Date( value ).getTime() + settings.timezone.offset * 3600000;
	const d = new Date( ms );
	const hours = d.getUTCHours();
	const map = {
		j: String( d.getUTCDate() ),
		F: MONTHS[ d.getUTCMonth() ],
		Y: String( d.getUTCFullYear() ),
		H: pad( hours ),
		i: pad( d.getUTCMinutes() ),
		g: String( hours % 12 || 12 ),
		a: hours < 12 ? 'am' : 'pm',
	};
	return String( format ).replace( /[jFYHiga]/g, ( c ) => map[ c ] );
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
		};
	},
};
