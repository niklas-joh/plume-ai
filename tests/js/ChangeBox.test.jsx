/**
 * The change box and what happens around it: what it says it will change, what
 * it shows while waiting and afterwards, and the notice on a narrow screen.
 *
 * @see src/editor/page/ChangeBox.jsx
 * @see src/editor/page/ChangeWatcher.jsx
 */
import React from 'react';
import { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import ChangeBox from '../../src/editor/page/ChangeBox';
import ChangeWatcher from '../../src/editor/page/ChangeWatcher';
import mountRoot from './helpers/mountRoot';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

let mockState;
let mockSelected;
let mockContent;
let mockUnsaved = true;
let mockWide;
const mockActions = {
	setRequest: jest.fn(),
	ask: jest.fn(),
	applyKept: jest.fn(),
	cancel: jest.fn(),
	putBack: jest.fn(),
	undo: jest.fn(),
	openGeneralSidebar: jest.fn(),
	closeGeneralSidebar: jest.fn(),
	createNotice: jest.fn(),
	removeNotice: jest.fn(),
};
const mockPage = [
	{
		clientId: 'hours',
		name: 'core/group',
		attributes: { metadata: { name: 'Opening hours' } },
		innerBlocks: [],
	},
];

jest.mock(
	'@wordpress/data',
	() => ( {
		createReduxStore: jest.fn(),
		register: jest.fn(),
		useSelect: ( selector ) =>
			selector( () => ( {
				getState: () => mockState,
				getEditedPostContent: () => mockContent,
				isEditedPostDirty: () => mockUnsaved,
				isSavingPost: () => false,
				isAutosavingPost: () => false,
				getActiveComplementaryArea: () => 'edit-post/document',
				getBlockSelectionStart: () => mockSelected,
				getBlockParents: () => [ 'hours' ],
				getBlocks: () => mockPage,
			} ) ),
		useDispatch: () => mockActions,
	} ),
	{ virtual: true }
);
jest.mock( '@wordpress/blocks', () => ( {} ), { virtual: true } );
jest.mock(
	'@wordpress/compose',
	() => ( { useViewportMatch: () => mockWide } ),
	{
		virtual: true,
	}
);
jest.mock(
	'@wordpress/components',
	() => ( {
		...jest.requireActual( './__mocks__/components' ),
		TextareaControl: ( { label, value, onChange } ) => (
			<textarea
				aria-label={ label }
				value={ value }
				onChange={ ( e ) => onChange( e.target.value ) }
			/>
		),
		Notice: ( { children } ) => <div role="alert">{ children }</div>,
	} ),
	{ virtual: true }
);
jest.mock( '../../src/shared/OutOfCreditsNotice', () => () => (
	<div className="stub-out-of-credits" />
) );
jest.mock( '../../src/shared/LowCreditsHint', () => () => (
	<div className="stub-low-credits" />
) );

const IDLE = {
	request: '',
	controller: null,
	cancelled: false,
	error: null,
	outOfCredits: false,
	result: null,
};
const RESULT = {
	answer: 'Changed the hours.',
	changes: [
		{
			op: 'text',
			part: 1,
			before: 'Open [daily](/a)',
			after: '**9 to 5**',
		},
		{
			op: 'move',
			side: 'before',
			before: 'Contact',
			target_words: 'Hours',
		},
	],
	addresses: { added: [ 'https://example.test/new/' ], removed: [] },
	credits: 3,
	after: 'changed',
};

let container;
let root;
mountRoot( ( view ) => ( { container, root } = view ) );

const render = ( element ) =>
	act( () => {
		root.render( element );
	} );
const button = ( words ) =>
	[ ...container.querySelectorAll( 'button' ) ].find(
		( el ) => el.textContent === words
	);
const field = () => container.querySelector( 'textarea' );

beforeEach( () => {
	jest.clearAllMocks();
	mockState = { ...IDLE };
	mockSelected = null;
	mockContent = 'changed';
	mockUnsaved = true;
	mockWide = true;
	window.sessionStorage.clear();
} );

describe( 'ChangeBox', () => {
	it( 'asks about the whole page with nothing selected', () => {
		mockState.request = 'Shorter';
		render( <ChangeBox postId={ 7 } /> );

		expect( field().getAttribute( 'aria-label' ) ).toBe(
			'Ask Plume to change this page'
		);
		act( () => button( 'Make the change' ).click() );
		expect( mockActions.ask ).toHaveBeenCalledWith( 7, null );
	} );

	it( 'asks about the selected section, until the whole page is chosen', () => {
		mockState.request = 'Shorter';
		mockSelected = 'a-paragraph';
		render( <ChangeBox postId={ 7 } /> );

		expect( field().getAttribute( 'aria-label' ) ).toBe(
			'Change this section: Opening hours'
		);
		act( () => button( 'Make the change' ).click() );
		expect( mockActions.ask ).toHaveBeenLastCalledWith( 7, 0 );

		act( () => button( 'Change the whole page' ).click() );
		act( () => button( 'Make the change' ).click() );
		expect( mockActions.ask ).toHaveBeenLastCalledWith( 7, null );
	} );

	it( 'offers Cancel while waiting and then warns that credits may be used', () => {
		mockState.controller = {};
		render( <ChangeBox postId={ 7 } /> );
		expect( button( 'Make the change' ) ).toBeUndefined();
		act( () => button( 'Cancel' ).click() );
		expect( mockActions.cancel ).toHaveBeenCalled();

		mockState = { ...IDLE, cancelled: true };
		render( <ChangeBox postId={ 7 } /> );
		expect( container.textContent ).toContain(
			'Credits may still be used'
		);
	} );

	it( 'shows the out of credits notice in place of the error', () => {
		mockState = { ...IDLE, error: 'No credits left.', outOfCredits: true };
		render( <ChangeBox postId={ 7 } /> );

		expect(
			container.querySelector( '.stub-out-of-credits' )
		).not.toBeNull();
		expect( container.querySelector( '.stub-low-credits' ) ).toBeNull();
		expect( container.textContent ).not.toContain( 'No credits left.' );
	} );

	it( 'shows what a failed request cost, with the reason', () => {
		mockState = { ...IDLE, error: 'That did not work.', spent: 4 };
		render( <ChangeBox postId={ 7 } /> );

		expect( container.textContent ).toContain( 'That did not work.' );
		expect( container.textContent ).toContain( 'Credits used: 4' );
	} );

	it( 'offers the saved earlier version and puts it back', async () => {
		apiFetch.mockResolvedValueOnce( { content: 'as it was' } );
		await act( async () => {
			root.render( <ChangeBox postId={ 7 } /> );
		} );

		const earlier =
			'Put back the page as it was before you last asked Plume';
		act( () => button( earlier ).click() );

		expect( mockActions.putBack ).toHaveBeenCalledWith( 'as it was' );
		expect( button( earlier ) ).toBeUndefined();
	} );

	it( 'shows what changed, every address and the cost, with Undo', () => {
		mockState.result = RESULT;
		render( <ChangeBox postId={ 7 } /> );

		const text = container.textContent;
		expect( text ).toContain( 'Before: Open daily' );
		expect( text ).toContain( 'Now: 9 to 5' );
		expect( text ).toContain( 'Moved “Contact” above “Hours”' );
		expect( text ).toContain( 'https://example.test/new/' );
		expect( text ).toContain( 'Credits used: 3' );
		act( () => button( 'Undo' ).click() );
		expect( mockActions.undo ).toHaveBeenCalled();
	} );

	it( 'renders picture and table changes with their formatted content', () => {
		mockState.result = {
			...RESULT,
			changes: [
				{
					op: 'picture',
					before: { alt: 'A photo of a cat' },
					after: { alt: 'A dog on a bench' },
				},
				{
					op: 'table',
					before: [
						[ 'Mon', 'Open' ],
						[ 'Sun', 'Closed' ],
					],
					after: [
						[ 'Mon', 'Open' ],
						[ 'Sun', 'Open' ],
					],
				},
			],
		};
		render( <ChangeBox postId={ 7 } /> );

		const text = container.textContent;
		expect( text ).toContain( 'A photo of a cat' );
		expect( text ).toContain( 'A dog on a bench' );
		expect( text ).toContain( 'Mon, Open; Sun, Closed' );
		expect( text ).toContain( 'Mon, Open; Sun, Open' );
	} );

	it( 'does not let Undo take back something done since', () => {
		mockState.result = RESULT;
		mockContent = 'changed, then typed in';
		render( <ChangeBox postId={ 7 } /> );

		act( () => button( 'Undo' ).click() );
		expect( mockActions.undo ).not.toHaveBeenCalled();
	} );

	it( 'shows a new section, and what a swapped one left out', () => {
		mockState.result = {
			...RESULT,
			changes: [
				{
					op: 'add_section',
					side: 'after',
					target_words: 'Welcome',
					after: 'Our prices',
				},
				{
					op: 'swap_section',
					before: 'Ring 020 7946',
					after: 'Ring us',
					gone: [ '020 7946' ],
				},
			],
		};
		render( <ChangeBox postId={ 7 } /> );

		const text = container.textContent;
		expect( text ).toContain( 'New section below “Welcome”' );
		expect( text ).toContain( 'Now: Our prices' );
		expect( text ).toContain( 'Before: Ring 020 7946' );
		expect( text ).toContain( 'Left out: 020 7946' );
	} );

	it( 'stops asking for Save once the page is saved', () => {
		mockState.result = RESULT;
		render( <ChangeBox postId={ 7 } /> );
		expect( container.textContent ).toContain( 'until you press Save' );

		mockUnsaved = false;
		render( <ChangeBox postId={ 7 } /> );
		expect( container.textContent ).not.toContain( 'until you press Save' );
	} );
} );

describe( 'ChangeWatcher', () => {
	const result = ( added = [] ) => ( {
		...RESULT,
		addresses: { added, removed: [] },
	} );

	it( 'on a narrow screen closes the sidebar and offers Undo while the change stands', () => {
		mockWide = false;
		mockState.result = result();
		render( <ChangeWatcher postId={ 7 } /> );

		expect( mockActions.closeGeneralSidebar ).toHaveBeenCalled();
		const [ , message, options ] = mockActions.createNotice.mock.calls[ 0 ];
		expect( message ).toContain( 'Changed 2 things' );
		expect( options.actions.map( ( a ) => a.label ) ).toEqual( [
			'Undo',
			'See what changed',
		] );

		mockContent = 'typed in since';
		render( <ChangeWatcher postId={ 7 } /> );
		expect( mockActions.removeNotice ).toHaveBeenLastCalledWith(
			'plume-page-changed'
		);
	} );

	it.each( [
		[ 'before any change', null ],
		[ 'after an answer that changed nothing', { ...RESULT, after: null } ],
	] )( 'gives no notice for typing %s', ( name, nothing ) => {
		mockWide = false;
		mockUnsaved = true;
		mockState.result = nothing;
		render( <ChangeWatcher postId={ 7 } /> );

		expect( mockActions.createNotice ).not.toHaveBeenCalled();
	} );

	it( 'takes its notice away once the change is saved', () => {
		mockWide = false;
		mockState.result = result();
		mockUnsaved = false;
		render( <ChangeWatcher postId={ 7 } /> );
		expect( mockActions.createNotice ).not.toHaveBeenCalled();
		expect( mockActions.removeNotice ).toHaveBeenCalledWith(
			'plume-page-changed'
		);
	} );

	it.each( [
		[ 'narrow', false ],
		[ 'wide', true ],
	] )(
		'shows the list on a %s screen when an address came or went',
		( name, wide ) => {
			mockWide = wide;
			mockState.result = result( [ 'https://example.test/new/' ] );
			render( <ChangeWatcher postId={ 7 } /> );

			expect( mockActions.openGeneralSidebar ).toHaveBeenCalledWith(
				'plume/plume-sidebar'
			);
			expect( mockActions.closeGeneralSidebar ).not.toHaveBeenCalled();
		}
	);

	it( 'applies the change chat worked out, once', () => {
		window.sessionStorage.setItem(
			'plume_ask_7',
			JSON.stringify( { request: 'New hours', change: 'kept-1' } )
		);
		render( <ChangeWatcher postId={ 7 } /> );
		render( <ChangeWatcher postId={ 7 } /> );

		expect( mockActions.applyKept ).toHaveBeenCalledTimes( 1 );
		expect( mockActions.applyKept ).toHaveBeenCalledWith(
			7,
			'New hours',
			'kept-1'
		);
		expect( mockActions.setRequest ).not.toHaveBeenCalled();
		expect( window.sessionStorage.getItem( 'plume_ask_7' ) ).toBeNull();
	} );

	it( 'says on a narrow screen when a change left details out', () => {
		mockWide = false;
		mockState.result = {
			...result(),
			changes: [
				{
					op: 'swap_section',
					before: 'Call 123',
					after: 'Call us',
					gone: [ '123' ],
				},
			],
		};
		render( <ChangeWatcher postId={ 7 } /> );

		expect( mockActions.createNotice.mock.calls[ 0 ][ 1 ] ).toContain(
			'left some details out'
		);
	} );

	it( 'puts the words chat left for this page in the box, once', () => {
		window.sessionStorage.setItem( 'plume_ask_7', 'New hours' );
		render( <ChangeWatcher postId={ 7 } /> );

		expect( mockActions.setRequest ).toHaveBeenCalledWith( 'New hours' );
		expect( mockActions.openGeneralSidebar ).toHaveBeenCalledWith(
			'plume/plume-sidebar'
		);
		expect( mockActions.ask ).not.toHaveBeenCalled();
		expect( window.sessionStorage.getItem( 'plume_ask_7' ) ).toBeNull();
	} );
} );
