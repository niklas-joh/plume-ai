import { registerPlugin } from '@wordpress/plugins';
import PagePanel from './PagePanel';

// Sent only when a page Plume made is opened from its card.
const check = window.plumeData?.pageCheck;

if ( check ) {
	registerPlugin( 'plume-page', {
		render: () => <PagePanel check={ check } />,
	} );
}
