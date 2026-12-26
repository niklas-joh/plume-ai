/**
 * Unit tests for the first card.
 *
 * @see src/admin/home/ConnectScreen.jsx
 */
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import ConnectScreen, {
	introLine,
} from '../../src/admin/home/ConnectScreen';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

jest.mock( '@wordpress/components', () => ( {
	...jest.requireActual( './__mocks__/components' ),
	ExternalLink: ( { href, children } ) => <a href={ href }>{ children }</a>,
} ) );

const CONNECTION = {
	showCard: true,
	canChoose: true,
	usesPlume: true,
	hasOwnKey: false,
	hasAiClient: false,
	ownWriter: '',
	mustChoose: false,
	creditsRefused: false,
	textToProvider: true,
	askUsage: true,
	freeCredits: 100,
};

describe( 'introLine', () => {
	it.each( [
		[
			true,
			true,
			'Plume makes pages and writes posts on your site. First, choose how it reaches an AI model.',
		],
		[
			false,
			true,
			'Plume makes pages and writes posts on your site, using Plume credits to reach an AI model.',
		],
		[
			true,
			false,
			'Plume writes and improves posts on your site. First, choose how it reaches an AI model.',
		],
		[
			false,
			false,
			'Plume writes and improves posts on your site, using Plume credits to reach an AI model.',
		],
	] )( 'hasTwoChoices=%s, canMakePage=%s', ( hasTwoChoices, canMakePage, expected ) => {
		expect( introLine( hasTwoChoices, canMakePage ) ).toBe( expected );
	} );
} );

