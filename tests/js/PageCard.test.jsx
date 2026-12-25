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

	it( 'links a page already made to the editor without asking again', async () => {
		await render( { ...CARD, state: 'made', edit_url: '/edit' } );

		expect( container.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
			'/edit'
		);
		expect( apiFetch ).not.toHaveBeenCalled();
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
