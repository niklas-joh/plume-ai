/**
 * Unit tests for PostListTable — the shared tabbed post list component.
 *
 * @see src/shared/PostListTable.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import PostListTable from '../../src/shared/PostListTable';

// @wordpress/element re-exports React hooks. Mock it to forward to React so
// useState/useEffect are available in the jsdom environment without needing the
// full WordPress build pipeline.
jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

// DOMPurify is used to sanitise post title HTML in PostRow (PostListTable.jsx
// line 267). In jsdom there is no real DOM sanitiser, so return the input as-is.
jest.mock( 'dompurify', () => ( {
	sanitize: ( html ) => html,
} ) );

/** Minimal WorkArea stub used as the expandable row component. */
const StubWorkArea = () => <div className="stub-work-area" />;

/** Tab definitions that mirror the real SEO_TABS shape. */
const STUB_TABS = [
	{ id: 'all', label: 'All Posts', filter: () => true },
	{ id: 'published', label: 'Published', filter: ( p ) => p.status === 'publish' },
];

/** Sample posts returned by the mocked apiFetch. */
const FIXTURE_POSTS = [
	{
		id: 1,
		title: { rendered: 'Hello World' },
		type: 'post',
		status: 'publish',
		// Fixed, distinct timestamps: the table sorts by `modified` (newest first),
		// so two `new Date()` calls a millisecond apart made the row order flaky.
		modified: '2026-01-02T10:00:00',
		plume_seo_status: null,
		link: 'https://example.com/hello-world/',
	},
	{
		id: 2,
		title: { rendered: 'About Page' },
		type: 'page',
		status: 'publish',
		modified: '2026-01-01T10:00:00',
		plume_seo_status: null,
		link: 'https://example.com/about/',
	},
];

