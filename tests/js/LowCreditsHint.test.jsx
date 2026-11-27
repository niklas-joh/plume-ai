/**
 * Unit tests for the shared low-credits hint.
 *
 * @see src/shared/LowCreditsHint.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import LowCreditsHint from '../../src/shared/LowCreditsHint';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

jest.mock( 'lucide-react', () =>
	new Proxy( {}, { get: () => () => <span /> } )
);

const LOW = {
	percent_used: 85,
	is_low: true,
	reset_at: '2026-12-01T00:00:00Z',
};

describe( 'LowCreditsHint', () => {
	let container;
	let root;

	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( null );
		window.sessionStorage.clear();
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
		jest.restoreAllMocks();
	} );

	function render( props ) {
		act( () => {
			root.render( <LowCreditsHint screen="chat" { ...props } /> );
		} );
	}

	function remount( props ) {
		act( () => {
			root.unmount();
		} );
		root = createRoot( container );
		render( props );
	}

	function dismissButton() {
		return container.querySelector( '.plume-low-credits__dismiss' );
	}

	it( 'renders nothing without a status', () => {
		render( { status: null } );
		expect( container.innerHTML ).toBe( '' );
	} );

	it( 'renders nothing while credits are not low', () => {
		render( { status: { ...LOW, percent_used: 50, is_low: false } } );
		expect( container.innerHTML ).toBe( '' );
	} );

	it( 'states the percentage and the reset date', () => {
		render( { status: LOW } );

		const hint = container.querySelector( '.plume-low-credits' );
		expect( hint.getAttribute( 'role' ) ).toBe( 'status' );
		expect( hint.textContent ).toContain(
			'You’ve used 85% of this month’s credits. Credits reset on 1 December.'
		);
	} );

	it( 'offers administrators the own-key link', () => {
		render( {
			status: LOW,
			settingsUrl: '/wp-admin/admin.php?page=plume-settings',
		} );

		expect(
			container
				.querySelector( '.plume-credit-actions__own-key' )
				.getAttribute( 'href' )
		).toBe( '/wp-admin/admin.php?page=plume-settings' );
	} );

	it( 'asks editors to contact their administrator', () => {
		render( { status: LOW, settingsUrl: '' } );

		expect(
			container.querySelector( '.plume-credit-actions__own-key' )
		).toBeNull();
		expect( container.textContent ).toContain(
			'Ask your site administrator to add an API key.'
		);
	} );

	it( 'reads the links from plumeData by default', () => {
		window.plumeData = {
			websiteUrl: 'https://wpaimind.com',
			settingsUrl: '/wp-admin/admin.php?page=plume-settings',
		};
		render( { status: LOW } );

		expect(
			container.querySelector( '.plume-credit-actions__own-key' )
		).not.toBeNull();
	} );

	it( 'tags the pricing link and records a low_credits upgrade click', async () => {
		render( { status: LOW, screen: 'generator' } );

		const link = container.querySelector( '.plume-credit-actions__more' );
		expect( link.getAttribute( 'href' ) ).toBe(
			'https://wpaimind.com/pricing?utm_source=plugin&utm_medium=generator&utm_content=low_credits'
		);

		link.addEventListener( 'click', ( e ) => e.preventDefault() );
		await act( async () => {
			link.click();
		} );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				path: '/plume/v1/telemetry/event',
				data: {
					event: 'upgrade_click',
					props: {
						placement: 'low_credits',
						screen: 'generator',
						plan: 'pricing',
					},
				},
			} )
		);
	} );

	it( 'records nothing when the pricing link is not clicked', () => {
		render( { status: LOW } );

		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( 'gives the dismiss button an accessible name', () => {
		render( { status: LOW } );

		expect( dismissButton().getAttribute( 'aria-label' ) ).toBe(
			'Dismiss for this session'
		);
		expect( dismissButton().getAttribute( 'type' ) ).toBe( 'button' );
	} );

	it( 'stays dismissed for the session until the next reset', () => {
		render( { status: LOW } );

		act( () => {
			dismissButton().click();
		} );
		expect( container.innerHTML ).toBe( '' );
		expect(
			window.sessionStorage.getItem( 'plume_low_credits_dismissed' )
		).toBe( LOW.reset_at );

		remount( { status: LOW } );
		expect( container.innerHTML ).toBe( '' );

		remount( { status: { ...LOW, reset_at: '2027-01-01T00:00:00Z' } } );
		expect( container.querySelector( '.plume-low-credits' ) ).not.toBeNull();
	} );

	it( 'still dismisses when sessionStorage throws', () => {
		jest.spyOn( Storage.prototype, 'getItem' ).mockImplementation( () => {
			throw new Error( 'blocked' );
		} );
		jest.spyOn( Storage.prototype, 'setItem' ).mockImplementation( () => {
			throw new Error( 'blocked' );
		} );
		const status = { ...LOW, reset_at: '2027-02-01T00:00:00Z' };

		render( { status } );
		act( () => {
			dismissButton().click();
		} );
		expect( container.innerHTML ).toBe( '' );

		remount( { status } );
		expect( container.innerHTML ).toBe( '' );
	} );

	it( 'never names a plan or tier', () => {
		render( { status: LOW } );

		expect( container.textContent ).not.toMatch(
			/\b(free|pro_managed|pro_byok|Pro)\b/
		);
	} );
} );
