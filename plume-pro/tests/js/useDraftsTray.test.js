/**
 * Unit tests for the useDraftsTray hook.
 *
 * @see plume-pro/src/calendar/useDraftsTray.js
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import { TRAY_MAX_PAGES } from '../../src/calendar/dateMath';
import { useDraftsTray } from '../../src/calendar/useDraftsTray';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

const draft = ( id, modified, extra = {} ) => ( {
	id,
	status: 'draft',
	title: { raw: `Draft ${ id }` },
	date: modified,
	modified,
	...extra,
} );

const response = ( posts, totalPages = 1 ) => ( {
	headers: { get: () => String( totalPages ) },
	json: async () => posts,
} );

describe( 'useDraftsTray', () => {
	let container;
	let root;
	let tray;

	function Probe() {
		tray = useDraftsTray( { canEditOthers: true, userId: 1 } );
		return null;
	}

	beforeEach( async () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue(
			response( [ draft( 1, '2026-03-12T10:00:00' ), draft( 2, '2026-03-10T10:00:00' ) ] )
		);
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
		await act( async () => {
			root.render( React.createElement( Probe ) );
		} );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		document.body.removeChild( container );
	} );

	it( 'drops a draft that was given a date of its own', () => {
		act( () => {
			tray.applyUpdate( draft( 1, '2026-03-15T12:00:00', { date: '2026-03-25T09:00:00' } ) );
		} );
		expect( tray.drafts.map( ( d ) => d.id ) ).toEqual( [ 2 ] );
	} );

	it( 'drops a post that was scheduled or published', () => {
		act( () => {
			tray.applyUpdate( draft( 2, '2026-03-15T12:00:00', { status: 'future', date: '2026-03-25T09:00:00' } ) );
		} );
		expect( tray.drafts.map( ( d ) => d.id ) ).toEqual( [ 1 ] );
	} );

	it( 'adds a post that became undated, most recently edited first', () => {
		act( () => {
			tray.applyUpdate( draft( 9, '2026-03-15T12:00:00' ) );
		} );
		expect( tray.drafts.map( ( d ) => d.id ) ).toEqual( [ 9, 1, 2 ] );
	} );

	it( 'replaces rather than duplicates a post that stays undated', () => {
		act( () => {
			tray.applyUpdate( draft( 2, '2026-03-15T12:00:00', { title: { raw: 'Renamed' } } ) );
		} );
		expect( tray.drafts.map( ( d ) => d.id ) ).toEqual( [ 2, 1 ] );
		expect( tray.drafts[ 0 ].title.raw ).toBe( 'Renamed' );
	} );

	it( 'reads no more than the page limit and says more drafts exist', async () => {
		apiFetch.mockClear();
		apiFetch.mockResolvedValue( response( [], TRAY_MAX_PAGES + 1 ) );
		await act( async () => tray.reload() );
		expect( apiFetch ).toHaveBeenCalledTimes( TRAY_MAX_PAGES );
		expect( tray.capped ).toBe( true );
	} );
} );
