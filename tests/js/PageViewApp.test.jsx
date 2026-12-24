/**
 * The screen where a change to a page is seen, approved, dropped or undone.
 *
 * @see src/admin/pages/PageViewApp.jsx
 */
import React from 'react';
import { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import mountRoot from './helpers/mountRoot';
import PageViewApp from '../../src/admin/pages/PageViewApp';
import { bringsNewFault } from '../../src/admin/pages/blockCheck';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

jest.mock( '@wordpress/components', () => {
	const stubs = jest.requireActual( './__mocks__/components.js' );
	const Box = ( { children } ) => <div>{ children }</div>;
	return {
		...stubs,
		Card: Box,
		CardBody: Box,
		CardHeader: Box,
		Notice: ( { status, children } ) => (
			<div data-status={ status }>{ children }</div>
		),
	};
} );

// The block editor's own reading of a page has its own suite.
jest.mock( '../../src/admin/pages/blockCheck', () => ( {
	bringsNewFault: jest.fn(),
} ) );

const page = {
	post_id: 7,
	title: 'Services',
	status: 'publish',
	view_url: 'https://example.org/services/?plume_page_frame=1',
	edit_url: 'https://example.org/wp-admin/post.php?post=7&action=edit',
	enabled: true,
	copies: [],
};

const change = {
	id: 'abc12345',
	post_id: 7,
	changes: [ { op: 'text', type: 'heading', before: 'Old', after: 'New' } ],
	current: 'current',
	proposed: 'proposed',
	preview_url: 'https://example.org/services/?plume_page_preview=abc12345',
	open_in_editor: false,
};

describe( 'PageViewApp', () => {
	let container;
	let root;
	mountRoot( ( view ) => ( { container, root } = view ) );

	let saved;

	beforeEach( () => {
		jest.useFakeTimers();
		saved = false;
		bringsNewFault.mockReset().mockReturnValue( false );
		apiFetch.mockReset().mockImplementation( ( { path, method } ) => {
			if ( method === 'POST' && path.endsWith( '/apply' ) ) {
				saved = true;
				return Promise.resolve( { copy_id: 'copy1' } );
			}
			if ( method ) {
				return Promise.resolve( {} );
			}
			if ( path.startsWith( '/plume/v1/page-edits/' ) ) {
				return Promise.resolve( change );
			}
			return Promise.resolve( {
				...page,
				copies: saved
					? [
							{
								id: 'copy1',
								created: 'today',
								by: 'Alex',
								can_undo: true,
							},
						]
					: [],
			} );
		} );
	} );

	afterEach( () => jest.useRealTimers() );

	const open = async ( changeId = 'abc12345' ) => {
		await act( async () =>
			root.render( <PageViewApp postId={ 7 } changeId={ changeId } /> )
		);
		// The check runs after the screen has drawn.
		await act( async () => jest.runOnlyPendingTimers() );
	};

	const button = ( name ) =>
		[ ...container.querySelectorAll( 'button' ) ].find(
			( found ) => found.textContent === name
		);

	const press = ( name ) => act( async () => button( name ).click() );

	const writes = () =>
		apiFetch.mock.calls
			.map( ( [ request ] ) => request )
			.filter( ( request ) => request.method );

	it( 'saves only on approval, and then offers to undo it', async () => {
		await open();

		expect( container.textContent ).toContain( 'This page is live.' );
		expect( container.querySelector( 'iframe' ).src ).toBe(
			change.preview_url
		);
		expect( writes() ).toEqual( [] );

		await press( 'Approve and save' );

		expect( writes() ).toEqual( [
			{ path: '/plume/v1/page-edits/abc12345/apply', method: 'POST' },
		] );
		expect( button( 'Approve and save' ) ).toBeUndefined();
		// The button that was pressed is gone, so focus is on what came of it.
		expect( container.ownerDocument.activeElement.textContent ).toContain(
			'Saved.'
		);

		await press( 'Undo' );

		expect( writes()[ 1 ] ).toEqual( {
			path: '/plume/v1/pages/7/page-copies/copy1/undo',
			method: 'POST',
		} );
	} );

	it( 'does not save a change the editor could not open cleanly', async () => {
		bringsNewFault.mockReturnValue( true );
		await open();

		await press( 'Approve and save' );

		expect( container.textContent ).toContain(
			'would not open cleanly in the editor'
		);
		expect( writes() ).toEqual( [] );
	} );

	it( 'does not save when the check itself could not run', async () => {
		bringsNewFault.mockImplementation( () => {
			throw new Error( 'no blocks' );
		} );
		await open();

		await press( 'Approve and save' );

		expect( container.textContent ).toContain( 'could not check' );
		expect( writes() ).toEqual( [] );
	} );

	it( 'drops a discarded change without saving', async () => {
		await open();

		await press( 'Discard' );

		expect( writes() ).toEqual( [
			{ path: '/plume/v1/page-edits/abc12345', method: 'DELETE' },
		] );
		expect( container.textContent ).toContain(
			'Nothing on the page changed.'
		);
	} );
} );
