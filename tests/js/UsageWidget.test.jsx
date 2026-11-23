/**
 * Unit tests for the Dashboard usage widget's plan label.
 *
 * @see src/admin/dashboard/UsageWidget.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import UsageWidget from '../../src/admin/dashboard/UsageWidget';

describe( 'UsageWidget', () => {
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
} );
