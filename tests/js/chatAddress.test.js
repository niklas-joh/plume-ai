/**
 * Unit tests for chatFromUrl() and writeChatToUrl().
 *
 * @see src/admin/components/Chat/chatAddress.js
 */
import {
	CHAT_PARAM,
	chatFromUrl,
	writeChatToUrl,
} from '../../src/admin/components/Chat/chatAddress';

afterEach( () => window.history.replaceState( null, '', '/' ) );

describe( 'chatFromUrl', () => {
	it.each( [
		[ 'a valid positive integer', '?chat=12', 12 ],
		[ 'a large integer', '?chat=99999', 99999 ],
		[ '1', '?chat=1', 1 ],
	] )( 'returns the number for %s', ( _label, search, expected ) => {
		window.history.replaceState( null, '', `/admin.php${ search }` );
		expect( chatFromUrl() ).toBe( expected );
	} );

	it.each( [
		[ 'missing param', '?page=plume' ],
		[ '0', '?chat=0' ],
		[ 'negative', '?chat=-1' ],
		[ 'leading zero', '?chat=01' ],
		[ 'non-numeric', '?chat=abc' ],
		[ 'empty string', '?chat=' ],
		[ 'float', '?chat=1.5' ],
	] )( 'returns null for %s', ( _label, search ) => {
		window.history.replaceState( null, '', `/admin.php${ search }` );
		expect( chatFromUrl() ).toBeNull();
	} );

	it( 'returns null and does not throw when the URL cannot be parsed', () => {
		const original = window.location.href;
		// Make URL() throw by mocking it.
		const OriginalURL = global.URL;
		global.URL = class {
			constructor() {
				throw new Error( 'bad url' );
			}
		};
		expect( () => chatFromUrl() ).not.toThrow();
		expect( chatFromUrl() ).toBeNull();
		global.URL = OriginalURL;
		expect( window.location.href ).toBe( original );
	} );
} );

describe( 'writeChatToUrl', () => {
	it( 'puts the chat id in the address without adding a history entry', () => {
		window.history.replaceState( null, '', '/admin.php?page=plume' );
		writeChatToUrl( 7 );
		const params = new URL( window.location.href ).searchParams;
		expect( params.get( CHAT_PARAM ) ).toBe( '7' );
	} );

	it( 'removes the chat param when given null', () => {
		window.history.replaceState( null, '', '/admin.php?chat=5&page=plume' );
		writeChatToUrl( null );
		const params = new URL( window.location.href ).searchParams;
		expect( params.has( CHAT_PARAM ) ).toBe( false );
	} );

	it( 'removes the chat param when given 0', () => {
		window.history.replaceState( null, '', '/admin.php?chat=5' );
		writeChatToUrl( 0 );
		expect( new URL( window.location.href ).searchParams.has( CHAT_PARAM ) ).toBe( false );
	} );

	it( 'does not throw when the History API is unavailable', () => {
		const original = window.history.replaceState;
		window.history.replaceState = () => {
			throw new Error( 'no history api' );
		};
		expect( () => writeChatToUrl( 3 ) ).not.toThrow();
		window.history.replaceState = original;
	} );
} );
