/**
 * Unit tests for the data hook of the Activity run tabs.
 *
 * @see plume-pro/src/inbox/useRuns.js
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import { POLL_MS, useRuns } from '../../src/inbox/useRuns';

jest.mock( '@wordpress/api-fetch' );

const run = ( id, extra = {} ) => ( {
	id,
	label: `Run ${ id }`,
	status: 'running',
	...extra,
} );

describe( 'useRuns', () => {
	let container;
	let root;
	let latest;
	let page;
	let hidden;

	function Probe( { view, active } ) {
		latest = useRuns( view, active );
		return null;
	}

	const mount = async ( view = 'running', active = true ) => {
		await act( async () => {
			root.render( <Probe view={ view } active={ active } /> );
		} );
	};
	const tick = async ( ms ) => {
		await act( async () => {
			jest.advanceTimersByTime( ms );
		} );
	};
	const reads = () =>
		apiFetch.mock.calls.filter( ( [ args ] ) => ! args.method );

	beforeEach( () => {
		jest.useFakeTimers();
		hidden = false;
		Object.defineProperty( document, 'hidden', {
			configurable: true,
			get: () => hidden,
		} );
		page = { items: [ run( 1 ) ], total: 1, queueAvailable: true };
		apiFetch.mockReset();
		apiFetch.mockImplementation( async ( { path, method } ) => {
			if ( 'POST' === method ) {
				return { stopped: true, id: Number( path.split( '/' ).at( -2 ) ) };
			}
			return page;
		} );
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		document.body.removeChild( container );
		jest.useRealTimers();
		delete document.hidden;
	} );

	it( 'loads page one of its view once, with the page size', async () => {
		await mount( 'history' );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].path ).toBe(
			'/plume-pro/v1/activity/runs?view=history&page=1&per_page=20'
		);
		expect( latest.items ).toHaveLength( 1 );
		expect( latest.loading ).toBe( false );
	} );

	it( 'sends nothing and sets no timer while not active', async () => {
		await mount( 'running', false );
		await tick( POLL_MS * 3 );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( 'refreshes Running now every 15 seconds, quietly', async () => {
		await mount();
		expect( reads() ).toHaveLength( 1 );
		await tick( POLL_MS - 1 );
		expect( reads() ).toHaveLength( 1 );
		await tick( 1 );
		expect( reads() ).toHaveLength( 2 );
		expect( latest.loading ).toBe( false );
		await tick( POLL_MS );
		expect( reads() ).toHaveLength( 3 );
	} );

	it( 'does not poll Upcoming or History', async () => {
		await mount( 'upcoming' );
		await tick( POLL_MS * 3 );
		expect( reads() ).toHaveLength( 1 );
	} );

	it( 'never has two refreshes in flight', async () => {
		await mount();
		let release;
		apiFetch.mockImplementation(
			() =>
				new Promise( ( resolve ) => {
					release = () => resolve( page );
				} )
		);
		await tick( POLL_MS );
		expect( reads() ).toHaveLength( 2 );
		// A long wait while the request is pending starts nothing new.
		await tick( POLL_MS * 4 );
		expect( reads() ).toHaveLength( 2 );
		await act( async () => release() );
		await tick( POLL_MS );
		expect( reads() ).toHaveLength( 3 );
	} );

	it( 'sends nothing while the browser tab is hidden and refreshes at once when it is shown', async () => {
		await mount();
		hidden = true;
		await tick( POLL_MS * 3 );
		expect( reads() ).toHaveLength( 1 );

		hidden = false;
		await act( async () => {
			document.dispatchEvent( new Event( 'visibilitychange' ) );
		} );
		expect( reads() ).toHaveLength( 2 );
		// The chain carries on afterwards.
		await tick( POLL_MS );
		expect( reads() ).toHaveLength( 3 );
	} );

	it( 'clears its timer and listener on unmount', async () => {
		await mount();
		act( () => root.unmount() );
		root = createRoot( container );
		await tick( POLL_MS * 3 );
		await act( async () => {
			document.dispatchEvent( new Event( 'visibilitychange' ) );
		} );
		expect( reads() ).toHaveLength( 1 );
	} );

	it( 'ignores an answer that lands after the tab was left', async () => {
		let release;
		apiFetch.mockImplementation(
			() =>
				new Promise( ( resolve ) => {
					release = () => resolve( { ...page, items: [ run( 9 ) ] } );
				} )
		);
		await mount();
		await mount( 'running', false );
		await act( async () => release() );
		expect( latest.items ).toEqual( [] );
		expect( latest.loading ).toBe( true );
	} );

	it( 'stops polling when the tab becomes inactive although it stays mounted', async () => {
		await mount();
		await mount( 'running', false );
		await tick( POLL_MS * 3 );
		expect( reads() ).toHaveLength( 1 );
	} );

	it( 'keeps the rows and flags a refresh that fails, then recovers', async () => {
		await mount();
		apiFetch.mockImplementation( async () => {
			throw new Error( 'offline' );
		} );
		await tick( POLL_MS );
		expect( latest.refreshFailed ).toBe( true );
		expect( latest.items ).toHaveLength( 1 );
		expect( latest.error ).toBeNull();

		apiFetch.mockImplementation( async () => page );
		await tick( POLL_MS );
		expect( latest.refreshFailed ).toBe( false );
	} );

	it( 'reports a failed first load as an error', async () => {
		apiFetch.mockImplementation( async () => {
			throw { message: 'Nope' };
		} );
		await mount( 'history' );
		expect( latest.error ).toEqual( { message: 'Nope' } );
		expect( latest.loading ).toBe( false );
	} );

	it( 'treats a missing queueAvailable as available, and false as not', async () => {
		page = { items: [], total: 0 };
		await mount( 'upcoming' );
		expect( latest.queueAvailable ).toBe( true );

		page = { items: [], total: 0, queueAvailable: false };
		await act( async () => {
			await latest.reload();
		} );
		expect( latest.queueAvailable ).toBe( false );
	} );

	it( 'appends the next page and does not repeat a run', async () => {
		page = { items: [ run( 1 ), run( 2 ) ], total: 3 };
		await mount( 'history' );
		page = { items: [ run( 2 ), run( 3 ) ], total: 3 };
		await act( async () => {
			await latest.loadMore();
		} );
		expect( latest.items.map( ( r ) => r.id ) ).toEqual( [ 1, 2, 3 ] );
		expect( apiFetch.mock.calls.at( -1 )[ 0 ].path ).toContain( 'page=2' );
	} );

	it( 'removes a stopped run and does not let an older answer bring it back', async () => {
		page = { items: [ run( 1 ), run( 2 ) ], total: 2 };
		await mount();
		await act( async () => {
			await latest.stop( 1 );
		} );
		expect( latest.items.map( ( r ) => r.id ) ).toEqual( [ 2 ] );
		expect( latest.total ).toBe( 1 );

		// A refresh that was read before the stop reached the server still lists it.
		await tick( POLL_MS );
		expect( latest.items.map( ( r ) => r.id ) ).toEqual( [ 2 ] );
	} );

	it( 'sends one stop request for a double click', async () => {
		await mount();
		let release;
		apiFetch.mockImplementation(
			( { method } ) =>
				'POST' === method
					? new Promise( ( resolve ) => {
							release = () => resolve( { stopped: true } );
					  } )
					: Promise.resolve( page )
		);
		let first;
		let second;
		await act( async () => {
			first = latest.stop( 1 );
			second = latest.stop( 1 );
		} );
		expect( latest.busy ).toEqual( { 1: true } );
		await act( async () => {
			release();
			await first;
		} );
		expect( await second ).toBeNull();
		expect(
			apiFetch.mock.calls.filter( ( [ args ] ) => 'POST' === args.method )
		).toHaveLength( 1 );
		expect( latest.busy ).toEqual( {} );
	} );

	it( 'keeps the row and clears busy when a stop is refused', async () => {
		await mount();
		apiFetch.mockImplementation( async ( { method } ) => {
			if ( 'POST' === method ) {
				throw { code: 'plume_run_not_found', message: 'No.' };
			}
			return page;
		} );
		await act( async () => {
			await expect( latest.stop( 1 ) ).rejects.toMatchObject( {
				code: 'plume_run_not_found',
			} );
		} );
		expect( latest.items ).toHaveLength( 1 );
		expect( latest.busy ).toEqual( {} );
	} );
} );
