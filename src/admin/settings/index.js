import { render } from '@wordpress/element';
import SettingsApp from './SettingsApp';
import '../../styles/tokens.css';
import '../../styles/animations.css';
import './settings.css';
import './usage.css';
import './plan.css';

const settingsRoot = document.getElementById( 'plume-settings' );
if ( settingsRoot ) {
	render( <SettingsApp />, settingsRoot );
}
