import { render } from '@wordpress/element';
import ChatApp from './components/Chat/ChatApp';
import SettingsApp from './settings/SettingsApp';
import '../styles/tokens.css';
import './admin.css';

const chatRoot = document.getElementById( 'plume-chat' );
if ( chatRoot ) {
	render( <ChatApp />, chatRoot );
}

const settingsRoot = document.getElementById( 'plume-settings' );
if ( settingsRoot ) {
	render( <SettingsApp />, settingsRoot );
}
