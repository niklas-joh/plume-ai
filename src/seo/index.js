import { render } from '@wordpress/element';
import SeoApp from './SeoApp';
import '../styles/tokens.css';
import '../styles/animations.css';
import './seo.css';

const root = document.getElementById( 'plume-seo' );
if ( root ) {
	render( <SeoApp />, root );
}
