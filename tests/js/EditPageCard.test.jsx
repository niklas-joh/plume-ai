/**
 * The card chat shows for a change made in the page editor.
 *
 * @see src/admin/components/Chat/EditPageCard.jsx
 */
import React from 'react';
import { act } from 'react';
import EditPageCard from '../../src/admin/components/Chat/EditPageCard';
import {
	ChatHostContext,
	OWN_SCREEN,
} from '../../src/admin/components/Chat/ChatHost';
import mountRoot from './helpers/mountRoot';

const CARD = {
	id: 7,
	title: 'Visit us',
	request: 'We open at 10 now',
	edit_url: 'https://example.test/wp-admin/post.php?post=7&action=edit',
};

let container;
let root;
mountRoot( ( view ) => ( { container, root } = view ) );

const render = ( card ) =>
	act( () => {
		root.render( <EditPageCard card={ card } /> );
	} );

it( 'links to the page and leaves the request for the editor on the way', () => {
	window.sessionStorage.clear();
	// jsdom cannot go anywhere.
	container.addEventListener( 'click', ( e ) => e.preventDefault() );

	render( CARD );
	const link = container.querySelector( 'a' );
	expect( link.getAttribute( 'href' ) ).toBe( CARD.edit_url );
	expect( window.sessionStorage.getItem( 'plume_ask_7' ) ).toBeNull();
	act( () => link.click() );

	expect( window.sessionStorage.getItem( 'plume_ask_7' ) ).toBe(
		'We open at 10 now'
	);
} );

it( 'shows what chat worked out and hands it to the editor to apply', () => {
	window.sessionStorage.clear();
	container.addEventListener( 'click', ( e ) => e.preventDefault() );

	render( {
		...CARD,
		change: 'kept-1',
		preview: {
			answer: 'I have the new hours ready.',
			changes: [ { op: 'text', before: 'Open daily', after: '10 to 5' } ],
			addresses: { added: [], removed: [] },
		},
	} );

	expect( container.textContent ).toContain( 'I have the new hours ready.' );
	expect( container.textContent ).toContain( 'After: 10 to 5' );
	const link = container.querySelector( 'a' );
	expect( link.textContent ).toBe( 'Open the page and apply it' );
	act( () => link.click() );

	expect(
		JSON.parse( window.sessionStorage.getItem( 'plume_ask_7' ) )
	).toEqual( { request: 'We open at 10 now', change: 'kept-1' } );
} );

it( 'shows a reply with no change and leaves only the request to send', () => {
	window.sessionStorage.clear();
	container.addEventListener( 'click', ( e ) => e.preventDefault() );

	render( {
		...CARD,
		change: 'kept-1',
		preview: {
			answer: 'Which hours do you mean?',
			changes: [],
			addresses: { added: [], removed: [] },
		},
	} );

	expect( container.textContent ).toContain( 'Which hours do you mean?' );
	const link = container.querySelector( 'a' );
	expect( link.textContent ).toBe( 'Open the page to change it' );
	act( () => link.click() );

	expect( window.sessionStorage.getItem( 'plume_ask_7' ) ).toBe(
		'We open at 10 now'
	);
} );

it( 'keeps a new section’s heading off its text and names another by its heading', () => {
	render( {
		...CARD,
		change: 'kept-1',
		preview: {
			answer: '',
			changes: [
				{
					op: 'add_section',
					side: 'after',
					target_words:
						'Order by 18 December\nPanettone and stollen.',
					after: 'Gift vouchers\nLet them choose.',
				},
			],
			addresses: { added: [], removed: [] },
		},
	} );

	expect( container.textContent ).toContain(
		'New section below “Order by 18 December”'
	);
	expect( container.textContent ).toContain(
		'After: \nGift vouchers\nLet them choose.'
	);
} );

it( 'shows bracketed gaps and links as words, not as marks', () => {
	render( {
		...CARD,
		change: 'kept-1',
		preview: {
			answer: '',
			changes: [
				{
					op: 'table',
					before: [ [ 'Saturday', '\\[opening hours\\]' ] ],
					after: [
						[
							'Saturday',
							'[**Closed**](/visit/) \\* bank holidays',
						],
					],
				},
			],
			addresses: { added: [], removed: [] },
		},
	} );

	expect( container.textContent ).toContain(
		'Before: Saturday, [opening hours]'
	);
	expect( container.textContent ).toContain(
		'After: Saturday, Closed * bank holidays'
	);
} );

it( 'places a multi-line before value under its label', () => {
	render( {
		...CARD,
		change: 'kept-1',
		preview: {
			answer: '',
			changes: [
				{
					op: 'swap_section',
					before: 'Heading\nBody text.',
					after: 'Gift vouchers',
				},
			],
			addresses: { added: [], removed: [] },
		},
	} );

	expect( container.textContent ).toContain(
		'Before: \nHeading\nBody text.'
	);
} );

it( 'offers nothing once the page cannot be changed', () => {
	render( { ...CARD, edit_url: '' } );

	expect( container.querySelector( 'a, button' ) ).toBeNull();
	expect( container.textContent ).toContain( 'cannot be changed from here' );
} );

describe( 'beside that page in the editor', () => {
	const READY = {
		...CARD,
		change: 'kept-1',
		preview: {
			answer: 'I have the new hours ready.',
			changes: [ { op: 'text', before: 'Open daily', after: '10 to 5' } ],
			addresses: { added: [], removed: [] },
		},
	};
	const applyHere = jest.fn();
	const beside = ( card, isBusy = false ) =>
		act( () => {
			root.render(
				<ChatHostContext.Provider
					value={ {
						...OWN_SCREEN,
						isOpenPost: ( id ) => id === 7,
						useIsChanging: () => isBusy,
						applyHere,
					} }
				>
					<EditPageCard card={ card } />
				</ChatHostContext.Provider>
			);
		} );
	const button = () => container.querySelector( 'button' );

	beforeEach( () => applyHere.mockReset() );

	it( 'applies the change where the page is, with nothing to open', async () => {
		applyHere.mockResolvedValue( true );
		beside( READY );

		expect( container.querySelector( 'a' ) ).toBeNull();
		expect( button().textContent ).toBe( 'Apply it' );
		await act( async () => button().click() );

		expect( applyHere ).toHaveBeenCalledWith( 'kept-1' );
		expect( button() ).toBeNull();
		// Done, so no longer listed as still to come.
		expect( container.textContent ).not.toContain( 'After: 10 to 5' );
	} );

	it( 'keeps the button when the change did not go in', async () => {
		applyHere.mockResolvedValue( false );
		beside( READY );

		await act( async () => button().click() );

		expect( button().textContent ).toBe( 'Apply it' );
	} );

	it( 'takes no press while another change is running', async () => {
		beside( READY, true );

		await act( async () => button().click() );

		expect( applyHere ).not.toHaveBeenCalled();
	} );

	it( 'offers nothing when there is no change to apply', () => {
		beside( CARD );

		expect( container.textContent ).toBe( 'Visit us' );
		expect( container.querySelector( 'a, button' ) ).toBeNull();
	} );

	it( 'still links to another page', () => {
		beside( { ...CARD, id: 9 } );

		expect( container.querySelector( 'a' ).textContent ).toBe(
			'Open the page to change it'
		);
	} );
} );
