/**
 * Unit tests for the page card in chat.
 *
 * @see src/admin/components/Chat/PageCard.jsx
 */
import React from 'react';
import { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import PageCard from '../../src/admin/components/Chat/PageCard';
import mountRoot from './helpers/mountRoot';

const CARD = { id: 'abc', title: 'Contact us', sections: 3 };

describe( 'PageCard', () => {
	let container;
	let root;

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => apiFetch.mockReset() );

	const render = async ( card = CARD ) => {
		await act( async () => {
			root.render( <PageCard card={ card } /> );
		} );
	};

	const button = () => container.querySelector( 'button' );

	it( 'shows a preview that can run nothing, and makes nothing by itself', async () => {
		apiFetch.mockResolvedValue( {
			state: 'ready',
			preview: '<p>Hello</p>',
		} );

		await render();

		const frame = container.querySelector( 'iframe' );
		expect( frame.getAttribute( 'sandbox' ) ).toBe( 'allow-same-origin' );
		expect( frame.getAttribute( 'srcdoc' ) ).toBe( '<p>Hello</p>' );
		expect( container.textContent ).toContain( '3 sections' );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].method ).toBeUndefined();
	} );

	it( 'names the page a new version was written from', async () => {
		apiFetch.mockResolvedValue( { state: 'ready', preview: '<p></p>' } );

		await render( { ...CARD, from: 'Our services' } );

		expect( container.textContent ).toContain(
			'A new version of “Our services”. The original stays as it is.'
		);
	} );

	it( 'makes the page when the button is pressed', async () => {
		apiFetch
			.mockResolvedValueOnce( { state: 'ready', preview: '' } )
			.mockResolvedValueOnce( { state: 'made' } );
		await render();

		await act( async () => button().click() );

		expect( apiFetch ).toHaveBeenLastCalledWith( {
			path: '/plume/v1/pages/abc',
			method: 'POST',
		} );
	} );

	const press = ( label ) =>
		act( async () =>
			[ ...container.querySelectorAll( 'button' ) ]
				.find( ( found ) => label === found.textContent )
				.click()
		);

	const pressed = () =>
		container.querySelector( 'button[aria-pressed="true"]' )?.textContent;

	const READY = { state: 'ready', preview: '<p>Clear</p>', look: 'clear' };
	const MADE = { ...CARD, state: 'made', edit_url: '/edit' };

	it( 'shows the look picked and makes the page in it', async () => {
		apiFetch
			.mockResolvedValueOnce( READY )
			.mockResolvedValueOnce( {
				...READY,
				preview: '<p>Bold</p>',
				look: 'bold',
			} )
			.mockResolvedValueOnce( { state: 'made' } );
		await render();
		expect( pressed() ).toBe( 'Clear' );

		await press( 'Bold' );

		expect( apiFetch ).toHaveBeenLastCalledWith( {
			path: '/plume/v1/pages/abc?look=bold',
		} );
		expect( pressed() ).toBe( 'Bold' );
		expect(
			container.querySelector( 'iframe' ).getAttribute( 'srcdoc' )
		).toBe( '<p>Bold</p>' );

		await press( 'Open the page' );

		expect( apiFetch ).toHaveBeenLastCalledWith( {
			path: '/plume/v1/pages/abc',
			method: 'POST',
			data: { look: 'bold' },
		} );
	} );

	it( 'keeps the newest choice when an older preview arrives late', async () => {
		let late;
		apiFetch
			.mockResolvedValueOnce( READY )
			.mockReturnValueOnce(
				new Promise( ( resolve ) => ( late = resolve ) )
			)
			.mockResolvedValueOnce( {
				...READY,
				preview: '<p>Editorial</p>',
				look: 'editorial',
			} );
		await render();

		await press( 'Bold' );
		await press( 'Editorial' );
		await act( async () =>
			late( { ...READY, preview: '<p>Bold</p>', look: 'bold' } )
		);

		expect( pressed() ).toBe( 'Editorial' );
		expect(
			container.querySelector( 'iframe' ).getAttribute( 'srcdoc' )
		).toBe( '<p>Editorial</p>' );
	} );

	it( 'gives a made page another look while it is untouched', async () => {
		const answer = {
			...MADE,
			preview: '<p>Clear</p>',
			look: 'clear',
			can_change: true,
		};
		apiFetch
			.mockResolvedValueOnce( answer )
			.mockResolvedValueOnce( { ...answer, look: 'editorial' } );
		await render( MADE );

		await press( 'Editorial' );

		expect( apiFetch ).toHaveBeenLastCalledWith( {
			path: '/plume/v1/pages/abc/look',
			method: 'POST',
			data: { look: 'editorial' },
		} );
		expect( pressed() ).toBe( 'Editorial' );
	} );

	it( 'says why and keeps the old look when a redraw is refused', async () => {
		apiFetch
			.mockResolvedValueOnce( {
				...MADE,
				preview: '',
				look: 'clear',
				can_change: true,
			} )
			.mockRejectedValueOnce( {
				code: 'plume_page_look_kept',
				message: 'This page has been changed.',
			} );
		await render( MADE );

		await press( 'Bold' );

		expect( container.textContent ).toContain(
			'This page has been changed.'
		);
		expect( pressed() ).toBe( 'Clear' );
	} );

	it.each( [
		[ 'the page was changed', () => Promise.resolve( MADE ) ],
		[
			'the page is no longer kept',
			() => Promise.reject( { code: 'plume_page_gone' } ),
		],
	] )( 'only links a made page when %s', async ( when, reply ) => {
		apiFetch.mockImplementation( reply );

		await render( MADE );

		expect( container.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
			'/edit'
		);
		expect( button() ).toBeNull();
		expect( container.textContent ).not.toContain( 'no longer kept' );
	} );

	it( 'keeps the link to a made page whose kept list has gone', async () => {
		apiFetch
			.mockResolvedValueOnce( {
				...MADE,
				preview: '<p>Clear</p>',
				look: 'clear',
				can_change: true,
			} )
			.mockRejectedValueOnce( { code: 'plume_page_gone' } );
		await render( MADE );

		await press( 'Bold' );

		expect( container.textContent ).toContain( 'can no longer be changed' );
		expect( container.textContent ).not.toContain( 'no longer kept' );
		expect( container.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
			'/edit'
		);
		expect( container.querySelector( 'button[aria-pressed]' ) ).toBeNull();
	} );

	it( 'does not offer to redraw a made page from inside the editor', async () => {
		await act( async () => {
			root.render( <PageCard card={ MADE } inEditor /> );
		} );

		expect( apiFetch ).not.toHaveBeenCalled();
		expect( button() ).toBeNull();
	} );

	it( 'offers no redraw in the editor to a page that turns out to be made', async () => {
		apiFetch.mockResolvedValueOnce( {
			...MADE,
			preview: '<p>Clear</p>',
			look: 'clear',
			can_change: true,
		} );

		await act( async () => {
			root.render( <PageCard card={ CARD } inEditor /> );
		} );

		expect( container.querySelector( 'button[aria-pressed]' ) ).toBeNull();
		expect( container.querySelector( 'iframe' ) ).toBeNull();
		expect( container.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
			'/edit'
		);
	} );

	it.each( [
		[ true, 'making it again uses credits' ],
		[ false, 'You can ask for it again in chat.' ],
	] )(
		'says an expired page is no longer kept (uses credits: %s)',
		async ( usesCredits, words ) => {
			apiFetch.mockRejectedValue( {
				code: 'plume_page_gone',
				data: { status: 404, uses_credits: usesCredits },
			} );

			await render();

			expect( container.textContent ).toContain( 'no longer kept' );
			expect( container.textContent ).toContain( words );
			expect( button() ).toBeNull();
		}
	);

	it.each( [
		[ 'binned', 'in the bin' ],
		[ 'deleted', 'has been deleted' ],
	] )( 'offers nothing for a %s page', async ( state, words ) => {
		await render( { ...CARD, state } );

		expect( container.textContent ).toContain( words );
		expect( button() ).toBeNull();
		expect( container.querySelector( 'a' ) ).toBeNull();
	} );
} );
