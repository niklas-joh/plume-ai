/**
 * Unit tests for proposed posts on the Calendar screen.
 *
 * @see src/calendar/CalendarProposal.jsx
 * @see src/calendar/ProposalDialog.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import CalendarApp from '../../src/calendar/CalendarApp';

jest.mock(
	'lucide-react',
	() => new Proxy( {}, { get: () => () => <span /> } )
);

jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ), {
	virtual: true,
} );

// The panel itself is covered by InboxApp.test.jsx; here only the calendar's wiring to it matters.
jest.mock( '../../src/inbox/ReviewPanel', () => ( {
	__esModule: true,
	default: ( { id, load, onApprove, onApproveEdit, onReject, onClose } ) => {
		const R = require( 'react' );
		R.useEffect( () => {
			load( id );
		}, [ id, load ] );
		return R.createElement(
			'div',
			{ 'data-testid': 'panel' },
			R.createElement( 'span', null, `Panel ${ id }` ),
			R.createElement( 'button', { onClick: onApprove }, 'Approve' ),
			R.createElement(
				'button',
				{ onClick: onApproveEdit },
				'Approve and edit'
			),
			R.createElement( 'button', { onClick: onReject }, 'Reject' ),
			R.createElement( 'button', { onClick: onClose }, 'Close panel' )
		);
	},
} ) );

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
		Notice: ( { children, status } ) =>
			R.createElement(
				'div',
				{ role: 'alert', 'data-status': status },
				children
			),
		Modal: ( { children, title, onRequestClose } ) =>
			R.createElement(
				'div',
				{ role: 'dialog', 'aria-label': title },
				R.createElement(
					'button',
					{ onClick: onRequestClose, 'aria-label': 'Close dialog' },
					'x'
				),
				children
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

const proposal = ( id, extra = {} ) => ( {
	id,
	status: 'waiting',
	kind: 'new_post',
	title: `Proposed ${ id }`,
	summary: `Summary ${ id }`,
	scheduledFor: '2026-03-20T09:30',
	datePassed: false,
	run: { id: 9, skill: 'Weekly Briefing', status: 'running', spent: 0 },
	...extra,
} );

const postsResponse = ( posts = [] ) => ( {
	headers: { get: () => '1' },
	json: async () => posts,
} );

describe( 'CalendarApp proposed posts', () => {
	let container;
	let root;
	let items;
	let total;
	let failing;

	const isPosts = ( path ) => path.startsWith( '/wp/v2/posts' );
	const inboxCalls = () =>
		apiFetch.mock.calls.filter( ( [ args ] ) =>
			args.path.startsWith( '/plume/v1/inbox' )
		);
	const postCalls = () =>
		apiFetch.mock.calls.filter( ( [ args ] ) => isPosts( args.path ) );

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
				b.textContent.trim().startsWith( name ) ||
				b.getAttribute( 'aria-label' ) === name
		);
	const cell = ( iso ) =>
		container.querySelector( `time[datetime="${ iso }"]` ).closest( 'td' );

	beforeEach( () => {
		jest.spyOn( Date, 'now' ).mockReturnValue( NOW );
		window.plumeData = {
			adminUrl: 'https://example.test/wp-admin/',
			calendar: {
				userId: 3,
				canEditOthers: true,
				canMove: true,
				minLeadMinutes: 5,
				proposals: {
					activityUrl:
						'https://example.test/wp-admin/admin.php?page=plume-activity',
				},
			},
		};
		items = [ proposal( 41 ) ];
		total = 1;
		// Paths whose request is made to fail, as `{ suffix: error }`.
		failing = {};
		apiFetch.mockReset();
		apiFetch.mockImplementation( async ( { path, method, data } ) => {
			const failure = Object.keys( failing ).find( ( key ) =>
				path.includes( key )
			);
			if ( failure ) {
				throw failing[ failure ];
			}
			if ( isPosts( path ) ) {
				return postsResponse();
			}
			if ( path.startsWith( '/plume/v1/inbox/proposals?' ) ) {
				return { items, total };
			}
			if ( /\/proposals\/\d+$/.test( path ) ) {
				return {
					item: items.find( ( item ) =>
						path.endsWith( `/${ item.id }` )
					),
				};
			}
			if ( path.endsWith( '/approve' ) ) {
				return {
					postId: 77,
					editUrl:
						'https://example.test/wp-admin/post.php?post=77&action=edit',
				};
			}
			if ( path.endsWith( '/reject' ) ) {
				return { item: null };
			}
			if ( path.endsWith( '/reschedule' ) ) {
				const id = Number( path.split( '/' ).slice( -2 )[ 0 ] );
				return {
					item: proposal( id, { scheduledFor: data.scheduledFor } ),
				};
			}
			return {};
		} );
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		document.body.removeChild( container );
		delete window.plumeData;
		delete window.matchMedia;
		jest.restoreAllMocks();
	} );

	it( 'asks for nothing and shows nothing when the server gave no proposals switch', async () => {
		window.plumeData.calendar.proposals = null;
		await mount();
		expect( inboxCalls() ).toHaveLength( 0 );
		expect(
			container.querySelector( '.plume-calendar__post--proposal' )
		).toBeNull();
	} );

	it( 'puts a proposed post on its day, marked as waiting for you', async () => {
		await mount();
		const text = cell( '2026-03-20' ).textContent;
		expect( text ).toContain( 'Proposed 41' );
		expect( text ).toContain( '09:30' );
		expect( text ).toContain( 'Waiting for you' );
		expect( text ).toContain( 'Proposed by Weekly Briefing' );
		expect(
			cell( '2026-03-20' ).querySelector( 'li' ).className
		).toContain( 'plume-calendar__post--proposal' );
	} );

	it( 'leaves out a proposal with no date or one that is no longer waiting', async () => {
		items = [
			proposal( 41 ),
			proposal( 42, { scheduledFor: '' } ),
			proposal( 43, { status: 'approved' } ),
		];
		await mount();
		expect(
			container.querySelectorAll( '.plume-calendar__post--proposal' )
		).toHaveLength( 1 );
	} );

	it( 'asks for a new date when the proposed time has passed', async () => {
		items = [
			proposal( 41, {
				datePassed: true,
				scheduledFor: '2026-03-10T09:00',
			} ),
		];
		await mount();
		expect( cell( '2026-03-10' ).textContent ).toContain(
			'Pick a new date'
		);
		expect( cell( '2026-03-10' ).textContent ).not.toContain(
			'Waiting for you'
		);
	} );

	it( 'opens the review panel and approving reloads the month', async () => {
		await mount();
		await click( button( 'Review' ) );
		expect(
			container.querySelector( '[data-testid="panel"]' ).textContent
		).toContain( 'Panel 41' );
		const before = postCalls().length;
		await click( button( 'Approve' ) );
		expect(
			apiFetch.mock.calls.some(
				( [ args ] ) =>
					args.path === '/plume/v1/inbox/proposals/41/approve' &&
					'POST' === args.method
			)
		).toBe( true );
		expect( container.querySelector( '[role="dialog"]' ) ).toBeNull();
		expect( document.activeElement ).toBe(
			container.querySelector( 'h2' )
		);
		// The approved proposal is now a scheduled post, so the month is read again.
		expect( postCalls().length ).toBeGreaterThan( before );
		expect(
			container.querySelector( '.plume-calendar__post--proposal' )
		).toBeNull();
	} );

	it( 'sends back the date the panel showed, so a date moved since is not approved unseen', async () => {
		await mount();
		await click( button( 'Review' ) );
		await click( button( 'Approve' ) );
		const call = apiFetch.mock.calls.find(
			( [ args ] ) => args.path === '/plume/v1/inbox/proposals/41/approve'
		);
		expect( call[ 0 ].data ).toEqual( {
			scheduledFor: '2026-03-20T09:30',
		} );
	} );

	it( 'leaves out a proposal for a kind of post the person could not schedule', async () => {
		items = [ proposal( 41, { canSchedule: false } ) ];
		await mount();
		expect(
			container.querySelector( '.plume-calendar__post--proposal' )
		).toBeNull();
	} );

	it( 'rejecting removes the proposal without reading the month again', async () => {
		await mount();
		await click( button( 'Review' ) );
		const before = postCalls().length;
		await click( button( 'Reject' ) );
		expect(
			apiFetch.mock.calls.some(
				( [ args ] ) =>
					args.path === '/plume/v1/inbox/proposals/41/reject'
			)
		).toBe( true );
		expect(
			container.querySelector( '.plume-calendar__post--proposal' )
		).toBeNull();
		expect( document.activeElement ).toBe(
			container.querySelector( 'h2' )
		);
		expect( postCalls().length ).toBe( before );
	} );

	it( 'closing the dialog decides nothing', async () => {
		await mount();
		await click( button( 'Review' ) );
		await click( button( 'Close dialog' ) );
		expect( container.querySelector( '[role="dialog"]' ) ).toBeNull();
		expect(
			apiFetch.mock.calls.some( ( [ args ] ) => 'POST' === args.method )
		).toBe( false );
		expect(
			container.querySelector( '.plume-calendar__post--proposal' )
		).not.toBeNull();
	} );

	it( 'moves a proposal to the date chosen in the popover', async () => {
		await mount();
		await click( button( 'Change date' ) );
		const input = container.querySelector(
			'input[aria-label="Date and time"]'
		);
		await act( async () => {
			const setter = Object.getOwnPropertyDescriptor(
				HTMLInputElement.prototype,
				'value'
			).set;
			setter.call( input, '2026-03-24T11:00:00' );
			input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
		await click( button( 'Save date' ) );
		const call = apiFetch.mock.calls.find(
			( [ args ] ) =>
				args.path === '/plume/v1/inbox/proposals/41/reschedule'
		);
		expect( call[ 0 ].method ).toBe( 'POST' );
		expect( call[ 0 ].data ).toEqual( {
			scheduledFor: '2026-03-24T11:00',
		} );
		expect( cell( '2026-03-24' ).textContent ).toContain( 'Proposed 41' );
		expect( cell( '2026-03-20' ).textContent ).not.toContain(
			'Proposed 41'
		);
		// The entry now sits in another day, so focus moves to the heading, not to the page body.
		expect( document.activeElement ).toBe( container.querySelector( 'h2' ) );
	} );

	it( 'will not offer a date less than five minutes ahead', async () => {
		items = [
			proposal( 41, {
				datePassed: true,
				scheduledFor: '2026-03-10T09:00',
			} ),
		];
		await mount();
		await click( button( 'Change date' ) );
		const input = container.querySelector(
			'input[aria-label="Date and time"]'
		);
		await act( async () => {
			const setter = Object.getOwnPropertyDescriptor(
				HTMLInputElement.prototype,
				'value'
			).set;
			setter.call( input, '2026-03-15T12:02:00' );
			input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
		expect( button( 'Save date' ).disabled ).toBe( true );
		expect( container.textContent ).toContain(
			'Choose a time at least 5 minutes from now.'
		);
	} );

	it( 'shows the server message when a date cannot be saved', async () => {
		failing = {
			'/reschedule': {
				message:
					'Choose a date and time at least 5 minutes in the future.',
			},
		};
		await mount();
		await click( button( 'Change date' ) );
		await click( button( 'Save date' ) );
		expect( container.textContent ).toContain(
			'at least 5 minutes in the future'
		);
	} );

	it( 'points to Activity when more is waiting than fits', async () => {
		total = 80;
		await mount();
		const link = [ ...container.querySelectorAll( 'a' ) ].find(
			( a ) => 'Open Activity' === a.textContent
		);
		expect( link.getAttribute( 'href' ) ).toContain(
			'page=plume-activity'
		);
	} );

	it( 'says so when the waiting list cannot be loaded, and the posts still show', async () => {
		failing = { '/plume/v1/inbox/proposals?': { message: 'nope' } };
		await mount();
		expect( container.textContent ).toContain(
			'Could not load the posts waiting for your review.'
		);
		expect( container.querySelector( 'table' ) ).not.toBeNull();
	} );
} );
