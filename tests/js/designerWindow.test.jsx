/**
 * The design window an add-on opens on a screen of its own.
 *
 * @see src/designer/index.js
 */
import { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import '../../src/designer/index';
import { chosen, designChoice } from './helpers/designChoice';

describe( 'window.plumeDesigner', () => {
	const CHOICE = designChoice( {
		design: 'editorial',
		previews: { editorial: '/?plume_sample=editorial' },
	} );
	let opener;

	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValueOnce( CHOICE );
		opener = document.body.appendChild(
			document.createElement( 'button' )
		);
		opener.focus();
	} );

	afterEach( () => {
		// Closes a window a failed test left open.
		act( () => document.querySelector( '[aria-label="Close"]' )?.click() );
		opener.remove();
	} );

	const open = ( options ) =>
		act( async () => window.plumeDesigner.open( options ) );
	const dialogs = () => document.querySelectorAll( '[role="dialog"]' );
	const button = ( label ) =>
		[ ...document.querySelectorAll( 'button' ) ].find(
			( found ) => label === found.textContent
		);

	it( 'opens once on the design asked for, and leaves nothing behind when closed', async () => {
		const before = document.body.childElementCount;

		await open( { design: 'bold' } );
		await open();

		expect( dialogs() ).toHaveLength( 1 );
		expect( document.querySelector( '[type="radio"]:checked' ).value ).toBe(
			'bold'
		);

		opener.blur();
		await act( async () => button( 'Cancel' ).click() );

		expect( dialogs() ).toHaveLength( 0 );
		expect( document.body.childElementCount ).toBe( before );
		expect( opener.ownerDocument.activeElement ).toBe( opener );
	} );

	it( "shows the add-on's pages in place of the sample, and says what was used", async () => {
		const onUsed = jest.fn();
		// jsdom measures everything as nothing, and a frame waits to be measured.
		const width = jest
			.spyOn( window.HTMLElement.prototype, 'clientWidth', 'get' )
			.mockReturnValue( 600 );
		await open( {
			previews: { editorial: '/?my_home=1' },
			onUsed,
		} );

		const sources = [ ...document.querySelectorAll( 'iframe' ) ].map(
			( frame ) => frame.getAttribute( 'src' )
		);
		expect( sources.length ).toBeGreaterThan( 0 );
		expect(
			sources.every( ( src ) => src.startsWith( '/?my_home=1' ) )
		).toBe( true );

		apiFetch.mockResolvedValueOnce( chosen( 'editorial' ) );
		await act( async () => button( 'Use this design' ).click() );

		expect( onUsed ).toHaveBeenCalledWith( 'editorial', {
			name: 'Editorial',
			swatch: '#111',
		} );
		expect( dialogs() ).toHaveLength( 0 );
		width.mockRestore();
	} );
} );
