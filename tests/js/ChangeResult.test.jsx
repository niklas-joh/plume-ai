/**
 * What came of a change to the open page or post, and the way back to the page
 * as it was before.
 *
 * @see src/editor/page/ChangeResult.jsx
 * @see src/editor/page/EarlierVersion.jsx
 */
import React from 'react';
import { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import ChangeResult from '../../src/editor/page/ChangeResult';
import EarlierVersion from '../../src/editor/page/EarlierVersion';
import mountRoot from './helpers/mountRoot';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

let mockContent;
let mockResult;
const mockActions = { putBack: jest.fn(), undo: jest.fn() };

jest.mock(
	'@wordpress/data',
	() => ( {
		useSelect: ( selector ) =>
			selector( () => ( {
				getEditedPostContent: () => mockContent,
				isSavingPost: () => false,
				isAutosavingPost: () => false,
			} ) ),
		useDispatch: () => mockActions,
	} ),
	{ virtual: true }
);
jest.mock(
	'@wordpress/editor',
	() => ( {
		PluginDocumentSettingPanel: ( { children } ) => (
			<section>{ children }</section>
		),
	} ),
	{ virtual: true }
);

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
const show = () => render( <ChangeResult result={ mockResult } /> );
const button = ( words ) =>
	[ ...container.querySelectorAll( 'button' ) ].find(
		( el ) => el.textContent === words
	);

beforeEach( () => {
	jest.clearAllMocks();
	mockResult = RESULT;
	mockContent = 'changed';
} );

describe( 'the earlier version', () => {
	const earlier = 'Put back the page as it was before you last asked Plume';
	const open = () =>
		act( async () => {
			root.render( <EarlierVersion postId={ 7 } /> );
		} );

	it( 'is offered in the settings and put back once', async () => {
		apiFetch.mockResolvedValueOnce( { content: 'as it was' } );
		await open();

		act( () => button( earlier ).click() );

		expect( mockActions.putBack ).toHaveBeenCalledWith( 'as it was' );
		expect( button( earlier ) ).toBeUndefined();
	} );

	it( 'takes no room where there is none', async () => {
		apiFetch.mockResolvedValueOnce( { content: null } );
		await open();

		expect( container.innerHTML ).toBe( '' );
	} );
} );

describe( 'ChangeResult', () => {
	it( 'lists what is left for the person to set, without speaking of applying', () => {
		mockResult = {
			...RESULT,
			fields: {
				changes: [
					{
						field: 'status',
						current: 'draft',
						proposed: 'publish',
						visibility: '',
					},
				],
				skipped: [],
			},
		};
		show();

		const text = container.textContent;
		expect( text ).toContain( 'Set these yourself' );
		expect( text ).toContain( 'Status' );
		expect( text ).not.toContain( 'Applying this' );
	} );

	it( 'shows what changed, every address and the cost, with Undo', () => {
		mockResult = RESULT;
		show();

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
		mockResult = {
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
		show();

		const text = container.textContent;
		expect( text ).toContain( 'A photo of a cat' );
		expect( text ).toContain( 'A dog on a bench' );
		expect( text ).toContain( 'Mon, Open; Sun, Closed' );
		expect( text ).toContain( 'Mon, Open; Sun, Open' );
	} );

	it( 'does not let Undo take back something done since', () => {
		mockResult = RESULT;
		mockContent = 'changed, then typed in';
		show();

		act( () => button( 'Undo' ).click() );
		expect( mockActions.undo ).not.toHaveBeenCalled();
	} );

	it( 'shows a new section, and what a swapped one left out', () => {
		mockResult = {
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
		show();

		const text = container.textContent;
		expect( text ).toContain( 'New section below “Welcome”' );
		expect( text ).toContain( 'Now: Our prices' );
		expect( text ).toContain( 'Before: Ring 020 7946' );
		expect( text ).toContain( 'Left out: 020 7946' );
	} );
} );
