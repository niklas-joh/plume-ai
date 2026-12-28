import { createRoot } from '@wordpress/element';
import SiteCheckApp from './SiteCheckApp';
import '../../../src/styles/tokens.css';
import '../../../src/styles/brand.css';
import '../site-words/site-words.css';
import './site-check.css';

const node = document.getElementById( 'plume-site-check' );
if ( node ) {
	createRoot( node ).render( <SiteCheckApp /> );
}
