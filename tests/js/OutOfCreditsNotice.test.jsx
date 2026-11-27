/**
 * Unit tests for the shared OutOfCreditsNotice banner.
 *
 * @see src/shared/OutOfCreditsNotice.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import OutOfCreditsNotice from '../../src/shared/OutOfCreditsNotice';
import { resetUsageBreakdownCache } from '../../src/shared/useUsageBreakdown';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

jest.mock( 'lucide-react', () =>
	new Proxy( {}, { get: () => () => <span /> } )
);

describe( 'OutOfCreditsNotice', () => {
	let container;
	let root;

	beforeEach( () => {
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

	it( 'renders the out-of-credits message', async () => {
		await act( async () => {
			root.render(
				<OutOfCreditsNotice websiteUrl="https://wpaimind.com" />
			);
		} );

		expect( container.textContent ).toContain(
			'You’ve used all of this month’s credits.'
		);
		expect( container.textContent ).not.toContain( 'billing period' );
	} );

	it( 'names the reset day from the resetAt prop', async () => {
		await act( async () => {
			root.render(
				<OutOfCreditsNotice
					websiteUrl="https://wpaimind.com"
					resetAt="2026-12-01T00:00:00Z"
				/>
			);
		} );

		expect(
			container.querySelector( '.plume-out-of-credits-banner__text' )
				.textContent
		).toBe(
			'You’ve used all of this month’s credits. Credits reset on 1 December.'
		);
	} );

	it( 'falls back to the localised credit status for the reset day', async () => {
		window.plumeData = {
			creditStatus: {
				percent_used: 100,
				is_low: true,
				reset_at: '2027-01-01T00:00:00Z',
			},
		};
		try {
			await act( async () => {
				root.render(
					<OutOfCreditsNotice websiteUrl="https://wpaimind.com" />
				);
			} );
		} finally {
			delete window.plumeData;
		}

		expect( container.textContent ).toContain(
			'Credits reset on 1 January.'
		);
	} );

	it( 'links to the pricing page using the supplied websiteUrl', async () => {
		await act( async () => {
			root.render(
				<OutOfCreditsNotice websiteUrl="https://example.test" />
			);
		} );

		const link = container.querySelector( 'a' );
		expect( link ).not.toBeNull();
		expect( link.getAttribute( 'href' ) ).toBe(
			'https://example.test/pricing'
		);
		expect( link.textContent ).toContain( 'Get more credits' );
	} );

	it( 'does not mention upgrading to Pro', async () => {
		await act( async () => {
			root.render(
				<OutOfCreditsNotice websiteUrl="https://wpaimind.com" />
			);
		} );

		expect( container.textContent ).not.toContain( 'Upgrade to Pro' );
	} );

	it( 'offers the free own-key route when a settings URL is supplied', async () => {
		await act( async () => {
			root.render(
				<OutOfCreditsNotice
					websiteUrl="https://wpaimind.com"
					settingsUrl="https://example.test/wp-admin/admin.php?page=plume-settings"
				/>
			);
		} );

		const links = Array.from( container.querySelectorAll( 'a' ) );
		const ownKey = links.find( ( a ) =>
			a.textContent.includes( 'own API key' )
		);
		expect( ownKey ).toBeDefined();
		expect( ownKey.getAttribute( 'href' ) ).toBe(
			'https://example.test/wp-admin/admin.php?page=plume-settings'
		);
	} );

	it( 'asks for the administrator instead when the user cannot open Settings', async () => {
		await act( async () => {
			root.render(
				<OutOfCreditsNotice
					websiteUrl="https://wpaimind.com"
					settingsUrl=""
				/>
			);
		} );

		expect( container.querySelectorAll( 'a' ).length ).toBe( 1 );
		expect( container.textContent ).toContain(
			'Ask your site administrator to add an API key.'
		);
	} );

	it( 'tags the pricing link with the screen and records the click', async () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( null );
		await act( async () => {
			root.render(
				<OutOfCreditsNotice
					websiteUrl="https://wpaimind.com"
					screen="seo"
				/>
			);
		} );

		const link = container.querySelector( 'a.button-primary' );
		expect( link.getAttribute( 'href' ) ).toBe(
			'https://wpaimind.com/pricing?utm_source=plugin&utm_medium=seo&utm_content=out_of_credits'
		);

		link.addEventListener( 'click', ( e ) => e.preventDefault() );
		await act( async () => {
			link.click();
		} );
		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				path: '/plume/v1/telemetry/event',
				data: {
					event: 'upgrade_click',
					props: {
						placement: 'out_of_credits',
						screen: 'seo',
						plan: 'pricing',
					},
				},
			} )
		);
	} );
	describe( 'what this month produced', () => {
		const BREAKDOWN = {
			months: [
				{
					month: '2026-11',
					recorded: true,
					features: {
						chat: { credits: 0, actions: 0 },
						generator: { credits: 120, actions: 12 },
						seo: { credits: 0, actions: 0 },
						images: { credits: 0, actions: 0 },
					},
					total: { credits: 120, actions: 12 },
				},
			],
		};

		beforeEach( () => {
			apiFetch.mockReset();
		} );

		it( 'adds the produced line for users who can open Settings', async () => {
			apiFetch.mockResolvedValue( { breakdown: BREAKDOWN } );

			await act( async () => {
				root.render(
					<OutOfCreditsNotice
						websiteUrl="https://wpaimind.com"
						screen="generator"
						settingsUrl="https://example.test/wp-admin/admin.php?page=plume-settings"
					/>
				);
			} );

			expect( apiFetch ).toHaveBeenCalledWith( {
				path: '/plume/v1/usage',
			} );
			expect(
				container.querySelector( '.plume-out-of-credits-banner__text' )
					.textContent
			).toContain( 'This month on this site: 12 drafts.' );
		} );

		it( 'shows the notice without the line when the request fails', async () => {
			apiFetch.mockRejectedValue( { status: 500 } );

			await act( async () => {
				root.render(
					<OutOfCreditsNotice
						websiteUrl="https://wpaimind.com"
						screen="chat"
						settingsUrl="https://example.test/settings"
					/>
				);
			} );

			expect( container.textContent ).toContain(
				'You’ve used all of this month’s credits.'
			);
			expect( container.textContent ).not.toContain( 'on this site' );
		} );

		it( 'makes no request without a Settings URL (no manage_options)', async () => {
			await act( async () => {
				root.render(
					<OutOfCreditsNotice
						websiteUrl="https://wpaimind.com"
						screen="chat"
						settingsUrl=""
					/>
				);
			} );

			expect( apiFetch ).not.toHaveBeenCalledWith( {
				path: '/plume/v1/usage',
			} );
			expect( container.textContent ).not.toContain( 'on this site' );
		} );
	} );
} );
