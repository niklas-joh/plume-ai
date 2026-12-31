import { __ } from '@wordpress/i18n';

// The longest a saved design's name can be, as the server has it.
export const NAME_LENGTH = 40;

// What a design changes about its look. An empty one leaves the look as it is.
const ADJUSTMENTS = [ 'colour', 'corners', 'spacing', 'headings' ];

/**
 * The designs Plume ships with, as the server names them.
 *
 * @return {Array<{value: string, label: string}>} In the order offered.
 */
export const designs = () => [
	{ value: 'clear', label: __( 'Clear', 'plume' ) },
	{ value: 'magazine', label: __( 'Magazine', 'plume' ) },
	{ value: 'mosaic', label: __( 'Mosaic', 'plume' ) },
	{ value: 'showcase', label: __( 'Showcase', 'plume' ) },
	{ value: 'sidebar', label: __( 'Sidebar', 'plume' ) },
	{ value: 'poster', label: __( 'Poster', 'plume' ) },
];

/**
 * A design's look and adjustments, without its name and the rest.
 *
 * @param {Object} design A design from the server.
 * @return {Object} `style` and the four adjustments.
 */
export const settingsOf = ( design ) =>
	Object.fromEntries(
		[ 'style', ...ADJUSTMENTS ].map( ( key ) => [
			key,
			design[ key ] ?? '',
		] )
	);

/**
 * Whether two designs draw the same.
 *
 * @param {Object} one   Settings.
 * @param {Object} other Settings.
 * @return {boolean} True when every adjustment matches.
 */
export const sameSettings = ( one, other ) =>
	ADJUSTMENTS.every( ( key ) => one[ key ] === other[ key ] );

/**
 * The address of the sample page drawn with a design.
 *
 * @param {Object} previews Sample address by look.
 * @param {Object} settings A design's settings.
 * @return {string|undefined} Undefined where the look has no sample.
 */
export function sampleUrl( previews, settings ) {
	const url = previews[ settings.style ];
	return (
		url &&
		url +
			ADJUSTMENTS.filter( ( key ) => settings[ key ] )
				.map(
					( key ) =>
						`&plume_${ key }=${ encodeURIComponent( settings[ key ] ) }`
				)
				.join( '' )
	);
}

/**
 * A name no design has yet, numbered where the one wanted is taken.
 *
 * @param {string}                wanted Name to start from.
 * @param {Array<{name: string}>} taken  Every design there is.
 * @return {string} A free name.
 */
export function freeName( wanted, taken ) {
	const names = taken.map( ( design ) => design.name.toLowerCase() );
	let name = wanted.slice( 0, NAME_LENGTH ).trim();
	for ( let number = 2; names.includes( name.toLowerCase() ); number++ ) {
		const end = ` ${ number }`;
		name = `${ wanted.slice( 0, NAME_LENGTH - end.length ).trim() }${ end }`;
	}
	return name;
}
