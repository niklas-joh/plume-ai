/**
 * The design button in the message box.
 *
 * @see src/admin/components/Chat/ChatApp.jsx
 */
import React, { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import ChatApp from '../../src/admin/components/Chat/ChatApp';
import { resetContentGapsCache } from '../../src/shared/contentGaps';
import mountRoot from './helpers/mountRoot';
import { chosen, designChoice } from './helpers/designChoice';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

async function flush( times = 8 ) {
	for ( let i = 0; i < times; i++ ) {
		await Promise.resolve();
	}
}

describe( 'ChatApp, the design button', () => {
	let container;
	let root;
	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		resetContentGapsCache();
		window.history.replaceState( {}, '', '/wp-admin/admin.php?page=plume' );
		window.HTMLElement.prototype.scrollIntoView = jest.fn();
		apiFetch.mockReset();
		apiFetch.mockImplementation( ( { path, method, data } ) => {
			if ( '/plume/v1/design-choice' === path ) {
				return Promise.resolve(
					method ? chosen( data.design ) : designChoice()
				);
			}
			return Promise.resolve( [] );
		} );
	} );

	afterEach( () => delete window.plumeData );

	const mount = async ( pageDesign ) => {
		window.plumeData = { defaultProvider: 'claude', pageDesign };
		await act( async () => {
			root.render( <ChatApp /> );
			await flush();
		} );
	};

	const click = async ( element ) => {
		await act( async () => {
			element.click();
			await flush();
		} );
	};

	const designButton = () =>
		container.querySelector( '.plume-composer .plume-design-button' );

	it( 'names the design of the next page, and the one picked instead', async () => {
		await mount( { current: 'clear', name: 'Clear', swatch: '#111' } );
		expect( designButton().getAttribute( 'aria-label' ) ).toBe(
			'Design: Clear. Change design'
		);

		await click( designButton() );
		await click(
			container.querySelector( '[type="radio"][value="mosaic"]' )
		);
		await click(
			[ ...container.querySelectorAll( 'button' ) ].find(
				( found ) => 'Use this design' === found.textContent
			)
		);

		expect( designButton().getAttribute( 'aria-label' ) ).toBe(
			'Design: Mosaic. Change design'
		);
		expect( container.querySelector( '[role="dialog"]' ) ).toBeNull();
	} );

	it( 'is left out for someone who cannot make pages', async () => {
		await mount( null );

		expect( designButton() ).toBeNull();
	} );
} );
