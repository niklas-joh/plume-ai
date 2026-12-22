/**
 * Unit tests for the Usage screen.
 *
 * @see src/usage/components/UsageDashboard.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import UsageDashboard from '../../src/usage/components/UsageDashboard';

jest.mock(
	'lucide-react',
	() => new Proxy( {}, { get: () => () => <span /> } )
);

describe( 'UsageDashboard', () => {
	let container;
	let root;

	beforeEach( () => {
		apiFetch.mockReset();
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

	async function clickPricing( scope ) {
		const link = scope.querySelector( '.plume-credit-actions__more' );
		link.addEventListener( 'click', ( e ) => e.preventDefault() );
		await act( async () => {
			link.click();
		} );
	}

	function upgradeClicks() {
		return apiFetch.mock.calls
			.map( ( [ options ] ) => options )
			.filter( ( options ) => options?.path === '/plume/v1/telemetry/event' )
			.map( ( options ) => options.data );
	}

	it( 'does not claim the limit is reached while credits remain', async () => {
		// The shape /plume/v1/usage really sends: snake_case `can_use`.
		apiFetch.mockResolvedValue( {
			tier: 'free',
			used: 10,
			limit: 100,
			remaining: 90,
			can_use: true,
		} );

		await act( async () => {
			root.render( <UsageDashboard /> );
		} );

		expect( container.textContent ).toContain( '10%' );
		expect( container.textContent ).not.toContain(
			'You’ve used all of this month’s credits.'
		);
		expect( container.querySelector( '.plume-credit-actions' ) ).toBeNull();
	} );

	it( 'says the limit is reached when the server reports it', async () => {
		apiFetch.mockResolvedValue( {
			tier: 'free',
			used: 100,
			limit: 100,
			remaining: 0,
			can_use: false,
		} );

		await act( async () => {
			root.render( <UsageDashboard /> );
		} );

		expect(
			container.querySelector( '.plume-usage__exhausted' ).textContent
		).toContain( 'You’ve used all of this month’s credits.' );
		expect( container.textContent ).not.toContain( 'Upgrade your plan' );
	} );

	it( 'treats a counter at the limit as used up even though can_use is true', async () => {
		// can_use has been hard-coded true since 1.11.0.
		apiFetch.mockResolvedValue( {
			tier_label: 'Free',
			used: 100,
			limit: 100,
			remaining: 0,
			can_use: true,
			reset_at: '2026-12-01T00:00:00Z',
			is_low: true,
		} );
		window.plumeData = {
			websiteUrl: 'https://wpaimind.com',
			settingsUrl: '/wp-admin/admin.php?page=plume-settings',
		};

		await act( async () => {
			root.render( <UsageDashboard /> );
		} );

		const exhausted = container.querySelector( '.plume-usage__exhausted' );
		expect( exhausted.textContent ).toContain(
			'You’ve used all of this month’s credits.'
		);
		expect(
			exhausted
				.querySelector( '.plume-credit-actions__own-key' )
				.getAttribute( 'href' )
		).toBe( '/wp-admin/admin.php?page=plume-settings' );
		expect(
			exhausted
				.querySelector( '.plume-credit-actions__more' )
				.getAttribute( 'href' )
		).toBe(
			'https://wpaimind.com/pricing?utm_source=plugin&utm_medium=usage&utm_content=out_of_credits'
		);
		expect(
			container
				.querySelector( 'progress' )
				.classList.contains( 'plume-progress--exhausted' )
		).toBe( true );
		// The low-credits links are not shown twice.
		expect(
			container.querySelectorAll( '.plume-credit-actions' )
		).toHaveLength( 1 );

		await clickPricing( exhausted );
		expect( upgradeClicks() ).toEqual( [
			{
				event: 'upgrade_click',
				props: {
					placement: 'out_of_credits',
					screen: 'usage',
					plan: 'pricing',
				},
			},
		] );
	} );

	it( 'shows when the credits reset', async () => {
		apiFetch.mockResolvedValue( {
			tier_label: 'Free',
			used: 10,
			limit: 100,
			remaining: 90,
			can_use: true,
			reset_at: '2026-12-01T00:00:00Z',
			is_low: false,
		} );

		await act( async () => {
			root.render( <UsageDashboard /> );
		} );

		expect(
			container.querySelector( '.plume-usage__reset' ).textContent
		).toBe( 'Credits reset on 1 December.' );
	} );

	it( 'shows the connected provider in place of credits, without a request', async () => {
		window.plumeData = {
			settingsUrl: '/wp-admin/admin.php?page=plume-settings',
			connection: { usesConnected: true },
		};

		await act( async () => {
			root.render( <UsageDashboard /> );
		} );

		expect( container.textContent ).toContain(
			'Using Claude through your WordPress connection'
		);
		expect(
			container.querySelector( 'a[href$="page=plume-settings"]' )
		).not.toBeNull();
		expect( container.querySelector( '.plume-usage__quota' ) ).toBeNull();
		expect( container.querySelector( '.plume-usage__stats' ) ).toBeNull();
		expect( container.textContent ).not.toContain( 'credits used' );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( 'offers the ways forward while credits are low', async () => {
		apiFetch.mockResolvedValue( {
			tier_label: 'Free',
			used: 85,
			limit: 100,
			remaining: 15,
			can_use: true,
			reset_at: '2026-12-01T00:00:00Z',
			is_low: true,
		} );

		await act( async () => {
			root.render( <UsageDashboard /> );
		} );

		const actions = container.querySelector( '.plume-usage__actions' );
		expect( actions ).not.toBeNull();
		expect(
			actions
				.querySelector( '.plume-credit-actions__more' )
				.getAttribute( 'href' )
		).toContain( 'utm_content=low_credits' );
		expect( container.querySelector( '.plume-usage__exhausted' ) ).toBeNull();

		await clickPricing( actions );
		expect( upgradeClicks() ).toEqual( [
			{
				event: 'upgrade_click',
				props: {
					placement: 'low_credits',
					screen: 'usage',
					plan: 'pricing',
				},
			},
		] );
	} );

	it( 'accepts a breakdown and renders nothing extra for it yet', async () => {
		// The per-feature breakdown (#860) is a reserved key; it must not break the screen.
		apiFetch.mockResolvedValue( {
			tier_label: 'Free',
			used: 10,
			limit: 100,
			remaining: 90,
			can_use: true,
			reset_at: '2026-12-01T00:00:00Z',
			is_low: false,
			breakdown: { chat: 6, generator: 4 },
		} );

		await act( async () => {
			root.render( <UsageDashboard /> );
		} );

		expect( container.textContent ).toContain( '10 of 100 credits used' );
		expect( container.textContent ).not.toContain( 'chat' );
	} );

	it( 'shows no reset date for an unlimited site', async () => {
		apiFetch.mockResolvedValue( {
			tier_label: 'Pro',
			used: 10,
			limit: null,
			remaining: null,
			can_use: true,
			reset_at: '2026-12-01T00:00:00Z',
			is_low: false,
		} );

		await act( async () => {
			root.render( <UsageDashboard /> );
		} );

		expect( container.textContent ).toContain( '∞' );
		expect( container.querySelector( '.plume-usage__reset' ) ).toBeNull();
	} );

	it( 'shows the plan name, never the tier slug', async () => {
		apiFetch.mockResolvedValue( {
			tier: 'pro_managed',
			tier_label: 'Pro',
			used: 10,
			limit: 100,
			remaining: 90,
			can_use: true,
		} );

		await act( async () => {
			root.render( <UsageDashboard /> );
		} );

		expect(
			container.querySelector( '.plume-usage__period' ).textContent
		).toBe( 'Pro' );
		expect( container.textContent ).not.toContain( 'pro_managed' );
		expect( container.textContent ).not.toContain( 'Tier:' );
	} );

	it( 'renders one h1, no inline styles, and an accessible quota bar', async () => {
		apiFetch.mockResolvedValue( {
			tier_label: 'Pro',
			used: 40,
			limit: 100,
			remaining: 60,
			can_use: true,
		} );

		await act( async () => {
			root.render( <UsageDashboard /> );
		} );

		expect( container.querySelectorAll( 'h1' ) ).toHaveLength( 1 );
		expect( container.querySelectorAll( '[style]' ) ).toHaveLength( 0 );
		const bar = container.querySelector( 'progress' );
		expect( bar.getAttribute( 'aria-label' ) ).toBe(
			'Monthly credit usage'
		);
		expect( bar.getAttribute( 'value' ) ).toBe( '40' );
		expect( container.textContent ).toContain( '40 of 100 credits used' );
	} );

	it( 'keeps the header on the error state', async () => {
		apiFetch.mockRejectedValue( { message: 'offline' } );

		await act( async () => {
			root.render( <UsageDashboard /> );
		} );

		expect( container.querySelectorAll( 'h1' ) ).toHaveLength( 1 );
		expect( container.querySelectorAll( '[style]' ) ).toHaveLength( 0 );
	} );
	const BREAKDOWN = {
		months: [
			{
				month: '2026-11',
				recorded: true,
				features: {
					chat: { credits: 4, actions: 2 },
					generator: { credits: 120, actions: 12 },
					seo: { credits: 30, actions: 30 },
					images: { credits: 0, actions: 0 },
				},
				total: { credits: 154, actions: 44 },
			},
		],
	};

	const LIMITED = {
		tier: 'free',
		tier_label: 'Free',
		used: 40,
		limit: 100,
		remaining: 60,
		can_use: true,
	};

	it( 'says what this month produced on the site, and shows the breakdown', async () => {
		apiFetch.mockResolvedValue( { ...LIMITED, breakdown: BREAKDOWN } );

		await act( async () => {
			root.render( <UsageDashboard /> );
		} );

		expect(
			container.querySelector( '.plume-usage__produced' ).textContent
		).toBe(
			'This month on this site: 12 drafts, 30 SEO suggestions, 2 chat messages.'
		);
		expect(
			container.querySelector( '.plume-usage__breakdown table' )
		).not.toBeNull();
		expect( container.querySelectorAll( 'h1' ) ).toHaveLength( 1 );
		expect( container.querySelectorAll( '[style]' ) ).toHaveLength( 0 );
	} );

	it( 'shows no produced line and an unavailable note when breakdown is null', async () => {
		apiFetch.mockResolvedValue( { ...LIMITED, breakdown: null } );

		await act( async () => {
			root.render( <UsageDashboard /> );
		} );

		expect( container.querySelector( '.plume-usage__produced' ) ).toBeNull();
		expect( container.textContent ).toContain(
			'A breakdown by feature isn’t available right now.'
		);
	} );

	it( 'copes with an older response that has no breakdown key', async () => {
		apiFetch.mockResolvedValue( LIMITED );

		await act( async () => {
			root.render( <UsageDashboard /> );
		} );

		expect( container.querySelector( '.plume-usage__produced' ) ).toBeNull();
		expect( container.textContent ).toContain( '40 of 100 credits used' );
	} );

	it( 'shows the breakdown on an unlimited managed plan', async () => {
		apiFetch.mockResolvedValue( {
			...LIMITED,
			tier: 'pro_managed',
			limit: null,
			remaining: null,
			breakdown: BREAKDOWN,
		} );

		await act( async () => {
			root.render( <UsageDashboard /> );
		} );

		expect(
			container.querySelector( '.plume-usage__breakdown table' )
		).not.toBeNull();
	} );

	it( 'hides the breakdown on a site using its own API key', async () => {
		apiFetch.mockResolvedValue( {
			tier: 'pro_byok',
			used: 0,
			limit: null,
			remaining: null,
			can_use: true,
			breakdown: null,
		} );

		await act( async () => {
			root.render( <UsageDashboard /> );
		} );

		expect( container.querySelector( '.plume-usage__breakdown' ) ).toBeNull();
		expect( container.textContent ).not.toContain( 'pro_byok' );
	} );

	it( 'returns to the plan section once usage has loaded', async () => {
		apiFetch.mockResolvedValue( {
			tier: 'free',
			used: 10,
			limit: 100,
			remaining: 90,
			can_use: true,
		} );
		const plan = document.createElement( 'section' );
		plan.id = 'plume-plan';
		plan.scrollIntoView = jest.fn();
		document.body.appendChild( plan );
		window.history.replaceState( null, '', '#plume-plan' );

		await act( async () => {
			root.render( <UsageDashboard /> );
		} );

		expect( plan.scrollIntoView ).toHaveBeenCalledTimes( 1 );

		window.history.replaceState( null, '', window.location.pathname );
		document.body.removeChild( plan );
	} );
} );
