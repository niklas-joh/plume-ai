/**
 * Unit tests for the onboarding first-result step.
 *
 * Only useContentGaps() is mocked; the pure content-gaps helpers run for real.
 *
 * @see src/admin/dashboard/FirstResult.jsx
 */
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import {
	normaliseContentGaps,
	useContentGaps,
} from '../../src/shared/contentGaps';
import FirstResult from '../../src/admin/dashboard/FirstResult';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '../../src/shared/contentGaps', () => ( {
	...jest.requireActual( '../../src/shared/contentGaps' ),
	useContentGaps: jest.fn(),
} ) );

const FLOW_URLS = {
	seo: 'http://example.test/wp-admin/admin.php?page=plume-seo',
	images: 'http://example.test/wp-admin/admin.php?page=plume-images',
};
const URLS = {
	chat: 'http://example.test/wp-admin/admin.php?page=plume-chat',
	generator: 'http://example.test/wp-admin/admin.php?page=plume-generator',
};

/**
 * Hook state for a ready response in the server's shape.
 *
 * @param {Object} [overrides] Overrides for total and the seo_fields gap.
 * @return {Object} useContentGaps() return value.
 */
function readyGaps( { total = 20, count = 14, firstPost } = {} ) {
	return {
		status: 'ready',
		error: null,
		retry: jest.fn(),
		data: normaliseContentGaps( {
			total,
			gaps: {
				seo_fields: {
					count,
					screen: 'seo',
					first_post:
						firstPost === undefined
							? { id: 12, type: 'post', title: 'Spring menu' }
							: firstPost,
				},
			},
		} ),
	};
}

