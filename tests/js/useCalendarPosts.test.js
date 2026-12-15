/**
 * Unit tests for the useCalendarPosts hook.
 *
 * @see src/calendar/useCalendarPosts.js
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import { useCalendarPosts } from '../../src/calendar/useCalendarPosts';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

const FIRST = '2026-03-01';
const LAST  = '2026-03-31';
const OPTS  = { canEditOthers: true, userId: 1 };

const post = ( id, date ) => ( {
	id,
	status: 'publish',
	title: { raw: `Post ${ id }` },
	date,
	date_gmt: date,
} );

const response = ( posts, pages = 1 ) => ( {
	headers: { get: () => String( pages ) },
	json: async () => posts,
} );

describe( 'useCalendarPosts', () => {
	let container;
	let root;
	let stateRef;

	function Probe( { first, last, options } ) {
		const result = useCalendarPosts( first, last, options );
		stateRef = result;
		return null;
	}

	async function mount( first = FIRST, last = LAST, options = OPTS ) {
		await act( async () => {
			root.render( React.createElement( Probe, { first, last, options } ) );
		} );
	}

	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( response( [] ) );
		stateRef = null;
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		document.body.removeChild( container );
	} );

	it( 'returns posts within the grid range and filters out padding-day posts', async () => {
		apiFetch.mockResolvedValue(
			response( [
				post( 1, '2026-03-10T10:00:00' ),
				post( 2, '2026-02-28T10:00:00' ), // before first — padded, must be excluded
			] )
		);
		await mount();
		expect( stateRef.loading ).toBe( false );
		expect( stateRef.error ).toBeNull();
		expect( stateRef.posts.map( ( p ) => p.id ) ).toEqual( [ 1 ] );
		expect( stateRef.truncated ).toBe( false );
	} );

	it( 'fetches additional pages in parallel when the server reports multiple pages', async () => {
		const p1 = post( 10, '2026-03-05T08:00:00' );
		const p2 = post( 20, '2026-03-20T08:00:00' );
		apiFetch
			.mockResolvedValueOnce( response( [ p1 ], 2 ) )
			.mockResolvedValueOnce( response( [ p2 ] ) );
		await mount();
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect( stateRef.posts.map( ( p ) => p.id ) ).toEqual( [ 10, 20 ] );
		expect( stateRef.truncated ).toBe( false );
	} );

	it( 'caps requests at MAX_PAGES and sets truncated when the server has more', async () => {
		apiFetch.mockResolvedValue( response( [], 6 ) );
		await mount();
		expect( stateRef.truncated ).toBe( true );
		expect( apiFetch ).toHaveBeenCalledTimes( 5 ); // MAX_PAGES = 5
	} );

	it( 'sets error state when page 1 fails', async () => {
		apiFetch.mockRejectedValueOnce( {
			status: 403,
			json: async () => ( { message: 'Forbidden' } ),
		} );
		await mount();
		expect( stateRef.loading ).toBe( false );
		expect( stateRef.error ).toMatchObject( { message: 'Forbidden' } );
		expect( stateRef.posts ).toHaveLength( 0 );
	} );

	it( 'sets error state when a later page fails after page 1 succeeds', async () => {
		const p1 = post( 10, '2026-03-05T08:00:00' );
		apiFetch
			.mockResolvedValueOnce( response( [ p1 ], 2 ) ) // page 1 OK
			.mockRejectedValueOnce( {
				status: 500,
				json: async () => ( { message: 'Server error' } ),
			} ); // page 2 fails
		await mount();
		expect( stateRef.loading ).toBe( false );
		expect( stateRef.error ).toMatchObject( { message: 'Server error' } );
		expect( stateRef.posts ).toHaveLength( 0 );
	} );

	it( 'discards the first fetch when a second navigation fires before it resolves', async () => {
		let resolveMarch;
		apiFetch.mockReturnValueOnce(
			new Promise( ( resolve ) => {
				resolveMarch = resolve;
			} )
		);
		apiFetch.mockResolvedValue(
			response( [ post( 20, '2026-04-10T10:00:00' ) ] )
		);

		// Mount with March range; the fetch is still pending.
		await mount( FIRST, LAST );
		expect( stateRef.loading ).toBe( true );

		// Navigate to April before March resolves; the second fetch settles immediately.
		await act( async () => {
			root.render(
				React.createElement( Probe, {
					first: '2026-04-01',
					last: '2026-04-30',
					options: OPTS,
				} )
			);
		} );
		expect( stateRef.loading ).toBe( false );
		expect( stateRef.posts.map( ( p ) => p.id ) ).toEqual( [ 20 ] );

		// Resolve the now-stale March fetch; it must be silently discarded.
		await act( async () => {
			resolveMarch(
				response( [ post( 10, '2026-03-10T10:00:00' ) ] )
			);
		} );
		expect( stateRef.posts.map( ( p ) => p.id ) ).toEqual( [ 20 ] );
		expect( stateRef.loading ).toBe( false );
	} );

	it( 'reload clears an error and returns a fresh result', async () => {
		apiFetch.mockRejectedValueOnce( {
			status: 503,
			json: async () => ( { message: 'Down' } ),
		} );
		await mount();
		expect( stateRef.error ).toMatchObject( { message: 'Down' } );

		apiFetch.mockResolvedValue( response( [ post( 5, '2026-03-15T10:00:00' ) ] ) );
		await act( async () => {
			stateRef.reload();
		} );
		expect( stateRef.error ).toBeNull();
		expect( stateRef.posts.map( ( p ) => p.id ) ).toEqual( [ 5 ] );
	} );

	it( 'discards an in-flight fetch when reload fires before it resolves', async () => {
		let resolveFirst;
		apiFetch.mockReturnValueOnce(
			new Promise( ( resolve ) => {
				resolveFirst = resolve;
			} )
		);
		apiFetch.mockResolvedValue( response( [ post( 99, '2026-03-25T10:00:00' ) ] ) );

		await mount();
		expect( stateRef.loading ).toBe( true );

		// Trigger reload before the first fetch resolves; the reload fetch settles immediately.
		await act( async () => {
			stateRef.reload();
		} );
		expect( stateRef.loading ).toBe( false );
		expect( stateRef.posts.map( ( p ) => p.id ) ).toEqual( [ 99 ] );

		// Resolve the stale first fetch; must be silently discarded.
		await act( async () => {
			resolveFirst( response( [ post( 1, '2026-03-10T10:00:00' ) ] ) );
		} );
		expect( stateRef.posts.map( ( p ) => p.id ) ).toEqual( [ 99 ] );
	} );

	describe( 'applyUpdate', () => {
		const saved = ( id, date, extra = {} ) => ( {
			...post( id, date ),
			modified: '2026-03-15T12:00:00',
			...extra,
		} );

		it( 'replaces a post by id without a refetch', async () => {
			apiFetch.mockResolvedValue( response( [ post( 1, '2026-03-10T10:00:00' ) ] ) );
			await mount();
			const calls = apiFetch.mock.calls.length;
			act( () => stateRef.applyUpdate( saved( 1, '2026-03-12T10:00:00' ) ) );
			expect( stateRef.posts ).toHaveLength( 1 );
			expect( stateRef.posts[ 0 ].date ).toBe( '2026-03-12T10:00:00' );
			expect( apiFetch.mock.calls.length ).toBe( calls );
		} );

		it( 'judges a late write against the range now shown, not the one it was made in', async () => {
			apiFetch.mockResolvedValue( response( [] ) );
			await mount();
			const lateApply = stateRef.applyUpdate;
			await mount( '2026-04-01', '2026-04-30' );
			act( () => lateApply( saved( 5, '2026-04-10T10:00:00' ) ) );
			expect( stateRef.posts.map( ( p ) => p.id ) ).toEqual( [ 5 ] );
			act( () => lateApply( saved( 6, '2026-03-10T10:00:00' ) ) );
			expect( stateRef.posts.map( ( p ) => p.id ) ).toEqual( [ 5 ] );
		} );

		it( 'removes a post that moved out of the shown range', async () => {
			apiFetch.mockResolvedValue( response( [ post( 1, '2026-03-10T10:00:00' ) ] ) );
			await mount();
			act( () => stateRef.applyUpdate( saved( 1, '2026-05-02T10:00:00' ) ) );
			expect( stateRef.posts ).toEqual( [] );
		} );

		it( 'adds a post that moved into the range', async () => {
			await mount();
			act( () => stateRef.applyUpdate( saved( 4, '2026-03-20T10:00:00' ) ) );
			expect( stateRef.posts.map( ( p ) => p.id ) ).toEqual( [ 4 ] );
		} );

		it( 'leaves out a draft that became undated, which belongs in the tray', async () => {
			apiFetch.mockResolvedValue( response( [ post( 1, '2026-03-10T10:00:00' ) ] ) );
			await mount();
			act( () =>
				stateRef.applyUpdate(
					saved( 1, '2026-03-15T12:00:00', { status: 'draft' } )
				)
			);
			expect( stateRef.posts ).toEqual( [] );
		} );
	} );
} );
