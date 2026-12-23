import { render } from '@wordpress/element';
import SettingsApp from './SettingsApp';
import '../../styles/tokens.css';
import './settings.css';

const settingsRoot = document.getElementById( 'plume-settings' );
if ( settingsRoot ) {
	render( <SettingsApp />, settingsRoot );
}
