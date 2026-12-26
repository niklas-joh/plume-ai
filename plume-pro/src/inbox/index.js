import { render } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import ActivityApp from './ActivityApp';
import '../../../src/styles/tokens.css';
import '../../../src/styles/animations.css';
import '../../../src/styles/brand.css';
import '../../../src/shared/page-header.css';
import '../shared/screen.css';
import './inbox.css';

const { nonce } = window.plumeData ?? {};
if ( nonce ) {
	apiFetch.use( apiFetch.createNonceMiddleware( nonce ) );
}

const root = document.getElementById( 'plume-inbox' );
if ( root ) {
	render( <ActivityApp />, root );
}
