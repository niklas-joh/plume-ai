/**
 * PostListTable column widths: set in CSS through header classes, never as
 * inline styles. Kept apart from PostListTable.test.jsx so it covers only the
 * header markup.
 *
 * @see src/shared/PostListTable.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import PostListTable from '../../src/shared/PostListTable';

const fs = require( 'fs' );
const path = require( 'path' );

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

jest.mock( 'dompurify', () => ( {
	sanitize: ( html ) => html,
} ) );

const StubWorkArea = () => <div className="stub-work-area" />;

const STUB_TABS = [ { id: 'all', label: 'All Posts', filter: () => true } ];

const COLUMNS = [
	{
		label: 'X',
		className: 'plume-post-list__col--x',
		render: () => <span>x</span>,
	},
];

describe( 'PostListTable column widths', () => {
	let container;
	let root;

	beforeEach( () => {
		const apiFetch = require( '@wordpress/api-fetch' );
		const post = {
			id: 1,
			title: { rendered: 'Hello' },
			type: 'post',
			status: 'publish',
			modified: '2026-01-02T10:00:00',
			link: 'https://example.com/hello/',
		};
		// One post from /wp/v2/posts, none from /wp/v2/pages.
		apiFetch.mockImplementation( ( { path: route } ) =>
			Promise.resolve( {
				json: () =>
					Promise.resolve(
						route && route.includes( '/wp/v2/posts' ) ? [ post ] : []
					),
				headers: { get: () => '1' },
			} )
		);

		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
	} );

	it( 'puts no inline style on any header cell', async () => {
		await act( async () => {
			root.render(
				<PostListTable
					tabs={ STUB_TABS }
					WorkArea={ StubWorkArea }
					columns={ COLUMNS }
				/>
			);
		} );

		const headers = container.querySelectorAll( 'thead th' );
		expect( headers.length ).toBe( 5 );
		headers.forEach( ( th ) => {
			expect( th.hasAttribute( 'style' ) ).toBe( false );
		} );
	} );

	it( 'gives the fixed and consumer columns their width classes', async () => {
		await act( async () => {
			root.render(
				<PostListTable
					tabs={ STUB_TABS }
					WorkArea={ StubWorkArea }
					columns={ COLUMNS }
				/>
			);
		} );

		[
			'plume-post-list__col--type',
			'plume-post-list__col--updated',
			'plume-post-list__col--actions',
			'plume-post-list__col--x',
		].forEach( ( cls ) => {
			expect( container.querySelector( `thead th.${ cls }` ) ).not.toBeNull();
		} );
	} );

	describe( 'widths in CSS', () => {
		const read = ( ...parts ) =>
			fs.readFileSync(
				path.resolve( __dirname, '../../src', ...parts ),
				'utf8'
			);

		it.each( [
			[ [ 'shared', 'shared.css' ], 'type', 70 ],
			[ [ 'shared', 'shared.css' ], 'updated', 90 ],
			[ [ 'shared', 'shared.css' ], 'actions', 120 ],
			[ [ 'seo', 'seo.css' ], 'post-status', 100 ],
			[ [ 'seo', 'seo.css' ], 'seo-status', 130 ],
			[ [ 'images', 'images.css' ], 'featured-image', 180 ],
		] )( '%j sets the %s column width', ( file, col, px ) => {
			const css = read( ...file );
			expect( css ).toMatch(
				new RegExp(
					`\\.plume-post-list__col--${ col } \\{\\s*width: ${ px }px;`
				)
			);
		} );

		it.each( [
			[ [ 'seo', 'SeoApp.jsx' ], 'post-status' ],
			[ [ 'seo', 'SeoApp.jsx' ], 'seo-status' ],
			[ [ 'images', 'ImagesApp.jsx' ], 'featured-image' ],
		] )( '%j names the %s column class', ( file, col ) => {
			const src = read( ...file );
			expect( src ).toContain( `'plume-post-list__col--${ col }'` );
			expect( src ).not.toMatch( /\bwidth:\s*\d+,/ );
		} );
	} );
} );
