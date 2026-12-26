import { render } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import CalendarApp from './CalendarApp';
import '../../../src/styles/tokens.css';
import '../../../src/styles/animations.css';
import '../../../src/styles/brand.css';
import '../../../src/shared/page-header.css';
import '../shared/screen.css';
// The view tabs and post title links are shared with the free list screens.
import '../../../src/shared/shared.css';
import '../inbox/inbox.css';
import './calendar.css';

const { nonce } = window.plumeData ?? {};
if ( nonce ) {
	apiFetch.use( apiFetch.createNonceMiddleware( nonce ) );
}

const root = document.getElementById( 'plume-calendar' );
if ( root ) {
	render( <CalendarApp />, root );
}
