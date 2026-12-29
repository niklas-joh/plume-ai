/**
 * Unit tests for the shared CreditActions links.
 *
 * @see src/shared/CreditActions.jsx
 */
import React from 'react';
import { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import CreditActions from '../../src/shared/CreditActions';
import mountRoot from './helpers/mountRoot';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

const SETTINGS = 'https://example.test/wp-admin/admin.php?page=plume-settings';

describe( 'CreditActions', () => {
	let container;
	let root;

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( null );
	} );

	function render( props ) {
		act( () => {
			root.render(
				<CreditActions
					websiteUrl="https://wpaimind.com"
					screen="chat"
					{ ...props }
				/>
			);
		} );
	}

	function pricingLink() {
		return container.querySelector( '.plume-credit-actions__more' );
	}

	async function click( link ) {
		link.addEventListener( 'click', ( e ) => e.preventDefault() );
		await act( async () => {
			link.click();
		} );
	}

	it( 'offers the own-key link to users who can open Settings', () => {
		render( { settingsUrl: SETTINGS } );

		const ownKey = container.querySelector(
			'.plume-credit-actions__own-key'
		);
		expect( ownKey.getAttribute( 'href' ) ).toBe( SETTINGS );
		expect( ownKey.textContent ).toBe( 'Use your own API key (free)' );
		expect( container.textContent ).not.toContain( 'administrator' );
	} );

	it( 'asks other users to contact their administrator', () => {
		render( { settingsUrl: '' } );

		expect(
			container.querySelector( '.plume-credit-actions__own-key' )
		).toBeNull();
		expect( container.textContent ).toContain(
			'Ask your site administrator to add an API key.'
		);
		expect( container.querySelectorAll( 'a' ) ).toHaveLength( 1 );
	} );

	it( 'offers another picture AI where the credits were for pictures', () => {
		window.plumeData = { ownKeyEnding: { useConnector: true } };
		render( { settingsUrl: SETTINGS, pictures: true } );
		expect(
			container.querySelector( '.plume-credit-actions__own-key' )
				.textContent
		).toBe( 'Use another picture AI' );

		render( { settingsUrl: '', pictures: true } );
		expect( container.textContent ).toContain(
			'Ask your site administrator to choose another picture AI.'
		);
		delete window.plumeData;
	} );

	describe( 'once own keys are ending', () => {
		afterEach( () => {
			delete window.plumeData;
		} );

		it( 'offers Claude through WordPress instead of a key where none is taken', () => {
			window.plumeData = { ownKeyEnding: { useConnector: true } };
			render( { settingsUrl: SETTINGS } );

			const way = container.querySelector(
				'.plume-credit-actions__own-key'
			);
			expect( way.textContent ).toBe(
				'Use your own Claude account through WordPress (no Plume credits, Anthropic bills you)'
			);
			expect( way.getAttribute( 'href' ) ).toBe( SETTINGS );
		} );

		it( 'tells other users who to ask', () => {
			window.plumeData = { ownKeyEnding: { useConnector: true } };
			render( {} );

			expect( container.textContent ).toContain(
				'Ask your site administrator to connect Claude in WordPress.'
			);
		} );

		it( 'says what the next version needs beside Get more credits', () => {
			window.plumeData = {
				ownKeyEnding: {
					useConnector: false,
					needsUpdate:
						'Version 3.0, which is still to come, will need WordPress 7.0.',
				},
			};
			render( { settingsUrl: SETTINGS } );

			expect( container.textContent ).toContain(
				'Version 3.0, which is still to come, will need WordPress 7.0.'
			);
			expect( container.textContent ).toContain(
				'Use your own API key (free)'
			);
		} );
	} );

	it( 'renders a primary button in the full variant', () => {
		render( {} );

		expect( pricingLink().classList.contains( 'button-primary' ) ).toBe(
			true
		);
		expect( pricingLink().textContent ).toBe( 'Get more credits →' );
	} );

	it( 'renders a plain link in the compact variant', () => {
		render( { compact: true, utmContent: 'low_credits' } );

		expect( pricingLink().classList.contains( 'button' ) ).toBe( false );
		expect( pricingLink().textContent ).toBe( 'Get more credits' );
		expect( pricingLink().getAttribute( 'href' ) ).toBe(
			'https://wpaimind.com/pricing?utm_source=plugin&utm_medium=chat&utm_content=low_credits'
		);
	} );

	it( 'records the click when a placement is set', async () => {
		render( { placement: 'out_of_credits', screen: 'editor' } );

		await click( pricingLink() );

		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				data: {
					event: 'upgrade_click',
					props: {
						placement: 'out_of_credits',
						screen: 'editor',
						plan: 'pricing',
					},
				},
			} )
		);
	} );

	it( 'records a low_credits click on the usage screen', async () => {
		render( {
			placement: 'low_credits',
			screen: 'usage',
			utmContent: 'low_credits',
			compact: true,
		} );

		await click( pricingLink() );

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				path: '/plume/v1/telemetry/event',
				data: {
					event: 'upgrade_click',
					props: {
						placement: 'low_credits',
						screen: 'usage',
						plan: 'pricing',
					},
				},
			} )
		);
	} );

	it( 'records nothing without a placement', async () => {
		render( { placement: null } );

		await click( pricingLink() );

		expect( apiFetch ).not.toHaveBeenCalled();
	} );
} );
