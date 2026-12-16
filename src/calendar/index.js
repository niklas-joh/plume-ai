import { render } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import CalendarApp from './CalendarApp';
import '../styles/tokens.css';
import '../styles/animations.css';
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
