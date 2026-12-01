/**
 * PostListTable with layout="cards": a list of post cards that open their work
 * area underneath, instead of a table.
 *
 * @see src/shared/PostListTable.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import PostListTable from '../../src/shared/PostListTable';
import { buildEditUrl } from '../../src/shared/flowLinks';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

jest.mock( 'dompurify', () => ( {
	sanitize: ( html ) => html,
} ) );

const ApplyWorkArea = ( { post, onUpdate, onDone } ) => (
	<div className="stub-work-area" data-id={ post.id }>
		<button
			type="button"
			className="stub-apply"
			onClick={ () => {
				onUpdate( { id: post.id, todo: false } );
				onDone();
			} }
		>
			Apply
		</button>
	</div>
);

const TABS = [
	{ id: 'all', label: 'All', filter: () => true },
	{ id: 'todo', label: 'To do', filter: ( p ) => p.todo },
];

const AFTER_APPLY = {
	message: 'Done it.',
	needsWork: ( p ) => p.todo,
};

const POSTS = [
	{
		id: 1,
		title: { rendered: 'Writer&#8217;s guide' },
		type: 'post',
		status: 'publish',
		modified: '2026-01-02T10:00:00',
		todo: true,
		link: 'https://example.com/1/',
	},
	{
		id: 2,
		title: { rendered: 'About us' },
		type: 'page',
		status: 'draft',
		modified: '2026-01-01T10:00:00',
		todo: false,
		link: 'https://example.com/2/',
	},
];

describe( 'PostListTable layout="cards"', () => {
	let container;
	let root;

	const mount = async ( props = {} ) => {
		await act( async () => {
			root.render(
				<PostListTable
					tabs={ TABS }
					WorkArea={ ApplyWorkArea }
					layout="cards"
					{ ...props }
				/>
			);
		} );
		await act( async () => {} );
	};

	const cardFor = ( id ) =>
		Array.from( container.querySelectorAll( '.plume-post-card' ) ).find(
			( li ) =>
				li
					.querySelector( '.plume-post-title-link' )
					?.getAttribute( 'href' ) === `https://example.com/${ id }/`
		);

	const click = async ( el ) => {
		await act( async () => {
			el.click();
		} );
	};

	beforeEach( () => {
		window.plumeData = { adminUrl: 'https://example.test/wp-admin/' };
		const makeResponse = ( data ) => ( {
			json: () => Promise.resolve( data ),
			headers: { get: () => '1' },
		} );
		const apiFetch = require( '@wordpress/api-fetch' );
		apiFetch.mockImplementation( ( { path } ) =>
			Promise.resolve(
				makeResponse(
					path.includes( '/wp/v2/posts' )
						? POSTS.filter( ( p ) => p.type === 'post' )
						: POSTS.filter( ( p ) => p.type === 'page' )
				)
			)
		);
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => {
			root.unmount();
		} );
		document.body.removeChild( container );
		delete window.plumeData;
	} );

	it( 'renders a list, not a table', async () => {
		await mount();

		expect( container.querySelector( 'table' ) ).toBeNull();
		expect(
			container.querySelectorAll( '.plume-post-cards > li' )
		).toHaveLength( 2 );
	} );

	it( 'names the post in each Open button for screen readers', async () => {
		await mount();

		const button = cardFor( 1 ).querySelector( 'button.button' );
		expect( button.querySelector( '.screen-reader-text' ).textContent ).toBe(
			'Open Writer’s guide'
		);
		expect( button.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
		expect( button.hasAttribute( 'aria-controls' ) ).toBe( false );
	} );

	it( 'opens the work area inside the same li and focuses it', async () => {
		await mount();

		await click( cardFor( 1 ).querySelector( 'button.button' ) );

		const card = cardFor( 1 );
		expect( card.classList.contains( 'is-open' ) ).toBe( true );
		expect( card.querySelector( '#plume-work-1 .stub-work-area' ) ).not.toBeNull();
		const button = card.querySelector( 'button.button' );
		expect( button.getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		expect( button.getAttribute( 'aria-controls' ) ).toBe( 'plume-work-1' );
		expect( button.querySelector( '.screen-reader-text' ).textContent ).toBe(
			'Close Writer’s guide'
		);

		const edit = card.querySelector( 'a.plume-action-link' );
		expect( edit.getAttribute( 'href' ) ).toBe( buildEditUrl( 1 ) );
		expect( edit.getAttribute( 'rel' ) ).toBe( 'noopener noreferrer' );
		expect( edit.textContent ).toContain( '(opens in a new tab)' );
		expect( cardFor( 2 ).querySelector( 'a.plume-action-link' ) ).toBeNull();
	} );

	it( 'renders thumb columns in the thumb slot and meta columns after status and date', async () => {
		await mount( {
			columns: [
				{
					label: 'T',
					slot: 'thumb',
					render: () => <i className="t" />,
				},
				{
					label: 'M',
					render: () => <b className="m" />,
				},
			],
		} );

		const card = cardFor( 1 );
		expect( card.querySelector( '.plume-post-card__thumb-slot .t' ) ).not.toBeNull();
		const meta = card.querySelector( '.plume-post-card__meta' );
		expect( meta.textContent.startsWith( 'Published · ' ) ).toBe( true );
		expect( meta.querySelector( '.m' ) ).not.toBeNull();
		expect( meta.querySelector( '.t' ) ).toBeNull();
	} );

	it( 'shows the done panel inside the card after an apply', async () => {
		await mount( { afterApply: AFTER_APPLY } );

		await click( cardFor( 1 ).querySelector( 'button.button' ) );
		await click( container.querySelector( '.stub-apply' ) );

		const card = cardFor( 1 );
		expect( card.querySelector( '.stub-work-area' ) ).toBeNull();
		expect( card.querySelector( '.plume-work-row__done' ).textContent ).toContain(
			'Done it.'
		);
	} );

	it( 'opens a deep-linked post under the first tab even when initialTab hides it', async () => {
		await mount( { initialTab: 'todo', initialPostId: 2 } );

		expect(
			container.querySelector( '.plume-list-tabs .is-active' ).textContent
		).toBe( 'All' );
		expect( cardFor( 2 ).classList.contains( 'is-open' ) ).toBe( true );
		expect( cardFor( 2 ).querySelector( '.stub-work-area' ) ).not.toBeNull();
		// Same as the table: a deep link moves focus into the opened work area.
		expect( document.activeElement ).toBe(
			cardFor( 2 ).querySelector( '.plume-work-row__focus' )
		);
	} );

	it( 'says No posts found. for an empty view', async () => {
		await mount( {
			tabs: [ { id: 'none', label: 'None', filter: () => false } ],
		} );

		expect(
			container.querySelector( '.plume-post-cards__empty' ).textContent
		).toBe( 'No posts found.' );
	} );
} );
