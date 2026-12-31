/**
 * The card's words in the person's language, which the site puts into the page.
 * Imported first, as other modules translate while they load.
 */
import { setLocaleData } from '@wordpress/i18n';

const words = window.plumeCardWords?.locale_data;
const data = words?.plume ?? words?.messages;

if ( data ) {
	setLocaleData( data, 'plume' );
}
