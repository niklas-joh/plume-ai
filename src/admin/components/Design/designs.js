import { __ } from '@wordpress/i18n';

/**
 * The designs a page can be drawn in, as the server names them.
 *
 * @return {Array<{value: string, label: string}>} In the order offered.
 */
export const designs = () => [
	{ value: 'clear', label: __( 'Clear', 'plume' ) },
	{ value: 'editorial', label: __( 'Editorial', 'plume' ) },
	{ value: 'bold', label: __( 'Bold', 'plume' ) },
];

/**
 * What a design is called.
 *
 * @param {string} id Design ID from the server.
 * @return {string} Its name, or the ID where it is not one of ours.
 */
export const designName = ( id ) =>
	designs().find( ( design ) => design.value === id )?.label ?? id;
