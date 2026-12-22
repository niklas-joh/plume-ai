import { render } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import ActivityApp from './ActivityApp';
import '../styles/tokens.css';
import '../styles/animations.css';
import './inbox.css';

const { nonce } = window.plumeData ?? {};
if ( nonce ) {
	apiFetch.use( apiFetch.createNonceMiddleware( nonce ) );
}

const root = document.getElementById( 'plume-inbox' );
if ( root ) {
	render( <ActivityApp />, root );
}
