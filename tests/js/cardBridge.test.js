/**
 * The card's messages to and from the app around it.
 *
 * @see src/card/bridge.js
 */
import '../../src/card/bridge';

describe( 'card bridge', () => {
	it( 'answers a message it does not handle with an error, whatever it is called', () => {
		const send = jest.spyOn( window.parent, 'postMessage' );

		for ( const method of [ 'constructor', 'toString', 'ping' ] ) {
			window.dispatchEvent(
				new window.MessageEvent( 'message', {
					source: window.parent,
					data: { jsonrpc: '2.0', id: 1, method },
				} )
			);
		}

		expect(
			send.mock.calls.map( ( [ sent ] ) => 'error' in sent )
		).toEqual( [ true, true, false ] );
		send.mockRestore();
	} );
} );
