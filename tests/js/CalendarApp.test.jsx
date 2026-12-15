/**
 * Unit tests for CalendarApp — the Calendar admin screen.
 *
 * @see src/calendar/CalendarApp.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import { setSettings } from '@wordpress/date';
import CalendarApp from '../../src/calendar/CalendarApp';

jest.mock( 'lucide-react', () =>
	new Proxy( {}, { get: () => () => <span /> } )
);

// The shared stub drops `label`; the navigation buttons need their names.
jest.mock( '@wordpress/components', () => {
	const R = require( 'react' );
	return {
		Spinner: () => R.createElement( 'span', { className: 'spinner' } ),
		Button: ( { children, onClick, label } ) =>
			R.createElement( 'button', { onClick, 'aria-label': label }, children ),
		Notice: ( { children, status } ) =>
			R.createElement( 'div', { role: 'alert', 'data-status': status }, children ),
	};
} );

jest.mock( '@wordpress/api-fetch' );

const NOW = Date.UTC( 2026, 2, 15, 12 ); // Sunday 15 March 2026.

const post = ( id, status, date, extra = {} ) => ( {
	id,
	status,
	title: { raw: `Post ${ id }` },
	date,
	date_gmt: date,
	...extra,
} );

const response = ( posts, pages = 1 ) => ( {
	headers: { get: () => String( pages ) },
	json: async () => posts,
} );

describe( 'CalendarApp', () => {
	let container;
	let root;

	const mount = async () => {
		await act( async () => {
			root.render( <CalendarApp /> );
		} );
	};
	const click = async ( el ) => {
		await act( async () => {
			el.dispatchEvent( new MouseEvent( 'click', { bubbles: true } ) );
		} );
	};
	const button = ( name ) =>
		[ ...container.querySelectorAll( 'button' ) ].find(
			( b ) =>
				b.textContent === name || b.getAttribute( 'aria-label' ) === name
		);

	beforeEach( () => {
		jest.spyOn( Date, 'now' ).mockReturnValue( NOW );
		window.plumeData = {
			adminUrl: 'https://example.test/wp-admin/',
			calendar: { userId: 3, canEditOthers: true },
		};
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( response( [] ) );
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		document.body.removeChild( container );
		delete window.plumeData;
		delete window.matchMedia;
		setSettings( {} );
		jest.restoreAllMocks();
	} );

	it( 'opens on the current month as a table with one h1', async () => {
		await mount();
		expect( container.querySelectorAll( 'h1' ) ).toHaveLength( 1 );
		expect( container.querySelector( 'h2' ).textContent ).toBe( 'March 2026' );
		// Sunday start: five rows for March 2026.
		expect( container.querySelectorAll( 'tbody tr' ) ).toHaveLength( 5 );
		expect(
			container.querySelector( 'time[aria-current="date"]' ).dateTime
		).toBe( '2026-03-15' );
	} );

	it( 'puts each post on its site-local day with title, time, status and edit link', async () => {
		apiFetch.mockResolvedValue(
			response( [
				post( 5, 'publish', '2026-03-10T08:05:00' ),
				post( 6, 'draft', '2026-03-10T09:00:00' ),
			] )
		);
		await mount();
		const cell = container
			.querySelector( 'time[datetime="2026-03-10"]' )
			.closest( 'td' );
		expect( cell.textContent ).toContain( 'Post 5' );
		expect( cell.textContent ).toContain( '08:05' );
		expect( cell.textContent ).toContain( 'Published' );
		expect( cell.textContent ).toContain( 'Draft' );
		expect( cell.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
			'https://example.test/wp-admin/post.php?post=5&action=edit'
		);
	} );

	it( 'marks a scheduled post that has passed its time', async () => {
		apiFetch.mockResolvedValue(
			response( [
				post( 7, 'future', '2026-03-14T09:00:00' ),
				post( 8, 'future', '2026-03-20T09:00:00' ),
			] )
		);
		await mount();
		const text = ( d ) =>
			container.querySelector( `time[datetime="${ d }"]` ).closest( 'td' )
				.textContent;
		expect( text( '2026-03-14' ) ).toContain( 'Missed its time' );
		expect( text( '2026-03-14' ) ).toContain( 'Scheduled for 09:00' );
		expect( text( '2026-03-20' ) ).toContain( 'Scheduled' );
		expect( text( '2026-03-20' ) ).not.toContain( 'Missed' );
	} );

	it( 'honours the site start of week and its language', async () => {
		setSettings( {
			l10n: {
				startOfWeek: 1,
				months: [ 'januar', 'februar', 'marts' ],
				weekdaysShort: [ 'søn', 'man', 'tir', 'ons', 'tor', 'fre', 'lør' ],
			},
		} );
		await mount();
		const heads = [ ...container.querySelectorAll( 'th' ) ].map(
			( th ) => th.textContent
		);
		expect( heads[ 0 ] ).toBe( 'man' );
		expect( heads[ 6 ] ).toBe( 'søn' );
		expect( container.querySelector( 'h2' ).textContent ).toBe( 'marts 2026' );
		// Monday start: six rows for March 2026, first cell 23 February (muted).
		expect( container.querySelectorAll( 'tbody tr' ) ).toHaveLength( 6 );
		const first = container.querySelector( 'tbody td' );
		expect( first.querySelector( 'time' ).dateTime ).toBe( '2026-02-23' );
		expect( first.className ).toBe( 'is-muted' );
	} );

	it( 'starts in list view on a phone and shows the month list', async () => {
		window.matchMedia = () => ( { matches: false } );
		apiFetch.mockResolvedValue(
			response( [ post( 9, 'publish', '2026-03-02T10:00:00' ) ] )
		);
		await mount();
		expect( container.querySelector( 'table' ) ).toBeNull();
		expect( container.querySelector( '.plume-calendar__list h3' ).textContent ).toBe(
			'2 March 2026'
		);
		expect( button( 'List' ).getAttribute( 'aria-pressed' ) ).toBe( 'true' );
	} );

	it( 'says so when the month is empty in list view', async () => {
		await mount();
		await click( button( 'List' ) );
		expect( container.textContent ).toContain(
			'Nothing scheduled or published in March 2026.'
		);
	} );

	it( 'fetches the new range on navigation and ignores a stale response', async () => {
		let resolveMarch;
		apiFetch.mockReturnValueOnce(
			new Promise( ( resolve ) => {
				resolveMarch = resolve;
			} )
		);
		await mount();
		apiFetch.mockResolvedValue(
			response( [ post( 11, 'publish', '2026-04-10T10:00:00' ) ] )
		);
		await click( button( 'Next month' ) );
		await act( async () => {
			resolveMarch( response( [ post( 10, 'publish', '2026-03-10T10:00:00' ) ] ) );
		} );
		expect( container.querySelector( 'h2' ).textContent ).toBe( 'April 2026' );
		expect( container.textContent ).toContain( 'Post 11' );
		expect( container.textContent ).not.toContain( 'Post 10' );
		const path = apiFetch.mock.calls[ 1 ][ 0 ].path;
		expect( path ).toContain( 'after=2026-03-28T00%3A00%3A00' );
	} );

	it( 'shows an error with a retry', async () => {
		// apiFetch with `parse: false` rejects with the raw response.
		apiFetch.mockRejectedValueOnce( {
			status: 403,
			json: async () => ( { message: 'Nope' } ),
		} );
		await mount();
		expect( container.querySelector( '[role="alert"]' ).textContent ).toContain(
			'Nope'
		);
		await click( button( 'Try again' ) );
		expect( container.querySelector( '[role="alert"]' ) ).toBeNull();
	} );

	it( 'fetches further pages together and warns past 500 posts', async () => {
		apiFetch.mockResolvedValue( response( [], 7 ) );
		await mount();
		expect( apiFetch ).toHaveBeenCalledTimes( 5 );
		expect( container.querySelector( '[role="alert"]' ).textContent ).toBe(
			'Showing the first 500 posts in this period.'
		);
	} );

	it( 'collapses a busy day to three posts and opens the list from "+N more"', async () => {
		apiFetch.mockResolvedValue(
			response(
				[ 1, 2, 3, 4, 5 ].map( ( n ) =>
					post( n, 'publish', `2026-03-10T0${ n }:00:00` )
				)
			)
		);
		await mount();
		const cell = container
			.querySelector( 'time[datetime="2026-03-10"]' )
			.closest( 'td' );
		expect( cell.querySelectorAll( 'li' ) ).toHaveLength( 3 );
		await click( button( '+2 more' ) );
		expect( container.querySelectorAll( '.plume-calendar__list li' ) ).toHaveLength( 5 );
		expect( document.activeElement.id ).toBe( 'plume-calendar-day-2026-03-10' );
	} );

	it( 'only reads posts: every request is a GET to wp/v2/posts', async () => {
		await mount();
		await click( button( 'Next month' ) );
		apiFetch.mock.calls.forEach( ( [ args ] ) => {
			expect( args.method ).toBeUndefined();
			expect( args.path.startsWith( '/wp/v2/posts?' ) ).toBe( true );
		} );
	} );
} );
