/**
 * Unit tests for FeaturesTab — module-enable settings grid.
 *
 * @see src/admin/settings/FeaturesTab.jsx
 */
import React from 'react';
import { act } from 'react';
import FeaturesTab from '../../src/admin/settings/FeaturesTab';
import mountRoot from './helpers/mountRoot';

// @wordpress/element re-exports React hooks.
jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

describe( 'FeaturesTab', () => {
	let container;
	let root;

	mountRoot( ( view ) => ( { container, root } = view ) );

	const render = ( settings, props = {} ) =>
		act( async () => {
			root.render(
				<FeaturesTab
					settings={ settings }
					values={ settings }
					setDraft={ jest.fn() }
					disabled={ false }
					saveBar={ {
						dirty: false,
						saving: false,
						failed: false,
						onSave: jest.fn(),
					} }
					saveSharing={ jest.fn().mockResolvedValue( true ) }
					{ ...props }
				/>
			);
		} );

	it( 'offers one switch for each of the three features on every plan', async () => {
		await render( { is_paid: false, enabled_modules: [ 'seo' ] } );

		const names = [ 'SEO', 'Images', 'Usage' ];
		names.forEach( ( name ) => {
			const toggle = container.querySelector(
				`input[aria-label="${ name }"]`
			);
			expect( toggle.disabled ).toBe( false );
			expect( toggle.checked ).toBe( name === 'SEO' );
		} );
		expect( container.textContent ).not.toContain( 'Requires Plume Pro' );
		expect( container.textContent ).not.toContain( 'Frontend Widget' );
	} );

	it( 'adds a feature to the draft when its switch is turned on', async () => {
		const setDraft = jest.fn();
		await render( { enabled_modules: [] }, { setDraft } );

		await act( async () => {
			container.querySelector( 'input[aria-label="SEO"]' ).click();
		} );

		expect( setDraft ).toHaveBeenCalledWith( {
			enabled_modules: [ 'seo' ],
		} );
	} );

	it( 'shows who can use Plume and adds a new choice to the draft', async () => {
		const setDraft = jest.fn();
		await render( { who_can_use: 'contributor' }, { setDraft } );
		const select = container.querySelector( 'select' );
		expect( select.value ).toBe( 'contributor' );

		await act( async () => {
			select.value = 'editor';
			select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );

		expect( setDraft ).toHaveBeenCalledWith( { who_can_use: 'editor' } );
	} );

	// ── Usage sharing ────────────────────────────────────────────────────────

	const usageToggle = () =>
		container.querySelector(
			'input[aria-label="Share usage statistics with Plume"]'
		);
	const statsToggle = () =>
		container.querySelector(
			'input[aria-label="Share managed-service request statistics"]'
		);

	it( 'reflects the stored usage-sharing consent', async () => {
		await render( {
			telemetry_consent: 'yes',
			telemetry_available: true,
		} );
		expect( usageToggle().checked ).toBe( true );
		expect( container.textContent ).not.toContain( 'What is shared?' );
	} );

	it( 'links Privacy policy with UTM tags in a new tab', async () => {
		await render( {} );
		const link = Array.from( container.querySelectorAll( 'a' ) ).find(
			( a ) => a.textContent.startsWith( 'Privacy policy' )
		);
		const url = new URL( link.href );
		expect( url.origin + url.pathname ).toBe(
			'https://wpaimind.com/privacy-policy'
		);
		expect( url.searchParams.get( 'utm_source' ) ).toBe( 'plugin' );
		expect( url.searchParams.get( 'utm_medium' ) ).toBe( 'settings' );
		expect( url.searchParams.get( 'utm_content' ) ).toBe( 'usage_sharing' );
		expect( link.target ).toBe( '_blank' );
		expect( link.rel ).toBe( 'noopener noreferrer' );
		expect( link.textContent ).toContain( '(opens in a new tab)' );
	} );

	it( 'keeps both statistics toggles below the save button and makes no unlinked-data claim', async () => {
		await render( { telemetry_available: true } );
		const section = usageToggle().closest( 'section' );
		expect( section.contains( statsToggle() ) ).toBe( true );
		const save = Array.from( container.querySelectorAll( 'button' ) ).find(
			( b ) => b.textContent === 'Save changes'
		);
		expect(
			save.compareDocumentPosition( section ) &
				window.Node.DOCUMENT_POSITION_FOLLOWING
		).toBeTruthy();
		expect( container.textContent ).not.toMatch( /anon[y]m/i );
	} );

	it( 'says what is shared and that it applies at once', async () => {
		await render( { telemetry_available: true } );
		const description = usageToggle()
			.closest( 'section' )
			.querySelector( 'p' ).textContent;
		expect( description ).toContain(
			'These two apply as soon as you change them.'
		);
		expect( usageToggle().getAttribute( 'aria-description' ) ).toBe(
			'Statistics on which features are used and where setup or AI requests fail, without your site address or content. Turning this off stops sharing and deletes this site’s install ID.'
		);
	} );

	it( 'is locked with its own explanation where sharing is not offered and not already on', async () => {
		await render( {
			telemetry_consent: 'unset',
			telemetry_available: false,
		} );
		expect( usageToggle().disabled ).toBe( true );
		expect( usageToggle().getAttribute( 'aria-description' ) ).toBe(
			'Usage sharing is turned off on this site.'
		);
	} );

	it( 'can still be turned off where sharing is no longer offered', async () => {
		const saveSharing = jest.fn().mockResolvedValue( true );
		await render(
			{ telemetry_consent: 'yes', telemetry_available: false },
			{ saveSharing }
		);
		expect( usageToggle().disabled ).toBe( false );
		await act( async () => {
			usageToggle().click();
		} );
		expect( saveSharing ).toHaveBeenCalledWith( {
			telemetry_consent: 'no',
		} );
	} );

	it( 'shows request statistics as on by default and says the screen is recorded', async () => {
		await render( {} );

		expect( statsToggle().checked ).toBe( true );
		expect( statsToggle().getAttribute( 'aria-description' ) ).toContain(
			'records each request’s feature and screen, model'
		);
	} );

	it( 'reflects a saved opt-out', async () => {
		await render( { share_usage_stats: false } );

		expect( statsToggle().checked ).toBe( false );
	} );

	describe( 'permission list', () => {
		const rows = [
			{
				action: 'create_post',
				label: 'Create posts and pages',
				description: 'Add a new post.',
				mode: 'ask',
			},
			{
				action: 'publish_post',
				label: 'Publish or schedule',
				description: 'Make a post public.',
				mode: 'allow',
			},
		];
		const select = ( name ) =>
			container.querySelector( `select[aria-label="${ name }"]` );

		it( 'is not shown when the server sends no list (not an administrator)', async () => {
			await render( {} );

			expect( container.textContent ).not.toContain(
				'What the assistant may do'
			);
		} );

		it( 'shows one named choice per action with its help and mode', async () => {
			await render( { tool_permissions: rows } );

			const create = select( 'Create posts and pages' );
			expect( create.value ).toBe( 'ask' );
			expect( create.getAttribute( 'aria-description' ) ).toBe(
				'Add a new post.'
			);
			expect( select( 'Publish or schedule' ).value ).toBe( 'allow' );
			expect(
				Array.from( create.options ).map( ( o ) => o.textContent )
			).toEqual( [ 'Never', 'Always ask', 'Approve all' ] );
		} );

		it( 'adds only the action that was changed to the draft', async () => {
			const setDraft = jest.fn();
			await render( { tool_permissions: rows }, { setDraft } );
			await act( async () => {
				const create = select( 'Create posts and pages' );
				create.value = 'never';
				create.dispatchEvent(
					new window.Event( 'change', { bubbles: true } )
				);
			} );

			expect( setDraft ).toHaveBeenCalledWith( {
				tool_permissions: { create_post: 'never' },
			} );
		} );

		it.each( [
			[
				'is saved as off',
				false,
				false,
				'Changes by the assistant are switched off above',
			],
			[
				'is being switched off',
				true,
				false,
				'Changes by the assistant will be switched off when you save.',
			],
			[
				'is being switched on',
				false,
				true,
				'Changes by the assistant stay switched off until you save.',
			],
		] )(
			'says what the choices are worth when the write switch %s',
			async ( _case, saved, chosen, note ) => {
				const settings = {
					tool_permissions: rows,
					enable_write_tools: saved,
				};
				await render( settings, {
					values: { ...settings, enable_write_tools: chosen },
				} );
				expect( container.textContent ).toContain( note );
			}
		);
	} );

	describe( 'other AI apps', () => {
		const server = {
			ready: true,
			address: 'https://example.test/wp-json/plume-mcp/v1',
			password_url:
				'https://example.test/wp-admin/authorize-application.php',
			install_url: '',
			sign_in: true,
		};
		const appsSwitch = () =>
			container.querySelector( '.plume-other-ai-apps input' );

		it( 'adds the switch to the draft, and shows the address only once it is saved on', async () => {
			const setDraft = jest.fn();
			await render(
				{ other_ai_apps: false, other_ai_apps_server: server },
				{ setDraft }
			);
			expect( container.textContent ).not.toContain( server.address );

			await act( async () => {
				appsSwitch().click();
			} );
			expect( setDraft ).toHaveBeenCalledWith( { other_ai_apps: true } );

			await render( {
				other_ai_apps: true,
				other_ai_apps_server: server,
			} );
			expect( container.textContent ).toContain( server.address );
			expect(
				container.querySelector( `a[href="${ server.password_url }"]` )
			).not.toBeNull();
		} );

		it( 'offers Claude on the web only where it can sign in', async () => {
			const claude = 'a[href="https://claude.ai/customize/connectors"]';
			await render( {
				other_ai_apps: true,
				other_ai_apps_server: server,
			} );
			expect( container.querySelector( claude ) ).not.toBeNull();

			await render( {
				other_ai_apps: true,
				other_ai_apps_server: { ...server, sign_in: false },
			} );
			expect( container.querySelector( claude ) ).toBeNull();
			expect( container.textContent ).toContain( 'needs HTTPS' );
		} );

		it( 'lets the person choose which of their apps may approve', async () => {
			const setDraft = jest.fn();
			const settings = {
				other_ai_apps: true,
				other_ai_apps_server: server,
				other_ai_apps_list: [
					{
						id: 'one',
						name: 'Claude Desktop',
						used: 'Created today',
					},
					{ id: 'two', name: 'Cursor', used: 'Created today' },
				],
				other_ai_apps_allowed: [ 'two' ],
			};
			await render( settings, { setDraft } );
			const box = ( name ) =>
				container.querySelector(
					`input[aria-label="Approve in ${ name }"]`
				);
			expect( box( 'Claude Desktop' ).checked ).toBe( false );
			expect( box( 'Cursor' ).checked ).toBe( true );

			await act( async () => {
				box( 'Claude Desktop' ).click();
			} );

			expect( setDraft ).toHaveBeenCalledWith( {
				other_ai_apps_allowed: [ 'two', 'one' ],
			} );
		} );

		it( 'offers only the MCP plugin to install while it is missing', async () => {
			await render( {
				other_ai_apps: false,
				other_ai_apps_server: {
					...server,
					ready: false,
					install_url:
						'https://example.test/wp-admin/plugin-install.php?tab=plugin-information&plugin=mcp-adapter',
				},
			} );

			const section = container.querySelector( '.plume-other-ai-apps' );
			expect( section.querySelector( 'input' ) ).toBeNull();
			expect( section.querySelector( 'a' ).href ).toContain(
				'plugin=mcp-adapter&TB_iframe=true'
			);
		} );

		it( 'is not shown to someone who cannot install the missing plugin', async () => {
			await render( {
				other_ai_apps_server: {
					...server,
					ready: false,
					install_url: '',
				},
			} );
			expect(
				container.querySelector( '.plume-other-ai-apps' )
			).toBeNull();
		} );
	} );
} );