describe( 'ConnectScreen', () => {
	let container;
	let root;
	let navigate;

	beforeEach( () => {
		apiFetch.mockReset();
		navigate = jest.fn();
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=plume&connect=1&plume_prompt=Hello'
		);
	} );

	afterEach( () => {
		act( () => {
			root.unmount();
		} );
		container.remove();
		delete window.plumeData;
	} );

	const render = ( overrides = {} ) => {
		window.plumeData = {
			settingsUrl: '/wp-admin/admin.php?page=plume-settings',
			websiteUrl: 'https://wpaimind.com',
			connection: { ...CONNECTION, ...overrides },
		};
		act( () => {
			root.render( <ConnectScreen navigate={ navigate } /> );
		} );
	};

	const button = ( label ) =>
		[ ...container.querySelectorAll( 'button' ) ].find(
			( el ) => el.textContent === label
		);

	const press = async ( label ) => {
		await act( async () => {
			button( label ).click();
		} );
	};

	it( 'makes no request on load', () => {
		render();

		expect( apiFetch ).not.toHaveBeenCalled();
		expect( container.textContent ).toContain(
			'100 free credits a month.'
		);
	} );

	it.each( [
		[ 'Accept and share', true ],
		[ 'Skip and continue', false ],
	] )( '%s connects and records the answer', async ( label, share ) => {
		apiFetch.mockResolvedValue( { status: 'ready' } );
		render();

		await press( label );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/plume/v1/connection',
			method: 'POST',
			data: { route: 'managed', share_usage: share },
		} );
		const url = new URL( navigate.mock.calls[ 0 ][ 0 ] );
		expect( url.search ).toBe( '?page=plume&plume_prompt=Hello' );
	} );

	it( 'keeps the starter and date of a link for the chat it opens', async () => {
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=plume&plume_starter=write_post&schedule_at=2026-12-24T09%3A00'
		);
		apiFetch.mockResolvedValue( { status: 'ready' } );
		render();

		await press( 'Skip and continue' );

		const url = new URL( navigate.mock.calls[ 0 ][ 0 ] );
		expect( url.searchParams.get( 'plume_starter' ) ).toBe( 'write_post' );
		expect( url.searchParams.get( 'schedule_at' ) ).toBe(
			'2026-12-24T09:00'
		);
	} );

	it( 'asks nothing about statistics when the answer exists', async () => {
		apiFetch.mockResolvedValue( { status: 'ready' } );
		render( { askUsage: false } );

		expect( container.textContent ).not.toContain(
			'sends nothing until you choose'
		);
		expect( button( 'Accept and share' ) ).toBeUndefined();
		await press( 'Continue' );

		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual( {
			route: 'managed',
		} );
	} );

	it( 'says nothing is sent only while it asks about statistics', () => {
		render();

		expect( container.textContent ).toContain(
			'Plume sends nothing until you choose.'
		);
	} );

	it( 'disables the buttons and announces the wait, with focus on it', async () => {
		apiFetch.mockReturnValue( new Promise( () => {} ) );
		render();

		await press( 'Accept and share' );

		const status = container.querySelector( '[role="status"]' );
		expect( status.textContent ).toContain( 'Connecting your site.' );
		expect( document.activeElement ).toBe( status );
		expect( button( 'Accept and share' ).disabled ).toBe( true );
		expect( button( 'Skip and continue' ).disabled ).toBe( true );
	} );

	it( 'shows why the service cannot reach the site and tries again with the same answer', async () => {
		apiFetch.mockResolvedValueOnce( {
			status: 'unreachable',
			message: 'Your site cannot be reached.',
		} );
		render();

		await press( 'Accept and share' );

		expect( container.textContent ).toContain(
			'Your site cannot be reached.'
		);
		expect( button( 'Accept and share' ) ).toBeUndefined();

		apiFetch.mockResolvedValueOnce( { status: 'ready' } );
		await press( 'Try again' );

		// The first request may never have arrived, so the answer is sent again.
		expect( apiFetch.mock.calls[ 1 ][ 0 ].data ).toEqual( {
			route: 'managed',
			share_usage: true,
		} );
		expect( navigate ).toHaveBeenCalledTimes( 1 );
	} );

	it.each( [
		[ 'retry', () => Promise.resolve( { status: 'retry' } ) ],
		[ 'a failed request', () => Promise.reject( new Error( 'offline' ) ) ],
	] )( 'offers another try after %s', async ( name, reply ) => {
		apiFetch.mockImplementationOnce( reply );
		render();

		await press( 'Skip and continue' );

		expect( container.textContent ).toContain(
			'Could not connect just now.'
		);
		expect( button( 'Try again' ) ).toBeDefined();
	} );

	it( 'links to Settings only when there is a key for another provider', () => {
		render( { hasOwnKey: true } );
		expect(
			container.querySelector( 'a[href$="page=plume-settings"]' )
		).not.toBeNull();

		render( { hasOwnKey: false } );
		expect(
			container.querySelector( 'a[href$="page=plume-settings"]' )
		).toBeNull();
	} );


	it( 'says the default provider stays when it does not use Plume credits', () => {
		render( { usesPlume: false, hasOwnKey: true, ownWriter: 'openai' } );

		expect( container.textContent ).toContain(
			'Your default AI provider stays as it is.'
		);
		expect( container.textContent ).not.toContain(
			'Already have an API key?'
		);
	} );

	it( 'gives someone who cannot choose a message and no buttons', () => {
		render( { canChoose: false } );

		expect( container.textContent ).toContain(
			'An administrator needs to connect Plume before you can use it.'
		);
		expect( container.querySelectorAll( 'button' ) ).toHaveLength( 0 );
	} );

	describe( 'with a choice of connection', () => {
		const READY = {
			route: '',
			hasAiClient: true,
			providerReady: true,
			anyProviderReady: true,
			connectorsUrl: '/wp-admin/options-connectors.php',
			usesConnected: false,
			isPro: false,
		};
		const radios = () => [
			...container.querySelectorAll( 'input[type="radio"]' ),
		];
		const pick = ( value ) =>
			act( () =>
				radios()
					.find( ( r ) => r.value === value )
					.click()
			);
		const chosen = () => radios().map( ( r ) => [ r.value, r.checked ] );

		it( 'offers both, with WordPress first and selected where Claude is connected', () => {
			render( READY );

			expect( container.querySelector( 'legend' ).textContent ).toBe(
				'Choose how Plume connects'
			);
			expect( chosen() ).toEqual( [
				[ 'connected', true ],
				[ 'managed', false ],
			] );
			const text = container.textContent;
			expect( text ).toContain( 'Recommended' );
			expect( text ).toContain( 'No key needed' );
			expect( text ).toContain(
				'100 free credits a month. Your requests go to Plume’s service, which uses Claude.'
			);
			expect( text ).toContain(
				'Post drafts and SEO details still use your connected provider, which bills you for them.'
			);
			expect( text ).toContain(
				'Your messages and the site content they need go to Anthropic, through the connection set up in Settings, Connectors. Anthropic bills you for everyone who uses Plume on this site. Uses no Plume credits. Set a spending limit with Anthropic.'
			);
			expect( text ).toContain( 'My own Claude account' );
			expect( text ).toContain(
				'Both start Plume with the connection you chose.'
			);
			expect( text ).not.toContain( 'larger allowance' );
			expect( apiFetch ).not.toHaveBeenCalled();
		} );

		it( 'selects Plume credits where Claude is not connected', () => {
			render( { ...READY, providerReady: false } );

			expect( chosen() ).toEqual( [ [ 'managed', true ] ] );
		} );

		it( 'tells an active licence where the larger allowance applies', () => {
			render( { ...READY, isPro: true } );

			expect( container.textContent ).toContain(
				'Your larger allowance applies only with Plume credits.'
			);
		} );

		it( 'sends the chosen route, and again on Try again', async () => {
			apiFetch.mockResolvedValueOnce( {
				status: 'refused',
				message: 'No provider answered.',
			} );
			render( READY );
			pick( 'managed' );
			pick( 'connected' );

			await press( 'Accept and share' );

			expect( container.textContent ).toContain( 'No provider answered.' );
			apiFetch.mockResolvedValueOnce( { status: 'ready' } );
			await press( 'Try again' );

			expect( apiFetch.mock.calls.map( ( [ o ] ) => o.data ) ).toEqual( [
				{ route: 'connected', share_usage: true },
				{ route: 'connected', share_usage: true },
			] );
			expect( navigate ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'shows a link to set a provider up instead of a second choice', () => {
			render( {
				...READY,
				providerReady: false,
				anyProviderReady: false,
			} );

			expect( radios() ).toHaveLength( 1 );
			const link = [ ...container.querySelectorAll( 'a' ) ].find(
				( a ) => 'Connect Claude in WordPress' === a.textContent
			);
			expect( link.getAttribute( 'href' ) ).toBe(
				'/wp-admin/options-connectors.php'
			);
			expect( container.textContent ).not.toContain(
				'still use your connected provider'
			);
			expect( container.textContent ).toContain(
				'Want to use your own Claude account instead?'
			);
		} );

		it( 'still says where drafts go when only another provider is ready', () => {
			render( { ...READY, providerReady: false } );

			expect( radios() ).toHaveLength( 1 );
			expect( container.textContent ).toContain(
				'still use your connected provider'
			);
		} );

		it.each( [
			[ 'WordPress 6.9', { hasAiClient: false, providerReady: '', anyProviderReady: '' } ],
			[ 'a site writing with OpenAI', { ownWriter: 'openai', usesPlume: false } ],
		] )( 'shows only Plume credits on %s', ( name, overrides ) => {
			render( { ...READY, ...overrides } );

			expect( radios() ).toHaveLength( 0 );
			expect( container.textContent ).toContain( 'Plume credits' );
			expect( container.textContent ).toContain(
				'Both start Plume with Plume credits.'
			);
			expect( container.textContent ).not.toContain(
				'Connect Claude in WordPress'
			);
		} );

		it( 'offers both to a site whose OpenAI key is only for images', () => {
			render( { ...READY, hasOwnKey: true } );

			expect( radios().map( ( r ) => r.value ) ).toEqual( [
				'connected',
				'managed',
			] );
		} );

		it( 'preselects nothing for a site writing with its own Claude key', async () => {
			apiFetch.mockResolvedValue( { status: 'ready' } );
			render( { ...READY, ownWriter: 'claude', usesPlume: false } );

			expect( chosen() ).toEqual( [
				[ 'connected', false ],
				[ 'managed', false ],
				[ 'own_key', false ],
			] );
			expect( button( 'Accept and share' ).disabled ).toBe( true );
			expect( container.textContent ).toContain(
				'Choosing a connection stops Plume using your saved key. You can go back to it in Settings.'
			);
			expect( container.textContent ).not.toContain(
				'Your default AI provider stays as it is.'
			);
			expect( container.textContent ).not.toContain(
				'Plume writes with your own API key or Ollama for now'
			);

			pick( 'managed' );
			await press( 'Accept and share' );

			expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual( {
				route: 'managed',
				share_usage: true,
			} );
		} );

		it( 'names the server, not a key, to a site writing with Ollama', () => {
			render( { ...READY, ownWriter: 'ollama', usesPlume: false } );

			expect( container.textContent ).toContain(
				'Choosing a connection stops Plume using your Ollama server. You can go back to it in Settings.'
			);
			expect( container.textContent ).not.toContain( 'your saved key' );
		} );

		it( 'tells a waiting administrator that putting it back ends the wait', () => {
			render( { ...READY, mustChoose: true, usesPlume: false } );

			expect( container.textContent ).toContain(
				'Or put your key or server address back in Settings, and Plume carries on as before.'
			);
			expect(
				container.querySelector(
					'a[href="/wp-admin/admin.php?page=plume-settings"]'
				)
			).not.toBeNull();
		} );

		it( 'does not quote the free allowance to an active licence', () => {
			render( { ...READY, isPro: true, paidPlan: true } );

			expect( container.textContent ).toContain(
				'Your Plume Pro monthly allowance applies here.'
			);
			expect( container.textContent ).not.toContain( 'free credits' );
		} );

		it.each( [
			[ 'among the choices', {} ],
			[ 'on the card without a choice', { hasAiClient: false } ],
		] )(
			'quotes the free allowance %s until the licence is linked',
			( name, overrides ) => {
				render( {
					...READY,
					...overrides,
					isPro: true,
					paidPlan: false,
					freeCredits: 100,
				} );

				expect( container.textContent ).toContain( '100 free credits' );
				expect( container.textContent ).not.toContain(
					'Plume Pro monthly allowance'
				);
			}
		);

		it( 'does not quote the free allowance on the card without a choice to a paid plan', () => {
			render( { ...READY, hasAiClient: false, paidPlan: true } );

			expect( container.textContent ).toContain(
				'Your Plume Pro monthly allowance applies here.'
			);
			expect( container.textContent ).not.toContain( 'free credits' );
		} );

		it( 'asks a site whose key has gone to choose, with nothing preselected', () => {
			render( { ...READY, mustChoose: true, usesPlume: false } );

			expect( container.querySelector( 'h2' ).textContent ).toBe(
				'Choose how Plume connects'
			);
			expect( container.textContent ).toContain(
				'The key or server Plume was writing with is no longer available.'
			);
			expect( chosen() ).toEqual( [
				[ 'connected', false ],
				[ 'managed', false ],
			] );
			expect( button( 'Accept and share' ).disabled ).toBe( true );
			expect( container.textContent ).not.toContain(
				'Your default AI provider stays as it is.'
			);
		} );

		it( 'tells someone who cannot choose that an administrator must', () => {
			render( { ...READY, mustChoose: true, canChoose: false } );

			expect( container.textContent ).toContain(
				'An administrator needs to choose how Plume connects.'
			);
			expect( container.querySelectorAll( 'button' ) ).toHaveLength( 0 );
		} );

		it( 'offers only WordPress where the plan cannot use Plume credits', () => {
			render( {
				...READY,
				mustChoose: true,
				creditsRefused: true,
				providerReady: false,
			} );

			expect( radios() ).toHaveLength( 0 );
			expect( container.textContent ).toContain(
				'Connect Claude in WordPress'
			);
			expect( button( 'Accept and share' ).disabled ).toBe( true );
		} );
	} );
} );
