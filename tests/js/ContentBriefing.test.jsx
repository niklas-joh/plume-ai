/**
 * Unit tests for the dashboard content briefing.
 *
 * @see src/admin/dashboard/ContentBriefing.jsx
 */
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import ContentBriefing from '../../src/admin/dashboard/ContentBriefing';
import { resetContentGapsCache } from '../../src/shared/contentGaps';

const SEO_URL = 'https://example.test/wp-admin/admin.php?page=plume-seo';
const IMAGES_URL = 'https://example.test/wp-admin/admin.php?page=plume-images';
const FLOW_URLS = { seo: SEO_URL, images: IMAGES_URL };
const URLS = {
	generator: 'https://example.test/wp-admin/admin.php?page=plume-generator',
};

/**
 * Raw response in the server's shape.
 *
 * @param {Object} options
 * @param {number} [options.total] Posts counted.
 * @param {number} [options.seo]   Posts missing SEO fields.
 * @param {number} [options.image] Posts missing a featured image.
 * @param {string} [options.title] Title of the first post missing SEO fields.
 * @param {string} [options.scope] 'site' or 'own'.
 * @return {Object} Response body.
 */
function response( {
	total = 20,
	seo = 14,
	image = 3,
	title = 'Hello world',
	scope = 'site',
} = {} ) {
	return {
		scope,
		total,
		gaps: {
			seo_fields: {
				count: seo,
				screen: 'seo',
				first_post: seo
					? { id: 12, type: 'post', title, edit_url: '' }
					: null,
			},
			meta_description: { count: 0, screen: 'seo', first_post: null },
			seo_title: { count: 0, screen: 'seo', first_post: null },
			featured_image: {
				count: image,
				screen: 'images',
				first_post: image
					? { id: 7, type: 'post', title: 'Other', edit_url: '' }
					: null,
			},
		},
		computed_at: '2026-11-25T10:00:00+00:00',
	};
}

