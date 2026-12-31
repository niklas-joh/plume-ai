/**
 * What chat on Plume's own screen left for a page: a change applied once, or
 * words waiting in the message box, and nothing ever sent.
 *
 * @see src/editor/chat/useKeptAsk.js
 */
import React from 'react';
import { act } from 'react';
import useKeptAsk from '../../src/editor/chat/useKeptAsk';
import mountRoot from './helpers/mountRoot';

let mockState;
let mockBlocks;
let mockPhone;
let mockReady;
const mockActions = {
	applyKept: jest.fn(),
	applyPlan: jest.fn(),
	ask: jest.fn(),
};

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );
jest.mock(
	'@wordpress/blocks',
	() => ( {} ),
	{ virtual: true }
);
jest.mock(
	'@wordpress/data',
	() => ( {
		useSelect: ( selector ) =>
			selector( () => ( {
				getState: () => mockState,
				getBlocks: () => mockBlocks,
				__unstableIsEditorReady: () => mockReady,
				getEditedPostContent: () => '',
			} ) ),
		useDispatch: () => mockActions,
	} ),
	{ virtual: true }
);

let root;
mountRoot( ( view ) => ( { root } = view ) );

let words;
let chat;
let plan;
let open;
const Probe = ( { isReady = true } ) => {
	( { words, chat, plan } = useKeptAsk( 7, { isReady, open } ) );
	return null;
};
const render = ( props ) =>
	act( () => {
		root.render( <Probe { ...props } /> );
	} );
const keep = ( value ) => window.sessionStorage.setItem( 'plume_ask_7', value );
const change = () =>
	keep( JSON.stringify( { request: 'New hours', change: 'kept-1' } ) );

beforeEach( () => {
	jest.clearAllMocks();
	open = jest.fn();
	mockState = { tag: null, controller: null, error: null };
	mockBlocks = [ {} ];
	mockPhone = false;
	mockReady = false;
	window.matchMedia = () => ( { matches: mockPhone } );
	window.sessionStorage.clear();
} );

it( 'applies the change chat worked out, once, and opens the chat', () => {
	change();

	render();
	render();

	expect( mockActions.applyKept.mock.calls ).toEqual( [ [ 7, 'kept-1' ] ] );
	expect( open ).toHaveBeenCalledTimes( 1 );
	expect( words ).toBeNull();
	expect( window.sessionStorage.getItem( 'plume_ask_7' ) ).toBeNull();
} );

it( 'leaves the chat down on a phone, where it would cover the change', () => {
	mockPhone = true;
	change();

	render();

	expect( mockActions.applyKept ).toHaveBeenCalled();
	expect( open ).not.toHaveBeenCalled();
} );

it.each( [
	[ 'was refused or failed', { error: 'Not saved.' } ],
	[ 'was stopped', { cancelled: true } ],
] )( 'puts the words in the box when the change %s', ( _, outcome ) => {
	mockPhone = true;
	change();
	render();

	mockState = { tag: 'kept', controller: null, ...outcome };
	render();

	expect( words ).toMatchObject( { text: 'New hours' } );
	expect( open ).toHaveBeenCalledTimes( 1 );
	expect( mockActions.ask ).not.toHaveBeenCalled();
} );

it( 'does not bring the words back for a later try that fails', () => {
	mockPhone = true;
	change();
	render();

	mockState = { tag: 'kept', controller: null, result: {} };
	render();
	mockState = { tag: 'kept', controller: null, error: 'Gone.' };
	render();

	expect( words ).toBeNull();
	expect( open ).not.toHaveBeenCalled();
} );

it( 'puts words with no change in the box, sending nothing', () => {
	mockPhone = true;
	keep( 'New hours' );

	render();

	expect( words ).toMatchObject( { text: 'New hours' } );
	expect( open ).toHaveBeenCalledTimes( 1 );
	expect( mockActions.applyKept ).not.toHaveBeenCalled();
	expect( mockActions.ask ).not.toHaveBeenCalled();
} );

it.each( [
	[ 'the chat can be opened', { isReady: false }, [ {} ] ],
	[ 'the editor holds the page', {}, [] ],
] )( 'reads nothing before %s', ( _, props, blocks ) => {
	mockBlocks = blocks;
	change();

	render( props );

	expect( mockActions.applyKept ).not.toHaveBeenCalled();
	expect( window.sessionStorage.getItem( 'plume_ask_7' ) ).not.toBeNull();
} );

const waiting = () =>
	keep(
		JSON.stringify( {
			request: '',
			plan: 'p1',
			chat: 4,
		} )
	);

it( 'puts a waiting change to a post in once, from the chat it came from', () => {
	waiting();

	render();
	render();

	expect( mockActions.applyPlan.mock.calls ).toEqual( [
		[ 7, 'p1' ],
	] );
	expect( mockActions.applyKept ).not.toHaveBeenCalled();
	expect( open ).toHaveBeenCalledTimes( 1 );
	expect( chat ).toBe( 4 );
	expect( plan ).toBe( 'p1' );
} );

it( 'puts no words in the box when a waiting change does not go in', () => {
	waiting();
	render();

	mockState = { tag: 'kept', controller: null, error: 'Not saved.' };
	render();

	expect( plan ).toBe( 'p1' );
	expect( chat ).toBe( 4 );
	expect( words ).toBeNull();
} );

it( 'puts a waiting change in a post that has nothing in it yet', () => {
	mockBlocks = [];
	mockReady = true;
	waiting();

	render();

	expect( mockActions.applyPlan ).toHaveBeenCalled();
} );
