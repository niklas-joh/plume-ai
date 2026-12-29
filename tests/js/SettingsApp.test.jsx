/**
 * Unit tests for the Settings screen shell.
 *
 * @see src/admin/settings/SettingsApp.jsx
 */
import React from 'react';
import { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import SettingsApp from '../../src/admin/settings/SettingsApp';
import { applyPatch } from '../../src/admin/settings/draft';
import mountRoot from './helpers/mountRoot';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

// The Providers tab has its own tests and its own way of saving.
jest.mock( '../../src/admin/settings/ProvidersTab', () => () => (
	<div data-testid="providers-tab" />
) );

jest.mock( '../../src/admin/settings/PlanTab', () => ( {
	__esModule: true,
	...jest.requireActual( '../../src/admin/settings/PlanTab' ),
	default: ( { outdated } ) => (
		<div data-testid="plan-tab">{ outdated ? 'outdated' : 'current' }</div>
	),
} ) );

describe( 'SettingsApp — loading settings', () => {
	let container;
	let root;

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		apiFetch.mockReset();
	} );

	it( 'says the settings could not be loaded instead of loading forever', async () => {
		apiFetch.mockRejectedValue( { message: 'offline' } );

		await act( async () => {
			root.render( <SettingsApp /> );
		} );

		expect( container.textContent ).toContain(
			'Your settings could not be loaded.'
		);
		expect( container.textContent ).not.toContain( 'Loading settings…' );
	} );

	it( 'still opens Plan and usage when the settings could not be loaded', async () => {
		window.history.replaceState( null, '', '/?tab=usage' );
		apiFetch.mockRejectedValue( { message: 'offline' } );

		await act( async () => {
			root.render( <SettingsApp /> );
		} );
		window.history.replaceState( null, '', '/' );

		expect(
			container.querySelector( '[data-testid="plan-tab"]' ).textContent
		).toBe( 'current' );
	} );

	it( 'loads the settings when the user tries again', async () => {
		apiFetch.mockRejectedValueOnce( { message: 'offline' } );
		apiFetch.mockResolvedValue( { api_keys: {} } );

		await act( async () => {
			root.render( <SettingsApp /> );
		} );

		const retry = Array.from( container.querySelectorAll( 'button' ) ).find(
			( b ) => b.textContent.includes( 'Try again' )
		);
		await act( async () => {
			retry.click();
		} );

		expect(
			container.querySelector( '[data-testid="providers-tab"]' )
		).not.toBeNull();
	} );

	it( 'renders one h1 named Settings, with no gear-icon title bar', async () => {
		apiFetch.mockResolvedValue( { api_keys: {} } );

		await act( async () => {
			root.render( <SettingsApp /> );
		} );

		const headings = container.querySelectorAll( 'h1' );
		expect( headings ).toHaveLength( 1 );
		expect( headings[ 0 ].textContent ).toBe( 'Settings' );
		expect( container.querySelector( '.plume-settings-title' ) ).toBeNull();
	} );
} );

