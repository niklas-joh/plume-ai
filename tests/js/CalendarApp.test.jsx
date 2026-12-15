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

const mockSpeak = jest.fn();
jest.mock( '@wordpress/a11y', () => ( { speak: ( ...a ) => mockSpeak( ...a ) } ), {
	virtual: true,
} );

// The shared stub drops `label`, `actions` and the popover parts the move controls use.
jest.mock( '@wordpress/components', () => {
	const R = require( 'react' );
	return {
		Spinner: () => R.createElement( 'span', { className: 'spinner' } ),
		Button: ( { children, onClick, label, disabled, className } ) =>
			R.createElement(
				'button',
				{ onClick, 'aria-label': label, disabled, className },
				children
			),
		Notice: ( { children, status, actions = [], onRemove } ) =>
			R.createElement(
				'div',
				{ role: 'alert', 'data-status': status },
				children,
				actions.map( ( a ) =>
					R.createElement(
						'button',
						{ key: a.label, onClick: a.onClick },
						a.label
					)
				),
				onRemove &&
					R.createElement( 'button', {
						onClick: onRemove,
						'aria-label': 'Dismiss this notice',
					} )
			),
		Dropdown: ( { renderToggle, renderContent } ) => {
			const [ open, setOpen ] = R.useState( false );
			return R.createElement(
				'span',
				null,
				renderToggle( {
					isOpen: open,
					onToggle: () => setOpen( ! open ),
				} ),
				open && renderContent( { onClose: () => setOpen( false ) } )
			);
		},
		DateTimePicker: ( { currentDate, onChange } ) =>
			R.createElement( 'input', {
				'aria-label': 'Date and time',
				value: currentDate,
				onChange: ( e ) => onChange( e.target.value ),
			} ),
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
	link: `https://example.test/?p=${ id }`,
	...extra,
} );

const response = ( posts, pages = 1 ) => ( {
	headers: { get: () => String( pages ) },
	json: async () => posts,
} );

// The range and the tray read the same route; tell them apart by sort order.
const isTray = ( path ) => path.includes( 'orderby=modified' );
const rangeCalls = () =>
	apiFetch.mock.calls.filter( ( [ args ] ) => ! isTray( args.path ) );

/**
 * Answer the range request and the tray request separately.
 *
 * @param {Object[]} range Posts for the visible range.
 * @param {Object[]} tray  Posts for the drafts tray.
 * @param {number}   trayPages `X-WP-TotalPages` of the tray.
 */
const answer = ( range, tray = [], trayPages = 1 ) =>
	apiFetch.mockImplementation( async ( { path, method } ) => {
		if ( method ) {
			return {};
		}
		return isTray( path ) ? response( tray, trayPages ) : response( range );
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
		const path = rangeCalls()[ 1 ][ 0 ].path;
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
		expect( rangeCalls() ).toHaveLength( 5 );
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

	describe( 'drafts tray', () => {
		const undatedNull = {
			id: 20,
			status: 'draft',
			title: { raw: 'Composting for small gardens' },
			date: null,
			date_gmt: '2026-03-12T10:00:00',
			modified: '2026-03-14T10:00:00',
		};
		const undatedSame = {
			id: 21,
			status: 'draft',
			title: { raw: 'Wildlife ponds' },
			date: '2026-03-13T08:00:00',
			date_gmt: '2026-03-13T08:00:00',
			modified: '2026-03-13T08:00:00',
		};
		const datedDraft = post( 22, 'draft', '2026-03-18T09:00:00', {
			title: { raw: 'Lawn seed' },
			modified: '2026-03-14T09:00:00',
		} );
		const pending = post( 23, 'pending', '2026-03-19T09:00:00', {
			title: { raw: 'Hedge guide' },
			modified: '2026-03-14T09:00:00',
		} );

		it( 'sits below the calendar and lists undated drafts newest edit first', async () => {
			answer( [], [ undatedNull, undatedSame, datedDraft ] );
			await mount();
			const tray = container.querySelector( '.plume-calendar__tray' );
			const table = container.querySelector( 'table' );
			expect(
				table.compareDocumentPosition( tray ) &
					Node.DOCUMENT_POSITION_FOLLOWING
			).toBeTruthy();
			expect( tray.querySelector( 'h2' ).textContent ).toBe(
				'Drafts with no date (2)'
			);
			const titles = [ ...tray.querySelectorAll( 'li a' ) ].map(
				( a ) => a.textContent
			);
			expect( titles ).toEqual( [
				'Composting for small gardens',
				'Wildlife ponds',
			] );
		} );

		it( 'asks for drafts and pending posts by last edit', async () => {
			await mount();
			const [ [ args ] ] = apiFetch.mock.calls.filter( ( [ a ] ) =>
				isTray( a.path )
			);
			expect( args.path ).toContain( 'status=draft%2Cpending' );
			expect( args.path ).toContain( 'order=desc' );
			expect( args.path ).toContain( 'per_page=100' );
		} );

		it( 'drops undated drafts from the month grid and keeps dated drafts and pending posts', async () => {
			answer( [ undatedNull, undatedSame, datedDraft, pending ] );
			await mount();
			const grid = container.querySelector( 'table' ).textContent;
			expect( grid ).not.toContain( 'Wildlife ponds' );
			expect( grid ).not.toContain( 'Composting' );
			const day = ( d ) =>
				container.querySelector( `time[datetime="${ d }"]` ).closest( 'td' );
			expect( day( '2026-03-18' ).textContent ).toContain( 'Lawn seed' );
			expect( day( '2026-03-18' ).textContent ).toContain( 'Draft' );
			expect( day( '2026-03-19' ).textContent ).toContain( 'Hedge guide' );
			expect( day( '2026-03-19' ).textContent ).toContain( 'Pending' );
		} );

		it( 'drops undated drafts from the list view too', async () => {
			answer( [ undatedSame, datedDraft ] );
			await mount();
			await click( button( 'List' ) );
			const list = container.querySelector( '.plume-calendar__list' ).textContent;
			expect( list ).toContain( 'Lawn seed' );
			expect( list ).not.toContain( 'Wildlife ponds' );
		} );

		it( 'reads three pages at most and then links to Posts > Drafts', async () => {
			answer( [], [ undatedNull ], 6 );
			await mount();
			const tray = apiFetch.mock.calls.filter( ( [ a ] ) => isTray( a.path ) );
			expect( tray ).toHaveLength( 3 );
			const link = [ ...container.querySelectorAll( 'a' ) ].find(
				( a ) => a.textContent === 'View all drafts'
			);
			expect( link.getAttribute( 'href' ) ).toBe(
				'https://example.test/wp-admin/edit.php?post_status=draft&post_type=post'
			);
		} );

		it( 'shows a draft once when an edit makes it appear on two pages', async () => {
			answer( [], [ undatedNull ], 2 );
			await mount();
			expect(
				container.querySelectorAll( '.plume-calendar__tray li' )
			).toHaveLength( 1 );
		} );

		it( 'has no "View all drafts" link below the cap', async () => {
			answer( [], [ undatedNull ], 3 );
			await mount();
			expect( container.textContent ).not.toContain( 'View all drafts' );
		} );

		it( 'does not touch the calendar when the tray fails', async () => {
			apiFetch.mockImplementation( async ( { path } ) => {
				if ( isTray( path ) ) {
					throw { json: async () => ( { message: 'Tray down' } ) };
				}
				return response( [ post( 5, 'publish', '2026-03-10T08:05:00' ) ] );
			} );
			await mount();
			expect( container.textContent ).toContain( 'Tray down' );
			expect( container.querySelector( 'table' ).textContent ).toContain( 'Post 5' );
		} );
	} );

	describe( 'write a post for this day', () => {
		const WRITE = 'https://example.test/wp-admin/admin.php?page=plume-generator';
		const withWriteUrl = ( writeUrl = WRITE ) => {
			window.plumeData.calendar = {
				userId: 3,
				canEditOthers: true,
				writeUrl,
			};
		};
		const cell = ( d ) =>
			container.querySelector( `time[datetime="${ d }"]` ).closest( 'td' );
		const link = ( d ) =>
			[ ...cell( d ).querySelectorAll( 'a' ) ].find( ( a ) =>
				a.textContent.startsWith( 'Write a post' )
			);

		it( 'links a future empty day to the Generator at 09:00 with the day for screen readers', async () => {
			withWriteUrl();
			await mount();
			expect( link( '2026-03-16' ).getAttribute( 'href' ) ).toBe(
				`${ WRITE }&schedule_at=2026-03-16T09%3A00`
			);
			expect( link( '2026-03-16' ).textContent ).toBe(
				'Write a post for 16 March 2026'
			);
			expect( link( '2026-03-16' ).querySelector( '.screen-reader-text' ) ).not.toBeNull();
		} );

		it( 'links today at the next quarter hour, at least ten minutes ahead', async () => {
			withWriteUrl();
			await mount();
			// 12:00 now, so 12:15.
			expect( link( '2026-03-15' ).getAttribute( 'href' ) ).toBe(
				`${ WRITE }&schedule_at=2026-03-15T12%3A15`
			);
		} );

		it( 'hides the link for today once no quarter hour is left', async () => {
			Date.now.mockReturnValue( Date.UTC( 2026, 2, 15, 23, 55 ) );
			withWriteUrl();
			await mount();
			expect( link( '2026-03-15' ) ).toBeUndefined();
			expect( link( '2026-03-16' ) ).toBeDefined();
		} );

		it( 'never links a past day', async () => {
			withWriteUrl();
			await mount();
			[ '2026-03-01', '2026-03-10', '2026-03-14' ].forEach( ( d ) =>
				expect( link( d ) ).toBeUndefined()
			);
		} );

		it( 'does not link a day that has a post, whatever its status', async () => {
			withWriteUrl();
			answer( [
				post( 30, 'future', '2026-03-20T09:00:00' ),
				post( 31, 'draft', '2026-03-21T09:00:00', { modified: '2026-03-01T00:00:00' } ),
				post( 32, 'pending', '2026-03-22T09:00:00', { modified: '2026-03-01T00:00:00' } ),
			] );
			await mount();
			[ '2026-03-20', '2026-03-21', '2026-03-22' ].forEach( ( d ) =>
				expect( link( d ) ).toBeUndefined()
			);
			expect( link( '2026-03-23' ) ).toBeDefined();
		} );

		it( 'links a day whose only draft has no date', async () => {
			withWriteUrl();
			answer( [
				{
					id: 40,
					status: 'draft',
					title: { raw: 'Floating' },
					date: '2026-03-20T09:00:00',
					date_gmt: '2026-03-20T09:00:00',
					modified: '2026-03-20T09:00:00',
				},
			] );
			await mount();
			expect( link( '2026-03-20' ) ).toBeDefined();
		} );

		it( 'offers no link without a writeUrl', async () => {
			await mount();
			expect( container.textContent ).not.toContain( 'Write a post' );
			withWriteUrl( '' );
			await act( async () => root.unmount() );
			root = createRoot( container );
			await mount();
			expect( container.textContent ).not.toContain( 'Write a post' );
		} );

		it( 'offers one link to an empty month in list view', async () => {
			withWriteUrl();
			await mount();
			await click( button( 'List' ) );
			const links = [ ...container.querySelectorAll( '.plume-calendar__empty a' ) ];
			expect( links ).toHaveLength( 1 );
			expect( links[ 0 ].getAttribute( 'href' ) ).toBe( WRITE );
		} );
	} );

	describe( 'Pro box', () => {
		const UPGRADE = 'https://example.test/wp-admin/admin.php?page=plume-upgrade';
		const withProBox = ( proBox ) => {
			window.plumeData.calendar = { userId: 3, canEditOthers: true, proBox };
		};

		it( 'shows below the tray when the server makes the user eligible', async () => {
			withProBox( { upgradeUrl: UPGRADE } );
			await mount();
			const box = container.querySelector( '.plume-calendar__pro' );
			expect( box.querySelector( 'h2' ).textContent ).toBe( 'More with Plume Pro' );
			expect( box.querySelector( 'a' ).getAttribute( 'href' ) ).toBe( UPGRADE );
			const tray = container.querySelector( '.plume-calendar__tray' );
			expect(
				tray.compareDocumentPosition( box ) & Node.DOCUMENT_POSITION_FOLLOWING
			).toBeTruthy();
		} );

		it( 'is absent when proBox is null or missing', async () => {
			withProBox( null );
			await mount();
			expect( container.querySelector( '.plume-calendar__pro' ) ).toBeNull();
		} );

		it( 'is absent when nothing was localised for it', async () => {
			await mount();
			expect( container.querySelector( '.plume-calendar__pro' ) ).toBeNull();
			expect( container.textContent ).not.toContain( 'Plume Pro' );
		} );

		it( 'disappears on dismiss and writes the user meta once', async () => {
			withProBox( { upgradeUrl: UPGRADE } );
			await mount();
			await click( button( 'Dismiss' ) );
			expect( container.querySelector( '.plume-calendar__pro' ) ).toBeNull();
			const writes = apiFetch.mock.calls.filter( ( [ a ] ) => a.method );
			expect( writes ).toHaveLength( 1 );
			expect( writes[ 0 ][ 0 ] ).toEqual( {
				path: '/wp/v2/users/me',
				method: 'POST',
				data: { meta: { plume_calendar_pro_box_dismissed: true } },
			} );
		} );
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

describe( 'CalendarApp moving posts', () => {
	let container;
	let root;

	const MOVE_DATA = { userId: 3, canEditOthers: true, canMove: true, minLeadMinutes: 5 };
	const sched = post( 10, 'future', '2026-03-20T10:00:00', { modified: '2026-03-01T08:00:00' } );
	const missed = post( 13, 'future', '2026-03-14T09:00:00', { modified: '2026-03-01T08:00:00' } );
	const dated = post( 11, 'draft', '2026-03-18T09:00:00', { modified: '2026-03-02T08:00:00' } );
	const published = post( 12, 'publish', '2026-03-10T09:00:00', { modified: '2026-03-10T09:00:00' } );
	const undated = post( 14, 'draft', '2026-03-12T07:00:00', { modified: '2026-03-12T07:00:00' } );

	const writes = () => apiFetch.mock.calls.filter( ( [ a ] ) => a.method );
	const lastWrite = () => writes().slice( -1 )[ 0 ][ 0 ];
	const saved = ( base, extra ) => ( { ...base, modified: '2026-03-15T12:00:00', ...extra } );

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
	const buttonStarting = ( text ) =>
		[ ...container.querySelectorAll( 'button' ) ].find( ( b ) =>
			b.textContent.startsWith( text )
		);
	const typeInto = async ( el, value ) => {
		const setter = Object.getOwnPropertyDescriptor( HTMLInputElement.prototype, 'value' ).set;
		await act( async () => {
			setter.call( el, value );
			el.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
	};
	const dragEvent = ( type ) => {
		const event = new Event( type, { bubbles: true, cancelable: true } );
		event.dataTransfer = { setData: jest.fn(), effectAllowed: '' };
		return event;
	};
	const dragTo = async ( postId, iso ) => {
		const row = container.querySelector( `li[data-plume-post-id="${ postId }"]` );
		const cell = container.querySelector( `time[datetime="${ iso }"]` ).closest( 'td' );
		await act( async () => {
			row.dispatchEvent( dragEvent( 'dragstart' ) );
		} );
		const over = dragEvent( 'dragover' );
		await act( async () => {
			cell.dispatchEvent( over );
		} );
		await act( async () => {
			cell.dispatchEvent( dragEvent( 'drop' ) );
		} );
		return over;
	};
	const answerMoves = ( range, tray, onWrite ) =>
		apiFetch.mockImplementation( async ( args ) => {
			if ( args.method ) {
				return onWrite( args );
			}
			return args.path.includes( 'orderby=modified' )
				? response( tray )
				: response( range );
		} );

	beforeEach( () => {
		jest.spyOn( Date, 'now' ).mockReturnValue( NOW );
		window.plumeData = {
			adminUrl: 'https://example.test/wp-admin/',
			calendar: { ...MOVE_DATA },
		};
		mockSpeak.mockReset();
		apiFetch.mockReset();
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

	it( 'drags a scheduled post to another day and keeps its time', async () => {
		answerMoves( [ sched ], [], ( args ) => saved( sched, { date: args.data.date } ) );
		await mount();
		const over = await dragTo( 10, '2026-03-22' );

		expect( over.defaultPrevented ).toBe( true );
		expect( lastWrite() ).toEqual( {
			path: expect.stringContaining( '/wp/v2/posts/10?context=edit' ),
			method: 'POST',
			data: { date: '2026-03-22T10:00:00' },
		} );
		const cell = container.querySelector( 'time[datetime="2026-03-22"]' ).closest( 'td' );
		expect( cell.textContent ).toContain( 'Post 10' );
		expect( mockSpeak ).toHaveBeenCalledWith( expect.stringContaining( '22 March 2026 at 10:00' ) );
	} );

	it( 'refuses a drop on a past day and on the day it already sits on', async () => {
		answerMoves( [ sched ], [], () => ( {} ) );
		await mount();
		const past = await dragTo( 10, '2026-03-10' );
		const same = await dragTo( 10, '2026-03-20' );

		expect( past.defaultPrevented ).toBe( false );
		expect( same.defaultPrevented ).toBe( false );
		expect( writes() ).toHaveLength( 0 );
	} );

	it( 'does not let a published post be dragged or given a date', async () => {
		answerMoves( [ published ], [], () => ( {} ) );
		await mount();
		const row = container.querySelector( 'li[data-plume-post-id="12"]' );
		expect( row.getAttribute( 'draggable' ) ).toBeNull();
		expect( row.textContent ).not.toContain( 'Change date' );
	} );

	it( 'offers no move controls to a user who cannot publish', async () => {
		window.plumeData.calendar.canMove = false;
		answerMoves( [ sched ], [ undated ], () => ( {} ) );
		await mount();
		expect( container.textContent ).not.toContain( 'Change date' );
		expect( container.querySelector( '[draggable]' ) ).toBeNull();
	} );

	it( 'offers no move controls when the server gave no lead time', async () => {
		delete window.plumeData.calendar.minLeadMinutes;
		answerMoves( [ sched ], [ undated ], () => ( {} ) );
		await mount();
		expect( container.textContent ).not.toContain( 'Change date' );
		expect( container.querySelector( '[draggable]' ) ).toBeNull();
	} );

	it( 'reschedules from the popover with the chosen time', async () => {
		answerMoves( [ sched ], [], ( args ) => saved( sched, { date: args.data.date } ) );
		await mount();
		await click( buttonStarting( 'Change date for Post 10' ) );
		await typeInto( container.querySelector( 'input[aria-label="Date and time"]' ), '2026-03-25T11:30:00' );
		await click( buttonStarting( 'Reschedule' ) );

		expect( lastWrite().data ).toEqual( { date: '2026-03-25T11:30:00' } );
		expect(
			container.querySelector( 'time[datetime="2026-03-25"]' ).closest( 'td' ).textContent
		).toContain( 'Post 10' );
	} );

	it( 'returns focus to the Change date control of the post that moved', async () => {
		answerMoves( [ sched ], [], ( args ) => saved( sched, { date: args.data.date } ) );
		await mount();
		await click( buttonStarting( 'Change date for Post 10' ) );
		await typeInto( container.querySelector( 'input[aria-label="Date and time"]' ), '2026-03-25T11:30:00' );
		await click( buttonStarting( 'Reschedule' ) );

		expect( document.activeElement ).toBe(
			container.querySelector( 'li[data-plume-post-id="10"] .plume-calendar__change' )
		);
	} );

	it( 'will not reschedule to a time less than the lead time ahead', async () => {
		answerMoves( [ sched ], [], () => ( {} ) );
		await mount();
		await click( buttonStarting( 'Change date for Post 10' ) );
		await typeInto( container.querySelector( 'input[aria-label="Date and time"]' ), '2026-03-15T12:03:00' );

		expect( buttonStarting( 'Reschedule' ).disabled ).toBe( true );
		await click( buttonStarting( 'Reschedule' ) );
		expect( writes() ).toHaveLength( 0 );
	} );

	it( 'applies the lead time on the site clock, not the browser clock', async () => {
		// Site is UTC+14. 12:00 UTC is 02:00 the next day there.
		setSettings( { timezone: { offset: 14 } } );
		answerMoves( [ sched ], [], () => ( {} ) );
		await mount();
		await click( buttonStarting( 'Change date for Post 10' ) );
		const picker = () => container.querySelector( 'input[aria-label="Date and time"]' );
		await typeInto( picker(), '2026-03-16T02:03:00' ); // 3 minutes ahead on the site clock
		expect( buttonStarting( 'Reschedule' ).disabled ).toBe( true );
		await typeInto( picker(), '2026-03-16T02:10:00' ); // 10 minutes ahead
		expect( buttonStarting( 'Reschedule' ).disabled ).toBe( false );
	} );

	it( 'sends a scheduled post back to drafts, keeping the date, and undoes it', async () => {
		answerMoves( [ sched ], [], ( args ) =>
			saved( sched, args.data.status ? { status: args.data.status } : {} )
		);
		await mount();
		await click( buttonStarting( 'Change date for Post 10' ) );
		await click( buttonStarting( 'Move back to drafts' ) );

		expect( lastWrite().data ).toEqual( { status: 'draft' } );
		expect( container.textContent ).toContain( 'Undo is available.' );
		expect(
			container.querySelector( 'li[data-plume-post-id="10"]' ).textContent
		).toContain( 'Draft' );

		await click( buttonStarting( 'Undo' ) );
		expect( lastWrite().data ).toEqual( { status: 'future', date: '2026-03-20T10:00:00' } );
		expect( container.textContent ).toContain( 'Undone.' );
	} );

	it( 'publishes a missed post with a null date, with no Undo', async () => {
		answerMoves( [ missed ], [], () =>
			saved( missed, { status: 'publish', date: '2026-03-15T12:00:00' } )
		);
		await mount();
		await click( buttonStarting( 'Change date for Post 13' ) );
		await click( buttonStarting( 'Publish now' ) );

		expect( lastWrite().data ).toEqual( { status: 'publish', date: null } );
		expect( buttonStarting( 'Undo' ) ).toBeUndefined();
		expect( buttonStarting( 'View post' ) ).toBeDefined();
		expect( mockSpeak ).toHaveBeenCalledWith( '"Post 13" is published.' );
	} );

	it( 'offers no View post action when the link is not an http or https address', async () => {
		answerMoves( [ missed ], [], () =>
			saved( missed, { status: 'publish', date: '2026-03-15T12:00:00', link: 'javascript:alert(1)' } )
		);
		await mount();
		await click( buttonStarting( 'Change date for Post 13' ) );
		await click( buttonStarting( 'Publish now' ) );

		expect( lastWrite().data ).toEqual( { status: 'publish', date: null } );
		expect( buttonStarting( 'View post' ) ).toBeUndefined();
	} );

	it( 'schedules a dated draft with the Schedule button', async () => {
		answerMoves( [ dated ], [], ( args ) =>
			saved( dated, { ...( args.data.status ? { status: args.data.status } : {} ), date: args.data.date } )
		);
		await mount();
		await click( buttonStarting( 'Change date for Post 11' ) );
		await typeInto( container.querySelector( 'input[aria-label="Date and time"]' ), '2026-03-24T09:00:00' );
		await click( buttonStarting( 'Schedule' ) );
		expect( lastWrite().data ).toEqual( { status: 'future', date: '2026-03-24T09:00:00' } );
	} );

	it( 'undoing the scheduling of an undated draft clears the date and keeps it a draft', async () => {
		answerMoves( [], [ undated ], ( args ) =>
			saved( undated, {
				...( args.data.status ? { status: args.data.status } : {} ),
				date: args.data.date ?? '2026-03-15T12:00:00',
			} )
		);
		await mount();
		await click( buttonStarting( 'Change date for Post 14' ) );
		await typeInto( container.querySelector( 'input[aria-label="Date and time"]' ), '2026-03-24T09:00:00' );
		await click( buttonStarting( 'Schedule' ) );
		expect( lastWrite().data ).toEqual( { status: 'future', date: '2026-03-24T09:00:00' } );

		await click( buttonStarting( 'Undo' ) );
		expect( lastWrite().data ).toEqual( { status: 'draft', date: null } );
		expect( container.querySelector( '.plume-calendar__tray' ).textContent ).toContain( 'Post 14' );
	} );

	it( 'cannot change month while a write is running, and tray drafts are not draggable in the list view', async () => {
		let release;
		answerMoves( [ sched ], [ undated ], () => new Promise( ( r ) => ( release = r ) ) );
		await mount();
		expect( container.querySelector( '.plume-calendar__tray li[draggable="true"]' ) ).not.toBeNull();
		await dragTo( 10, '2026-03-22' );
		const next = [ ...container.querySelectorAll( 'button' ) ].find( ( b ) => 'Next month' === b.getAttribute( 'aria-label' ) );
		expect( next.disabled ).toBe( true );
		await act( async () => release( saved( sched, { date: '2026-03-22T10:00:00' } ) ) );
		expect( next.disabled ).toBe( false );

		await click( buttonStarting( 'List' ) );
		expect( container.querySelector( '.plume-calendar__tray li[draggable="true"]' ) ).toBeNull();
	} );

	it( 'saves a date on a draft without scheduling it', async () => {
		answerMoves( [ dated ], [], ( args ) => saved( dated, { date: args.data.date } ) );
		await mount();
		await click( buttonStarting( 'Change date for Post 11' ) );
		await typeInto( container.querySelector( 'input[aria-label="Date and time"]' ), '2026-03-26T09:00:00' );
		await click( buttonStarting( 'Save date only' ) );
		expect( lastWrite().data ).toEqual( { date: '2026-03-26T09:00:00' } );
	} );

	it( 'drops a draft from the tray onto a day and gives it 09:00 as a date only', async () => {
		answerMoves( [], [ undated ], ( args ) => saved( undated, { date: args.data.date } ) );
		await mount();
		expect( container.querySelector( '.plume-calendar__tray' ).textContent ).toContain( 'Post 14' );
		await dragTo( 14, '2026-03-27' );

		expect( lastWrite().data ).toEqual( { date: '2026-03-27T09:00:00' } );
		expect( container.querySelector( '.plume-calendar__tray' ).textContent ).not.toContain( 'Post 14' );
		expect(
			container.querySelector( 'time[datetime="2026-03-27"]' ).closest( 'td' ).textContent
		).toContain( 'Post 14' );
	} );

	it( 'undoing a tray drop clears the date and the draft returns to the tray', async () => {
		answerMoves( [], [ undated ], ( args ) =>
			saved( undated, { date: args.data.date ?? '2026-03-15T12:00:00' } )
		);
		await mount();
		await dragTo( 14, '2026-03-27' );
		await click( buttonStarting( 'Undo' ) );

		expect( lastWrite().data ).toEqual( { date: null } );
		expect( container.querySelector( '.plume-calendar__tray' ).textContent ).toContain( 'Post 14' );
	} );

	it( 'keeps the post and shows the server message when a write fails', async () => {
		answerMoves( [ sched ], [], () => {
			throw { message: 'Sorry, you are not allowed to edit this post.' };
		} );
		await mount();
		await dragTo( 10, '2026-03-22' );

		expect( container.textContent ).toContain( 'Sorry, you are not allowed to edit this post.' );
		expect(
			container.querySelector( 'time[datetime="2026-03-20"]' ).closest( 'td' ).textContent
		).toContain( 'Post 10' );
		expect( buttonStarting( 'Undo' ) ).toBeUndefined();
	} );

	it( 'ignores a second drag while the first write is running', async () => {
		let release;
		answerMoves( [ sched, dated ], [], () => new Promise( ( r ) => ( release = r ) ) );
		await mount();
		await dragTo( 10, '2026-03-22' );
		await dragTo( 11, '2026-03-23' );
		expect( writes() ).toHaveLength( 1 );
		await act( async () => release( saved( sched, { date: '2026-03-22T10:00:00' } ) ) );
	} );

	it( 'a newer move replaces the Undo, so Undo only ever means the last one', async () => {
		answerMoves( [ sched, dated ], [], ( args ) =>
			saved( args.path.includes( '/10?' ) ? sched : dated, { date: args.data.date } )
		);
		await mount();
		await dragTo( 10, '2026-03-22' );
		await dragTo( 11, '2026-03-23' );
		const undos = [ ...container.querySelectorAll( 'button' ) ].filter( ( b ) => 'Undo' === b.textContent );
		expect( undos ).toHaveLength( 1 );
		await click( undos[ 0 ] );
		expect( lastWrite().path ).toContain( '/wp/v2/posts/11?' );
	} );

	it( 'still offers Undo after a move to another month, and focuses the month heading', async () => {
		answerMoves( [ sched ], [], ( args ) => saved( sched, { date: args.data.date } ) );
		await mount();
		await click( buttonStarting( 'Change date for Post 10' ) );
		await typeInto( container.querySelector( 'input[aria-label="Date and time"]' ), '2026-05-20T10:00:00' );
		await click( buttonStarting( 'Reschedule' ) );

		expect( container.querySelector( 'li[data-plume-post-id="10"]' ) ).toBeNull();
		expect( buttonStarting( 'Undo' ) ).toBeDefined();
		expect( document.activeElement ).toBe( container.querySelector( 'h2' ) );
	} );

	it( 'drops the Undo when a reload shows the post was changed since', async () => {
		let range = [ sched ];
		apiFetch.mockImplementation( async ( args ) => {
			if ( args.method ) {
				return saved( sched, { date: args.data.date } );
			}
			return args.path.includes( 'orderby=modified' ) ? response( [] ) : response( range );
		} );
		await mount();
		await dragTo( 10, '2026-03-22' );
		expect( buttonStarting( 'Undo' ) ).toBeDefined();

		// Next month's range returns the post, edited again by someone else.
		range = [ { ...sched, date: '2026-03-30T10:00:00', modified: '2026-03-15T12:30:00' } ];
		await click( [ ...container.querySelectorAll( 'button' ) ].find( ( b ) => 'Next month' === b.getAttribute( 'aria-label' ) ) );
		expect( buttonStarting( 'Undo' ) ).toBeUndefined();
	} );
} );
