/**
 * The chat screen is one column at every width; on a phone the header buttons
 * are icons with names.
 *
 * @see src/admin/components/Chat/ChatApp.jsx
 */
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import ChatApp from '../../src/admin/components/Chat/ChatApp';
import { resetContentGapsCache } from '../../src/shared/contentGaps';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

jest.mock(
	'lucide-react',
	() => new Proxy( {}, { get: () => () => <span /> } )
);

/**
 * Make matchMedia report the phone layout (or not).
 *
 * @param {boolean} isPhone Whether the phone media query should match.
 */
function setPhone( isPhone ) {
	window.matchMedia = jest.fn( () => ( {
		matches: isPhone,
		addEventListener: jest.fn(),
		removeEventListener: jest.fn(),
	} ) );
}

describe( 'ChatApp on a phone', () => {
	let container;
	let root;

	beforeEach( () => {
		resetContentGapsCache();
		window.history.replaceState( {}, '', '/wp-admin/admin.php?page=plume' );
		window.HTMLElement.prototype.scrollIntoView = jest.fn();
		window.plumeData = {
			defaultProvider: 'claude',
			credits: { left: 64, limit: 100 },
			links: { usage: '/wp-admin/admin.php?page=plume-usage' },
		};
		apiFetch.mockImplementation( ( { path } ) =>
			path === '/plume/v1/conversations'
				? Promise.resolve( [ { id: 3, title: 'Spring ideas' } ] )
				: Promise.resolve( [] )
		);
		setPhone( true );
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		document.body.removeChild( container );
		delete window.matchMedia;
		delete window.plumeData;
	} );

	const mount = () =>
		act( async () => {
			root.render( <ChatApp /> );
		} );
	const header = () => container.querySelector( '.plume-home-header' );
	const action = ( name ) =>
		header().querySelector( `button[aria-label="${ name }"]` );

	it( 'names its icon buttons and keeps the badge short', async () => {
		await mount();

		expect( action( 'History' ).textContent ).toBe( '' );
		expect( action( 'New chat' ).textContent ).toBe( '' );
		expect(
			header().querySelector( '.plume-home-badge' ).textContent
		).toBe( '64 credits left' );
	} );

	it( 'spells the buttons and the allowance out on a wide screen', async () => {
		setPhone( false );
		await mount();

		expect( action( 'History' ).textContent ).toBe( 'History' );
		expect( action( 'New chat' ).textContent ).toBe( 'New chat' );
		expect(
			header().querySelector( '.plume-home-badge' ).textContent
		).toBe( '64 of 100 credits left' );
	} );

	it( 'opens past chats over the screen and closes them on a choice', async () => {
		await mount();
		await act( async () => {
			action( 'History' ).click();
		} );
		expect(
			container.querySelector( '[role="dialog"]' ).textContent
		).toContain( 'Spring ideas' );

		await act( async () => {
			container.querySelector( '.plume-conv-item__body' ).click();
		} );

		expect( container.querySelector( '[role="dialog"]' ) ).toBeNull();
		expect( window.location.search ).toContain( 'chat=3' );
	} );
} );