describe( 'SettingsApp: saving the Voice and Features tabs', () => {
	let container;
	let root;
	let server;
	let posts;
	// 'offline' saves nothing; 'lost' saves and then loses the answer.
	let outage;
	// When set, POST requests wait until the test lets them go.
	let hold;

	mountRoot( ( view ) => ( { container, root } = view ) );

	const row = ( action, label ) => ( {
		action,
		label,
		description: `${ label } description.`,
		mode: 'ask',
	} );

	beforeEach( () => {
		server = {
			api_keys: {},
			site_voice: 'Friendly.',
			enabled_modules: [ 'usage', 'seo' ],
			allowed_post_types: [ 'post' ],
			available_post_types: [
				{ slug: 'post', label: 'Post' },
				{ slug: 'page', label: 'Page' },
				{ slug: 'book', label: 'Book' },
			],
			enable_write_tools: true,
			tool_permissions: [
				row( 'create_post', 'Create posts and pages' ),
				row( 'publish_post', 'Publish or schedule' ),
			],
			share_usage_stats: true,
			telemetry_consent: 'no',
			telemetry_available: true,
		};
		posts = [];
		outage = null;
		hold = null;
		apiFetch.mockReset();
		apiFetch.mockImplementation( async ( { method, data } ) => {
			if ( method !== 'POST' ) {
				if ( outage === 'offline' ) {
					throw new Error( 'offline' );
				}
				return JSON.parse( JSON.stringify( server ) );
			}
			posts.push( data );
			if ( hold ) {
				await hold;
			}
			if ( outage === 'offline' ) {
				throw new Error( 'offline' );
			}
			server = applyPatch( server, data );
			if ( outage === 'lost' ) {
				throw new Error( 'lost' );
			}
			return { saved: true };
		} );
	} );

	const byName = ( name ) =>
		container.querySelector( `[aria-label="${ name }"]` );
	const button = ( text ) =>
		Array.from( container.querySelectorAll( 'button' ) ).find(
			( b ) => b.textContent === text
		);
	const saveButton = () => button( 'Save changes' );
	const canSave = () =>
		saveButton().getAttribute( 'aria-disabled' ) !== 'true';
	const postType = ( label ) =>
		Array.from( container.querySelectorAll( 'label' ) )
			.find( ( l ) => l.textContent.startsWith( label ) )
			.querySelector( 'input' );
	const unsaved = () =>
		container.textContent.includes( 'You have unsaved changes.' );
	const failed = () =>
		container.textContent.includes( 'Your changes could not be saved.' );
	const voiceBox = () => container.querySelector( 'textarea' );

	const click = ( element ) =>
		act( async () => {
			element.click();
		} );

	const choose = ( name, value ) =>
		act( async () => {
			const select = byName( name );
			select.value = value;
			select.dispatchEvent(
				new window.Event( 'change', { bubbles: true } )
			);
		} );

	const type = ( text ) =>
		act( async () => {
			const setter = Object.getOwnPropertyDescriptor(
				window.HTMLTextAreaElement.prototype,
				'value'
			).set;
			setter.call( voiceBox(), text );
			voiceBox().dispatchEvent(
				new window.Event( 'input', { bubbles: true } )
			);
		} );

	const open = async ( name ) => {
		if ( ! container.firstChild ) {
			await act( async () => {
				root.render( <SettingsApp /> );
			} );
		}
		await click(
			Array.from( container.querySelectorAll( '[role="tab"]' ) ).find(
				( t ) => t.textContent === name
			)
		);
	};

	it( 'sends nothing until "Save changes", then only what changed, in one request', async () => {
		await open( 'Features' );
		expect( canSave() ).toBe( false );

		await click( postType( 'Page' ) );
		await click( postType( 'Book' ) );
		await choose( 'Create posts and pages', 'never' );
		expect( posts ).toEqual( [] );
		expect( unsaved() ).toBe( true );

		await click( saveButton() );

		expect( posts ).toEqual( [
			{
				allowed_post_types: [ 'post', 'page', 'book' ],
				tool_permissions: { create_post: 'never' },
			},
		] );
		expect( unsaved() ).toBe( false );
		expect( canSave() ).toBe( false );
		expect( container.textContent ).toContain( 'Saved successfully' );
	} );

	it( 'has Plan and usage loaded again only after something it shows has changed', async () => {
		const plan = async () => {
			await open( 'Plan and usage' );
			return container.querySelector( '[data-testid="plan-tab"]' )
				.textContent;
		};
		window.plumeData = { connection: { route: 'managed' } };

		await open( 'Features' );
		await click( byName( 'SEO' ) );
		expect( await plan() ).toBe( 'current' );

		await open( 'Features' );
		await click( byName( 'Usage' ) );
		expect( await plan() ).toBe( 'current' );
		await open( 'Features' );
		await click( saveButton() );
		expect( await plan() ).toBe( 'outdated' );

		await open( 'Features' );
		await click( byName( 'Usage' ) );
		await click( saveButton() );
		expect( await plan() ).toBe( 'current' );

		// What the Providers tab does after a change of connection.
		await open( 'Features' );
		window.plumeData.connection = { route: 'connected' };
		expect( await plan() ).toBe( 'outdated' );
		delete window.plumeData;
	} );

	it( 'leaves nothing to save when a switch is put back', async () => {
		await open( 'Features' );

		await click( byName( 'SEO' ) );
		expect( unsaved() ).toBe( true );
		await click( byName( 'SEO' ) );

		expect( unsaved() ).toBe( false );
		expect( canSave() ).toBe( false );
	} );

	it( 'keeps changes across tabs and saves each tab on its own', async () => {
		await open( 'Features' );
		await click( byName( 'Images' ) );
		await open( 'Voice' );
		expect( canSave() ).toBe( false );
		await type( 'Plain and short.' );
		await open( 'Features' );

		expect( byName( 'Images' ).checked ).toBe( true );
		await click( saveButton() );

		expect( posts ).toEqual( [
			{ enabled_modules: [ 'usage', 'seo', 'images' ] },
		] );
		await open( 'Voice' );
		expect( voiceBox().value ).toBe( 'Plain and short.' );
		expect( unsaved() ).toBe( true );
	} );

	it( 'keeps every choice after a failed save, and saves on the next try', async () => {
		await open( 'Voice' );
		await type( 'Plain and short.' );
		await open( 'Features' );
		await click( byName( 'SEO' ) );
		await choose( 'Publish or schedule', 'never' );
		outage = 'offline';

		await click( saveButton() );

		expect( failed() ).toBe( true );
		expect( byName( 'SEO' ).checked ).toBe( false );
		expect( byName( 'Publish or schedule' ).value ).toBe( 'never' );
		expect( container.textContent ).not.toContain( 'Save failed' );
		await open( 'Voice' );
		expect( voiceBox().value ).toBe( 'Plain and short.' );
		expect( failed() ).toBe( false );

		outage = null;
		await click( saveButton() );
		await open( 'Features' );
		await click( saveButton() );

		expect( server.site_voice ).toBe( 'Plain and short.' );
		expect( server.enabled_modules ).toEqual( [ 'usage' ] );
		expect( failed() ).toBe( false );
		expect( unsaved() ).toBe( false );
	} );

	it( 'marks nothing as unsaved when the server took the change but its answer was lost', async () => {
		await open( 'Features' );
		await click( byName( 'SEO' ) );
		outage = 'lost';

		await click( saveButton() );

		expect( byName( 'SEO' ).checked ).toBe( false );
		expect( unsaved() ).toBe( false );
		expect( failed() ).toBe( false );
		expect( container.textContent ).toContain( 'Saved successfully' );
	} );

	it( 'leaves unsaved only the permission the server does not have', async () => {
		await open( 'Features' );
		await choose( 'Create posts and pages', 'never' );
		await choose( 'Publish or schedule', 'allow' );
		outage = 'offline';
		apiFetch.mockImplementationOnce( async () => {
			server.tool_permissions[ 0 ].mode = 'never';
			throw new Error( 'partly saved' );
		} );
		apiFetch.mockImplementationOnce( async () =>
			JSON.parse( JSON.stringify( server ) )
		);

		await click( saveButton() );
		outage = null;
		posts = [];
		await click( saveButton() );

		expect( posts ).toEqual( [
			{ tool_permissions: { publish_post: 'allow' } },
		] );
	} );

	it( 'disables the draft controls while a save runs', async () => {
		let release;
		await open( 'Features' );
		await click( byName( 'SEO' ) );
		hold = new Promise( ( resolve ) => {
			release = resolve;
		} );

		await click( saveButton() );

		expect( byName( 'SEO' ).disabled ).toBe( true );
		expect( postType( 'Page' ).disabled ).toBe( true );
		expect( byName( 'Create posts and pages' ).disabled ).toBe( true );
		await open( 'Voice' );
		expect( voiceBox().disabled ).toBe( true );

		await act( async () => {
			release();
		} );
		expect( voiceBox().disabled ).toBe( false );
	} );

	it( 'cannot save a voice over 2,000 characters', async () => {
		await open( 'Voice' );

		await type( 'a'.repeat( 2001 ) );

		expect( canSave() ).toBe( false );
		expect( container.textContent ).toContain(
			'Shorten the text to save it.'
		);
		await click( saveButton() );
		expect( posts ).toEqual( [] );
	} );

	it( 'saves a usage sharing switch at once and leaves the draft alone', async () => {
		let release;
		await open( 'Features' );
		await click( byName( 'SEO' ) );
		hold = new Promise( ( resolve ) => {
			release = resolve;
		} );
		const stats = () =>
			byName( 'Share managed-service request statistics' );

		await click( stats() );

		expect( posts ).toEqual( [ { share_usage_stats: false } ] );
		expect( stats().disabled ).toBe( true );
		expect( stats().checked ).toBe( true );

		await act( async () => {
			release();
		} );

		expect( stats().checked ).toBe( false );
		expect( stats().disabled ).toBe( false );
		expect( unsaved() ).toBe( true );
		expect( byName( 'SEO' ).checked ).toBe( false );

		await click( byName( 'Share usage statistics with Plume' ) );
		expect( posts[ 1 ] ).toEqual( { telemetry_consent: 'yes' } );
	} );

	it( 'says beside a usage sharing switch that it could not be saved', async () => {
		await open( 'Features' );
		outage = 'offline';

		await click( byName( 'Share usage statistics with Plume' ) );

		expect( byName( 'Share usage statistics with Plume' ).checked ).toBe(
			false
		);
		expect( container.textContent ).toContain(
			'This choice could not be saved.'
		);
		expect( container.textContent ).not.toContain( 'Save failed' );
	} );

	it( 'shows a sharing choice the server took even though its answer was lost', async () => {
		await open( 'Features' );
		outage = 'lost';

		await click( byName( 'Share usage statistics with Plume' ) );

		expect( byName( 'Share usage statistics with Plume' ).checked ).toBe(
			true
		);
		expect( container.textContent ).not.toContain(
			'This choice could not be saved.'
		);
	} );

	it( 'lets only one tab save at a time', async () => {
		let release;
		await open( 'Features' );
		await click( byName( 'SEO' ) );
		await open( 'Voice' );
		await type( 'Plain and short.' );
		await open( 'Features' );
		hold = new Promise( ( resolve ) => {
			release = resolve;
		} );
		await click( saveButton() );

		await open( 'Voice' );
		expect( canSave() ).toBe( false );

		await act( async () => {
			release();
		} );
		expect( canSave() ).toBe( true );
	} );

	it( 'asks before leaving the page only while something is unsaved', async () => {
		const leaving = () => {
			const event = new window.Event( 'beforeunload', {
				cancelable: true,
			} );
			window.dispatchEvent( event );
			return event.defaultPrevented;
		};
		await open( 'Features' );
		expect( leaving() ).toBe( false );

		await click( byName( 'SEO' ) );
		await open( 'Providers' );
		expect( leaving() ).toBe( true );

		await open( 'Features' );
		await click( saveButton() );
		expect( leaving() ).toBe( false );
	} );
} );


