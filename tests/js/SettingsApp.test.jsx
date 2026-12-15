/**
 * Unit tests for the Settings screen shell.
 *
 * @see src/admin/settings/SettingsApp.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import SettingsApp from '../../src/admin/settings/SettingsApp';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

jest.mock( 'lucide-react', () =>
	new Proxy( {}, { get: () => () => <span /> } )
);

jest.mock( '../../src/admin/settings/VoiceTab', () => () => (
	<div data-testid="voice-tab" />
) );

// The tabs have their own tests; here only the shell's load handling matters.
jest.mock( '../../src/admin/settings/ProvidersTab', () => () => (
	<div data-testid="providers-tab" />
) );

describe( 'SettingsApp — loading settings', () => {
	let container;
	let root;

	beforeEach( () => {
		apiFetch.mockReset();
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => {
			root.unmount();
		} );
		document.body.removeChild( container );
	} );

	it( 'says the settings could not be loaded instead of loading forever', async () => {
		apiFetch.mockRejectedValue( { message: 'offline' } );

		await act( async () => {
			root.render( <SettingsApp /> );
		} );

		expect( container.textContent ).toContain(
			'Your settings could not be loaded.'
		);
		expect( container.textContent ).not.toContain( 'Loading settings…' );
	} );

	it( 'loads the settings when the user tries again', async () => {
		apiFetch.mockRejectedValueOnce( { message: 'offline' } );
		apiFetch.mockResolvedValue( { api_keys: {} } );

		await act( async () => {
			root.render( <SettingsApp /> );
		} );

		const retry = Array.from( container.querySelectorAll( 'button' ) ).find(
			( b ) => b.textContent.includes( 'Try again' )
		);
		await act( async () => {
			retry.click();
		} );

		expect(
			container.querySelector( '[data-testid="providers-tab"]' )
		).not.toBeNull();
	} );

	it( 'renders one h1 named Settings, with no gear-icon title bar', async () => {
		apiFetch.mockResolvedValue( { api_keys: {} } );

		await act( async () => {
			root.render( <SettingsApp /> );
		} );

		const headings = container.querySelectorAll( 'h1' );
		expect( headings ).toHaveLength( 1 );
		expect( headings[ 0 ].textContent ).toBe( 'Settings' );
		expect( container.querySelector( '.plume-settings-title' ) ).toBeNull();
	} );
} );

describe( 'SettingsApp — permission list across tabs', () => {
	let container;
	let root;

	beforeEach( () => {
		apiFetch.mockReset();
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => {
			root.unmount();
		} );
		document.body.removeChild( container );
	} );

	const tab = ( name ) =>
		Array.from( container.querySelectorAll( '[role="tab"]' ) ).find( ( t ) =>
			t.textContent.includes( name )
		);

	it( 'keeps the list, with the saved choice, when the user leaves the Features tab and comes back', async () => {
		apiFetch.mockImplementation( ( { method } ) =>
			Promise.resolve(
				'POST' === method
					? {}
					: {
							api_keys: {},
							enable_write_tools: true,
							tool_permissions: [
								{
									action: 'create_post',
									label: 'Create posts and pages',
									description: 'Add a new post.',
									mode: 'ask',
								},
							],
						}
			)
		);
		await act( async () => {
			root.render( <SettingsApp /> );
		} );
		await act( async () => {
			tab( 'Features' ).click();
		} );
		const select = container.querySelector( '.plume-permission-row select' );
		await act( async () => {
			select.value = 'never';
			select.dispatchEvent( new window.Event( 'change', { bubbles: true } ) );
		} );
		await act( async () => {
			tab( 'Providers' ).click();
		} );
		await act( async () => {
			tab( 'Features' ).click();
		} );

		const again = container.querySelector( '.plume-permission-row select' );
		expect( again ).not.toBeNull();
		expect( again.value ).toBe( 'never' );
	} );
} );


describe( 'SettingsApp — tab named in the address', () => {
	let container;
	let root;

	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( { api_keys: {} } );
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => {
			root.unmount();
		} );
		document.body.removeChild( container );
		window.history.replaceState( null, '', '/' );
	} );

	const selectedTab = async () => {
		await act( async () => {
			root.render( <SettingsApp /> );
		} );
		return container.querySelector( '[role="tab"][aria-selected="true"]' )
			.textContent;
	};

	it( 'opens the tab named by ?tab=', async () => {
		window.history.replaceState( null, '', '/?page=plume-settings&tab=voice' );
		expect( await selectedTab() ).toBe( 'Voice' );
	} );

	it.each( [ [ 'an unknown tab', 'nope' ], [ 'markup', '<script>' ], [ 'nothing', '' ] ] )(
		'opens the first tab for %s',
		async ( _label, value ) => {
			window.history.replaceState( null, '', `/?tab=${ encodeURIComponent( value ) }` );
			expect( await selectedTab() ).toBe( 'Providers' );
		}
	);
} );
