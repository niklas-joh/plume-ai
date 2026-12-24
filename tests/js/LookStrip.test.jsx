/**
 * Unit tests for LookStrip, the site Look card on the Images screen.
 *
 * @see src/images/LookStrip.jsx
 */
import React from 'react';
import { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import LookStrip from '../../src/images/LookStrip';
import mountRoot from './helpers/mountRoot';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

const PRESETS = [
	[ 'photo', 'Photo' ],
	[ 'editorial', 'Editorial illustration' ],
	[ 'flat-vector', 'Flat vector' ],
	[ 'isometric-3d', 'Isometric 3D' ],
	[ 'watercolour', 'Watercolour' ],
	[ 'risograph', 'Risograph' ],
	[ 'line-art', 'Line art' ],
	[ 'duotone', 'Duotone' ],
].map( ( [ slug, label ] ) => ( { slug, label } ) );

const PALETTE = [
	{ name: 'Navy', hex: '#1e3a5f' },
	{ name: 'Sand', hex: '#e9dcc3' },
];

const NO_LOOK = { preset: '', use_palette: true };
const WATERCOLOUR = { preset: 'watercolour', use_palette: true };

describe( 'LookStrip', () => {
	let container;
	let root;
	let onChange;

	const mount = async ( props = {} ) => {
		await act( async () => {
			root.render(
				<LookStrip
					look={ NO_LOOK }
					presets={ PRESETS }
					palette={ PALETTE }
					canChange
					onChange={ onChange }
					{ ...props }
				/>
			);
		} );
	};

	const radio = ( slug ) =>
		container.querySelector( `input[type="radio"][value="${ slug }"]` );

	const choose = async ( slug ) => {
		await act( async () => {
			radio( slug ).click();
		} );
	};

	/** An apiFetch call that stays pending until `resolve` or `reject` is called. */
	const deferred = () => {
		const d = {};
		d.promise = new Promise( ( resolve, reject ) => {
			d.resolve = resolve;
			d.reject = reject;
		} );
		return d;
	};

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		window.plumeData = {
			nonce: 'n',
			restUrl: 'http://example.test/wp-json/plume/v1',
		};
		apiFetch.mockReset();
		onChange = jest.fn();
	} );

	afterEach( () => {
		delete window.plumeData;
	} );

	it( 'invites a choice when no Look is set', async () => {
		await mount();

		expect( container.textContent ).toContain(
			"Choose a Look for your site's images"
		);
		const radios = container.querySelectorAll( 'input[type="radio"]' );
		expect( radios ).toHaveLength( 9 );
		expect( radios[ 0 ].closest( 'label' ).textContent ).toBe( 'No Look' );
		expect( radios[ 0 ].checked ).toBe( true );
	} );

	it( 'names the chosen Look', async () => {
		await mount( { look: WATERCOLOUR } );

		expect( container.textContent ).toContain( 'Watercolour' );
		expect( container.textContent ).toContain( 'Used for every post.' );
		expect( radio( 'watercolour' ).checked ).toBe( true );
	} );

	it( 'saves a choice at once and says Saved', async () => {
		apiFetch.mockResolvedValue( {
			preset: 'risograph',
			use_palette: true,
		} );
		await mount( { look: WATERCOLOUR } );

		await choose( 'risograph' );

		expect( onChange ).toHaveBeenNthCalledWith( 1, {
			preset: 'risograph',
			use_palette: true,
		} );
		expect( onChange ).toHaveBeenNthCalledWith( 2, {
			preset: 'risograph',
			use_palette: true,
		} );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].path ).toMatch(
			/\/images\/look$/
		);
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual( {
			preset: 'risograph',
			use_palette: true,
		} );
		expect( container.querySelector( '[role="status"]' ).textContent ).toBe(
			'Saved'
		);
	} );

	it( 'restores the previous Look and shows an error when saving fails', async () => {
		apiFetch.mockRejectedValue( new Error( 'nope' ) );
		await mount( { look: WATERCOLOUR } );

		await choose( 'duotone' );

		expect( onChange ).toHaveBeenLastCalledWith( {
			preset: 'watercolour',
			use_palette: true,
		} );
		expect( container.querySelector( '[role="alert"]' ).textContent ).toBe(
			'Could not save the site Look. Please try again.'
		);
	} );

	it( 'sends two quick choices one after the other, newest last', async () => {
		const first = deferred();
		apiFetch
			.mockReturnValueOnce( first.promise )
			.mockResolvedValueOnce( { preset: 'duotone', use_palette: true } );
		await mount();

		await choose( 'photo' );
		await choose( 'duotone' );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );

		await act( async () => {
			first.resolve( { preset: 'photo', use_palette: true } );
		} );

		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect( apiFetch.mock.calls[ 1 ][ 0 ].data.preset ).toBe( 'duotone' );
		expect( onChange ).toHaveBeenLastCalledWith( {
			preset: 'duotone',
			use_palette: true,
		} );
		// The older response must not overwrite the newer choice on screen.
		expect(
			onChange.mock.calls.some(
				( [ look ], i ) => i > 1 && 'photo' === look.preset
			)
		).toBe( false );
	} );

	it( 'keeps only the latest of several pending choices', async () => {
		const first = deferred();
		apiFetch
			.mockReturnValueOnce( first.promise )
			.mockResolvedValueOnce( { preset: 'line-art', use_palette: true } );
		await mount();

		await choose( 'photo' );
		await choose( 'duotone' );
		await choose( 'line-art' );
		await act( async () => {
			first.resolve( { preset: 'photo', use_palette: true } );
		} );

		expect(
			apiFetch.mock.calls.map( ( [ args ] ) => args.data.preset )
		).toEqual( [ 'photo', 'line-art' ] );
	} );

	it( 'does not roll back when a newer choice is waiting behind a failed save', async () => {
		const first = deferred();
		apiFetch
			.mockReturnValueOnce( first.promise )
			.mockResolvedValueOnce( { preset: 'duotone', use_palette: true } );
		await mount( { look: WATERCOLOUR } );

		await choose( 'photo' );
		await choose( 'duotone' );
		await act( async () => {
			first.reject( new Error( 'nope' ) );
		} );

		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect( onChange ).toHaveBeenLastCalledWith( {
			preset: 'duotone',
			use_palette: true,
		} );
		expect( container.querySelector( '[role="alert"]' ) ).toBeNull();
	} );

	it( 'disables the choices for people who cannot change the Look', async () => {
		await mount( { canChange: false, look: WATERCOLOUR } );

		const radios = Array.from(
			container.querySelectorAll( 'input[type="radio"]' )
		);
		expect( radios.every( ( r ) => r.disabled ) ).toBe( true );
		expect(
			radios.every(
				( r ) =>
					'plume-look-locked' === r.getAttribute( 'aria-describedby' )
			)
		).toBe( true );
		expect(
			container.querySelector( 'input[type="checkbox"]' ).disabled
		).toBe( true );
		expect(
			container.querySelector( '#plume-look-locked' ).textContent
		).toBe( 'Ask an administrator to change the site Look.' );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( 'saves the palette switch and "No Look"', async () => {
		apiFetch.mockImplementation( ( { data } ) => Promise.resolve( data ) );
		await mount( { look: WATERCOLOUR } );

		await act( async () => {
			container.querySelector( 'input[type="checkbox"]' ).click();
		} );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual( {
			preset: 'watercolour',
			use_palette: false,
		} );

		await choose( '' );
		expect( apiFetch.mock.calls[ 1 ][ 0 ].data.preset ).toBe( '' );
	} );

	it( 'offers no palette switch without a Look, since no colours are sent', async () => {
		await mount();

		expect(
			container.querySelector( 'input[type="checkbox"]' )
		).toBeNull();
	} );

	it( 'offers no palette switch when the theme has no palette', async () => {
		await mount( { look: WATERCOLOUR, palette: [] } );

		expect(
			container.querySelector( 'input[type="checkbox"]' )
		).toBeNull();
	} );

	it( 'opens the choices with Change, for a phone', async () => {
		await mount();

		const change = Array.from(
			container.querySelectorAll( 'button' )
		).find( ( b ) => 'Change' === b.textContent );
		expect( change.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
		await act( async () => {
			change.click();
		} );
		expect( change.getAttribute( 'aria-expanded' ) ).toBe( 'true' );
	} );

	it( 'shows palette dots with names, or says there is no palette', async () => {
		await mount();
		expect(
			container.querySelector( 'li span[role="img"][aria-label="Navy"]' )
		).not.toBeNull();

		await mount( { palette: [] } );
		expect( container.textContent ).toContain(
			'Your theme has no colour palette'
		);
	} );

	it( 'shows no prices', async () => {
		await mount( { look: WATERCOLOUR } );

		expect( container.textContent ).not.toMatch(
			/[$€£]|\bprice\b|\bcost\b/i
		);
	} );
} );
