/**
 * The post list shared by the SEO and Images screens.
 *
 * @see src/shared/PostList.jsx
 */
import React from 'react';
import { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import PostList from '../../src/shared/PostList';
import { buildEditUrl } from '../../src/shared/flowLinks';
import mountRoot from './helpers/mountRoot';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

const ADMIN = 'https://example.test/wp-admin/';

const makePost = ( id, extra = {} ) => ( {
	id,
	title: { rendered: `Post ${ id }` },
	type: 'post',
	status: 'publish',
	// Distinct times, newest first in id order.
	modified: new Date( Date.UTC( 2026, 0, 31 ) - id * 60000 ).toISOString(),
	link: `https://example.com/${ id }/`,
	todo: true,
	...extra,
} );

const POSTS = [ makePost( 1 ), makePost( 3, { status: 'draft' } ) ];
const PAGES = [ makePost( 2, { type: 'page', title: { rendered: 'About' } } ) ];

const TABS = [
	{ id: 'all', label: 'All', filter: () => true },
	{ id: 'todo', label: 'To do', filter: ( p ) => p.todo },
];

const AFTER_APPLY = {
	message: 'Done it.',
	needsWork: ( p ) => p.todo,
	related: { screen: 'images', label: 'Related step' },
};

/**
 * Work-area stub: "Apply" marks the post as done and reports completion, as the
 * real work areas do after a successful apply.
 *
 * @param {Object}   props
 * @param {Object}   props.post     Post in the row.
 * @param {Function} props.onUpdate Row patch callback.
 * @param {Function} props.onDone   Completion callback.
 * @return {ReactElement} Stub markup.
 */
const WorkArea = ( { post, onUpdate, onDone } ) => (
	<div data-testid="work-area" data-id={ post.id }>
		<button
			type="button"
			onClick={ () => {
				onUpdate( { id: post.id, todo: false } );
				onDone();
			} }
		>
			Apply
		</button>
	</div>
);

const response = ( items, totalPages = 1 ) => ( {
	json: () => Promise.resolve( items ),
	headers: { get: () => String( totalPages ) },
} );

const serve = ( posts = POSTS, pages = PAGES ) =>
	apiFetch.mockImplementation( ( { path } ) =>
		Promise.resolve(
			response( path.startsWith( '/wp/v2/pages' ) ? pages : posts )
		)
	);

let container;
let root;

mountRoot( ( view ) => ( { container, root } = view ) );

beforeEach( () => {
	window.plumeData = {
		adminUrl: ADMIN,
		writeUrl: `${ ADMIN }admin.php?page=plume&plume_starter=write_post`,
		listTypes: [ 'posts', 'pages' ],
		flowUrls: { images: `${ ADMIN }admin.php?page=plume-images` },
	};
	apiFetch.mockReset();
	serve();
} );

afterEach( () => {
	delete window.plumeData;
} );

const mount = async ( props = {} ) => {
	await act( async () => {
		root.render(
			<PostList tabs={ TABS } WorkArea={ WorkArea } { ...props } />
		);
	} );
	await act( async () => {} );
};

const click = async ( el ) => {
	await act( async () => {
		el.click();
	} );
};

const all = ( selector ) =>
	Array.from( container.querySelectorAll( selector ) );
const button = ( name ) =>
	all( 'button' ).find(
		( b ) => ( b.getAttribute( 'aria-label' ) ?? b.textContent ) === name
	);
const link = ( name ) => all( 'a' ).find( ( a ) => a.textContent === name );
const rows = () => all( 'li' );
const rowFor = ( id ) =>
	rows().find( ( li ) =>
		li.querySelector( `a[href="https://example.com/${ id }/"]` )
	);
const openRow = ( id ) =>
	click( rowFor( id ).querySelector( 'button[aria-label^="Open "]' ) );
const status = () => container.querySelector( '[role="status"]' );
const searchBox = () => container.querySelector( 'input[type="search"]' );
const openWorkAreaId = () =>
	container
		.querySelector( '[data-testid="work-area"]' )
		?.getAttribute( 'data-id' );

const type = async ( input, value ) => {
	const setter = Object.getOwnPropertyDescriptor(
		window.HTMLInputElement.prototype,
		'value'
	).set;
	await act( async () => {
		setter.call( input, value );
		input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	} );
};

describe( 'PostList: what it asks WordPress for', () => {
	const paths = () => apiFetch.mock.calls.map( ( [ args ] ) => args.path );

	it( 'asks for posts and pages in every status, merged newest first', async () => {
		await mount();

		expect( paths() ).toHaveLength( 2 );
		paths().forEach( ( path ) =>
			expect( path ).toContain(
				'context=edit&status=publish,draft,pending,future,private'
			)
		);
		expect(
			rows().map( ( li ) =>
				li.querySelector( 'a' ).getAttribute( 'href' )
			)
		).toEqual( [
			'https://example.com/1/',
			'https://example.com/2/',
			'https://example.com/3/',
		] );
	} );

	it( 'never asks for a type the server left out', async () => {
		window.plumeData.listTypes = [ 'posts' ];
		await mount();

		expect( paths() ).toHaveLength( 1 );
		expect( paths()[ 0 ] ).toMatch( /^\/wp\/v2\/posts\?/ );
		expect( searchBox().getAttribute( 'aria-label' ) ).toBe(
			'Search posts'
		);
	} );

	it( 'asks only for the fields it reads, on every page, with no embed', async () => {
		apiFetch.mockImplementation( () =>
			Promise.resolve( response( [], 2 ) )
		);
		await mount( { fields: [ 'featured_media' ] } );

		expect( paths() ).toHaveLength( 4 ); // Two pages each of posts and pages.
		paths().forEach( ( path ) => {
			expect( path ).toContain(
				'&_fields=id,type,status,modified,link,title.rendered,featured_media&page='
			);
			expect( path ).not.toContain( '_embed' );
		} );
	} );

	it( 'shows what preparePosts returns', async () => {
		await mount( {
			preparePosts: async ( posts ) =>
				posts.map( ( p ) => ( {
					...p,
					title: { rendered: `Prepared ${ p.id }` },
				} ) ),
		} );

		expect( rowFor( 1 ).textContent ).toContain( 'Prepared 1' );
	} );

	it( 'draws the notice for the filter in view', async () => {
		await mount( {
			notice: ( { tab, posts } ) => (
				<p data-testid="notice">{ `${ tab }:${ posts.length }` }</p>
			),
		} );
		const notice = () =>
			container.querySelector( '[data-testid="notice"]' ).textContent;
		const total = POSTS.length + PAGES.length;

		expect( notice() ).toBe( `all:${ total }` );

		await click( button( 'To do' ) );

		expect( notice() ).toBe( `todo:${ total }` );
	} );

	it( 'says it is loading until the lists arrive', async () => {
		apiFetch.mockImplementation( () => new Promise( () => {} ) );
		await mount();

		expect( container.textContent ).toContain( 'Loading posts…' );
	} );
} );

describe( 'PostList: when a list cannot be loaded', () => {
	// With parse:false apiFetch rejects with the response itself.
	const refusal = () =>
		Promise.reject( {
			json: () =>
				Promise.resolve( { message: 'You may not list these.' } ),
		} );

	it( "shows the server's reason instead of half a list, and loads again", async () => {
		apiFetch.mockImplementation( ( { path } ) =>
			path.startsWith( '/wp/v2/pages' )
				? refusal()
				: Promise.resolve( response( POSTS ) )
		);
		await mount();

		const alert = container.querySelector( '[data-status="error"]' );
		expect( alert.textContent ).toContain( 'You may not list these.' );
		expect( rows() ).toHaveLength( 0 );

		serve();
		await click( button( 'Try again' ) );
		await act( async () => {} );

		expect( container.querySelector( '[data-status="error"]' ) ).toBeNull();
		expect( rows() ).toHaveLength( 3 );
		// Focus does not fall to the top of the page with the button gone.
		expect( container.contains( document.activeElement ) ).toBe( true );
	} );

	it( 'still opens a linked post once loading works', async () => {
		apiFetch.mockImplementation( refusal );
		await mount( { initialPostId: 3 } );
		serve();
		await click( button( 'Try again' ) );
		await act( async () => {} );

		expect( openWorkAreaId() ).toBe( '3' );
	} );
} );

describe( 'PostList: rows and filters', () => {
	it( 'links the title to the post and says what the row is', async () => {
		await mount();

		const title = rowFor( 1 ).querySelector( 'a' );
		expect( title.textContent ).toBe( 'Post 1' );
		expect( title.getAttribute( 'target' ) ).toBe( '_blank' );
		expect( title.getAttribute( 'rel' ) ).toBe( 'noopener noreferrer' );
		expect( rowFor( 3 ).textContent ).toContain( 'Draft · ' );
		expect( rowFor( 2 ).textContent ).toContain( 'Page · Published · ' );
		expect( rowFor( 1 ).textContent ).not.toContain( 'Page · ' );
	} );

	it( 'shows a title with entities as text, and never runs markup in it', async () => {
		serve(
			[
				makePost( 1, {
					title: {
						rendered:
							'Writer&#8217;s &amp; reader&#8217;s guide<img src=x onerror="window.hit=1">',
					},
				} ),
			],
			[]
		);
		await mount();

		expect( rowFor( 1 ).querySelector( 'a' ).textContent ).toBe(
			'Writer’s & reader’s guide'
		);
		expect( rowFor( 1 ).querySelector( '[onerror]' ) ).toBeNull();
		expect( button( 'Open Writer’s & reader’s guide' ) ).toBeDefined();
	} );

	it( 'names the post in the Open button and ties it to the work area', async () => {
		await mount();

		const open = button( 'Open Post 1' );
		expect( open.textContent ).toBe( 'Open' );
		expect( open.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
		expect( open.hasAttribute( 'aria-controls' ) ).toBe( false );

		await click( open );

		const close = button( 'Close Post 1' );
		expect( close.getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		const region = rowFor( 1 ).querySelector( '[role="region"]' );
		expect( close.getAttribute( 'aria-controls' ) ).toBe( region.id );
		expect( region.getAttribute( 'aria-label' ) ).toBe( 'Post 1' );
		expect( openWorkAreaId() ).toBe( '1' );

		const edit = rowFor( 1 ).querySelector(
			`a[href="${ buildEditUrl( 1 ) }"]`
		);
		expect( edit.textContent ).toContain( 'Edit post' );
		expect( edit.textContent ).toContain( '(opens in a new tab)' );
		expect(
			rowFor( 2 ).querySelector( `a[href="${ buildEditUrl( 2 ) }"]` )
		).toBeNull();
	} );

	it( 'puts thumbnail columns beside the title and the rest on the status line', async () => {
		await mount( {
			columns: [
				{ label: 'T', slot: 'thumb', render: () => <i /> },
				{ label: 'M', render: () => <b /> },
			],
		} );

		const row = rowFor( 1 );
		const meta = row.querySelector( 'b' ).parentElement;
		expect( meta.textContent ).toContain( 'Published · ' );
		expect( meta.querySelector( 'i' ) ).toBeNull();
		expect( row.querySelector( 'i' ) ).not.toBeNull();
	} );

	it( 'says which filter is pressed, in a named group', async () => {
		await mount( { initialTab: 'todo' } );

		const group = container.querySelector( '[role="group"]' );
		expect( group.getAttribute( 'aria-label' ) ).toBe( 'Filter posts' );
		const pressed = () =>
			Array.from( group.querySelectorAll( 'button' ) ).map( ( b ) => [
				b.textContent,
				b.getAttribute( 'aria-pressed' ),
			] );
		expect( pressed() ).toEqual( [
			[ 'All', 'false' ],
			[ 'To do', 'true' ],
		] );

		await click( button( 'All' ) );
		expect( pressed() ).toEqual( [
			[ 'All', 'true' ],
			[ 'To do', 'false' ],
		] );
	} );

	it( 'opens on the first filter when the one asked for is unknown', async () => {
		await mount( { initialTab: 'nope' } );

		expect( button( 'All' ).getAttribute( 'aria-pressed' ) ).toBe( 'true' );
	} );

	it( 'pages a long list, counting posts and pages', async () => {
		serve(
			Array.from( { length: 25 }, ( _, i ) => makePost( i + 1 ) ),
			[]
		);
		await mount();

		expect( rows() ).toHaveLength( 20 );
		expect( container.textContent ).toContain(
			'Showing 20 of 25 posts and pages'
		);
		expect( button( 'Previous' ).getAttribute( 'aria-disabled' ) ).toBe(
			'true'
		);

		await click( button( 'Next' ) );
		expect( rows() ).toHaveLength( 5 );
		expect( button( 'Next' ).getAttribute( 'aria-disabled' ) ).toBe(
			'true'
		);
		await click( button( 'Previous' ) );
		expect( rows() ).toHaveLength( 20 );
	} );

	it( 'counts posts only for someone who cannot list pages', async () => {
		window.plumeData.listTypes = [ 'posts' ];
		serve( Array.from( { length: 25 }, ( _, i ) => makePost( i + 1 ) ) );
		await mount();

		expect( container.textContent ).toContain( 'Showing 20 of 25 posts' );
		expect( container.textContent ).not.toContain( 'pages' );
	} );

	it( 'keeps the open row listed when it leaves the filter', async () => {
		// Saves part of the work and stays open, as saving one SEO field does.
		const SavesOne = ( { post, onUpdate } ) => (
			<button
				type="button"
				data-testid="work-area"
				data-id={ post.id }
				onClick={ () => onUpdate( { id: post.id, todo: false } ) }
			>
				Save one
			</button>
		);
		await mount( { initialTab: 'todo', WorkArea: SavesOne } );
		await openRow( 1 );
		await click( button( 'Save one' ) );

		expect( openWorkAreaId() ).toBe( '1' );

		await click( button( 'Close Post 1' ) );

		expect( rowFor( 1 ) ).toBeUndefined();
	} );
} );

describe( 'PostList: nothing to show', () => {
	it( 'offers to write a post to someone with none', async () => {
		serve( [], [] );
		await mount();

		expect( container.textContent ).toContain(
			'You have no posts you can edit yet.'
		);
		expect( link( 'Write a post' ).getAttribute( 'href' ) ).toBe(
			window.plumeData.writeUrl
		);
		expect( searchBox() ).toBeNull();
	} );

	it( 'offers to clear a search that matches nothing', async () => {
		await mount();
		await type( searchBox(), 'zzz' );

		expect( container.textContent ).toContain(
			'Nothing matches your search.'
		);
		await click( button( 'Clear search' ) );
		expect( searchBox().value ).toBe( '' );
		expect( rows() ).toHaveLength( 3 );
	} );

	it( 'offers everything when a filter matches nothing', async () => {
		await mount( {
			tabs: [
				TABS[ 0 ],
				{ id: 'none', label: 'None', filter: () => false },
			],
			initialTab: 'none',
		} );

		expect( container.textContent ).toContain( 'Nothing to show here.' );
		await click( button( 'Show all' ) );
		expect( rows() ).toHaveLength( 3 );
	} );
} );

describe( 'PostList: deep links and next steps', () => {
	// 25 posts, so ids 21 to 25 sit on list page 2. Post 2 needs no work.
	const MANY = Array.from( { length: 25 }, ( _, i ) =>
		makePost( i + 1, {
			todo: i !== 1,
			...( i === 2
				? { title: { rendered: 'Writer&#8217;s guide' } }
				: {} ),
		} )
	);

	beforeEach( () => serve( MANY, [] ) );

	const apply = async () => {
		const applyButton = button( 'Apply' );
		applyButton.focus();
		await click( applyButton );
	};
	const next = () => button( 'Next post that needs this' );
	const donePanel = () =>
		container.querySelector( '[role="group"][aria-label="Next steps"]' );
	const region = () => container.querySelector( '[role="region"]' );

	const mountWithSteps = ( props = {} ) =>
		mount( { afterApply: AFTER_APPLY, ...props } );

	it( 'opens a linked post on its list page and focuses its work area', async () => {
		await mountWithSteps( { initialPostId: 22 } );

		expect( openWorkAreaId() ).toBe( '22' );
		expect( rowFor( 1 ) ).toBeUndefined();
		expect( document.activeElement ).toBe( region() );
	} );

	it( 'opens a linked post under the first filter even when another was asked for', async () => {
		serve( [ makePost( 1 ), makePost( 2, { todo: false } ) ], [] );
		await mountWithSteps( { initialTab: 'todo', initialPostId: 2 } );

		expect( button( 'All' ).getAttribute( 'aria-pressed' ) ).toBe( 'true' );
		expect( openWorkAreaId() ).toBe( '2' );
	} );

	it( 'says so once when a linked post is not in the list', async () => {
		await mountWithSteps( { initialPostId: 999 } );

		const message = 'The linked post could not be found in this list.';
		const notice = container.querySelector( '[data-status="warning"]' );
		expect( notice.textContent ).toBe( message );
		expect( status().textContent ).toBe( message );
		expect( region() ).toBeNull();
	} );

	it( 'announces an apply through the same, initially empty status region', async () => {
		await mountWithSteps();
		const announcer = status();
		expect( announcer.textContent ).toBe( '' );
		expect( announcer.getAttribute( 'aria-live' ) ).toBe( 'polite' );

		await openRow( 1 );
		await apply();
		expect( status() ).toBe( announcer );
		expect( announcer.textContent ).toBe( 'Done it.' );

		await click( next() );
		expect( status() ).toBe( announcer );
		expect( announcer.textContent ).toBe( '' );
	} );

	it( 'turns the finished row into next steps and focuses the first', async () => {
		await mountWithSteps();
		await openRow( 1 );
		await apply();

		expect( openWorkAreaId() ).toBeUndefined();
		expect( rowFor( 1 ).textContent ).toContain( 'Done it.' );
		expect( link( 'Related step' ).getAttribute( 'href' ) ).toBe(
			`${ ADMIN }admin.php?page=plume-images&post=1`
		);
		expect(
			all( 'a' )
				.find( ( a ) => a.textContent.startsWith( 'Open in editor' ) )
				.getAttribute( 'href' )
		).toBe( buildEditUrl( 1 ) );
		expect( document.activeElement ).toBe( next() );
	} );

	it( 'focuses the first link when no other post needs the work', async () => {
		await mountWithSteps( {
			afterApply: { ...AFTER_APPLY, needsWork: () => false },
		} );
		await openRow( 1 );
		await apply();

		expect( rowFor( 1 ).textContent ).toContain(
			'Done it. No other post in this view needs this.'
		);
		expect( next() ).toBeUndefined();
		expect( document.activeElement ).toBe(
			donePanel().querySelector( 'a' )
		);
	} );

	it( 'opens the next post that needs the work, skipping the rest', async () => {
		await mountWithSteps();
		await openRow( 1 );
		await apply();
		await click( next() );

		// Post 2 needs no work, so post 3 opens.
		expect( openWorkAreaId() ).toBe( '3' );
		expect( donePanel() ).toBeNull();
		expect( document.activeElement ).toBe( region() );
		expect( region().getAttribute( 'aria-label' ) ).toBe(
			'Writer’s guide'
		);
	} );

	it( 'opens the right page when the finished post left the filter at a page boundary', async () => {
		await mountWithSteps();
		await click( button( 'To do' ) );

		// "To do" lists 24 posts (not post 2); post 21 is the last row of page 1.
		await openRow( 21 );
		await apply();
		await click( next() );

		// Post 21 left the filter, so post 22 moved up to the last row of page 1.
		expect( openWorkAreaId() ).toBe( '22' );
	} );

	it( 'keeps the finished row while it no longer matches the filter', async () => {
		await mountWithSteps();
		await click( button( 'To do' ) );
		await openRow( 1 );
		await apply();

		expect( rowFor( 1 ) ).toBeDefined();
		expect( donePanel() ).not.toBeNull();
	} );

	it( 'goes back a page when the last post on it has been finished', async () => {
		serve(
			Array.from( { length: 21 }, ( _, i ) => makePost( i + 1 ) ),
			[]
		);
		await mountWithSteps();
		await click( button( 'To do' ) );
		await click( button( 'Next' ) );
		await openRow( 21 );
		await apply();
		// Opening another row lets the finished one go.
		expect( rowFor( 21 ) ).toBeDefined();
		await type( searchBox(), 'Post' );

		expect( rows() ).toHaveLength( 20 );
	} );

	it( 'does not offer Next on the extra page a finished row is left on', async () => {
		serve(
			Array.from( { length: 41 }, ( _, i ) => makePost( i + 1 ) ),
			[]
		);
		await mountWithSteps();
		await click( button( 'To do' ) );
		await click( button( 'Next' ) );
		await click( button( 'Next' ) );
		await openRow( 41 );
		await apply();

		// Two full pages are left, and the finished row sits on a third.
		expect( rowFor( 41 ) ).toBeDefined();
		expect( button( 'Next' ).getAttribute( 'aria-disabled' ) ).toBe(
			'true'
		);
	} );

	it( 'removes the next steps and clears the status on filter change and search', async () => {
		await mountWithSteps();
		await openRow( 1 );
		await apply();
		await click( button( 'To do' ) );

		expect( donePanel() ).toBeNull();
		expect( status().textContent ).toBe( '' );

		await openRow( 3 );
		await apply();
		expect( status().textContent ).toBe( 'Done it.' );

		await type( searchBox(), 'Post' );
		expect( donePanel() ).toBeNull();
		expect( status().textContent ).toBe( '' );
	} );

	it( 'just closes the row when no next steps are configured', async () => {
		await mount();
		await openRow( 1 );
		await apply();

		expect( openWorkAreaId() ).toBeUndefined();
		expect( donePanel() ).toBeNull();
		expect( status().textContent ).toBe( '' );
	} );
} );
