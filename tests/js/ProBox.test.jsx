/**
 * Unit tests for ProBox — the dismissible pointer to Plume Pro.
 *
 * @see src/calendar/ProBox.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import ProBox from '../../src/calendar/ProBox';

jest.mock( 'lucide-react', () =>
	new Proxy( {}, { get: () => () => <span /> } )
);

jest.mock( '@wordpress/components', () => {
	const R = require( 'react' );
	return {
		Button: ( { children, onClick, label } ) =>
			R.createElement( 'button', { onClick, 'aria-label': label }, children ),
	};
} );

jest.mock( '@wordpress/api-fetch' );

const UPGRADE = 'https://example.test/wp-admin/admin.php?page=plume-upgrade';

describe( 'ProBox', () => {
	let container;
	let root;

	const mount = async ( proBox ) => {
		await act( async () => {
			root.render( <ProBox proBox={ proBox } /> );
		} );
	};

	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( {} );
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		document.body.removeChild( container );
	} );

	it( 'shows the heading, text and a link to the Upgrade screen when eligible', async () => {
		await mount( { upgradeUrl: UPGRADE } );
		expect( container.querySelector( 'h2' ).textContent ).toBe( 'More with Plume Pro' );
		expect( container.querySelector( 'p' ).textContent ).toBe(
			'A larger monthly allowance, larger models and tools for working on many posts at once.'
		);
		const link = container.querySelector( 'a' );
		expect( link.textContent ).toBe( 'See Plume Pro' );
		expect( link.getAttribute( 'href' ) ).toBe( UPGRADE );
	} );

	it( 'renders nothing for an address that is not a safe link', async () => {
		await mount( { upgradeUrl: '//evil.test/upgrade' } );
		expect( container.innerHTML ).toBe( '' );
		await mount( { upgradeUrl: 'javascript:alert(1)' } );
		expect( container.innerHTML ).toBe( '' );
	} );

	it( 'promises no price, credit amount or unbuilt feature', async () => {
		await mount( { upgradeUrl: UPGRADE } );
		const text = container.textContent;
		expect( text ).not.toMatch( /[$€£]|\d/ );
		expect( text ).not.toMatch( /week|agent|every/i );
	} );

	it( 'renders nothing when the server says it must not show', async () => {
		await mount( null );
		expect( container.innerHTML ).toBe( '' );
		await mount( undefined );
		expect( container.innerHTML ).toBe( '' );
		await mount( {} );
		expect( container.innerHTML ).toBe( '' );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( 'hides at once on dismiss and saves it as user meta', async () => {
		await mount( { upgradeUrl: UPGRADE } );
		await act( async () => container.querySelector( 'button' ).click() );
		expect( container.innerHTML ).toBe( '' );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wp/v2/users/me',
			method: 'POST',
			data: { meta: { plume_calendar_pro_box_dismissed: true } },
		} );
	} );

	it( 'stays hidden and says nothing when saving the dismissal fails', async () => {
		apiFetch.mockRejectedValue( { message: 'Offline' } );
		await mount( { upgradeUrl: UPGRADE } );
		await act( async () => container.querySelector( 'button' ).click() );
		expect( container.innerHTML ).toBe( '' );
	} );

	it( 'names its dismiss button', async () => {
		await mount( { upgradeUrl: UPGRADE } );
		expect( container.querySelector( 'button' ).getAttribute( 'aria-label' ) ).toBe(
			'Dismiss'
		);
	} );
} );