describe( 'PostListTable', () => {
	let container;
	let root;

	beforeEach( () => {
		// PostListTable fetches /wp/v2/posts and /wp/v2/pages using apiFetch with
		// parse:false, so the mock must return a Response-like object that exposes
		// .json() and .headers.get() (PostListTable.jsx lines 45–53).
		const makeResponse = ( data ) => ( {
			json: () => Promise.resolve( data ),
			headers: { get: () => '1' }, // X-WP-TotalPages = 1
		} );

		const apiFetch = require( '@wordpress/api-fetch' );
		apiFetch.mockImplementation( ( { path } ) => {
			if ( path && path.includes( '/wp/v2/posts' ) ) {
				return Promise.resolve( makeResponse( FIXTURE_POSTS.filter( ( p ) => p.type === 'post' ) ) );
			}
			if ( path && path.includes( '/wp/v2/pages' ) ) {
				return Promise.resolve( makeResponse( FIXTURE_POSTS.filter( ( p ) => p.type === 'page' ) ) );
			}
			return Promise.resolve( makeResponse( [] ) );
		} );

		container = document.createElement( 'div' );
		document.body.appendChild( container );
		// React 18 createRoot — avoids the deprecated ReactDOM.render warning.
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => {
			root.unmount();
		} );
		document.body.removeChild( container );
	} );

	it( 'renders a table element after posts load', async () => {
		await act( async () => {
			root.render( <PostListTable tabs={ STUB_TABS } WorkArea={ StubWorkArea } /> );
		} );

		// PostListTable renders .plume-list-loading while fetching (line 125).
		// After the mocked fetch resolves, it renders a <table> (line 156).
		const table = container.querySelector( 'table.wp-list-table' );
		expect( table ).not.toBeNull();
	} );

	it( 'renders a tab button for each entry in the tabs prop', async () => {
		await act( async () => {
			root.render( <PostListTable tabs={ STUB_TABS } WorkArea={ StubWorkArea } /> );
		} );

		// Tab buttons are rendered in .plume-list-tabs (PostListTable.jsx line 134).
		const tabButtons = container.querySelectorAll( '.plume-list-tabs .plume-tab' );
		expect( tabButtons.length ).toBe( STUB_TABS.length );

		const labels = Array.from( tabButtons ).map( ( btn ) => btn.textContent );
		expect( labels ).toContain( 'All Posts' );
		expect( labels ).toContain( 'Published' );
	} );

	it( 'renders a row for each post after data loads', async () => {
		await act( async () => {
			root.render( <PostListTable tabs={ STUB_TABS } WorkArea={ StubWorkArea } /> );
		} );

		// Each post becomes a <tr> inside <tbody> (PostListTable.jsx line 188).
		// The fixture has 2 posts (1 post + 1 page), merged in fetchAll.
		const rows = container.querySelectorAll( 'tbody tr' );
		expect( rows.length ).toBeGreaterThanOrEqual( FIXTURE_POSTS.length );
	} );

	it( 'includes draft posts in the all-posts view', async () => {
		const apiFetch = require( '@wordpress/api-fetch' );
		const draftPost = {
			id: 3,
			title: { rendered: 'Draft Post' },
			type: 'post',
			status: 'draft',
			modified: new Date().toISOString(),
			plume_seo_status: null,
		};
		const makeResponse = ( data ) => ( {
			json: () => Promise.resolve( data ),
			headers: { get: () => '1' },
		} );
		apiFetch.mockImplementation( ( { path } ) => {
			if ( path && path.includes( '/wp/v2/posts' ) ) {
				return Promise.resolve(
					makeResponse( [
						...FIXTURE_POSTS.filter( ( p ) => p.type === 'post' ),
						draftPost,
					] )
				);
			}
			if ( path && path.includes( '/wp/v2/pages' ) ) {
				return Promise.resolve(
					makeResponse( FIXTURE_POSTS.filter( ( p ) => p.type === 'page' ) )
				);
			}
			return Promise.resolve( makeResponse( [] ) );
		} );

		await act( async () => {
			root.render( <PostListTable tabs={ STUB_TABS } WorkArea={ StubWorkArea } /> );
		} );

		// All three posts (2 fixture + 1 draft) should appear under the "All Posts" tab.
		const rows = container.querySelectorAll( 'tbody tr' );
		expect( rows.length ).toBeGreaterThanOrEqual( 3 );

		// Verify the fetch path requests all statuses so drafts are not filtered server-side.
		const calls = apiFetch.mock.calls;
		const postFetchPath = calls.find( ( [ args ] ) =>
			args.path && args.path.includes( '/wp/v2/posts' )
		)?.[ 0 ]?.path ?? '';
		expect( postFetchPath ).toContain( 'status=publish,draft,pending,future,private' );
	} );

	it( 'asks only for the fields it reads, on every page, with no embed', async () => {
		const apiFetch = require( '@wordpress/api-fetch' );
		apiFetch.mockClear();
		apiFetch.mockImplementation( () =>
			Promise.resolve( {
				json: () => Promise.resolve( [] ),
				headers: { get: () => '2' },
			} )
		);

		await act( async () => {
			root.render(
				<PostListTable
					tabs={ STUB_TABS }
					WorkArea={ StubWorkArea }
					fields={ [ 'featured_media' ] }
				/>
			);
		} );

		const paths = apiFetch.mock.calls.map( ( [ args ] ) => args.path );
		expect( paths ).toHaveLength( 4 ); // Two pages each of posts and pages.
		paths.forEach( ( path ) => {
			expect( path ).toContain(
				'&_fields=id,type,status,modified,link,title.rendered,featured_media&page='
			);
			expect( path ).not.toContain( '_embed' );
		} );
	} );

	it( 'shows what preparePosts returns', async () => {
		const preparePosts = jest.fn( async ( posts ) =>
			posts.map( ( p ) => ( { ...p, type: `prepared-${ p.id }` } ) )
		);

		await act( async () => {
			root.render(
				<PostListTable
					tabs={ STUB_TABS }
					WorkArea={ StubWorkArea }
					preparePosts={ preparePosts }
				/>
			);
		} );

		expect( preparePosts ).toHaveBeenCalledTimes( 1 );
		expect( container.textContent ).toContain( 'prepared-1' );
		expect( container.textContent ).toContain( 'prepared-2' );
	} );

	it( 'renders the post title as a link to the live post', async () => {
		await act( async () => {
			root.render( <PostListTable tabs={ STUB_TABS } WorkArea={ StubWorkArea } /> );
		} );

		// Title cell wraps the sanitised title in an <a> (PostListTable.jsx PostRow).
		const link = container.querySelector( 'tbody tr td a' );
		expect( link ).not.toBeNull();
		expect( link.getAttribute( 'href' ) ).toBe( FIXTURE_POSTS[ 0 ].link );
		expect( link.getAttribute( 'target' ) ).toBe( '_blank' );
		expect( link.getAttribute( 'rel' ) ).toBe( 'noopener noreferrer' );
	} );

	it( 'opens on the tab named by initialTab', async () => {
		await act( async () => {
			root.render(
				<PostListTable
					tabs={ STUB_TABS }
					WorkArea={ StubWorkArea }
					initialTab="published"
				/>
			);
		} );

		const active = container.querySelector( '.plume-list-tabs .is-active' );
		expect( active.textContent ).toBe( 'Published' );
	} );

	it( 'falls back to the first tab for an unknown initialTab', async () => {
		await act( async () => {
			root.render(
				<PostListTable
					tabs={ STUB_TABS }
					WorkArea={ StubWorkArea }
					initialTab="nope"
				/>
			);
		} );

		const active = container.querySelector( '.plume-list-tabs .is-active' );
		expect( active.textContent ).toBe( 'All Posts' );
	} );

	// Pins the table layout so the cards layout cannot change it.
	it( 'keeps the table markup unchanged', async () => {
		await act( async () => {
			root.render( <PostListTable tabs={ STUB_TABS } WorkArea={ StubWorkArea } /> );
		} );

		expect( container.innerHTML ).toMatchSnapshot();
	} );

	it( 'keeps the table markup unchanged with the first row expanded', async () => {
		await act( async () => {
			root.render( <PostListTable tabs={ STUB_TABS } WorkArea={ StubWorkArea } /> );
		} );
		await act( async () => {
			container.querySelector( 'tbody .button-small' ).click();
		} );

		expect( container.innerHTML ).toMatchSnapshot();
	} );

	it( 'renders the search input', async () => {
		await act( async () => {
			root.render( <PostListTable tabs={ STUB_TABS } WorkArea={ StubWorkArea } /> );
		} );

		// .plume-list-search is the <input type="search"> (PostListTable.jsx line 147).
		const searchInput = container.querySelector( '.plume-list-search' );
		expect( searchInput ).not.toBeNull();
		expect( searchInput.getAttribute( 'type' ) ).toBe( 'search' );
	} );
} );

