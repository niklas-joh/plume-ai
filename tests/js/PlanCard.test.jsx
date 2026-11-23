/**
 * Unit tests for PlanCard's status options.
 *
 * The publish option must only be offered to users the server would actually
 * let publish — a Contributor holds edit_posts but not publish_posts, so
 * offering them "Published" would only produce a 403 on confirmation.
 *
 * @see src/admin/components/Chat/PlanCard.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import PlanCard from '../../src/admin/components/Chat/PlanCard';

jest.mock( 'lucide-react', () =>
	new Proxy( {}, { get: () => () => <span /> } )
);

const plan = {
	id: 'abc12345',
	plan_type: 'create',
	title: 'Widgets',
	outline: 'An outline',
	content: 'Full body.',
	post_status: 'draft',
	post_type: 'post',
};

describe( 'PlanCard status options', () => {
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
		delete window.plumeData;
	} );

	/**
	 * Render the card and open its edit form, where the status select lives.
	 *
	 * @param {Object} planProps Plan object to render.
	 * @return {string[]} The values of the rendered status options.
	 */
	function statusOptions( planProps = plan ) {
		act( () => {
			root.render( <PlanCard plan={ planProps } onDismiss={ () => {} } /> );
		} );

		const editButton = Array.from(
			container.querySelectorAll( 'button' )
		).find( ( button ) => /edit/i.test( button.textContent ) );

		act( () => {
			editButton.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);
		} );

		return Array.from(
			container.querySelectorAll( '#plume-plan-edit-status option' )
		).map( ( option ) => option.value );
	}

	it( 'offers every status when the user may publish', () => {
		window.plumeData = { publishCaps: { post: true, page: true } };

		expect( statusOptions() ).toEqual( [ 'draft', 'publish', 'pending' ] );
	} );

	it( 'hides publish when the user may not publish that post type', () => {
		window.plumeData = { publishCaps: { post: false, page: true } };

		expect( statusOptions() ).toEqual( [ 'draft', 'pending' ] );
	} );

	it( 'resolves the capability against the plan post type', () => {
		window.plumeData = { publishCaps: { post: true, page: false } };

		expect( statusOptions( { ...plan, post_type: 'page' } ) ).toEqual( [
			'draft',
			'pending',
		] );
	} );

	it( 'offers publish when no capability data is localised', () => {
		expect( statusOptions() ).toEqual( [ 'draft', 'publish', 'pending' ] );
	} );
} );

describe( 'PlanCard next steps after creating a post', () => {
	const apiFetch = require( '@wordpress/api-fetch' );
	const FLOW_URLS = {
		seo: 'https://example.test/wp-admin/admin.php?page=plume-seo',
		images: 'https://example.test/wp-admin/admin.php?page=plume-images',
	};
	let container;
	let root;

	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( {
			post_id: 7,
			edit_url: 'https://example.test/wp-admin/post.php?post=7&action=edit',
		} );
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

	/**
	 * Render the card, confirm it, and return the next-step links.
	 *
	 * @param {Object} planProps Plan object to render.
	 * @return {HTMLAnchorElement[]} Links inside the next-steps group.
	 */
	async function createAndGetSteps( planProps = plan ) {
		await act( async () => {
			root.render( <PlanCard plan={ planProps } onDismiss={ () => {} } /> );
		} );
		const create = Array.from( container.querySelectorAll( 'button' ) ).find(
			( button ) => button.textContent.includes( 'Create post' )
		);
		await act( async () => {
			create.click();
		} );
		expect( container.textContent ).toContain( 'Post created.' );
		return Array.from(
			container.querySelectorAll( '.plume-next-steps a' )
		);
	}

	it( 'links to the SEO and featured-image screens for the new post in new tabs', async () => {
		window.plumeData = { flowUrls: FLOW_URLS };
		const links = await createAndGetSteps();

		expect( links.map( ( a ) => a.getAttribute( 'href' ) ) ).toEqual( [
			`${ FLOW_URLS.seo }&post=7`,
			`${ FLOW_URLS.images }&post=7`,
		] );
		links.forEach( ( a ) => {
			expect( a.getAttribute( 'target' ) ).toBe( '_blank' );
		} );
		expect( links[ 0 ].firstChild.textContent ).toBe( 'Write SEO fields' );
		expect( links[ 1 ].firstChild.textContent ).toBe( 'Create featured image' );
		expect( container.textContent ).toContain( 'Edit post' );
	} );

	it( 'shows no such links for a post type the screens do not list', async () => {
		window.plumeData = { flowUrls: FLOW_URLS };
		const links = await createAndGetSteps( { ...plan, post_type: 'product' } );

		expect( links ).toHaveLength( 0 );
	} );

	it( 'shows no such links when the screens are unavailable', async () => {
		window.plumeData = { flowUrls: { seo: '', images: '' } };
		const links = await createAndGetSteps();

		expect( links ).toHaveLength( 0 );
		expect( container.textContent ).toContain( 'Edit post' );
	} );
} );
