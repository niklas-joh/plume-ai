/**
 * Unit tests for SeoApp — the AI SEO admin screen root component.
 *
 * @see src/seo/SeoApp.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import SeoApp from '../../src/seo/SeoApp';

jest.mock( 'lucide-react', () =>
	new Proxy( {}, { get: () => () => <span /> } )
);

// Props of the last PostListTable render (`mock` prefix: allowed in jest.mock).
let mockListProps = null;
jest.mock( '../../src/shared/PostListTable', () => ( props ) => {
	mockListProps = props;
	return <div data-testid="post-list-table" />;
} );

beforeAll( () => {
	global.window.plumeData = {
		isPaid: false,
		websiteUrl: 'https://wpaimind.com',
	};
} );

afterAll( () => {
	delete global.window.plumeData;
} );

describe( 'SeoApp', () => {
	let container;
	let root;

	beforeEach( () => {
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => {
			root.unmount();
		} );
		document.body.removeChild( container );
	} );

	it( 'renders the page header unconditionally regardless of isPaid', async () => {
		await act( async () => {
			root.render( <SeoApp /> );
		} );

		expect( container.querySelector( '.plume-page-header' ) ).not.toBeNull();
		expect( container.querySelector( '[data-testid="post-list-table"]' ) ).not.toBeNull();
	} );

	it( 'asks the list for the SEO status', async () => {
		await act( async () => {
			root.render( <SeoApp /> );
		} );

		expect( mockListProps.fields ).toEqual( [ 'plume_seo_status' ] );
	} );

	it( 'renders one h1 with the screen name', async () => {
		await act( async () => {
			root.render( <SeoApp /> );
		} );

		const headings = container.querySelectorAll( 'h1' );
		expect( headings ).toHaveLength( 1 );
		expect( headings[ 0 ].textContent ).toBe( 'SEO' );
	} );

	it( 'does not render a PRO badge in the header', async () => {
		await act( async () => {
			root.render( <SeoApp /> );
		} );

		expect( container.querySelector( '.plume-pro-badge' ) ).toBeNull();
		expect( container.textContent ).not.toContain( 'PRO' );
	} );

	it( 'does not render the locked plume-pro-gate placeholder', async () => {
		await act( async () => {
			root.render( <SeoApp /> );
		} );

		expect( container.querySelector( '.plume-pro-gate' ) ).toBeNull();
	} );

	describe( 'deep link and next steps', () => {
		afterEach( () => {
			window.history.replaceState( {}, '', '/' );
		} );

		it( 'opens the post named in the URL', async () => {
			window.history.replaceState(
				{},
				'',
				'/wp-admin/admin.php?page=plume-seo&post=2'
			);
			await act( async () => {
				root.render( <SeoApp /> );
			} );

			expect( mockListProps.initialPostId ).toBe( 2 );
		} );

		it.each( [
			[ '?page=plume-seo&filter=missing', 'missing' ],
			[ '?page=plume-seo&filter=partial', 'partial' ],
			[ '?page=plume-seo&filter=bogus', 'all' ],
			[ '?page=plume-seo', 'all' ],
		] )( 'opens %p on the %p tab', async ( search, tab ) => {
			window.history.replaceState(
				{},
				'',
				`/wp-admin/admin.php${ search }`
			);
			await act( async () => {
				root.render( <SeoApp /> );
			} );

			expect( mockListProps.initialTab ).toBe( tab );
		} );

		it( 'opens no post without a post arg', async () => {
			window.history.replaceState( {}, '', '/wp-admin/admin.php?page=plume-seo' );
			await act( async () => {
				root.render( <SeoApp /> );
			} );

			expect( mockListProps.initialPostId ).toBe( 0 );
		} );

		it( 'offers the next post with incomplete SEO and the featured-image screen', async () => {
			await act( async () => {
				root.render( <SeoApp /> );
			} );

			const { afterApply } = mockListProps;
			expect( afterApply.message ).toBe( 'SEO fields applied.' );
			expect( afterApply.related ).toEqual( {
				screen: 'images',
				label: 'Create featured image',
			} );
			expect( afterApply.needsWork( { plume_seo_status: null } ) ).toBe( true );
			const complete = {
				plume_seo_status: {
					meta_title: { status: 'filled' },
					og_description: { status: 'filled' },
					excerpt: { status: 'filled' },
					alt_text: { status: 'filled' },
				},
			};
			expect( afterApply.needsWork( complete ) ).toBe( false );
		} );
	} );
} );
