/**
 * Unit tests for the onboarding wizard's usage-sharing consent and events.
 *
 * @see src/admin/dashboard/OnboardingPage.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import {
	normaliseContentGaps,
	useContentGaps,
} from '../../src/shared/contentGaps';
import OnboardingPage from '../../src/admin/dashboard/OnboardingPage';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '../../src/shared/contentGaps', () => ( {
	...jest.requireActual( '../../src/shared/contentGaps' ),
	useContentGaps: jest.fn(),
} ) );

const FLOW_URLS = {
	seo: 'http://example.test/wp-admin/admin.php?page=plume-seo',
	images: 'http://example.test/wp-admin/admin.php?page=plume-images',
};

/** useContentGaps() state with one post missing SEO fields. */
const SEO_GAPS = {
	status: 'ready',
	error: null,
	retry: () => {},
	data: normaliseContentGaps( {
		total: 4,
		gaps: {
			seo_fields: {
				count: 2,
				screen: 'seo',
				first_post: { id: 12, type: 'post', title: 'Spring menu' },
			},
		},
	} ),
};

const REST = 'http://example.test/wp-json/plume/v1';
const URLS = {
	upgrade:
		'https://wpaimind.com/pricing?utm_source=plugin&utm_medium=dashboard',
	chat: 'http://example.test/wp-admin/admin.php?page=plume-chat',
};

/**
 * Bodies posted with window.fetch, keyed by path suffix.
 *
 * @return {Array<{url: string, body: Object}>} Calls in order.
 */
function fetchCalls() {
	return window.fetch.mock.calls.map( ( [ url, opts ] ) => ( {
		url,
		body: JSON.parse( opts.body ),
	} ) );
}

/**
 * Flush pending promises inside act().
 */
async function flush() {
	await act( async () => {
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
	} );
}

