/**
 * Unit tests for the page card in chat.
 *
 * @see src/admin/components/Chat/PageCard.jsx
 */
import React from 'react';
import { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import PageCard from '../../src/admin/components/Chat/PageCard';
import PageDesignContext from '../../src/admin/components/Design/PageDesignContext';
import mountRoot from './helpers/mountRoot';
import { chosen, design, designChoice } from './helpers/designChoice';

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

	const designButton = () =>
		container.querySelector( 'button[aria-haspopup="dialog"]' );
	const named = () => designButton()?.getAttribute( 'aria-label' );
	const frameHtml = () =>
		container.querySelector( 'iframe' ).getAttribute( 'srcdoc' );

	// Opens the designer from the card, picks a design and uses it.
	const choose = async ( name ) => {
		await act( async () => designButton().click() );
		await act( async () =>
			[ ...container.querySelectorAll( 'label' ) ]
				.find( ( found ) => name === found.textContent )
				.click()
		);
		await press( 'Use this design' );
	};

	// Answers the card's calls in turn; the designer's own are always the same.
	const answers = ( ...queue ) =>
		apiFetch.mockImplementation( ( { path, method, data } ) => {
			if ( '/plume/v1/design-choice' === path ) {
				return Promise.resolve(
					method ? chosen( data.design ) : designChoice()
				);
			}
			return queue.shift()();
		} );
	const gives = ( value ) => () => Promise.resolve( value );
	const refuses = ( error ) => () => Promise.reject( error );
	// The card's own calls, without the designer's.
	const pageCalls = () =>
		apiFetch.mock.calls
			.map( ( [ call ] ) => call )
			.filter( ( { path } ) => ! path.includes( 'design-choice' ) );

	const READY = {
		state: 'ready',
		preview: '<p>Clear</p>',
		look: 'clear',
		name: 'Clear',
		swatch: '#111',
	};
	const MADE = { ...CARD, state: 'made', edit_url: '/edit' };
	const CHANGEABLE = {
		...MADE,
		preview: '<p>Clear</p>',
		look: 'clear',
		name: 'Clear',
		swatch: '#111',
		can_change: true,
	};

	it( 'shows the design picked and makes the page in it', async () => {
		answers(
			gives( READY ),
			gives( {
				...READY,
				preview: '<p>Bold</p>',
				look: 'bold',
				name: 'Bold',
			} ),
			gives( { state: 'made' } )
		);
		await render();
		expect( named() ).toBe( 'Design: Clear. Change design' );

		await choose( 'Bold' );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/plume/v1/design-choice',
			method: 'POST',
			data: { design: 'bold', page: 'abc' },
		} );
		expect( pageCalls().at( -1 ) ).toEqual( {
			path: '/plume/v1/pages/abc?look=bold',
		} );
		expect( named() ).toBe( 'Design: Bold. Change design' );
		expect( frameHtml() ).toBe( '<p>Bold</p>' );
		expect( container.querySelector( '[role="dialog"]' ) ).toBeNull();

		await press( 'Open the page' );

		expect( pageCalls().at( -1 ) ).toEqual( {
			path: '/plume/v1/pages/abc',
			method: 'POST',
			data: { look: 'bold' },
		} );
	} );

	it( 'tells the message box which design was picked', async () => {
		answers(
			gives( READY ),
			gives( { ...READY, look: 'bold', name: 'Bold' } )
		);
		const used = jest.fn();
		await act( async () => {
			root.render(
				<PageDesignContext.Provider value={ used }>
					<PageCard card={ CARD } />
				</PageDesignContext.Provider>
			);
		} );

		await choose( 'Bold' );

		expect( used ).toHaveBeenCalledWith( 'bold', {
			name: 'Bold',
			swatch: '#111',
		} );
	} );

	it( 'changes nothing when the designer is cancelled', async () => {
		answers( gives( READY ) );
		await render();

		await act( async () => designButton().click() );
		await act( async () =>
			[ ...container.querySelectorAll( 'label' ) ]
				.find( ( found ) => 'Bold' === found.textContent )
				.click()
		);
		await press( 'Cancel' );

		expect( pageCalls() ).toHaveLength( 1 );
		expect(
			apiFetch.mock.calls.filter( ( [ call ] ) => call.method )
		).toHaveLength( 0 );
		expect( named() ).toBe( 'Design: Clear. Change design' );
	} );

	it( 'draws nothing again when the same design is kept', async () => {
		answers( gives( CHANGEABLE ) );
		await render( MADE );

		await choose( 'Clear' );

		expect( pageCalls() ).toHaveLength( 1 );
	} );

	it( 'draws a saved design again, as it may have changed since', async () => {
		const id = 'dabcdefghij';
		const own = design( id, {
			saved: true,
			name: 'Nursery',
			style: 'bold',
		} );
		const kept = { ...CHANGEABLE, look: id, name: 'Nursery' };
		const queue = [ kept, kept ];
		apiFetch.mockImplementation( ( { path, method } ) => {
			if ( '/plume/v1/design-choice' === path ) {
				return Promise.resolve(
					method
						? { design: id, name: 'Nursery', swatch: '#111' }
						: designChoice( { design: id, designs: [ own ] } )
				);
			}
			return Promise.resolve( queue.shift() );
		} );
		await render( MADE );

		await choose( 'Nursery' );

		expect( pageCalls().at( -1 ) ).toEqual( {
			path: '/plume/v1/pages/abc/look',
			method: 'POST',
			data: { look: id },
		} );
	} );

	it( 'keeps the newest choice when an older preview arrives late', async () => {
		let late;
		answers(
			gives( READY ),
			() => new Promise( ( resolve ) => ( late = resolve ) ),
			gives( {
				...READY,
				preview: '<p>Editorial</p>',
				look: 'editorial',
				name: 'Editorial',
			} )
		);
		await render();

		await choose( 'Bold' );
		// The button waits only while a made page is being saved.
		await choose( 'Editorial' );
		await act( async () =>
			late( {
				...READY,
				preview: '<p>Bold</p>',
				look: 'bold',
				name: 'Bold',
			} )
		);

		expect( named() ).toBe( 'Design: Editorial. Change design' );
		expect( frameHtml() ).toBe( '<p>Editorial</p>' );
	} );

	it( 'gives a made page another design while it is untouched', async () => {
		answers(
			gives( CHANGEABLE ),
			gives( { ...CHANGEABLE, look: 'editorial', name: 'Editorial' } )
		);
		await render( MADE );
		expect( container.textContent ).toContain(
			'Choosing a design changes the saved draft.'
		);

		await choose( 'Editorial' );

		expect( pageCalls().at( -1 ) ).toEqual( {
			path: '/plume/v1/pages/abc/look',
			method: 'POST',
			data: { look: 'editorial' },
		} );
		expect( named() ).toBe( 'Design: Editorial. Change design' );
	} );

	it( 'says why and keeps the old design when a redraw is refused', async () => {
		answers(
			gives( CHANGEABLE ),
			refuses( {
				code: 'plume_page_look_kept',
				message: 'This page has been changed.',
			} )
		);
		await render( MADE );

		await choose( 'Bold' );

		expect( container.textContent ).toContain(
			'This page has been changed.'
		);
		expect( named() ).toBe( 'Design: Clear. Change design' );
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
			'http://localhost/edit?plume_chat=1'
		);
		expect( button() ).toBeNull();
		expect( container.textContent ).not.toContain( 'no longer kept' );
	} );

	it( 'keeps the link to a made page whose kept list has gone', async () => {
		answers( gives( CHANGEABLE ), refuses( { code: 'plume_page_gone' } ) );
		await render( MADE );

		await choose( 'Bold' );

		expect( container.textContent ).toContain( 'can no longer be changed' );
		expect( container.textContent ).not.toContain( 'no longer kept' );
		expect( container.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
			'http://localhost/edit?plume_chat=1'
		);
		expect( designButton() ).toBeNull();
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

		expect( designButton() ).toBeNull();
		expect( container.querySelector( 'iframe' ) ).toBeNull();
		expect( container.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
			'http://localhost/edit?plume_chat=1'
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

	it( 'offers Plume Pro under a finished page until it is closed for good', async () => {
		apiFetch.mockResolvedValue( {
			state: 'made',
			edit_url: '#',
			pro_hint: 'admin.php?page=plume-settings&tab=usage',
		} );
		await render( { ...CARD, state: 'made', edit_url: '#' } );

		expect( container.textContent ).toContain(
			'Making more pages? Plume Pro can write your main pages together, in this design. See how.'
		);
		apiFetch.mockClear();
		await act( async () =>
			container.querySelector( '[aria-label="Close"]' ).click()
		);

		expect( container.textContent ).not.toContain( 'Making more pages?' );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/plume/v1/pages/hint',
			method: 'POST',
		} );
	} );
} );
