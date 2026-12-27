import { createRoot } from '@wordpress/element';
import SiteSetupApp from './SiteSetupApp';
import '../../../src/styles/tokens.css';
import '../../../src/styles/brand.css';
import './site-setup.css';

const node = document.getElementById( 'plume-site-setup' );
if ( node ) {
	createRoot( node ).render(
		<SiteSetupApp { ...( window.plumeData?.setup ?? {} ) } />
	);
}
