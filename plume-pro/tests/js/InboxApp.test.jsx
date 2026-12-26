/**
 * Unit tests for the review inbox screen.
 *
 * @see plume-pro/src/inbox/InboxApp.jsx
 * @see plume-pro/src/inbox/ReviewPanel.jsx
 */
import React from 'react';
import { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { setSettings } from '@wordpress/date';
import InboxApp from '../../src/inbox/InboxApp';
import { useInbox } from '../../src/inbox/useInbox';
import mountRoot from '../../../tests/js/helpers/mountRoot';

const mockSpeak = jest.fn();
jest.mock( '@wordpress/a11y', () => ( { speak: ( ...a ) => mockSpeak( ...a ) } ), {
	virtual: true,
} );

jest.mock( '@wordpress/components', () => {
	const R = require( 'react' );
	return {
		Spinner: () => R.createElement( 'span', { className: 'spinner' } ),
		Button: ( { children, onClick, disabled } ) =>
			R.createElement( 'button', { onClick, disabled }, children ),
		Notice: ( { children, status, actions = [] } ) =>
			R.createElement(
				'div',
				{ role: 'alert', 'data-status': status },
				children,
				actions.map( ( a ) =>
					a.url
						? R.createElement( 'a', { key: a.label, href: a.url }, a.label )
						: R.createElement( 'button', { key: a.label, onClick: a.onClick }, a.label )
				)
			),
	};
} );

jest.mock( '@wordpress/api-fetch' );

const item = ( id, extra = {} ) => ( {
	id,
	tool: 'plan_post',
	kind: 'new_post',
	summary: `Draft a post ${ id }`,
	status: 'waiting',
	createdAt: '2026-12-16T09:30:00Z',
	decidedAt: '',
	reason: 'Your site has nothing on this yet.',
	run: { id: 1, skill: 'Weekly briefing', status: 'done', spent: 4, tainted: false },
	needsSingleReview: false,
	canApply: true,
	blockedReason: '',
	lastError: '',
	result: { postId: 0, editUrl: '', message: '' },
	...extra,
} );

const detail = ( id, extra = {} ) => ( {
	item: {
		...item( id ),
		preview: {
			type: 'new_post',
			title: `Draft a post ${ id }`,
			content: 'Hello **world** <img src="https://evil.test/x.png"> <script>alert(1)</script>',
			status: 'draft',
			postType: 'post',
			meta: { _sku: 'ABC' },
		},
		...extra,
	},
} );

// The screen above InboxApp owns the hook; this stands in for it.
function InboxWithState() {
	return <InboxApp inbox={ useInbox() } />;
}

describe( 'InboxApp', () => {
	let container;
	let root;
	let waiting;
	let calls;

	const mount = async () => {
		await act( async () => {
			root.render( <InboxWithState /> );
		} );
	};
	const click = async ( el ) => {
		await act( async () => {
			el.dispatchEvent( new MouseEvent( 'click', { bubbles: true } ) );
		} );
	};
	const button = ( text ) =>
		[ ...container.querySelectorAll( 'button' ) ].find( ( b ) =>
			b.textContent.startsWith( text )
		);

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		mockSpeak.mockClear();
		calls = [];
		waiting = [ item( 1 ), item( 2, { needsSingleReview: true } ) ];
		setSettings( { formats: { date: 'j F Y', time: 'H:i' } } );
		window.plumeData = { inbox: { bulkLimit: 10 } };
		apiFetch.mockReset();
		apiFetch.mockImplementation( async ( { path, method, data } ) => {
			calls.push( { path, method, data } );
			if ( 'POST' === method && /\/approve$/.test( path ) ) {
				return { item: null, postId: 55, editUrl: 'https://example.test/wp-admin/post.php?post=55&action=edit' };
			}
			if ( 'POST' === method && /\/reject$/.test( path ) ) {
				return { item: null };
			}
			if ( 'POST' === method && /\/bulk$/.test( path ) ) {
				return { results: data.ids.map( ( id ) => ( { id, outcome: 'applied', message: '' } ) ) };
			}
			if ( /proposals\/\d+$/.test( path ) ) {
				return detail( Number( path.split( '/' ).pop() ) );
			}
			return { items: waiting, total: waiting.length, totalPages: 1 };
		} );
	} );

	afterEach( () => {
		delete window.plumeData;
		setSettings( {} );
		jest.restoreAllMocks();
	} );

	it( 'says so when nothing needs a review', async () => {
		waiting = [];
		await mount();
		expect( container.textContent ).toContain( 'Nothing needs your review' );
	} );

	it( 'shows the time in the site\'s own zone and date and time formats', async () => {
		setSettings( {
			formats: { date: 'd/m/Y', time: 'g:i a' },
			timezone: { offset: -8 },
		} );
		await mount();
		// 09:30 UTC is 01:30 at UTC-8, shown with the formats the site owner chose.
		expect( container.textContent ).toContain( '16/12/2026 at 1:30 am' );
	} );

	it( 'lists the waiting proposals with their skill and time', async () => {
		await mount();
		expect( container.textContent ).toContain( 'Draft a post 1' );
		expect( container.textContent ).toContain( 'Weekly briefing' );
		expect( container.textContent ).toContain( '16 December 2026 at 09:30' );
	} );

	it( 'offers Review, not Approve, for a proposal that has to be read first, and does not let it be ticked', async () => {
		await mount();
		const cards = container.querySelectorAll( 'li' );
		expect( cards[ 0 ].textContent ).toContain( 'Approve' );
		expect( cards[ 1 ].textContent ).not.toContain( 'Approve' );
		expect( cards[ 1 ].textContent ).toContain( 'Review' );
		expect( cards[ 0 ].querySelector( 'input' ).disabled ).toBe( false );
		expect( cards[ 1 ].querySelector( 'input' ).disabled ).toBe( true );
	} );

	it( 'approves from the card and says what happened', async () => {
		await mount();
		await click( container.querySelectorAll( 'li' )[ 0 ].querySelector( 'button.plume-inbox__open' ).parentElement.parentElement.querySelectorAll( 'button' )[ 1 ] );
		expect( calls.some( ( c ) => c.path.endsWith( '/proposals/1/approve' ) && 'POST' === c.method ) ).toBe( true );
		expect( container.textContent ).toContain( 'Approved. The change has been made.' );
		expect( container.querySelectorAll( 'li' ) ).toHaveLength( 1 );
	} );

	it( 'offers Undo after an approval the server says can be undone, and sends it', async () => {
		apiFetch.mockImplementation( async ( { path, method } ) => {
			calls.push( { path, method } );
			if ( 'POST' === method && /\/approve$/.test( path ) ) {
				return { item: null, postId: 55, editUrl: '', canUndo: true };
			}
			if ( 'POST' === method ) {
				return { undone: true };
			}
			return { items: waiting, total: waiting.length, totalPages: 1 };
		} );
		await mount();
		await click( button( 'Approve' ) );
		await click( button( 'Undo' ) );

		expect( calls.some( ( c ) => c.path.endsWith( '/proposals/1/undo' ) ) ).toBe( true );
		expect( container.textContent ).toContain( 'Undone. The post is in the Trash' );
		expect( button( 'Undo' ) ).toBeUndefined();
	} );

	it( 'sends back the date it showed when approving a scheduled post', async () => {
		waiting = [ item( 1, { scheduledFor: '2026-12-24T09:30' } ) ];
		await mount();
		await click( container.querySelectorAll( 'li' )[ 0 ].querySelector( 'button.plume-inbox__open' ).parentElement.parentElement.querySelectorAll( 'button' )[ 1 ] );
		const approval = calls.find( ( c ) => c.path.endsWith( '/proposals/1/approve' ) );
		expect( approval.data ).toEqual( { scheduledFor: '2026-12-24T09:30' } );
	} );

	it( 'rejects from the card', async () => {
		await mount();
		await click( button( 'Reject' ) );
		expect( calls.some( ( c ) => c.path.endsWith( '/proposals/1/reject' ) ) ).toBe( true );
		expect( container.textContent ).toContain( 'Rejected. Nothing was changed.' );
	} );

	it( 'opens the review panel on a click and shows the full proposal without remote images or scripts', async () => {
		await mount();
		await click( container.querySelector( '#plume-inbox-open-1' ) );
		const panel = container.querySelector( '.plume-inbox__panel' );
		expect( panel ).not.toBeNull();
		expect( panel.textContent ).toContain( 'Your site has nothing on this yet.' );
		expect( panel.textContent ).toContain( "Used Plume's background allowance" );
		expect( panel.textContent ).not.toContain( '4 credits' );
		expect( [ ...panel.querySelectorAll( 'strong' ) ].map( ( n ) => n.textContent ) ).toContain( 'world' );
		expect( panel.querySelector( 'img' ) ).toBeNull();
		expect( panel.querySelector( 'script' ) ).toBeNull();
		expect( panel.textContent ).toContain( '_sku' );
	} );

	it( 'warns in the panel when the run read other people\'s text', async () => {
		apiFetch.mockImplementation( async ( { path } ) =>
			/proposals\/\d+$/.test( path )
				? detail( 2, { run: { id: 1, skill: 'Comments', status: 'done', spent: 0, tainted: true } } )
				: { items: waiting, total: 2, totalPages: 1 }
		);
		await mount();
		await click( container.querySelector( '#plume-inbox-open-2' ) );
		expect( container.querySelector( '.plume-inbox__panel' ).textContent ).toContain( 'read text written by other people' );
	} );

	it( 'shows why a proposal cannot be approved and disables the buttons', async () => {
		apiFetch.mockImplementation( async ( { path } ) =>
			/proposals\/\d+$/.test( path )
				? detail( 1, { canApply: false, blockedReason: 'The run that proposed this change was cancelled.' } )
				: { items: waiting, total: 2, totalPages: 1 }
		);
		await mount();
		await click( container.querySelector( '#plume-inbox-open-1' ) );
		const panel = container.querySelector( '.plume-inbox__panel' );
		expect( panel.textContent ).toContain( 'was cancelled' );
		expect( [ ...panel.querySelectorAll( 'button' ) ].find( ( b ) => 'Approve' === b.textContent ).disabled ).toBe( true );
	} );

	it( 'says when more changes are waiting than the list shows', async () => {
		apiFetch.mockImplementation( async () => ( {
			items: waiting,
			total: 73,
			totalPages: 2,
		} ) );
		await mount();
		expect( container.textContent ).toContain( 'Showing 2 of 73 changes' );
	} );

	it( 'approves selected proposals in one request', async () => {
		await mount();
		const box = container.querySelectorAll( 'li' )[ 0 ].querySelector( 'input' );
		await click( box );
		await click( button( 'Approve selected' ) );
		const bulk = calls.find( ( c ) => c.path.endsWith( '/bulk' ) );
		expect( bulk.data ).toEqual( { action: 'approve', ids: [ 1 ] } );
	} );

	it( 'shows the server\'s message when a change cannot be applied', async () => {
		apiFetch.mockImplementation( async ( { path, method } ) => {
			if ( 'POST' === method ) {
				throw { message: 'This post was changed after the run read it.' };
			}
			return { items: waiting, total: 2, totalPages: 1 };
		} );
		await mount();
		await click( container.querySelectorAll( 'li' )[ 0 ].querySelectorAll( 'button' )[ 1 ] );
		expect( container.querySelector( '[data-status="error"]' ).textContent ).toContain( 'changed after the run read it' );
	} );
} );