describe( 'FirstResult', () => {
	let container;
	let root;
	let consoleError;

	beforeEach( () => {
		apiFetch.mockReset();
		useContentGaps.mockReset();
		useContentGaps.mockReturnValue( readyGaps() );
		// jsdom cannot navigate; silence its "Not implemented" notice for link clicks.
		consoleError = jest
			.spyOn( console, 'error' )
			.mockImplementation( ( ...args ) => {
				if ( ! String( args[ 0 ] ).includes( 'Not implemented' ) ) {
					// eslint-disable-next-line no-console
					console.warn( ...args );
				}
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
		consoleError.mockRestore();
	} );

	async function render( props = {} ) {
		await act( async () => {
			root.render(
				<FirstResult
					connection="plugin"
					apiTierLabel="Using Plugin API (free tier)."
					registered
					urls={ URLS }
					flowUrls={ FLOW_URLS }
					{ ...props }
				/>
			);
		} );
	}

	const link = ( text ) =>
		Array.from( container.querySelectorAll( 'a' ) ).find(
			( a ) => a.textContent === text
		);
	const button = ( text ) =>
		Array.from( container.querySelectorAll( 'button' ) ).find(
			( b ) => b.textContent === text
		);
	const status = () => container.querySelector( '[role="status"]' );

	it( 'announces the loading line and keeps Go to Dashboard usable', async () => {
		useContentGaps.mockReturnValue( {
			status: 'loading',
			data: null,
			error: null,
			retry: jest.fn(),
		} );
		await render();
		expect( status().textContent ).toBe( 'Looking at your posts…' );
		expect( container.querySelector( 'h2' ).textContent ).toBe(
			'Your next step'
		);
		expect( button( 'Go to Dashboard' ) ).toBeDefined();
	} );

	it( 'shows the SEO fact and the post title as text', async () => {
		useContentGaps.mockReturnValue(
			readyGaps( {
				firstPost: { id: 12, type: 'post', title: '<b>Bold</b> menu' },
			} )
		);
		await render();
		expect( container.querySelector( 'h2' ).textContent ).toBe(
			"Here's a first quick win"
		);
		expect( status().textContent ).toContain(
			'14 of your posts are missing an SEO title or meta description.'
		);
		expect( status().textContent ).toContain(
			'Start with “<b>Bold</b> menu”.'
		);
		expect( container.querySelector( 'b' ) ).toBeNull();
	} );

	it( 'uses the singular for one post and a placeholder for no title', async () => {
		useContentGaps.mockReturnValue(
			readyGaps( {
				count: 1,
				firstPost: { id: 12, type: 'post', title: '' },
			} )
		);
		await render();
		expect( status().textContent ).toContain(
			'1 of your posts is missing an SEO title or meta description.'
		);
		expect( status().textContent ).toContain( 'Start with “(no title)”.' );
	} );

	it( 'links the primary action to the SEO screen for that post', async () => {
		await render();
		const cta = link( 'Write SEO fields for this post →' );
		expect( cta.className ).toBe(
			'plume-dash-btn plume-dash-btn--primary'
		);
		const url = new URL( cta.href );
		expect( url.searchParams.get( 'page' ) ).toBe( 'plume-seo' );
		expect( url.searchParams.get( 'post' ) ).toBe( '12' );
		// The visible text is the accessible name (WCAG 2.5.3).
		expect( cta.getAttribute( 'aria-label' ) ).toBeNull();
	} );

	it( 'calls onPrimaryAction on the click without blocking navigation', async () => {
		const onPrimaryAction = jest.fn();
		await render( { onPrimaryAction } );
		let allowed;
		await act( async () => {
			allowed = link( 'Write SEO fields for this post →' ).dispatchEvent(
				new window.MouseEvent( 'click', {
					bubbles: true,
					cancelable: true,
				} )
			);
		} );
		expect( onPrimaryAction ).toHaveBeenCalledTimes( 1 );
		expect( allowed ).toBe( true );
	} );

	it( 'calls onDashboard from Go to Dashboard', async () => {
		const onDashboard = jest.fn();
		await render( { onDashboard } );
		await act( async () => {
			button( 'Go to Dashboard' ).click();
		} );
		expect( onDashboard ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'falls back to Open Chat when the gaps are unavailable', async () => {
		const onPrimaryAction = jest.fn();
		useContentGaps.mockReturnValue( {
			status: 'error',
			data: null,
			error: { code: 'plume_invalid_content_gaps' },
			retry: jest.fn(),
		} );
		await render( { onPrimaryAction } );
		expect( container.querySelector( 'h2' ).textContent ).toBe(
			"You're all set"
		);
		const chat = link( 'Open Chat →' );
		expect( chat.href ).toBe( URLS.chat );
		await act( async () => {
			chat.click();
		} );
		expect( onPrimaryAction ).toHaveBeenCalledTimes( 1 );
		expect( button( 'Go to Dashboard' ) ).toBeDefined();
	} );

	it( 'offers the Generator, then Chat, when the site has no posts', async () => {
		useContentGaps.mockReturnValue(
			readyGaps( { total: 0, count: 0, firstPost: null } )
		);
		await render();
		expect( container.querySelector( 'h2' ).textContent ).toBe(
			"Let's write your first post"
		);
		const actions = container.querySelectorAll(
			'.plume-ob-result__actions a'
		);
		expect( Array.from( actions, ( a ) => a.textContent ) ).toEqual( [
			'Write your first post →',
			'Open Chat →',
		] );
		expect( actions[ 0 ].href ).toBe( URLS.generator );
	} );

	it( 'says the posts are in good shape only when all are clear', async () => {
		useContentGaps.mockReturnValue(
			readyGaps( { count: 0, firstPost: null } )
		);
		await render();
		expect( container.querySelector( 'h2' ).textContent ).toBe(
			'Your posts are in good shape'
		);
		expect( status().textContent ).toContain(
			'All 20 posts already have an SEO title and meta description.'
		);
		expect( link( 'Draft a new post →' ) ).toBeDefined();
	} );

	it( 'does not claim all clear when no gap post can be opened', async () => {
		useContentGaps.mockReturnValue( readyGaps( { firstPost: null } ) );
		await render();
		expect( container.querySelector( 'h2' ).textContent ).toBe(
			"Let's write something new"
		);
		expect( status().textContent ).not.toContain( 'already' );
		expect( link( 'Draft a new post →' ) ).toBeDefined();
	} );

	it( 'notes that registration is still finishing', async () => {
		await render( { registered: false } );
		expect( container.textContent ).toContain(
			'Finishing setup — this can take a few seconds.'
		);
	} );

	it( 'shows the reset date and credit actions when out of credits', async () => {
		await render( {
			creditStatus: {
				percent_used: 100,
				is_low: true,
				reset_at: '2026-12-01T00:00:00Z',
			},
			settingsUrl:
				'http://example.test/wp-admin/admin.php?page=plume-settings',
		} );
		const credits = container.querySelector( '.plume-ob-result__credits' );
		expect( credits.textContent ).toContain(
			"You've used this month's credits."
		);
		expect( credits.textContent ).toContain( 'Credits reset on' );
		// One primary action: the way past the limit.
		const more = link( 'Get more credits →' );
		expect( more.className ).toContain( 'button-primary' );
		expect(
			container.querySelectorAll( '.plume-dash-btn--primary' )
		).toHaveLength( 0 );
		expect( status().textContent ).not.toContain( 'Nothing changes' );
		const url = new URL( more.href );
		expect( url.searchParams.get( 'utm_content' ) ).toBe(
			'onboarding_result'
		);
		expect( link( 'Use your own API key (free)' ) ).toBeDefined();
		// The SEO link stays, demoted to secondary.
		expect( link( 'Write SEO fields for this post →' ).className ).toBe(
			'plume-dash-btn'
		);
	} );

	it( 'never shows credit copy on the own-key route', async () => {
		await render( {
			connection: 'own_key',
			creditStatus: { percent_used: 100, reset_at: '' },
		} );
		expect(
			container.querySelector( '.plume-ob-result__credits' )
		).toBeNull();
	} );

	it( 'makes no request of its own (no credits are spent)', async () => {
		await render();
		expect( apiFetch ).not.toHaveBeenCalled();
	} );
} );
