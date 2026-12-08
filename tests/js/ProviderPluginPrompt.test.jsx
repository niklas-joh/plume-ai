/**
 * Unit tests for ProviderPluginPrompt, the link to WordPress's Connectors screen.
 *
 * @see src/shared/ProviderPluginPrompt.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import ProviderPluginPrompt from '../../src/shared/ProviderPluginPrompt';

describe( 'ProviderPluginPrompt', () => {
	let container;
	let root;

	beforeEach( () => {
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

	const mount = async ( props ) => {
		await act( async () => {
			root.render( <ProviderPluginPrompt { ...props } /> );
		} );
	};

	it( 'renders nothing without a URL', async () => {
		await mount( { connectorsUrl: '' } );

		expect( container.innerHTML ).toBe( '' );
	} );

	it( 'links to the given Connectors URL', async () => {
		await mount( { connectorsUrl: 'https://example.test/c' } );

		expect( container.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
			'https://example.test/c'
		);
		expect( container.textContent ).toContain( 'OpenAI or Google' );
	} );

	it( 'says set up, never install, because core may hide its Install buttons', async () => {
		await mount( { connectorsUrl: 'https://example.test/c' } );

		expect( container.textContent ).toContain( 'Set up a provider' );
		expect( container.textContent ).not.toMatch( /install/i );
	} );

	it( 'never mentions Plume plans or credits', async () => {
		await mount( {
			connectorsUrl: 'https://example.test/c',
			followUp: 'Choose Automatic.',
		} );

		expect( container.textContent ).not.toMatch(
			/credit|plan|upgrade|subscribe|pro\b/i
		);
		expect( container.textContent ).toContain( 'Choose Automatic.' );
	} );

	it( 'uses a given lead sentence in place of the default', async () => {
		await mount( {
			connectorsUrl: 'https://example.test/c',
			lead: 'Not set up yet?',
		} );

		expect( container.textContent ).toContain( 'Not set up yet?' );
		expect( container.textContent ).not.toContain( 'No key to hand?' );
	} );

	it( 'renders both a custom lead and a followUp', async () => {
		await mount( {
			connectorsUrl: 'https://example.test/c',
			lead: 'Not set up yet?',
			followUp: 'Choose Automatic.',
		} );

		expect( container.textContent ).toContain( 'Not set up yet?' );
		expect( container.textContent ).toContain( 'Choose Automatic.' );
	} );
} );