describe( 'OnboardingPage usage sharing', () => {
	let container;
	let root;
	let consoleError;

	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( null );
		useContentGaps.mockReset();
		useContentGaps.mockReturnValue( SEO_GAPS );
		window.fetch = jest.fn( () =>
			Promise.resolve( {
				json: () =>
					Promise.resolve( { success: true, registered: true } ),
			} )
		);
		// jsdom cannot navigate; silence its "Not implemented" notice for reload().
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
		delete window.fetch;
		consoleError.mockRestore();
	} );

	async function render( props = {} ) {
		await act( async () => {
			root.render(
				<OnboardingPage
					nonce="n"
					restUrl={ REST }
					urls={ URLS }
					telemetryConsent="unset"
					telemetryAvailable
					flowUrls={ FLOW_URLS }
					{ ...props }
				/>
			);
		} );
	}

	const button = ( text ) =>
		Array.from( container.querySelectorAll( 'button' ) ).find(
			( b ) => b.textContent === text
		);

	it( 'shows the consent card when unset and available', async () => {
		await render();
		expect( container.querySelector( '.plume-ob-consent' ) ).not.toBeNull();
	} );

	it.each( [ 'yes', 'no' ] )(
		'hides the consent card once the choice is %s',
		async ( consent ) => {
			await render( { telemetryConsent: consent } );
			expect( container.querySelector( '.plume-ob-consent' ) ).toBeNull();
		}
	);

	it( 'hides the consent card when usage sharing is unavailable', async () => {
		await render( { telemetryAvailable: false } );
		expect( container.querySelector( '.plume-ob-consent' ) ).toBeNull();
	} );

	it( 'emphasises Share statistics, keeps No thanks neutral and pre-selects neither', async () => {
		await render();
		const yes = button( 'Share statistics' );
		const no = button( 'No thanks' );
		expect( yes.className ).toBe( 'plume-dash-btn plume-dash-btn--primary' );
		expect( no.className ).toBe( 'plume-dash-btn' );
		expect( yes.getAttribute( 'aria-pressed' ) ).toBeNull();
		expect( no.getAttribute( 'aria-pressed' ) ).toBeNull();
		expect(
			container.querySelector( '.plume-ob-consent' ).contains( document.activeElement )
		).toBe( false );
		expect(
			Array.from(
				container.querySelectorAll( '.plume-dash-btn--primary' ),
				( b ) => b.textContent
			).some( ( t ) => t.includes( 'Get started' ) )
		).toBe( true );
	} );

	it( 'titles the onboarding card with an h3 that names its section', async () => {
		await render();
		const section = container.querySelector( 'section.plume-ob-consent' );
		const heading = document.getElementById(
			section.getAttribute( 'aria-labelledby' )
		);
		expect( heading.tagName ).toBe( 'H3' );
		expect( heading.textContent ).toBe( 'Help improve Plume' );
	} );

	it( 'shows the consent wording and a Learn more link to the privacy policy', async () => {
		await render();
		const card = container.querySelector( '.plume-ob-consent' );
		expect( card.textContent ).toContain( 'Help improve Plume' );
		expect( card.textContent ).toContain(
			'Share usage statistics, such as which features you use and where setup or AI requests fail. They don’t include your site address or content. You can change this in Settings at any time.'
		);
		expect( card.textContent ).not.toMatch( /anon[y]m/i );
		expect( button( 'What is shared?' ) ).toBeUndefined();
		const link = card.querySelector( 'a' );
		expect( link.textContent ).toBe( 'Learn more(opens in a new tab)' );
		const url = new URL( link.href );
		expect( url.origin + url.pathname ).toBe(
			'https://wpaimind.com/privacy-policy'
		);
		expect( url.searchParams.get( 'utm_source' ) ).toBe( 'plugin' );
		expect( url.searchParams.get( 'utm_medium' ) ).toBe( 'onboarding' );
		expect( url.searchParams.get( 'utm_content' ) ).toBe( 'usage_sharing' );
		expect( link.target ).toBe( '_blank' );
		expect( link.rel ).toBe( 'noopener noreferrer' );
	} );

	it( 'saves yes through /settings with the onboarding source', async () => {
		await render();
		await act( async () => {
			button( 'Share statistics' ).click();
		} );
		expect( fetchCalls() ).toEqual( [
			{
				url: `${ REST }/settings`,
				body: {
					telemetry_consent: 'yes',
					telemetry_source: 'onboarding',
				},
			},
		] );
	} );

	it( 'announces the choice in a status region that receives focus', async () => {
		await render();
		await act( async () => {
			button( 'No thanks' ).click();
		} );
		const status = container.querySelector( '[role="status"]' );
		expect( status.textContent ).toBe(
			'Thanks. You can change this in Settings → Features.'
		);
		expect( document.activeElement ).toBe( status );
		expect( button( 'Share statistics' ) ).toBeUndefined();
	} );

	it( 'sends no step events before consent', async () => {
		await render();
		await act( async () => {
			button( 'Get started →' ).click();
		} );
		await flush();
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( 'sends step events after consent yes', async () => {
		await render();
		await act( async () => {
			button( 'Share statistics' ).click();
		} );
		await act( async () => {
			button( 'Get started →' ).click();
		} );
		await flush();
		const events = apiFetch.mock.calls.map( ( [ req ] ) => req.data );
		expect( events ).toEqual( [
			{
				event: 'onboarding_step',
				props: { step: 'welcome', action: 'completed' },
			},
			{
				event: 'onboarding_step',
				props: { step: 'done', action: 'viewed' },
			},
		] );
	} );

	it( 'records welcome/completed when consent and continue are clicked together', async () => {
		await render();
		await act( async () => {
			button( 'Share statistics' ).click();
			button( 'Get started →' ).click();
		} );
		await flush();
		const events = apiFetch.mock.calls.map( ( [ req ] ) => req.data );
		expect( events ).toContainEqual( {
			event: 'onboarding_step',
			props: { step: 'welcome', action: 'completed' },
		} );
	} );

	it( 'sends the managed route with the onboarding request', async () => {
		await render();
		await act( async () => {
			button( 'Get started →' ).click();
		} );
		await flush();
		expect( fetchCalls() ).toContainEqual( {
			url: `${ REST }/onboarding`,
			body: { seen: true, route: 'managed' },
		} );
	} );

	it( 'sends the skipped route when setup is skipped', async () => {
		await render();
		await act( async () => {
			button( 'Skip setup' ).click();
		} );
		await flush();
		expect( fetchCalls() ).toContainEqual( {
			url: `${ REST }/onboarding`,
			body: { seen: true, route: 'skipped' },
		} );
	} );

	it( 'sends the own_key route and the providers step events', async () => {
		await render( { telemetryConsent: 'yes' } );
		await act( async () => {
			container.querySelectorAll( '.plume-ob-choice' )[ 1 ].click();
		} );
		await act( async () => {
			button( 'Get started →' ).click();
		} );
		await flush();
		await act( async () => {
			button( 'Finish setup →' ).click();
		} );
		await flush();

		expect( fetchCalls() ).toContainEqual(
			expect.objectContaining( {
				url: `${ REST }/onboarding`,
				body: expect.objectContaining( {
					seen: true,
					route: 'own_key',
				} ),
			} )
		);
		const steps = apiFetch.mock.calls.map( ( [ req ] ) => req.data.props );
		expect( steps ).toEqual( [
			{ step: 'welcome', action: 'completed' },
			{ step: 'providers', action: 'viewed' },
			{ step: 'providers', action: 'completed' },
			{ step: 'done', action: 'viewed' },
		] );
	} );

	it( 'tags the Pro link and records the upgrade route and click', async () => {
		await render();
		await act( async () => {
			container.querySelectorAll( '.plume-ob-choice' )[ 2 ].click();
		} );
		const link = container.querySelector( 'a.plume-dash-btn--primary' );
		const href = new URL( link.getAttribute( 'href' ) );
		expect( href.searchParams.get( 'utm_source' ) ).toBe( 'plugin' );
		expect( href.searchParams.get( 'utm_medium' ) ).toBe( 'onboarding' );

		await act( async () => {
			link.click();
		} );
		await flush();
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual( {
			event: 'upgrade_click',
			props: {
				placement: 'onboarding',
				screen: 'dashboard',
				plan: 'pricing',
			},
		} );
		expect( fetchCalls() ).toContainEqual( {
			url: `${ REST }/onboarding`,
			body: { seen: true, route: 'upgrade' },
		} );
	} );
	const headings = ( level ) =>
		Array.from(
			container.querySelectorAll( level ),
			( h ) => h.textContent
		);

	it( 'ends the managed route on the first result, not "Setup complete"', async () => {
		await render();
		await act( async () => {
			button( 'Get started →' ).click();
		} );
		await flush();
		expect( container.textContent ).not.toContain( 'Setup complete' );
		expect( headings( 'h2' ) ).toEqual( [ "Here's a first quick win" ] );
		const cta = Array.from( container.querySelectorAll( 'a' ) ).find(
			( a ) => a.textContent === 'Write SEO fields for this post →'
		);
		expect( new URL( cta.href ).searchParams.get( 'post' ) ).toBe( '12' );
	} );

	it( 'names the own-key provider as written by the provider', async () => {
		await render();
		await act( async () => {
			container.querySelectorAll( '.plume-ob-choice' )[ 1 ].click();
		} );
		await act( async () => {
			button( 'Get started →' ).click();
		} );
		await act( async () => {
			container.querySelector( '.plume-ob-provider' ).click();
		} );
		await act( async () => {
			button( 'Finish setup →' ).click();
		} );
		await flush();
		expect( container.textContent ).toContain(
			'Using your own OpenAI API key.'
		);
	} );

	it( 'gives every step the shared header and one h1', async () => {
		await render();
		const check = ( h2 ) => {
			expect( headings( 'h1' ) ).toEqual( [ 'Set up Plume' ] );
			expect( container.querySelector( '.plume-logo' ) ).not.toBeNull();
			expect(
				container.querySelector( '.plume-screen .plume-ob-page' )
			).not.toBeNull();
			expect( headings( 'h2' ) ).toEqual( [ h2 ] );
		};
		check( 'Welcome to Plume - Write and Design' );

		await act( async () => {
			container.querySelectorAll( '.plume-ob-choice' )[ 1 ].click();
		} );
		await act( async () => {
			button( 'Get started →' ).click();
		} );
		check( 'Choose your AI providers' );

		await act( async () => {
			button( 'Finish setup →' ).click();
		} );
		await flush();
		check( "Here's a first quick win" );
	} );

	it( 'does not move focus on load, then focuses each new step title', async () => {
		await render();
		expect( document.activeElement ).toBe( document.body );

		await act( async () => {
			container.querySelectorAll( '.plume-ob-choice' )[ 1 ].click();
		} );
		await act( async () => {
			button( 'Get started →' ).click();
		} );
		expect( document.activeElement.tagName ).toBe( 'H2' );
		expect( document.activeElement.textContent ).toBe(
			'Choose your AI providers'
		);

		await act( async () => {
			button( 'Finish setup →' ).click();
		} );
		await flush();
		expect( document.activeElement.textContent ).toBe(
			"Here's a first quick win"
		);
	} );

	it( 'records done/completed on the result action after consent yes', async () => {
		await render( { telemetryConsent: 'yes' } );
		await act( async () => {
			button( 'Get started →' ).click();
		} );
		await flush();
		await act( async () => {
			Array.from( container.querySelectorAll( 'a' ) )
				.find(
					( a ) =>
						a.textContent === 'Write SEO fields for this post →'
				)
				.click();
		} );
		await flush();
		const events = apiFetch.mock.calls.map( ( [ req ] ) => req.data );
		expect( events ).toEqual( [
			{ event: 'onboarding_step', props: { step: 'welcome', action: 'completed' } },
			{ event: 'onboarding_step', props: { step: 'done', action: 'viewed' } },
			{ event: 'onboarding_step', props: { step: 'done', action: 'completed' } },
			{
				event: 'next_step_click',
				props: { surface: 'admin_dashboard', step: 'seo', trigger: 'first_result' },
			},
		] );
	} );

	it( 'records only next_step_click for Open Chat and Go to Dashboard', async () => {
		useContentGaps.mockReturnValue( {
			...SEO_GAPS,
			data: normaliseContentGaps( { total: 0, gaps: {} } ),
		} );
		await render( { telemetryConsent: 'yes' } );
		await act( async () => {
			button( 'Get started →' ).click();
		} );
		await flush();
		apiFetch.mockClear();
		await act( async () => {
			Array.from( container.querySelectorAll( 'a' ) )
				.find( ( a ) => a.textContent === 'Open Chat →' )
				.click();
			button( 'Go to Dashboard' ).click();
		} );
		await flush();
		expect( apiFetch.mock.calls.map( ( [ req ] ) => req.data ) ).toEqual( [
			{
				event: 'next_step_click',
				props: { surface: 'admin_dashboard', step: 'chat', trigger: 'first_result' },
			},
			{
				event: 'next_step_click',
				props: { surface: 'admin_dashboard', step: 'dashboard', trigger: 'first_result' },
			},
		] );
	} );

	it( 'records no done/completed or next_step_click event without consent', async () => {
		await render( { telemetryConsent: 'no' } );
		await act( async () => {
			button( 'Get started →' ).click();
		} );
		await flush();
		await act( async () => {
			Array.from( container.querySelectorAll( 'a' ) )
				.find(
					( a ) =>
						a.textContent === 'Write SEO fields for this post →'
				)
				.click();
		} );
		await flush();
		expect( apiFetch ).not.toHaveBeenCalled();
	} );
} );
