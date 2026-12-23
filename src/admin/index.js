import { render } from '@wordpress/element';
import ChatApp from './components/Chat/ChatApp';
import ConnectScreen from './home/ConnectScreen';
import '../styles/tokens.css';
import './admin.css';

const chatRoot = document.getElementById( 'plume-chat' );
if ( chatRoot ) {
	// Until an administrator has chosen how Plume connects, the first card stands in for chat.
	render(
		window.plumeData?.connection?.showCard ? (
			<ConnectScreen />
		) : (
			<ChatApp />
		),
		chatRoot
	);
}
