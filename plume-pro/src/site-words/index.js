import { createRoot } from '@wordpress/element';
import SiteWordsApp from './SiteWordsApp';
import '../../../src/styles/tokens.css';
import '../../../src/styles/brand.css';
import './site-words.css';

const node = document.getElementById( 'plume-site-words' );
if ( node ) {
	createRoot( node ).render( <SiteWordsApp /> );
}
