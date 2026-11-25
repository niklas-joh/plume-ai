/**
 * Unit tests for the Dashboard usage widget's plan label.
 *
 * @see src/admin/dashboard/UsageWidget.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import UsageWidget from '../../src/admin/dashboard/UsageWidget';
import { resetUsageBreakdownCache } from '../../src/shared/useUsageBreakdown';

describe( 'UsageWidget', () => {
	let container;
	let root;

	beforeEach( () => {
		apiFetch.mockReset();
		resetUsageBreakdownCache();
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

	function render( usage, resetAt ) {
		act( () => {
			root.render( <UsageWidget usage={ usage } resetAt={ resetAt } /> );
		} );
	}

	const USAGE = {
		tier_label: 'Free',
		used: 20,
		limit: 100,
		remaining: 80,
		can_use: true,
	};

	it( 'shows the plan name and never the tier slug', () => {
		render( {
			tier: 'pro_managed',
			tier_label: 'Pro',
			used: 20,
			limit: 100,
			remaining: 80,
			can_use: true,
		} );

		expect(
			container.querySelector( '.plume-usage-widget__plan' ).textContent
		).toBe( 'Pro' );
		expect( container.textContent ).not.toContain( 'pro_managed' );
		expect( container.textContent ).not.toContain( 'Tier:' );
	} );

	it( 'shows nothing for the plan when no label was sent', () => {
		render( {
			tier: 'free',
			used: 20,
			limit: 100,
			remaining: 80,
			can_use: true,
		} );

		expect(
			container.querySelector( '.plume-usage-widget__tier-badge' )
		).toBeNull();
		expect( container.textContent ).not.toMatch( /\bfree\b/ );
	} );

	it( 'renders nothing without usage data', () => {
		render( null );
		expect( container.innerHTML ).toBe( '' );
	} );

	it( 'shows when the credits reset', () => {
		render( USAGE, '2026-12-01T00:00:00Z' );

		expect(
			container.querySelector( '.plume-usage-widget__reset' ).textContent
		).toBe( 'Credits reset on 1 December.' );
	} );

	it( 'shows no reset line without a reset moment', () => {
		render( USAGE );
		expect(
			container.querySelector( '.plume-usage-widget__reset' )
		).toBeNull();
	} );

	it( 'shows no reset line for an unlimited site', () => {
		render(
			{ ...USAGE, limit: null, remaining: null },
			'2026-12-01T00:00:00Z'
		);
		expect(
			container.querySelector( '.plume-usage-widget__reset' )
		).toBeNull();
	} );

	it( 'treats a counter at the limit as used up even though can_use is true', () => {
		render( { ...USAGE, used: 100, remaining: 0 } );

		expect(
			container.querySelector( '.plume-usage-widget__limit-message' )
				.textContent
		).toBe( 'You’ve used all of this month’s credits.' );
		expect(
			container.querySelector(
				'.plume-usage-widget__value--limit-reached'
			)
		).not.toBeNull();
	} );

	it( 'does not claim the limit is reached below it', () => {
		render( { ...USAGE, used: 99, remaining: 1 } );

		expect(
			container.querySelector( '.plume-usage-widget__limit-message' )
		).toBeNull();
	} );
	const BREAKDOWN = {
		months: [
			{
				month: '2026-11',
				recorded: true,
				features: {
					chat: { credits: 0, actions: 0 },
					generator: { credits: 30, actions: 3 },
					seo: { credits: 1, actions: 1 },
					images: { credits: 50, actions: 5 },
				},
				total: { credits: 81, actions: 9 },
			},
		],
	};

	it( 'adds what this month produced once the breakdown arrives', async () => {
		apiFetch.mockResolvedValue( { breakdown: BREAKDOWN } );

		await act( async () => {
			root.render( <UsageWidget usage={ USAGE } /> );
		} );

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch ).toHaveBeenCalledWith( { path: '/plume/v1/usage' } );
		expect(
			container.querySelector( '.plume-usage-widget__produced' )
				.textContent
		).toBe( 'This month on this site: 3 drafts, 1 SEO suggestion.' );
	} );

	it( 'shows no produced line when the request fails', async () => {
		apiFetch.mockRejectedValue( { status: 403 } );

		await act( async () => {
			root.render( <UsageWidget usage={ USAGE } /> );
		} );

		expect(
			container.querySelector( '.plume-usage-widget__produced' )
		).toBeNull();
		expect( container.textContent ).toContain( '20%' );
	} );

	it( 'makes no request without a limit or without usage', async () => {
		await act( async () => {
			root.render(
				<UsageWidget usage={ { ...USAGE, limit: null, remaining: null } } />
			);
		} );
		await act( async () => {
			root.render( <UsageWidget usage={ null } /> );
		} );

		expect( apiFetch ).not.toHaveBeenCalled();
	} );
} );
