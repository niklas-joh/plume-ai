/**
 * Unit tests for ProvidersTab — default provider select and managed-provider notices.
 *
 * @see src/admin/settings/ProvidersTab.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import ProvidersTab from '../../src/admin/settings/ProvidersTab';
import { connectorLine } from '../../src/admin/settings/connectors';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
	createInterpolateElement:
		jest.requireActual( '@wordpress/element' ).createInterpolateElement,
} ) );

// The shared stub does not render per-option `disabled`; this one does.
jest.mock( '@wordpress/components', () => {
	const mockReact = require( 'react' );
	return {
		RadioControl: jest.requireActual( './__mocks__/components' ).RadioControl,
		Button: ( { children, onClick, disabled } ) =>
			mockReact.createElement(
				'button',
				{ onClick, disabled },
				children
			),
		SelectControl: ( { label, value, onChange, options = [], help } ) =>
			mockReact.createElement(
				mockReact.Fragment,
				null,
				mockReact.createElement(
					'select',
					{
						'aria-label': label,
						value,
						onChange: ( e ) => onChange( e.target.value ),
					},
					options.map( ( o ) =>
						mockReact.createElement(
							'option',
							{
								key: o.value,
								value: o.value,
								disabled: o.disabled,
							},
							o.label
						)
					)
				),
				help
					? mockReact.createElement(
							'p',
							{ 'data-help-for': label },
							help
						)
					: null
			),
		TextControl: ( { label, value, onChange, disabled, help, ref } ) =>
			mockReact.createElement(
				mockReact.Fragment,
				null,
				mockReact.createElement( 'input', {
					ref,
					'aria-label': label,
					value,
					disabled,
					onChange: ( e ) => onChange( e.target.value ),
				} ),
				help
					? mockReact.createElement(
							'p',
							{ 'data-help-for': label },
							help
						)
					: null
			),
		Modal: ( { children, title } ) =>
			mockReact.createElement(
				'div',
				{ role: 'dialog', 'aria-label': title },
				children
			),
		Notice: ( { children, status } ) =>
			mockReact.createElement(
				'div',
				{ role: 'status', 'data-status': status },
				children
			),
	};
} );

const NO_KEYS = { claude: false, openai: false, gemini: false };

// The confirmation Modal renders its own "Remove key" button, so look inside it.
function buttonIn( root, text ) {
	return Array.from( root.querySelectorAll( 'button' ) ).find(
		( b ) => b.textContent === text
	);
}

describe( 'ProvidersTab', () => {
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

	async function renderTab( settings ) {
		await act( async () => {
			root.render(
				<ProvidersTab
					settings={ settings }
					saveSettings={ jest.fn() }
					isSaving={ false }
				/>
			);
		} );
	}

	function option( selectLabel, value ) {
		const select = container.querySelector(
			`select[aria-label="${ selectLabel }"]`
		);
		return select.querySelector( `option[value="${ value }"]` );
	}

	it( 'disables and labels managed-disabled providers that have no own key', async () => {
		await renderTab( {
			default_provider: 'claude',
			managed_providers: [ 'claude' ],
			api_keys: NO_KEYS,
		} );

		const openai = option( 'Default AI Provider', 'openai' );
		const gemini = option( 'Default AI Provider', 'gemini' );
		expect( openai.disabled ).toBe( true );
		expect( openai.textContent ).toBe( 'OpenAI (needs your own API key)' );
		expect( gemini.disabled ).toBe( true );
		expect( gemini.textContent ).toBe( 'Gemini (needs your own API key)' );
		expect( option( 'Default AI Provider', 'claude' ).disabled ).toBe(
			false
		);
		expect( option( 'Default AI Provider', 'ollama' ).disabled ).toBe(
			false
		);
	} );

	it( 'enables a managed-disabled provider once the site has its own key', async () => {
		await renderTab( {
			default_provider: 'claude',
			managed_providers: [ 'claude' ],
			api_keys: { ...NO_KEYS, openai: '••••••' },
		} );

		const openai = option( 'Default AI Provider', 'openai' );
		expect( openai.disabled ).toBe( false );
		expect( openai.textContent ).toBe( 'OpenAI' );
		expect( option( 'Default AI Provider', 'gemini' ).disabled ).toBe(
			true
		);
	} );

	it( 'enables every provider when managed_providers is undefined', async () => {
		await renderTab( { default_provider: 'claude', api_keys: NO_KEYS } );

		[ 'claude', 'openai', 'gemini', 'ollama' ].forEach( ( id ) => {
			expect( option( 'Default AI Provider', id ).disabled ).toBe(
				false
			);
		} );
		expect( container.querySelector( '[role="status"]' ) ).toBeNull();
	} );

	it( 'enables every provider when managed_providers is null (pro_byok)', async () => {
		await renderTab( {
			default_provider: 'openai',
			managed_providers: null,
			api_keys: NO_KEYS,
		} );

		expect( option( 'Default AI Provider', 'openai' ).disabled ).toBe(
			false
		);
		expect( container.querySelector( '[role="status"]' ) ).toBeNull();
	} );

	it( 'leaves the Image Provider select unchanged', async () => {
		await renderTab( {
			default_provider: 'claude',
			managed_providers: [ 'claude' ],
			api_keys: NO_KEYS,
		} );

		const openai = option( 'Image Provider', 'openai' );
		const gemini = option( 'Image Provider', 'gemini' );
		expect( openai.disabled ).toBe( false );
		expect( openai.textContent ).toBe( 'OpenAI (GPT Image)' );
		expect( gemini.disabled ).toBe( false );
		expect( gemini.textContent ).toBe( 'Google Gemini' );
	} );

	describe( 'Automatic image provider', () => {
		const ROUTE = {
			automatic: true,
			show: true,
			url: 'https://example.test/wp-admin/options-connectors.php',
		};

		it( 'offers Automatic when the server says the AI Client is there', async () => {
			await renderTab( {
				default_provider: 'claude',
				api_keys: NO_KEYS,
				image_route: ROUTE,
			} );

			expect( option( 'Image Provider', 'auto' ) ).not.toBeNull();
			expect( option( 'Image Provider', 'auto' ).textContent ).toContain(
				'Automatic'
			);
		} );

		it( 'saves Automatic when it is chosen', async () => {
			const saveSettings = jest.fn();
			await act( async () => {
				root.render(
					<ProvidersTab
						settings={ {
							default_provider: 'claude',
							image_provider: 'gemini',
							api_keys: NO_KEYS,
							image_route: ROUTE,
						} }
						saveSettings={ saveSettings }
						isSaving={ false }
					/>
				);
			} );

			const select = container.querySelector(
				'select[aria-label="Image Provider"]'
			);
			await act( async () => {
				select.value = 'auto';
				select.dispatchEvent(
					new Event( 'change', { bubbles: true } )
				);
			} );

			expect( saveSettings ).toHaveBeenCalledWith( {
				image_provider: 'auto',
			} );
		} );

		it( 'does not offer Automatic without the AI Client', async () => {
			await renderTab( {
				default_provider: 'claude',
				api_keys: NO_KEYS,
				image_route: { automatic: false, show: false, url: '' },
			} );

			expect( option( 'Image Provider', 'auto' ) ).toBeNull();
		} );

		it( 'keeps a saved Automatic choice in the list even where it is not offered', async () => {
			await renderTab( {
				default_provider: 'claude',
				image_provider: 'auto',
				api_keys: NO_KEYS,
				image_route: { automatic: false, show: false, url: '' },
			} );

			const select = container.querySelector(
				'select[aria-label="Image Provider"]'
			);
			expect( option( 'Image Provider', 'auto' ) ).not.toBeNull();
			expect( select.value ).toBe( 'auto' );
		} );

		it( 'links to Connectors while Automatic is chosen and the server asks for it', async () => {
			await renderTab( {
				default_provider: 'claude',
				image_provider: 'auto',
				api_keys: NO_KEYS,
				image_route: ROUTE,
			} );

			const help = container.querySelector(
				'[data-help-for="Image Provider"]'
			);
			expect( help.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
				ROUTE.url
			);
			expect( help.textContent ).not.toMatch(
				/credit|upgrade|subscribe/i
			);
			// Alt text is still read through Gemini, and the help says so.
			expect( help.textContent ).toContain( 'Gemini' );
		} );

		it( 'shows no link while another provider is chosen', async () => {
			await renderTab( {
				default_provider: 'claude',
				image_provider: 'gemini',
				api_keys: NO_KEYS,
				image_route: ROUTE,
			} );

			const help = container.querySelector(
				'[data-help-for="Image Provider"]'
			);
			expect( help.querySelector( 'a' ) ).toBeNull();
		} );

		it( 'shows no link when the server does not ask for one', async () => {
			await renderTab( {
				default_provider: 'claude',
				image_provider: 'auto',
				api_keys: NO_KEYS,
				image_route: { automatic: true, show: false, url: '' },
			} );

			const help = container.querySelector(
				'[data-help-for="Image Provider"]'
			);
			expect( help.querySelector( 'a' ) ).toBeNull();
		} );
	} );

	it( 'says the image provider key may also be used for SEO alt text', async () => {
		await renderTab( {
			default_provider: 'claude',
			api_keys: NO_KEYS,
		} );

		const help = container.querySelector(
			'[data-help-for="Image Provider"]'
		);
		expect( help ).not.toBeNull();
		expect( help.textContent ).toContain( 'alt text' );
		expect( help.textContent ).toContain( 'API key' );
	} );

	describe( 'notice when the site has no own key', () => {
		it( 'tells the user chats use Claude', async () => {
			await renderTab( {
				default_provider: 'openai',
				managed_providers: [ 'claude' ],
				api_keys: NO_KEYS,
			} );

			const notice = container.querySelector( '[role="status"]' );
			expect( notice ).not.toBeNull();
			expect( notice.dataset.status ).toBe( 'info' );
			expect( notice.textContent ).toBe(
				'OpenAI is not available through the Plume service. Chats use Claude until you add your own OpenAI API key below.'
			);
		} );
	} );

	describe( 'notice when the site has an own key for another provider', () => {
		it( 'shows the "not available" text without promising Claude', async () => {
			await renderTab( {
				default_provider: 'openai',
				managed_providers: [ 'claude' ],
				api_keys: { ...NO_KEYS, claude: '••••••' },
			} );

			const notice = container.querySelector( '[role="status"]' );
			expect( notice ).not.toBeNull();
			expect( notice.textContent ).toBe(
				'OpenAI is not available through the Plume service. Add your own OpenAI API key or choose a different provider.'
			);
			expect( notice.textContent ).not.toContain( 'Chats use Claude' );
		} );
	} );

	it( 'shows no notice when the stored default is served by the Plume service', async () => {
		await renderTab( {
			default_provider: 'claude',
			managed_providers: [ 'claude' ],
			api_keys: NO_KEYS,
		} );

		expect( container.querySelector( '[role="status"]' ) ).toBeNull();
	} );

	describe( 'saving an API key', () => {
		let saveSettings;

		beforeEach( () => {
			apiFetch.mockReset();
			saveSettings = jest.fn( () => Promise.resolve( true ) );
		} );

		async function renderWithSave() {
			await act( async () => {
				root.render(
					<ProvidersTab
						settings={ {
							default_provider: 'claude',
							api_keys: NO_KEYS,
						} }
						saveSettings={ saveSettings }
						isSaving={ false }
					/>
				);
			} );
		}

		async function typeKey( label, value ) {
			const input = container.querySelector(
				`input[aria-label="${ label }"]`
			);
			const setter = Object.getOwnPropertyDescriptor(
				window.HTMLInputElement.prototype,
				'value'
			).set;
			await act( async () => {
				setter.call( input, value );
				input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			} );
		}

		async function typeKeyAndSave( label, value ) {
			await typeKey( label, value );
			const saveButton = container
				.querySelector( `input[aria-label="${ label }"]` )
				.closest( '.plume-field-input-group' )
				.querySelector( 'button' );
			await act( async () => {
				saveButton.click();
			} );
		}

		it( 'checks the key with the provider, then saves it', async () => {
			apiFetch.mockResolvedValue( { success: true } );
			await renderWithSave();

			await typeKeyAndSave( 'OpenAI', 'sk-good' );

			expect( apiFetch ).toHaveBeenCalledWith( {
				path: '/plume/v1/test-key',
				method: 'POST',
				data: { provider: 'openai', api_key: 'sk-good' },
			} );
			expect( saveSettings ).toHaveBeenCalledWith( {
				api_keys: { openai: 'sk-good' },
			} );
			expect( container.textContent ).toContain(
				'Key verified and saved.'
			);
		} );

		it( 'does not save a key the provider rejects, and says why', async () => {
			apiFetch.mockRejectedValue( {
				code: 'invalid_key',
				message: 'Incorrect API key provided',
			} );
			await renderWithSave();

			await typeKeyAndSave( 'OpenAI', 'sk-bad' );

			expect( saveSettings ).not.toHaveBeenCalled();
			const alert = container.querySelector( '.plume-key-status--error' );
			expect( alert ).not.toBeNull();
			expect( alert.textContent ).toContain(
				'Incorrect API key provided'
			);
			// The rejected key stays in the field so it can be corrected.
			expect(
				container.querySelector( 'input[aria-label="OpenAI"]' ).value
			).toBe( 'sk-bad' );
		} );

		it( 'still saves when the check itself could not run, and says so', async () => {
			apiFetch.mockRejectedValue( {
				code: 'verification_failed',
				message: 'The key could not be verified: Rate limit reached',
			} );
			await renderWithSave();

			await typeKeyAndSave( 'OpenAI', 'sk-unknown' );

			expect( saveSettings ).toHaveBeenCalledWith( {
				api_keys: { openai: 'sk-unknown' },
			} );
			expect(
				container.querySelector( '.plume-key-status--warning' )
			).not.toBeNull();
		} );

		it( 'keeps Save disabled for an empty value, so clearing the field removes nothing', async () => {
			await renderWithSave();

			await typeKey( 'OpenAI', 'x' );
			await typeKey( 'OpenAI', '  ' );

			const saveButton = container
				.querySelector( 'input[aria-label="OpenAI"]' )
				.closest( '.plume-field-input-group' )
				.querySelector( 'button' );
			expect( saveButton.disabled ).toBe( true );
			expect( apiFetch ).not.toHaveBeenCalledWith(
				expect.objectContaining( { path: '/plume/v1/test-key' } )
			);
			expect( saveSettings ).not.toHaveBeenCalled();
		} );
	} );

	describe( 'removing an API key (#1151)', () => {
		let saveSettings;

		/**
		 * Holds settings in state and merges each saved patch, like SettingsApp,
		 * so the tab re-renders from what was saved without a reload.
		 *
		 * @param {Object} props
		 * @param {Object} props.initial Settings the tab starts with.
		 * @return {ReactElement} The tab under test.
		 */
		function Harness( { initial } ) {
			const [ settings, setSettings ] = React.useState( initial );
			async function save( patch ) {
				await saveSettings( patch );
				setSettings( ( prev ) => ( { ...prev, ...patch } ) );
				return true;
			}
			return (
				<ProvidersTab
					settings={ settings }
					saveSettings={ save }
					isSaving={ false }
				/>
			);
		}

		beforeEach( () => {
			apiFetch.mockReset();
			saveSettings = jest.fn( () => Promise.resolve( true ) );
		} );

		async function renderHarness( initial ) {
			await act( async () => {
				root.render( <Harness initial={ initial } /> );
			} );
		}

		function groupFor( label ) {
			return container
				.querySelector( `input[aria-label="${ label }"]` )
				.closest( '.plume-field-input-group' );
		}

		function removeButton( label ) {
			return (
				Array.from(
					groupFor( label ).querySelectorAll( 'button' )
				).find( ( b ) => b.textContent === 'Remove key' ) ?? null
			);
		}

		async function click( element ) {
			await act( async () => {
				element.click();
			} );
		}

		const STORED_OPENAI = {
			default_provider: 'claude',
			api_keys: { ...NO_KEYS, openai: '••••••' },
			api_key_sources: { claude: '', openai: 'stored', gemini: '' },
		};

		it( 'shows Remove only for a provider with a saved key', async () => {
			await renderHarness( STORED_OPENAI );

			expect( removeButton( 'OpenAI' ) ).not.toBeNull();
			expect( removeButton( 'Claude (Anthropic)' ) ).toBeNull();
			expect( removeButton( 'Google Gemini' ) ).toBeNull();
		} );

		it( 'asks for confirmation, then sends an empty key and says it was removed', async () => {
			await renderHarness( STORED_OPENAI );

			await click( removeButton( 'OpenAI' ) );
			const dialog = container.querySelector( '[role="dialog"]' );
			expect( dialog ).not.toBeNull();
			expect( dialog.textContent ).toContain(
				'Remove the saved OpenAI API key? Plume will stop using your own key for OpenAI until you add a new one.'
			);
			expect( saveSettings ).not.toHaveBeenCalled();

			await click( buttonIn( dialog, 'Remove key' ) );

			expect( saveSettings ).toHaveBeenCalledWith( {
				api_keys: { openai: '' },
			} );
			expect( apiFetch ).not.toHaveBeenCalledWith(
				expect.objectContaining( { path: '/plume/v1/test-key' } )
			);
			expect( container.querySelector( '[role="dialog"]' ) ).toBeNull();
			expect( removeButton( 'OpenAI' ) ).toBeNull();
			const status = container.querySelector(
				'.plume-key-status--success'
			);
			expect( status.getAttribute( 'role' ) ).toBe( 'status' );
			expect( status.textContent ).toBe( 'Key removed.' );
			// The Remove button had focus and is gone, so focus moves to the field.
			expect( document.activeElement ).toBe(
				container.querySelector( 'input[aria-label="OpenAI"]' )
			);
		} );

		it( 'sends nothing when the removal is cancelled', async () => {
			await renderHarness( STORED_OPENAI );

			await click( removeButton( 'OpenAI' ) );
			await click(
				buttonIn(
					container.querySelector( '[role="dialog"]' ),
					'Cancel'
				)
			);

			expect( saveSettings ).not.toHaveBeenCalled();
			expect( container.querySelector( '[role="dialog"]' ) ).toBeNull();
			expect( removeButton( 'OpenAI' ) ).not.toBeNull();
		} );

		it( 'offers Remove straight after a key is saved, without a reload', async () => {
			apiFetch.mockResolvedValue( { success: true } );
			await renderHarness( {
				default_provider: 'claude',
				api_keys: NO_KEYS,
				api_key_sources: { claude: '', openai: '', gemini: '' },
			} );
			expect( removeButton( 'Google Gemini' ) ).toBeNull();

			const input = container.querySelector(
				'input[aria-label="Google Gemini"]'
			);
			const setter = Object.getOwnPropertyDescriptor(
				window.HTMLInputElement.prototype,
				'value'
			).set;
			await act( async () => {
				setter.call( input, 'g-key' );
				input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			} );
			await click(
				groupFor( 'Google Gemini' ).querySelector( 'button' )
			);

			expect( removeButton( 'Google Gemini' ) ).not.toBeNull();
		} );

		it( 'says a server key is set by the server, and offers no Remove', async () => {
			await renderHarness( {
				default_provider: 'claude',
				api_keys: { ...NO_KEYS, openai: '••••••' },
				api_key_sources: { claude: '', openai: 'env', gemini: '' },
			} );

			expect( removeButton( 'OpenAI' ) ).toBeNull();
			expect(
				container.querySelector( 'input[aria-label="OpenAI"]' ).disabled
			).toBe( true );
			const help = container.querySelector( '[data-help-for="OpenAI"]' );
			expect( help.textContent ).toBe(
				'Set by the server (OPENAI_API_KEY). Remove it there to change it.'
			);
			expect( help.querySelector( 'code' ).textContent ).toBe(
				'OPENAI_API_KEY'
			);
		} );

		it( 'disables a non-managed provider again once its key is removed', async () => {
			await renderHarness( {
				...STORED_OPENAI,
				managed_providers: [ 'claude' ],
			} );
			expect( option( 'Default AI Provider', 'openai' ).disabled ).toBe(
				false
			);

			await click( removeButton( 'OpenAI' ) );
			await click(
				buttonIn(
					container.querySelector( '[role="dialog"]' ),
					'Remove key'
				)
			);

			expect( option( 'Default AI Provider', 'openai' ).disabled ).toBe(
				true
			);
		} );
	} );

	describe( 'providers also connected in WordPress', () => {
		const SETTINGS = { default_provider: 'claude', api_keys: NO_KEYS };
		const CONNECTORS = {
			present: true,
			url: 'https://example.test/wp-admin/options-connectors.php',
			providers: {
				claude: { connected: false, source: '' },
				openai: { connected: true, source: 'connectors' },
				gemini: { connected: true, source: 'env' },
			},
		};

		const lines = () =>
			Array.from( container.querySelectorAll( '.plume-key-status' ) ).map(
				( p ) => p.textContent
			);

		beforeEach( () => {
			apiFetch.mockReset();
		} );

		it( 'asks the connectors route and says what Plume uses each connection for', async () => {
			apiFetch.mockResolvedValue( CONNECTORS );

			await renderTab( SETTINGS );

			expect( apiFetch ).toHaveBeenCalledWith( {
				path: '/plume/v1/settings/connectors',
			} );
			const text = lines().join( '\n' );
			expect( text ).toContain(
				'OpenAI is also connected in WordPress. Plume uses it for images when the Image Provider is Automatic. When your site has no API key of its own, Plume also writes SEO text through it, and posts started with "Write a post about a topic" or "Turn my notes into a post" in chat, so those do not use your Plume credits. Everything else you ask in chat, including changes to a draft, still uses your Plume credits and is not sent through this connection.'
			);
			expect( text ).toContain(
				'Google Gemini is also connected in WordPress. Plume uses it for images when the Image Provider is Automatic. When your site has no API key of its own, Plume also writes SEO text through it, and posts started with "Write a post about a topic" or "Turn my notes into a post" in chat, so those do not use your Plume credits. Everything else you ask in chat, including changes to a draft, still uses your Plume credits and is not sent through this connection. Its key is set by the server.'
			);
			expect( text ).not.toContain( 'Claude (Anthropic) is also' );
			expect( text ).toContain(
				'WordPress checks a key when you save it on its Connectors screen, and removes one it cannot verify.'
			);
			expect(
				container.querySelector( 'a[href$="options-connectors.php"]' )
			).not.toBeNull();
		} );

		it( 'says Anthropic writes text but makes no images', async () => {
			apiFetch.mockResolvedValue( {
				...CONNECTORS,
				providers: {
					...CONNECTORS.providers,
					claude: { connected: true, source: 'connectors' },
				},
			} );

			await renderTab( SETTINGS );

			expect( lines().join( '\n' ) ).toContain(
				'Claude (Anthropic) is also connected in WordPress. When your site has no API key of its own, Plume writes SEO text through it, and posts started with "Write a post about a topic" or "Turn my notes into a post" in chat, so those do not use your Plume credits. Everything else you ask in chat, including changes to a draft, still uses your Plume credits, and images do not use this connection.'
			);
		} );

		it( 'says a constant is set by the server', async () => {
			apiFetch.mockResolvedValue( {
				...CONNECTORS,
				providers: {
					...CONNECTORS.providers,
					openai: { connected: true, source: 'constant' },
				},
			} );

			await renderTab( SETTINGS );

			expect( lines().join( '\n' ) ).toContain(
				'OpenAI is also connected in WordPress. Plume uses it for images when the Image Provider is Automatic. When your site has no API key of its own, Plume also writes SEO text through it, and posts started with "Write a post about a topic" or "Turn my notes into a post" in chat, so those do not use your Plume credits. Everything else you ask in chat, including changes to a draft, still uses your Plume credits and is not sent through this connection. Its key is set by the server.'
			);
		} );

		it( 'shows only the static sentence when nothing is connected', async () => {
			apiFetch.mockResolvedValue( {
				...CONNECTORS,
				providers: {
					claude: { connected: false, source: '' },
					openai: { connected: false, source: '' },
					gemini: { connected: false, source: '' },
				},
			} );

			await renderTab( SETTINGS );

			expect( lines() ).toHaveLength( 1 );
			expect( lines()[ 0 ] ).toContain( 'WordPress checks a key' );
		} );

		it.each( [
			[ 'an empty address', '' ],
			[ 'a javascript address', 'javascript:alert(1)' ],
		] )( 'renders no link for %s', async ( _name, url ) => {
			apiFetch.mockResolvedValue( { ...CONNECTORS, url } );

			await renderTab( SETTINGS );

			// The sentences still show, so the link is the only thing withheld.
			expect( lines().join( '\n' ) ).toContain(
				'OpenAI is also connected'
			);
			expect(
				container.querySelector( '.plume-key-status a' )
			).toBeNull();
		} );

		it( 'shows nothing on a site without the AI Client', async () => {
			apiFetch.mockResolvedValue( {
				present: false,
				url: '',
				providers: {},
			} );

			await renderTab( SETTINGS );

			expect( lines() ).toEqual( [] );
		} );

		it( 'shows nothing when the request fails', async () => {
			apiFetch.mockRejectedValue( { code: 'rest_forbidden' } );

			await renderTab( SETTINGS );

			expect( lines() ).toEqual( [] );
		} );
	} );

	describe( 'Chat model', () => {
		const MODELS = [
			{ slug: 'claude', models: { 'claude-a': 'Claude A' } },
			{ slug: 'openai', models: { 'gpt-a': 'GPT A' } },
		];
		const select = () =>
			container.querySelector( 'select[aria-label="Chat model"]' );
		const choose = async ( label, value ) => {
			const el = container.querySelector(
				`select[aria-label="${ label }"]`
			);
			await act( async () => {
				el.value = value;
				el.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			} );
		};

		beforeEach( () => {
			apiFetch.mockImplementation( ( { path } ) =>
				Promise.resolve( '/plume/v1/providers' === path ? MODELS : {} )
			);
		} );

		afterEach( () => {
			apiFetch.mockReset();
		} );

		it( 'lists the default model and then those of the default provider', async () => {
			await renderTab( {
				default_provider: 'claude',
				api_keys: NO_KEYS,
			} );

			expect(
				[ ...select().options ].map( ( o ) => o.textContent )
			).toEqual( [ 'Default model', 'Claude A' ] );
		} );

		it( 'keeps a saved model that is no longer offered', async () => {
			await renderTab( {
				default_provider: 'claude',
				chat_model: 'claude-old',
				api_keys: NO_KEYS,
			} );

			expect( select().value ).toBe( 'claude-old' );
		} );

		it( 'is hidden when there is nothing to choose', async () => {
			apiFetch.mockImplementation( () =>
				Promise.reject( { data: { status: 404 } } )
			);
			await renderTab( {
				default_provider: 'claude',
				api_keys: NO_KEYS,
			} );

			expect( select() ).toBeNull();
		} );

		describe( 'on a Claude account connected in WordPress', () => {
			beforeEach( () => {
				window.plumeData = { connection: { route: 'connected' } };
			} );

			afterEach( () => {
				delete window.plumeData;
			} );

			it( 'lists the Claude models whatever the default provider says', async () => {
				await renderTab( {
					default_provider: 'openai',
					api_keys: NO_KEYS,
				} );

				expect(
					[ ...select().options ].map( ( o ) => o.textContent )
				).toEqual( [ 'Default model', 'Claude A' ] );
				expect( container.textContent ).toContain(
					'A chat that has started stays on its model.'
				);
			} );

			it( 'keeps the chat model when the default provider changes', async () => {
				const saveSettings = jest.fn();
				await act( async () => {
					root.render(
						<ProvidersTab
							settings={ {
								default_provider: 'claude',
								api_keys: NO_KEYS,
							} }
							saveSettings={ saveSettings }
							isSaving={ false }
						/>
					);
				} );

				await choose( 'Default AI Provider', 'openai' );

				expect( saveSettings ).toHaveBeenLastCalledWith( {
					default_provider: 'openai',
				} );
			} );

			it( 'does not offer a model saved for another connection', async () => {
				await renderTab( {
					default_provider: 'claude',
					chat_model: 'claude-old',
					api_keys: NO_KEYS,
				} );

				expect( select().value ).toBe( '' );
				expect( option( 'Chat model', 'claude-old' ) ).toBeNull();
			} );
		} );

		it( 'saves the choice, and clears it with another provider', async () => {
			const saveSettings = jest.fn();
			await act( async () => {
				root.render(
					<ProvidersTab
						settings={ {
							default_provider: 'claude',
							api_keys: NO_KEYS,
						} }
						saveSettings={ saveSettings }
						isSaving={ false }
					/>
				);
			} );

			await choose( 'Chat model', 'claude-a' );
			expect( saveSettings ).toHaveBeenLastCalledWith( {
				chat_model: 'claude-a',
			} );

			await choose( 'Default AI Provider', 'openai' );
			expect( saveSettings ).toHaveBeenLastCalledWith( {
				default_provider: 'openai',
				chat_model: '',
			} );
		} );
	} );

	describe( 'How Plume connects', () => {
		const CONNECTION = {
			route: 'managed',
			hasAiClient: true,
			hasOwnKey: false,
			providerReady: true,
			anyProviderReady: true,
			connectorsUrl: '/wp-admin/options-connectors.php',
			freeCredits: 100,
			isPro: false,
		};
		const SETTINGS = { default_provider: 'claude', api_keys: NO_KEYS };
		const radios = () => [
			...container.querySelectorAll( 'input[type="radio"]' ),
		];
		const pick = async ( index ) => {
			await act( async () => {
				radios()[ index ].click();
			} );
		};

		beforeEach( () => {
			apiFetch.mockReset();
			apiFetch.mockResolvedValue( [] );
			window.plumeData = { connection: { ...CONNECTION } };
		} );

		afterEach( () => {
			delete window.plumeData;
		} );

		const posts = () =>
			apiFetch.mock.calls
				.map( ( [ o ] ) => o )
				.filter( ( o ) => '/plume/v1/connection' === o.path )
				.map( ( o ) => o.data );

		it( 'offers the same two choices, with the stored route selected', async () => {
			await renderTab( SETTINGS );

			expect( container.querySelector( 'legend' ).textContent ).toBe(
				'How Plume connects'
			);
			expect( radios().map( ( r ) => r.checked ) ).toEqual( [
				true,
				false,
			] );
		} );

		it( 'switches to the provider without a statistics answer', async () => {
			await renderTab( SETTINGS );
			apiFetch.mockClear();
			apiFetch.mockResolvedValueOnce( { status: 'ready' } );

			await pick( 1 );

			expect( posts() ).toEqual( [ { route: 'connected' } ] );
			expect( radios()[ 1 ].checked ).toBe( true );
			expect( window.plumeData.connection.route ).toBe( 'connected' );
			// Each connection has its own chat models.
			expect( apiFetch ).toHaveBeenCalledWith( {
				path: '/plume/v1/providers',
			} );
		} );

		it( 'keeps the old route and says why when the provider is refused', async () => {
			await renderTab( SETTINGS );
			apiFetch.mockResolvedValueOnce( {
				status: 'refused',
				message: 'No provider answered.',
			} );

			await pick( 1 );

			expect( container.textContent ).toContain( 'No provider answered.' );
			expect( radios()[ 0 ].checked ).toBe( true );
		} );

		it( 'keeps a stored switch to credits and tries the same route again', async () => {
			window.plumeData.connection.route = 'connected';
			await renderTab( SETTINGS );
			apiFetch.mockResolvedValueOnce( {
				status: 'retry',
				message: '',
			} );

			await pick( 0 );

			expect( radios()[ 0 ].checked ).toBe( true );
			apiFetch.mockResolvedValueOnce( { status: 'ready' } );
			await act( async () => {
				buttonIn( container, 'Try again' ).click();
			} );
			expect( posts() ).toEqual( [
				{ route: 'managed' },
				{ route: 'managed' },
			] );
		} );

		it.each( [
			[ 'WordPress 6.9', { hasAiClient: false } ],
			[ 'a site with its own key', { hasOwnKey: true } ],
			[ 'a site on Ollama', { usesOllama: true } ],
		] )( 'is left out on %s', async ( name, overrides ) => {
			Object.assign( window.plumeData.connection, overrides );

			await renderTab( SETTINGS );

			expect( container.textContent ).not.toContain(
				'How Plume connects'
			);
		} );

		it.each( [
			[ 'managed', 'Plan my week uses your connected provider' ],
			[ 'connected', 'Plan my week uses Claude through WordPress' ],
		] )(
			'says who pays for Plan my week only with Plume Pro, on the %s route',
			async ( name, words ) => {
				Object.assign( window.plumeData.connection, {
					route: name,
					providerReady: true,
					anyProviderReady: true,
					isPro: true,
				} );
				await renderTab( SETTINGS );
				expect( container.textContent ).toContain( words );

				await act( async () => root.render( null ) );
				window.plumeData.connection.isPro = '';
				await renderTab( SETTINGS );
				expect( container.textContent ).not.toContain( 'Plan my week' );
			}
		);

		it( 'stays while chat runs on the provider, whatever other keys there are', async () => {
			Object.assign( window.plumeData.connection, {
				route: 'connected',
				usesConnected: true,
				hasOwnKey: true,
			} );

			await renderTab( SETTINGS );

			expect( radios() ).toHaveLength( 2 );
		} );

		it.each( [
			[ 'its own key', { hasOwnKey: true } ],
			[ 'Ollama', { usesOllama: true } ],
		] )(
			'keeps the way back, and says what is used, for %s',
			async ( name, overrides ) => {
				Object.assign( window.plumeData.connection, {
					route: 'connected',
					isPro: true,
					...overrides,
				} );

				await renderTab( SETTINGS );

				expect( radios() ).toHaveLength( 2 );
				expect( container.textContent ).toContain(
					'Plume writes with your own API key or Ollama for now'
				);
				expect( container.textContent ).not.toContain(
					'Plan my week uses'
				);
			}
		);

		it( 'drops the notices about chatting through Plume on the provider route', async () => {
			window.plumeData.connection.route = 'connected';

			await renderTab( {
				default_provider: 'openai',
				managed_providers: [ 'claude' ],
				api_keys: NO_KEYS,
			} );

			expect( container.textContent ).not.toContain( 'Chats use Claude' );
		} );

		it.each( [
			[ 'managed', 'Everything else you ask in chat, including changes to a draft, still uses your Plume credits' ],
			[ 'connected', 'Chat, posts and SEO text run on it' ],
		] )( 'describes the connection for the %s route', ( route, words ) => {
			expect(
				connectorLine( 'claude', { connected: true }, route )
			).toContain( words );
		} );
	} );
} );

