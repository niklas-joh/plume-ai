import { render } from '@wordpress/element';
import ChatApp from './components/Chat/ChatApp';
import ConnectScreen from './home/ConnectScreen';
import SampleScreen from './home/SampleScreen';
import '../styles/tokens.css';
import './admin.css';

const chatRoot = document.getElementById( 'plume-chat' );
if ( chatRoot ) {
	// Until an administrator has chosen how Plume connects, the first card stands in for chat.
	// A new site sees sample pages first only where PHP gives addresses for them,
	// which it does not by default.
	let screen = <ChatApp />;
	if ( window.plumeData?.connection?.showCard ) {
		screen = window.plumeData.samples?.length ? (
			<SampleScreen />
		) : (
			<ConnectScreen />
		);
	}
	render( screen, chatRoot );
}