describe( 'SettingsApp: tab named in the address', () => {
	let container;
	let root;

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( { api_keys: {} } );
	} );

	afterEach( () => {
		window.history.replaceState( null, '', '/' );
	} );

	const selectedTab = async () => {
		await act( async () => {
			root.render( <SettingsApp /> );
		} );
		return container.querySelector( '[role="tab"][aria-selected="true"]' )
			.textContent;
	};

	it( 'opens the tab named by ?tab=', async () => {
		window.history.replaceState( null, '', '/?page=plume-settings&tab=voice' );
		expect( await selectedTab() ).toBe( 'Voice' );
	} );

	it( 'drops the link to the plan once another tab is chosen', async () => {
		window.history.replaceState( null, '', '/?tab=usage#plume-plan' );
		expect( await selectedTab() ).toBe( 'Plan and usage' );
		expect( window.location.hash ).toBe( '#plume-plan' );

		await act( async () => {
			container.querySelector( '[role="tab"]' ).click();
		} );
		expect( window.location.hash ).toBe( '' );
	} );

	it.each( [ [ 'an unknown tab', 'nope' ], [ 'markup', '<script>' ], [ 'nothing', '' ] ] )(
		'opens the first tab for %s',
		async ( _label, value ) => {
			window.history.replaceState( null, '', `/?tab=${ encodeURIComponent( value ) }` );
			expect( await selectedTab() ).toBe( 'Providers' );
		}
	);
} );