describe( 'PostListTable — deep links and next steps', () => {
	let container;
	let root;

	/**
	 * Work-area stub: "Apply" marks the post as done (todo: false) and reports
	 * completion, as SeoWorkArea / ImagesWorkArea do after a successful apply.
	 *
	 * @param {Object}   props
	 * @param {Object}   props.post     Post in the row.
	 * @param {Function} props.onUpdate Row patch callback.
	 * @param {Function} props.onDone   Completion callback.
	 * @return {ReactElement} Stub markup.
	 */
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
		related: { screen: 'images', label: 'Related step' },
	};

	// 25 posts, newest first in id order, so ids 21–25 sit on list page 2.
	// Post 2 needs no work; post 3's title carries an entity.
	const POSTS = Array.from( { length: 25 }, ( _, i ) => {
		const id = i + 1;
		return {
			id,
			title: {
				rendered: 3 === id ? 'Writer&#8217;s guide' : `Post ${ id }`,
			},
			type: 'post',
			status: 'publish',
			modified: new Date( Date.UTC( 2026, 0, 31 ) - id * 60000 ).toISOString(),
			todo: 2 !== id,
			link: `https://example.com/${ id }/`,
		};
	} );

	const flush = () => act( async () => {} );

	const mount = async ( props = {} ) => {
		await act( async () => {
			root.render(
				<PostListTable
					tabs={ TABS }
					WorkArea={ ApplyWorkArea }
					afterApply={ AFTER_APPLY }
					{ ...props }
				/>
			);
		} );
		await flush();
	};

	const rowFor = ( id ) =>
		Array.from( container.querySelectorAll( 'tbody tr' ) ).find(
			( tr ) =>
				tr.querySelector( '.plume-post-title-link' )?.getAttribute( 'href' ) ===
				`https://example.com/${ id }/`
		);

	const click = async ( el ) => {
		await act( async () => {
			el.click();
		} );
	};

	const expandRow = ( id ) => click( rowFor( id ).querySelector( '.button-small' ) );

	const apply = async () => {
		const button = container.querySelector( '.stub-apply' );
		button.focus();
		await click( button );
	};

	const buttonByText = ( text ) =>
		Array.from( container.querySelectorAll( 'button' ) ).find(
			( b ) => b.textContent === text
		);

	const status = () => container.querySelector( '[role="status"]' );
	const openWorkAreaId = () =>
		container.querySelector( '.stub-work-area' )?.getAttribute( 'data-id' );

	beforeEach( () => {
		window.plumeData = {
			adminUrl: 'https://example.test/wp-admin/',
			flowUrls: {
				seo: 'https://example.test/wp-admin/admin.php?page=plume-seo',
				images: 'https://example.test/wp-admin/admin.php?page=plume-images',
			},
		};
		const makeResponse = ( data ) => ( {
			json: () => Promise.resolve( data ),
			headers: { get: () => '1' },
		} );
		const apiFetch = require( '@wordpress/api-fetch' );
		apiFetch.mockImplementation( ( { path } ) =>
			Promise.resolve(
				makeResponse( path.includes( '/wp/v2/posts' ) ? POSTS : [] )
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

	it( 'opens a deep-linked post on its list page and focuses its work area', async () => {
		await mount( { initialPostId: 22 } );

		expect( openWorkAreaId() ).toBe( '22' );
		expect( rowFor( 1 ) ).toBeUndefined();
		expect( document.activeElement ).toBe(
			container.querySelector( '.plume-work-row__focus' )
		);
	} );

	it( 'says so when a deep-linked post is not in the list', async () => {
		await mount( { initialPostId: 999 } );

		const notice = container.querySelector( '.plume-list-notice' );
		expect( notice.textContent ).toBe(
			'The linked post could not be found in this list.'
		);
		expect( notice.hasAttribute( 'role' ) ).toBe( false );
		expect( status().textContent ).toBe(
			'The linked post could not be found in this list.'
		);
		expect( container.querySelector( '.plume-work-row' ) ).toBeNull();
	} );

	it( 'announces an apply through the same, initially empty status region', async () => {
		await mount();
		const region = status();
		expect( region.textContent ).toBe( '' );
		expect( region.getAttribute( 'aria-live' ) ).toBe( 'polite' );

		await expandRow( 1 );
		await apply();
		expect( status() ).toBe( region );
		expect( region.textContent ).toBe( 'Done it.' );

		await click( buttonByText( 'Next post that needs this' ) );
		expect( status() ).toBe( region );
		expect( region.textContent ).toBe( '' );
	} );

	it( 'turns the finished row into a done panel with next steps', async () => {
		await mount();
		await expandRow( 1 );
		await apply();

		const done = container.querySelector( '.plume-work-row--done' );
		expect( done.textContent ).toContain( 'Done it.' );
		expect( container.querySelector( '.stub-work-area' ) ).toBeNull();

		const links = Object.fromEntries(
			Array.from( done.querySelectorAll( 'a' ) ).map( ( a ) => [
				a.firstChild.textContent,
				a.getAttribute( 'href' ),
			] )
		);
		expect( links ).toEqual( {
			'Related step':
				'https://example.test/wp-admin/admin.php?page=plume-images&post=1',
			'Open in editor':
				'https://example.test/wp-admin/post.php?post=1&action=edit',
		} );
	} );

	it( 'moves focus to the next-post action after an apply', async () => {
		await mount();
		await expandRow( 1 );
		await apply();

		const active = document.activeElement;
		expect( active ).not.toBe( document.body );
		expect(
			container.querySelector( '.plume-work-row--done' ).contains( active )
		).toBe( true );
		expect( active.textContent ).toBe( 'Next post that needs this' );
	} );

	it( 'moves focus to the first link when no other post needs the work', async () => {
		await mount( {
			afterApply: { ...AFTER_APPLY, needsWork: () => false },
		} );
		await expandRow( 1 );
		await apply();

		const done = container.querySelector( '.plume-work-row--done' );
		expect( done.textContent ).toContain(
			'Done it. No other post in this view needs this.'
		);
		expect( buttonByText( 'Next post that needs this' ) ).toBeUndefined();
		expect( document.activeElement ).toBe( done.querySelector( 'a' ) );
	} );

	it( 'opens the next post that needs the work, skipping the rest', async () => {
		await mount();
		await expandRow( 1 );
		await apply();
		await click( buttonByText( 'Next post that needs this' ) );

		// Post 2 needs no work, so post 3 opens.
		expect( openWorkAreaId() ).toBe( '3' );
		expect( container.querySelector( '.plume-work-row--done' ) ).toBeNull();
		const region = container.querySelector( '.plume-work-row__focus' );
		expect( document.activeElement ).toBe( region );
		expect( region.getAttribute( 'role' ) ).toBe( 'region' );
		expect( region.getAttribute( 'aria-label' ) ).toBe( 'Writer’s guide' );
	} );

	it( 'opens the right page when the finished post left the filter at a page boundary', async () => {
		await mount();
		await click( buttonByText( 'To do' ) );

		// "To do" lists 24 posts (not post 2); post 21 is the last row of page 1.
		await expandRow( 21 );
		await apply();
		await click( buttonByText( 'Next post that needs this' ) );

		// Post 21 left the filter, so post 22 moved up to the last row of page 1.
		expect( openWorkAreaId() ).toBe( '22' );
	} );

	it( 'keeps the done row while the finished post no longer matches the tab', async () => {
		await mount();
		await click( buttonByText( 'To do' ) );
		await expandRow( 1 );
		await apply();

		expect( rowFor( 1 ) ).toBeDefined();
		expect( container.querySelector( '.plume-work-row--done' ) ).not.toBeNull();
	} );

	it( 'removes the done panel and clears the status on tab change and search', async () => {
		await mount();
		await expandRow( 1 );
		await apply();
		await click( buttonByText( 'To do' ) );

		expect( container.querySelector( '.plume-work-row--done' ) ).toBeNull();
		expect( status().textContent ).toBe( '' );

		await expandRow( 3 );
		await apply();
		expect( status().textContent ).toBe( 'Done it.' );

		const input = container.querySelector( '.plume-list-search' );
		const setter = Object.getOwnPropertyDescriptor(
			window.HTMLInputElement.prototype,
			'value'
		).set;
		await act( async () => {
			setter.call( input, 'Post' );
			input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
		expect( container.querySelector( '.plume-work-row--done' ) ).toBeNull();
		expect( status().textContent ).toBe( '' );
	} );

	it( 'just closes the row when no next steps are configured', async () => {
		await mount( { afterApply: undefined } );
		await expandRow( 1 );
		await apply();

		expect( container.querySelector( '.plume-work-row' ) ).toBeNull();
		expect( status().textContent ).toBe( '' );
	} );
} );
