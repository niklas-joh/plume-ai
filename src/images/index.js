import { render } from '@wordpress/element';
import ImagesApp from './ImagesApp';
import '../styles/tokens.css';
import '../styles/animations.css';
import './images.css';

const root = document.getElementById( 'plume-images' );
if ( root ) {
	render( <ImagesApp />, root );
}
