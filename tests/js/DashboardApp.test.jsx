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

	it( 'keeps the earlier layout, with the content briefing above the body, when the switch is off', async () => {
		window.plumeDashboard = {
			onboardingSeen: true,
			home: { actionLed: false },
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

	it( 'shows the Browse everything directory in place of the shortcut tiles', async () => {
		window.plumeDashboard.urls = {
			chat: 'https://example.test/wp-admin/admin.php?page=plume-chat',
		};
		window.plumeDashboard.homeActions = {
			categories: [
				{ id: 'content', title: 'Content', description: 'Write.' },
			],
			actions: [
				{
					id: 'write-post',
					category: 'content',
					title: 'Write a new post',
					description: 'Describe it.',
					url: 'https://example.test/wp-admin/admin.php?page=plume-generator',
					icon: 'pen-line',
					step: 'generator',
				},
			],
		};
		await act( async () => {
			root.render( <DashboardApp /> );
		} );
		const titles = Array.from(
			container.querySelectorAll( '.plume-dash-section-title' ),
			( el ) => el.textContent
		);
		expect( titles ).toContain( 'Browse everything' );
		expect( titles ).not.toContain( 'Shortcuts' );
		expect(
			container.querySelector( '.plume-home-browse a' ).textContent
		).toContain( 'Write a new post' );
		expect( container.querySelector( '.plume-dash-tiles' ) ).toBeNull();
		// The Chat shortcut left the body on purpose; Chat stays in the admin menu.
		expect(
			container.querySelector( '.plume-dash-body a[href*="plume-chat"]' )
		).toBeNull();
	} );

	it( 'shows the action led home by default, in the agreed order', async () => {
		window.plumeDashboard = {
			onboardingSeen: true,
			urls: { chat: 'https://example.test/wp-admin/admin.php?page=plume-chat' },
			home: {
				actionLed: true,
				signals: {
					canAsk: true,
					voiceSet: false,
					voiceUrl: 'https://example.test/wp-admin/admin.php?page=plume-settings&tab=voice',
					meter: 'own',
					posts: { publish: 2, draft: 0, future: 0, daysSincePublished: 3 },
					proBox: { upgradeUrl: 'https://example.test/wp-admin/admin.php?page=plume-upgrade' },
				},
				prefs: {},
			},
			homeActions: {
				categories: [ { id: 'content', title: 'Content', description: 'Write.' } ],
				actions: [
					{
						id: 'write-post',
						category: 'content',
						title: 'Write a new post',
						description: 'Describe it.',
						url: 'https://example.test/wp-admin/admin.php?page=plume-generator',
						icon: 'pen-line',
						step: 'generator',
					},
				],
			},
		};
		await act( async () => {
			root.render( <DashboardApp /> );
		} );

		const order = [
			'.plume-home-ask',
			'.plume-home-setup',
			'.plume-home-moves',
			'.plume-home-fav',
			'.plume-home-pro',
			'.plume-home-browse',
		].map( ( selector ) => container.querySelector( selector ) );
		order.forEach( ( node ) => expect( node ).not.toBeNull() );
		order.slice( 1 ).forEach( ( node, index ) =>
			expect(
				// eslint-disable-next-line no-bitwise
				order[ index ].compareDocumentPosition( node ) &
					Node.DOCUMENT_POSITION_FOLLOWING
			).toBeTruthy()
		);
		// The voice move is the only one the signals allow.
		expect(
			container.querySelector( '.plume-home-move__heading' ).textContent
		).toBe( 'Teach Plume how you write' );
		// Pro appears only in its own box.
		expect( container.querySelector( '.plume-home-moves' ).textContent ).not.toMatch( /Pro/ );
		expect( container.querySelector( '.plume-home-setup' ).textContent ).not.toMatch( /Pro/ );
		expect( container.querySelector( '.plume-briefing' ) ).toBeNull();
	} );

	it( 'renders no directory when the page sends no home actions', async () => {
		await act( async () => {
			root.render( <DashboardApp /> );
		} );
		expect( container.querySelector( '.plume-home-browse' ) ).toBeNull();
		expect( container.querySelector( '.plume-dash-body' ) ).not.toBeNull();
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

	describe( 'usage sharing card', () => {
		const REST = 'http://example.test/wp-json/plume/v1';

		beforeEach( () => {
			window.fetch = jest.fn( () => Promise.resolve( {} ) );
		} );

		afterEach( () => {
			delete window.fetch;
		} );

		async function renderWith( props, target = root ) {
			window.plumeDashboard = {
				onboardingSeen: true,
				urls: {},
				resourceUrls: {},
				nonce: 'n',
				restUrl: REST,
				telemetryAvailable: true,
				telemetryConsent: 'unset',
				...props,
			};
			await act( async () => {
				target.render( <DashboardApp /> );
			} );
		}

		const card = () =>
			container.querySelector( 'section.plume-ob-consent' );
		const cardHeading = () =>
			card()
				? document.getElementById(
						card().getAttribute( 'aria-labelledby' )
				  )
				: null;
		const button = ( text ) =>
			Array.from( container.querySelectorAll( 'button' ) ).find(
				( b ) => b.textContent === text
			);
		const hasDashboardCardLink = () =>
			Array.from( container.querySelectorAll( 'a' ) ).some( ( a ) =>
				a.href.includes( 'utm_medium=dashboard' ) &&
				a.href.includes( 'utm_content=usage_sharing' )
			);
		const hasDashboardCardHeading = () =>
			Array.from( container.querySelectorAll( 'h2' ) ).some(
				( h ) => h.textContent === 'Help improve Plume'
			);

		it( 'is shown as an h2 section at the top of the dashboard body', async () => {
			await renderWith( {} );
			expect( card() ).not.toBeNull();
			expect( cardHeading().tagName ).toBe( 'H2' );
			expect( cardHeading().textContent ).toBe( 'Help improve Plume' );
			// StatusBanner renders nothing for bannerState 'none', so the card opens the body.
			expect(
				container.querySelector( '.plume-screen__body' ).firstElementChild
			).toBe( card() );
			expect(
				// eslint-disable-next-line no-bitwise
				card().compareDocumentPosition(
					container.querySelector( '.plume-dash-body' )
				) & Node.DOCUMENT_POSITION_FOLLOWING
			).toBeTruthy();
		} );

		it.each( [ 'yes', 'no' ] )(
			'is hidden once the choice is %s',
			async ( consent ) => {
				await renderWith( { telemetryConsent: consent } );
				expect( card() ).toBeNull();
			}
		);

		it( 'is hidden when usage sharing is unavailable (or for non-admins)', async () => {
			await renderWith( { telemetryAvailable: false } );
			expect( card() ).toBeNull();
		} );

		it( 'is not the dashboard card during onboarding', async () => {
			await renderWith( { onboardingSeen: false } );
			expect( hasDashboardCardLink() ).toBe( false );
			expect( hasDashboardCardHeading() ).toBe( false );
		} );

		it.each( [
			[ 'Share statistics', 'yes' ],
			[ 'No thanks', 'no' ],
		] )(
			'%s saves %s with the dashboard source and shows the thanks message',
			async ( label, value ) => {
				await renderWith( {} );
				await act( async () => {
					button( label ).click();
				} );
				expect( window.fetch ).toHaveBeenCalledTimes( 1 );
				const [ url, opts ] = window.fetch.mock.calls[ 0 ];
				expect( url ).toBe( `${ REST }/settings` );
				expect( opts.headers[ 'X-WP-Nonce' ] ).toBe( 'n' );
				expect( JSON.parse( opts.body ) ).toEqual( {
					telemetry_consent: value,
					telemetry_source: 'dashboard',
				} );
				expect( button( 'Share statistics' ) ).toBeUndefined();
				expect( button( 'No thanks' ) ).toBeUndefined();
				const status = card().querySelector( '[role="status"]' );
				expect( document.activeElement ).toBe( status );
			}
		);

		it( 'is gone on the next visit after a choice', async () => {
			await renderWith( {} );
			await act( async () => {
				button( 'Share statistics' ).click();
			} );
			// showConsentCard is decided once per mount, so the next visit needs a fresh root.
			act( () => {
				root.unmount();
			} );
			root = createRoot( container );
			await renderWith( { telemetryConsent: 'yes' } );
			expect( card() ).toBeNull();
		} );

		it( 'does not throw when the save fails', async () => {
			window.fetch = jest.fn( () =>
				Promise.reject( new Error( 'offline' ) )
			);
			await renderWith( {} );
			await act( async () => {
				button( 'No thanks' ).click();
			} );
			expect( card().querySelector( '[role="status"]' ).textContent ).toBe(
				'Thanks. You can change this in Settings → Features.'
			);
		} );
	} );
} );
