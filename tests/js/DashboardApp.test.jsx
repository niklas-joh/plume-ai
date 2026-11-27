/**
 * Unit tests for DashboardApp — the Plume dashboard root component.
 *
 * @see src/admin/dashboard/DashboardApp.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import DashboardApp from '../../src/admin/dashboard/DashboardApp';
import { resetContentGapsCache } from '../../src/shared/contentGaps';
import OnboardingPage from '../../src/admin/dashboard/OnboardingPage';

jest.mock( '../../src/admin/dashboard/OnboardingPage', () => {
	const actual = jest.requireActual(
		'../../src/admin/dashboard/OnboardingPage'
	);
	return { __esModule: true, default: jest.fn( actual.default ) };
} );

jest.mock(
	'lucide-react',
	() => new Proxy( {}, { get: () => () => <span /> } )
);

describe( 'DashboardApp', () => {
	let container;
	let root;

	beforeEach( () => {
		resetContentGapsCache();
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( {
			scope: 'site',
			total: 3,
			gaps: {
				seo_fields: {
					count: 2,
					screen: 'seo',
					first_post: { id: 5, type: 'post', title: 'A post' },
				},
			},
		} );
		window.plumeDashboard = {
			onboardingSeen: true,
			version: '1.2.3',
			urls: {},
			resourceUrls: {},
		};
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => {
			root.unmount();
		} );
		document.body.removeChild( container );
		delete window.plumeDashboard;
	} );

	it( 'renders the shared page header with exactly one h1', async () => {
		await act( async () => {
			root.render( <DashboardApp /> );
		} );

		const headings = container.querySelectorAll( 'h1' );
		expect( headings ).toHaveLength( 1 );
		expect( headings[ 0 ].textContent ).toBe( 'Dashboard' );
		expect( container.querySelector( '.plume-logo' ) ).not.toBeNull();
	} );

	it( 'keeps the version badge in the header actions', async () => {
		await act( async () => {
			root.render( <DashboardApp /> );
		} );

		const badge = container.querySelector(
			'.plume-page-header__actions .plume-dash-version'
		);
		expect( badge ).not.toBeNull();
		expect( badge.textContent ).toBe( 'v1.2.3' );
	} );

	it( 'passes the usage-sharing props through to onboarding', async () => {
		window.plumeDashboard = {
			onboardingSeen: false,
			urls: {},
			telemetryConsent: 'unset',
			telemetryAvailable: true,
		};
		await act( async () => {
			root.render( <DashboardApp /> );
		} );
		expect( container.querySelector( '.plume-ob-consent' ) ).not.toBeNull();
	} );

	it( 'defaults to no consent card when the props are missing', async () => {
		window.plumeDashboard = { onboardingSeen: false, urls: {} };
		await act( async () => {
			root.render( <DashboardApp /> );
		} );
		expect( container.querySelector( '.plume-ob-page' ) ).not.toBeNull();
		expect( container.querySelector( '.plume-ob-consent' ) ).toBeNull();
	} );

	it( 'opens with the content briefing, above the dashboard body', async () => {
		window.plumeDashboard = {
			onboardingSeen: true,
			urls: {},
			resourceUrls: {},
			flowUrls: {
				seo: 'https://example.test/wp-admin/admin.php?page=plume-seo',
				images: '',
			},
		};
		await act( async () => {
			root.render( <DashboardApp /> );
		} );

		const briefing = container.querySelector( '.plume-briefing' );
		const body = container.querySelector( '.plume-dash-body' );
		expect( briefing ).not.toBeNull();
		expect(
			// eslint-disable-next-line no-bitwise
			briefing.compareDocumentPosition( body ) &
				Node.DOCUMENT_POSITION_FOLLOWING
		).toBeTruthy();
		expect(
			briefing.querySelector( '.plume-briefing__item a' ).getAttribute( 'href' )
		).toBe( 'https://example.test/wp-admin/admin.php?page=plume-seo&post=5' );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'labels the tiles as shortcuts', async () => {
		await act( async () => {
			root.render( <DashboardApp /> );
		} );
		const titles = Array.from(
			container.querySelectorAll( '.plume-dash-section-title' ),
			( el ) => el.textContent
		);
		expect( titles ).toContain( 'Shortcuts' );
		expect( titles ).not.toContain( 'Start' );
	} );

	it( 'passes flowUrls, creditStatus and settingsUrl through to onboarding', async () => {
		const flowUrls = { seo: '/seo', images: '/images' };
		const creditStatus = {
			percent_used: 100,
			is_low: true,
			reset_at: '2026-12-01T00:00:00Z',
		};
		window.plumeDashboard = {
			onboardingSeen: false,
			urls: {},
			flowUrls,
			creditStatus,
			settingsUrl: '/settings',
		};
		await act( async () => {
			root.render( <DashboardApp /> );
		} );
		expect( OnboardingPage.mock.lastCall[ 0 ] ).toEqual(
			expect.objectContaining( {
				flowUrls,
				creditStatus,
				settingsUrl: '/settings',
			} )
		);
	} );
} );
