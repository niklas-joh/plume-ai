/**
 * Unit tests for the shared usage-sharing consent card and saveConsent().
 *
 * @see src/admin/dashboard/ConsentCard.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import ConsentCard, {
	saveConsent,
} from '../../src/admin/dashboard/ConsentCard';

const TEXT =
	'Share usage statistics, such as which features you use and where setup or AI requests fail. They don’t include your site address or content. You can change this in Settings at any time.';

describe( 'ConsentCard', () => {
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

	async function render( props = {} ) {
		const onChoose = jest.fn();
		await act( async () => {
			root.render(
				<ConsentCard
					placement="dashboard"
					onChoose={ onChoose }
					{ ...props }
				/>
			);
		} );
		return onChoose;
	}

	const button = ( text ) =>
		Array.from( container.querySelectorAll( 'button' ) ).find(
			( b ) => b.textContent === text
		);

	const heading = () => {
		const section = container.querySelector( 'section.plume-ob-consent' );
		return document.getElementById(
			section.getAttribute( 'aria-labelledby' )
		);
	};

	it( 'shows the exact title and text', async () => {
		await render();
		expect( heading().textContent ).toBe( 'Help improve Plume' );
		expect( container.querySelector( 'p' ).textContent ).toBe( TEXT );
		expect( container.textContent ).not.toMatch( /anon[y]m/i );
	} );

	it.each( [
		[ 'dashboard', 'H2' ],
		[ 'onboarding', 'H3' ],
	] )(
		'names its section with the heading for %s placement (%s)',
		async ( placement, tag ) => {
			await render( { placement } );
			const h = heading();
			expect( h ).not.toBeNull();
			expect( h.tagName ).toBe( tag );
			expect( h.textContent ).toBe( 'Help improve Plume' );
			expect( container.contains( h ) ).toBe( true );
		}
	);

	it( 'emphasises Share statistics, keeps No thanks neutral and focuses nothing on mount', async () => {
		await render();
		const yes = button( 'Share statistics' );
		const no = button( 'No thanks' );
		expect( yes.classList.contains( 'plume-dash-btn--primary' ) ).toBe(
			true
		);
		expect( no.classList.contains( 'plume-dash-btn--primary' ) ).toBe(
			false
		);
		expect( no.classList.contains( 'plume-dash-btn' ) ).toBe( true );
		for ( const b of [ yes, no ] ) {
			expect( b.getAttribute( 'type' ) ).toBe( 'button' );
			expect( b.hasAttribute( 'aria-pressed' ) ).toBe( false );
		}
		expect( container.contains( document.activeElement ) ).toBe( false );
	} );

	it.each( [ 'dashboard', 'onboarding' ] )(
		'links Learn more with the %s UTM medium in a new tab',
		async ( placement ) => {
			await render( { placement } );
			const link = container.querySelector( 'a' );
			const url = new URL( link.href );
			expect( url.origin + url.pathname ).toBe(
				'https://wpaimind.com/privacy-policy'
			);
			expect( url.searchParams.get( 'utm_medium' ) ).toBe( placement );
			expect( url.searchParams.get( 'utm_content' ) ).toBe(
				'usage_sharing'
			);
			expect( link.target ).toBe( '_blank' );
			expect(
				link.querySelector( '.screen-reader-text' ).textContent
			).toBe( '(opens in a new tab)' );
		}
	);

	it.each( [
		[ 'Share statistics', 'yes' ],
		[ 'No thanks', 'no' ],
	] )(
		'calls onChoose when %s is clicked and focuses the thanks message',
		async ( label, value ) => {
			const onChoose = await render();
			await act( async () => {
				button( label ).click();
			} );
			expect( onChoose ).toHaveBeenCalledWith( value );
			expect( container.querySelectorAll( 'button' ) ).toHaveLength( 0 );
			const status = container.querySelector( '[role="status"]' );
			expect( status.textContent ).toBe(
				'Thanks. You can change this in Settings → Features.'
			);
			expect( document.activeElement ).toBe( status );
		}
	);
} );

describe( 'saveConsent', () => {
	afterEach( () => {
		delete window.fetch;
	} );

	it( 'posts the choice and its source to /settings with the nonce', async () => {
		window.fetch = jest.fn( () => Promise.resolve( {} ) );
		await saveConsent( 'http://example.test/wp-json/plume/v1', 'n1', 'yes', 'dashboard' );
		expect( window.fetch ).toHaveBeenCalledTimes( 1 );
		const [ url, opts ] = window.fetch.mock.calls[ 0 ];
		expect( url ).toBe( 'http://example.test/wp-json/plume/v1/settings' );
		expect( opts.method ).toBe( 'POST' );
		expect( opts.headers ).toEqual( {
			'Content-Type': 'application/json',
			'X-WP-Nonce': 'n1',
		} );
		expect( JSON.parse( opts.body ) ).toEqual( {
			telemetry_consent: 'yes',
			telemetry_source: 'dashboard',
		} );
	} );

	it( 'resolves when fetch rejects', async () => {
		window.fetch = jest.fn( () => Promise.reject( new Error( 'offline' ) ) );
		await expect(
			saveConsent( '/r', 'n', 'no', 'onboarding' )
		).resolves.toBeUndefined();
	} );
} );
