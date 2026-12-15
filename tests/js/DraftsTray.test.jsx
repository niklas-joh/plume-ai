/**
 * Unit tests for DraftsTray — drafts with no date, below the calendar.
 *
 * @see src/calendar/DraftsTray.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import DraftsTray from '../../src/calendar/DraftsTray';

jest.mock( 'lucide-react', () =>
	new Proxy( {}, { get: () => () => <span /> } )
);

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

const draft = ( id, extra = {} ) => ( {
	id,
	status: 'draft',
	title: { raw: `Draft ${ id }` },
	date: null,
	modified: '2026-12-14T10:15:00',
	...extra,
} );

const many = ( n ) => Array.from( { length: n }, ( _, i ) => draft( i + 1 ) );

describe( 'DraftsTray', () => {
	let container;
	let root;

	const mount = async ( props = {} ) => {
		await act( async () => {
			root.render(
				<DraftsTray
					drafts={ [] }
					loading={ false }
					error={ null }
					capped={ false }
					today="2026-12-15"
					allUrl="https://example.test/wp-admin/edit.php?post_status=draft&post_type=post"
					onRetry={ () => {} }
					{ ...props }
				/>
			);
		} );
	};
	const items = () => container.querySelectorAll( 'li' );
	const button = ( name ) =>
		[ ...container.querySelectorAll( 'button' ) ].find(
			( b ) => b.textContent === name
		);

	beforeEach( () => {
		window.plumeData = { adminUrl: 'https://example.test/wp-admin/' };
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		document.body.removeChild( container );
		delete window.plumeData;
	} );

	it( 'lists each draft with its title link, status badge and when it was edited', async () => {
		await mount( {
			drafts: [
				draft( 4, { title: { raw: 'Wildlife ponds' }, modified: '2026-12-15T08:00:00' } ),
				draft( 5, { status: 'pending', title: { raw: '' }, modified: '2026-12-14T08:00:00' } ),
				draft( 6, { modified: '2026-12-01T08:00:00' } ),
			],
		} );
		const [ first, second, third ] = items();
		expect( first.querySelector( 'a' ).textContent ).toBe( 'Wildlife ponds' );
		expect( first.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
			'https://example.test/wp-admin/post.php?post=4&action=edit'
		);
		expect( first.textContent ).toContain( 'Draft' );
		expect( first.textContent ).toContain( 'edited today' );
		expect( second.querySelector( 'a' ).textContent ).toBe( '(no title)' );
		expect( second.textContent ).toContain( 'Pending' );
		expect( second.textContent ).toContain( 'edited yesterday' );
		expect( third.textContent ).toContain( 'edited 1 December 2026' );
	} );

	it( 'counts the drafts in its heading', async () => {
		await mount( { drafts: many( 3 ) } );
		expect( container.querySelector( 'h2' ).textContent ).toBe(
			'Drafts with no date (3)'
		);
	} );

	it( 'says so when there are none', async () => {
		await mount();
		expect( container.textContent ).toContain( 'No drafts are waiting for a date.' );
	} );

	it( 'shows twenty, then twenty more with "Show more"', async () => {
		await mount( { drafts: many( 45 ) } );
		expect( items() ).toHaveLength( 20 );
		await act( async () => button( 'Show more' ).click() );
		expect( items() ).toHaveLength( 40 );
		await act( async () => button( 'Show more' ).click() );
		expect( items() ).toHaveLength( 45 );
		expect( button( 'Show more' ) ).toBeUndefined();
		// The button is gone, so focus moves to the first newly shown draft.
		expect( document.activeElement.textContent ).toBe( 'Draft 41' );
	} );

	it( 'offers no "Show more" for twenty drafts or fewer', async () => {
		await mount( { drafts: many( 20 ) } );
		expect( items() ).toHaveLength( 20 );
		expect( button( 'Show more' ) ).toBeUndefined();
	} );

	it( 'links to Posts > Drafts, and drops the count, when the read cap was hit', async () => {
		await mount( { drafts: many( 3 ), capped: true } );
		const link = [ ...container.querySelectorAll( 'a' ) ].find(
			( a ) => a.textContent === 'View all drafts'
		);
		expect( link.getAttribute( 'href' ) ).toBe(
			'https://example.test/wp-admin/edit.php?post_status=draft&post_type=post'
		);
		expect( container.querySelector( 'h2' ).textContent ).toBe(
			'Drafts with no date'
		);
	} );

	it( 'has no "View all drafts" link when every page was read', async () => {
		await mount( { drafts: many( 3 ) } );
		expect( container.textContent ).not.toContain( 'View all drafts' );
	} );

	it( 'shows the server error with a retry', async () => {
		const onRetry = jest.fn();
		await mount( { error: { message: 'Nope' }, onRetry } );
		expect( container.querySelector( '[role="alert"]' ).textContent ).toContain( 'Nope' );
		await act( async () => button( 'Try again' ).click() );
		expect( onRetry ).toHaveBeenCalledTimes( 1 );
	} );
} );
