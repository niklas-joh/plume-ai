/**
 * Unit tests for the dashboard status banner.
 *
 * @see src/admin/dashboard/StatusBanner.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import StatusBanner from '../../src/admin/dashboard/StatusBanner';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

const URLS = {
	settings: '/wp-admin/admin.php?page=plume-settings',
	upgrade:
		'https://wpaimind.com/pricing?utm_source=plugin&utm_medium=dashboard',
};

const LOW = {
	percent_used: 85,
	is_low: true,
	reset_at: '2026-12-01T00:00:00Z',
};

describe( 'StatusBanner', () => {
	let container;
	let root;

	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( null );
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

	function render( props ) {
		act( () => {
			root.render( <StatusBanner urls={ URLS } { ...props } /> );
		} );
	}

	function link( text ) {
		return Array.from( container.querySelectorAll( 'a' ) ).find(
			( a ) => a.textContent === text
		);
	}

	it( 'renders nothing in the none state', () => {
		render( { bannerState: 'none', creditStatus: LOW } );
		expect( container.innerHTML ).toBe( '' );
	} );

	it( 'states the percentage and the reset date', () => {
		render( { bannerState: 'low_credits', creditStatus: LOW } );

		expect(
			container.querySelector( '.plume-dash-banner__text' ).textContent
		).toBe(
			'You’ve used 85% of this month’s credits. Credits reset on 1 December.'
		);
		expect( container.textContent ).not.toMatch(
			/free credits|Upgrade to Pro|pro_managed/
		);
	} );

	it( 'offers administrators the own-key route', () => {
		render( {
			bannerState: 'low_credits',
			creditStatus: LOW,
			settingsUrl: URLS.settings,
		} );

		expect( link( 'Add your own API key' ).getAttribute( 'href' ) ).toBe(
			URLS.settings
		);
		expect( container.textContent ).not.toContain( 'administrator' );
	} );

	it( 'asks editors to contact their administrator instead of linking to Settings', () => {
		render( {
			bannerState: 'low_credits',
			creditStatus: LOW,
			settingsUrl: '',
		} );

		expect( link( 'Add your own API key' ) ).toBeUndefined();
		expect( container.textContent ).toContain(
			'Ask your site administrator to add an API key.'
		);
		expect(
			container.querySelector( `a[href="${ URLS.settings }"]` )
		).toBeNull();
	} );

	it( 'records the "Get more credits" click as dashboard_banner', async () => {
		render( { bannerState: 'low_credits', creditStatus: LOW } );

		const more = link( 'Get more credits' );
		expect( more.getAttribute( 'href' ) ).toBe( URLS.upgrade );
		more.addEventListener( 'click', ( e ) => e.preventDefault() );
		await act( async () => {
			more.click();
		} );

		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				data: {
					event: 'upgrade_click',
					props: {
						placement: 'dashboard_banner',
						screen: 'dashboard',
						plan: 'pricing',
					},
				},
			} )
		);
	} );

	it( 'keeps the invalid-key state unchanged', () => {
		render( { bannerState: 'invalid_key' } );

		expect( container.textContent ).toContain(
			'Your API key appears to be invalid.'
		);
		expect( link( 'Go to Settings' ).getAttribute( 'href' ) ).toBe(
			URLS.settings
		);
	} );
} );