describe( 'ContentBriefing', () => {
	let container;
	let root;

	beforeEach( () => {
		resetContentGapsCache();
		apiFetch.mockReset();
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		document.body.removeChild( container );
	} );

	async function renderBriefing( props = {} ) {
		await act( async () => {
			root.render(
				<ContentBriefing flowUrls={ FLOW_URLS } urls={ URLS } { ...props } />
			);
		} );
	}

	const status = () => container.querySelector( '[aria-live="polite"]' );

	it( 'shows a loading status until the counts arrive', () => {
		apiFetch.mockReturnValue( new Promise( () => {} ) );
		act( () => {
			root.render( <ContentBriefing flowUrls={ FLOW_URLS } urls={ URLS } /> );
		} );
		expect( status().textContent ).toBe( 'Checking your posts…' );
		expect(
			status().classList.contains( 'plume-briefing__status--hidden' )
		).toBe( false );
		expect( status().getAttribute( 'aria-busy' ) ).toBe( 'true' );
		expect( status().querySelector( '.components-spinner' ) ).not.toBeNull();
		expect( container.querySelector( 'h2' ).textContent ).toBe(
			'Your content'
		);
	} );

	it( 'shows the SEO row only, deep-linked to the first post', async () => {
		apiFetch.mockResolvedValue( response() );
		await renderBriefing();

		const rows = container.querySelectorAll( '.plume-briefing__item' );
		expect( rows ).toHaveLength( 1 );
		expect(
			rows[ 0 ].querySelector( '.plume-briefing__label' ).textContent
		).toBe( '14 posts need SEO fields' );
		const start = rows[ 0 ].querySelector( 'a' );
		expect( start.textContent ).toBe( 'Start' );
		expect( start.getAttribute( 'href' ) ).toBe( `${ SEO_URL }&post=12` );
		expect( start.getAttribute( 'aria-label' ) ).toBe(
			'Start writing SEO fields, beginning with “Hello world”'
		);
		expect( container.textContent ).not.toContain( 'featured image' );
	} );

	it( 'keeps the links out of the live region', async () => {
		apiFetch.mockResolvedValue( response() );
		await renderBriefing();
		expect( status() ).not.toBeNull();
		expect( status().getAttribute( 'aria-busy' ) ).toBe( 'false' );
		expect( status().querySelector( 'a, ul' ) ).toBeNull();
		// Announced, but visually hidden: the row below shows the same text.
		expect( status().textContent ).toBe( '14 posts need SEO fields' );
		expect(
			status().classList.contains( 'plume-briefing__status--hidden' )
		).toBe( true );
	} );

	it( 'renders an HTML title as literal text', async () => {
		apiFetch.mockResolvedValue(
			response( { title: '<img src=x onerror=alert(1)>' } )
		);
		await renderBriefing();
		const start = container.querySelector( '.plume-briefing__item a' );
		expect( start.getAttribute( 'aria-label' ) ).toBe(
			'Start writing SEO fields, beginning with “<img src=x onerror=alert(1)>”'
		);
		expect( container.querySelector( 'img' ) ).toBeNull();
	} );

	it( 'shows the all-clear copy when every post has SEO fields', async () => {
		apiFetch.mockResolvedValue( response( { seo: 0, image: 5 } ) );
		await renderBriefing();
		expect( status().textContent ).toBe(
			'You’re all caught up. Every post has SEO fields.'
		);
		expect( container.querySelector( '.plume-briefing__list' ) ).toBeNull();
	} );

	it( 'offers the generator when there are no posts', async () => {
		apiFetch.mockResolvedValue( response( { total: 0, seo: 0, image: 0 } ) );
		await renderBriefing();
		expect( status().textContent ).toBe(
			'You haven’t published or drafted any posts yet.'
		);
		const link = container.querySelector( '.plume-briefing__start' );
		expect( link.textContent ).toBe( 'Write your first post' );
		expect( link.getAttribute( 'href' ) ).toBe( URLS.generator );
	} );

	it.each( [
		[ 'Start', response(), '.plume-briefing__item a', 'seo' ],
		[
			'Write your first post',
			response( { total: 0, seo: 0, image: 0 } ),
			'.plume-briefing__start',
			'generator',
		],
	] )( 'records a briefing click on %s', async ( _label, body, selector, step ) => {
		apiFetch.mockResolvedValue( body );
		await renderBriefing();
		apiFetch.mockClear();
		const stop = ( event ) => event.preventDefault();
		document.addEventListener( 'click', stop );
		act( () => {
			container.querySelector( selector ).click();
		} );
		document.removeEventListener( 'click', stop );

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual( {
			event: 'next_step_click',
			props: { surface: 'admin_dashboard', step, trigger: 'briefing' },
		} );
	} );

	it( 'shows an error with a retry that recovers', async () => {
		apiFetch.mockRejectedValueOnce( {
			code: 'rest_forbidden',
			message: 'Secret detail',
		} );
		await renderBriefing();
		expect( status().textContent ).toBe(
			'We couldn’t check your posts just now.'
		);
		expect( container.textContent ).not.toContain( 'Secret detail' );

		apiFetch.mockResolvedValue( response() );
		const retry = container.querySelector( '.plume-briefing__retry' );
		expect( retry.textContent ).toBe( 'Try again' );
		await act( async () => {
			retry.click();
		} );
		expect( container.querySelectorAll( '.plume-briefing__item' ) ).toHaveLength(
			1
		);
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'treats an unreadable response as an error', async () => {
		apiFetch.mockResolvedValue( 'nope' );
		await renderBriefing();
		expect( status().textContent ).toBe(
			'We couldn’t check your posts just now.'
		);
	} );

	it( 'renders nothing when counts exist but no screen can be linked', async () => {
		apiFetch.mockResolvedValue( response() );
		await renderBriefing( { flowUrls: { seo: '', images: '' } } );
		expect( container.innerHTML ).toBe( '' );
		expect( container.textContent ).not.toContain( 'caught up' );
	} );

	it( 'links to the SEO list when the first post is not linkable', async () => {
		const raw = response();
		raw.gaps.seo_fields.first_post = null;
		apiFetch.mockResolvedValue( raw );
		await renderBriefing();
		const start = container.querySelector( '.plume-briefing__item a' );
		expect( start.getAttribute( 'href' ) ).toBe( SEO_URL );
		expect( start.getAttribute( 'aria-label' ) ).toBe(
			'Start writing SEO fields'
		);
	} );

	it( 'notes when the counts cover only the user’s own posts', async () => {
		apiFetch.mockResolvedValue( response( { scope: 'own' } ) );
		await renderBriefing();
		expect( container.querySelector( '.plume-briefing__scope' ).textContent ).toBe(
			'Counts cover the posts you can edit.'
		);
	} );

	it( 'omits the scope note for site-wide counts', async () => {
		apiFetch.mockResolvedValue( response() );
		await renderBriefing();
		expect( container.querySelector( '.plume-briefing__scope' ) ).toBeNull();
	} );
} );
