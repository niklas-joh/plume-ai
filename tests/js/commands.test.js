/**
 * Unit tests for the Plume command palette entries.
 *
 * @see src/commands/commands.jsx
 * @see src/commands/index.js
 */
import { isValidElement } from 'react';
import {
	buildPostCommands,
	buildStaticCommands,
	PLUME_SIDEBAR_ID,
} from '../../src/commands/commands';
import { OPEN_CHAT_EVENT, requestOpenChat } from '../../src/shared/openChat';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

// Store calls made by src/commands/index.js (`mock` prefix: allowed in jest.mock).
const mockStore = {
	commandsStore: { name: 'core/commands' },
	registerCommand: jest.fn(),
	registerCommandLoader: jest.fn(),
	openGeneralSidebar: jest.fn(),
	editor: null,
};

jest.mock(
	'@wordpress/commands',
	() => ( {
		get store() {
			return mockStore.commandsStore;
		},
	} ),
	{ virtual: true }
);

jest.mock(
	'@wordpress/data',
	() => ( {
		dispatch: ( store ) =>
			store === 'core/edit-post'
				? { openGeneralSidebar: mockStore.openGeneralSidebar }
				: {
						registerCommand: mockStore.registerCommand,
						registerCommandLoader: mockStore.registerCommandLoader,
					},
		useSelect: ( callback ) =>
			callback( ( name ) =>
				'core/editor' === name ? mockStore.editor : undefined
			),
	} ),
	{ virtual: true }
);

const BASE = 'https://example.test/wp-admin/admin.php?page=';
const URLS = {
	chat: `${ BASE }plume-chat`,
	write: `${ BASE }plume&plume_starter=write_post`,
	settings: `${ BASE }plume-settings`,
	seo: `${ BASE }plume-seo`,
	seoMissing: `${ BASE }plume-seo&filter=missing`,
};
const EMPTY_URLS = {
	chat: '',
	write: '',
	settings: '',
	seo: '',
	seoMissing: '',
};

const names = ( commands ) => commands.map( ( c ) => c.name );
const byName = ( commands, name ) => commands.find( ( c ) => c.name === name );

describe( 'buildStaticCommands', () => {
	const deps = () => ( { navigate: jest.fn(), openSidebar: jest.fn() } );

	it( 'offers every command when every URL is available', () => {
		const commands = buildStaticCommands(
			{ urls: URLS, editorSidebar: '' },
			deps()
		);
		expect( names( commands ) ).toEqual( [
			'plume/ask',
			'plume/generate-post',
			'plume/seo-missing',
			'plume/settings',
		] );
		commands.forEach( ( command ) => {
			expect( typeof command.label ).toBe( 'string' );
			expect( isValidElement( command.icon ) ).toBe( true );
			// The palette fills icons with CSS; only an inline style keeps the outline.
			expect( command.icon.props.style ).toEqual( { fill: 'none' } );
			expect( Array.isArray( command.keywords ) ).toBe( true );
		} );
		const seoMissing = byName( commands, 'plume/seo-missing' );
		expect( seoMissing.label ).toBe( 'Find posts with no SEO fields' );
		// The palette-admin screenshot searches "plume".
		expect( seoMissing.keywords ).toContain( 'Plume' );
		expect( seoMissing.keywords ).toContain( 'need SEO' );
	} );

	it.each( [
		[ 'chat', 'plume/ask' ],
		[ 'write', 'plume/generate-post' ],
		[ 'seoMissing', 'plume/seo-missing' ],
		[ 'settings', 'plume/settings' ],
	] )( 'leaves a command out when urls.%s is empty', ( key, name ) => {
		const commands = buildStaticCommands(
			{ urls: { ...URLS, [ key ]: '' } },
			deps()
		);
		expect( names( commands ) ).not.toContain( name );
		expect( commands ).toHaveLength( 3 );
	} );

	it( 'offers nothing without URLs or data', () => {
		expect( buildStaticCommands( { urls: EMPTY_URLS }, deps() ) ).toEqual(
			[]
		);
		expect( buildStaticCommands( undefined, deps() ) ).toEqual( [] );
	} );

	it.each( [
		[ 'the chat beside the post where it can', true, '1', true, 'column' ],
		[
			'the sidebar on a page with the change box',
			false,
			'1',
			true,
			'sidebar',
		],
		[ "Plume's own screen on a template", false, '1', false, 'screen' ],
		[ "Plume's own screen outside an editor", false, '', false, 'screen' ],
		[
			"Plume's own screen without Plume's editor script",
			false,
			'',
			true,
			'screen',
		],
	] )(
		'"Chat with Plume" opens %s',
		( _, took, editorSidebar, box, where ) => {
			const d = {
				...deps(),
				openChat: jest.fn( () => took ),
				hasChangeBox: () => box,
			};
			const close = jest.fn();
			byName(
				buildStaticCommands( { urls: URLS, editorSidebar }, d ),
				'plume/ask'
			).callback( { close } );

			expect( close ).toHaveBeenCalled();
			expect( d.openSidebar.mock.calls ).toEqual(
				'sidebar' === where ? [ [ PLUME_SIDEBAR_ID ] ] : []
			);
			expect( d.navigate.mock.calls ).toEqual(
				'screen' === where ? [ [ URLS.chat ] ] : []
			);
		}
	);

	it( 'names the sidebar as the editor registers it', () => {
		expect( PLUME_SIDEBAR_ID ).toBe( 'plume/plume-sidebar' );
	} );

	it( 'asks for the chat with an event the editor column can cancel', () => {
		const take = ( event ) => event.preventDefault();
		expect( requestOpenChat() ).toBe( false );
		window.addEventListener( OPEN_CHAT_EVENT, take );
		expect( requestOpenChat() ).toBe( true );
		window.removeEventListener( OPEN_CHAT_EVENT, take );
	} );

	it.each( [
		[ 'plume/generate-post', URLS.write ],
		[ 'plume/seo-missing', URLS.seoMissing ],
		[ 'plume/settings', URLS.settings ],
	] )( '%s closes the palette and opens %s', ( name, url ) => {
		const d = deps();
		const close = jest.fn();
		byName( buildStaticCommands( { urls: URLS }, d ), name ).callback( {
			close,
		} );
		expect( close ).toHaveBeenCalled();
		expect( d.navigate ).toHaveBeenCalledWith( url );
	} );
} );

describe( 'buildStaticCommands recording', () => {
	it.each( [
		[ 'plume/ask', 'chat', '' ],
		[ 'plume/ask', 'chat', '1' ],
		[ 'plume/generate-post', 'generator', '' ],
		[ 'plume/seo-missing', 'seo_list', '' ],
		[ 'plume/settings', 'settings', '' ],
	] )(
		'%s records %s before it leaves (editorSidebar "%s")',
		( name, step, editorSidebar ) => {
			const order = [];
			const d = {
				navigate: jest.fn( () => order.push( 'navigate' ) ),
				openSidebar: jest.fn( () => order.push( 'sidebar' ) ),
				hasChangeBox: () => true,
				record: jest.fn( ( s ) => order.push( `record:${ s }` ) ),
			};
			byName(
				buildStaticCommands( { urls: URLS, editorSidebar }, d ),
				name
			).callback( { close: () => order.push( 'close' ) } );
			expect( d.record ).toHaveBeenCalledTimes( 1 );
			expect( order[ 0 ] ).toBe( `record:${ step }` );
			expect( order[ 1 ] ).toBe( 'close' );
			expect( order ).toHaveLength( 3 );
		}
	);

	it( 'still runs the command when recording throws', () => {
		const navigate = jest.fn();
		byName(
			buildStaticCommands(
				{ urls: URLS },
				{
					navigate,
					openSidebar: jest.fn(),
					record: () => {
						throw new Error( 'telemetry down' );
					},
				}
			),
			'plume/generate-post'
		).callback( { close: jest.fn() } );
		expect( navigate ).toHaveBeenCalledWith( URLS.write );
	} );
} );

describe( 'buildPostCommands', () => {
	const build = ( overrides = {} ) =>
		buildPostCommands( {
			postId: 42,
			postType: 'post',
			status: 'draft',
			urls: URLS,
			navigate: jest.fn(),
			...overrides,
		} );

	it( 'offers SEO for a saved post', () => {
		const navigate = jest.fn();
		const close = jest.fn();
		const commands = build( { navigate } );
		expect( names( commands ) ).toEqual( [ 'plume/seo-current' ] );
		expect( commands[ 0 ].label ).toBe( 'Write SEO fields for this post' );
		expect( commands[ 0 ].keywords ).toContain( 'Plume' );
		expect( isValidElement( commands[ 0 ].icon ) ).toBe( true );
		expect( commands[ 0 ].icon.props.style ).toEqual( { fill: 'none' } );
		commands[ 0 ].callback( { close } );
		expect( close ).toHaveBeenCalled();
		expect( navigate ).toHaveBeenCalledWith( `${ URLS.seo }&post=42` );
	} );

	it( 'records seo before it leaves for the SEO screen', () => {
		const order = [];
		const commands = build( {
			navigate: () => order.push( 'navigate' ),
			record: ( step ) => order.push( `record:${ step }` ),
		} );
		commands[ 0 ].callback( { close: () => order.push( 'close' ) } );
		expect( order ).toEqual( [ 'record:seo', 'close', 'navigate' ] );
	} );

	it( 'says "this page" for a page', () => {
		expect( build( { postType: 'page' } )[ 0 ].label ).toBe(
			'Write SEO fields for this page'
		);
	} );

	it.each( [
		[ { postType: 'wp_template' } ],
		[ { postType: 'product' } ],
		[ { postId: 0 } ],
		[ { status: 'auto-draft' } ],
		[ { urls: { ...URLS, seo: '' } } ],
	] )( 'offers nothing for %p', ( overrides ) => {
		expect( build( overrides ) ).toEqual( [] );
	} );

	it( 'never offers a featured-image command', () => {
		expect( names( build() ) ).not.toContain( 'plume/image-current' );
	} );
} );

describe( 'index.js registration', () => {
	// React and react-dom come from the same isolate as index.js: a hook must
	// render with the React copy it imported.
	const load = () => {
		let mod;
		jest.isolateModules( () => {
			mod = {
				...require( '../../src/commands/index' ),
				React: require( 'react' ),
				createRoot: require( 'react-dom/client' ).createRoot,
				apiFetch: require( '@wordpress/api-fetch' ),
			};
		} );
		return mod;
	};

	beforeEach( () => {
		mockStore.commandsStore = { name: 'core/commands' };
		mockStore.registerCommand.mockClear();
		mockStore.registerCommandLoader.mockClear();
		mockStore.openGeneralSidebar.mockClear();
		mockStore.editor = null;
	} );

	afterEach( () => {
		delete window.plumeCommands;
		delete window.plumeData;
	} );

	it( 'registers nothing without window.plumeCommands', () => {
		load();
		expect( mockStore.registerCommand ).not.toHaveBeenCalled();
		expect( mockStore.registerCommandLoader ).not.toHaveBeenCalled();
	} );

	it( 'registers nothing, without throwing, when the commands store is missing', () => {
		window.plumeCommands = { urls: URLS, editorSidebar: '' };
		mockStore.commandsStore = undefined;
		expect( load ).not.toThrow();
		expect( mockStore.registerCommand ).not.toHaveBeenCalled();
	} );

	it( 'registers the static commands and the current-post loader', () => {
		window.plumeCommands = { urls: URLS, editorSidebar: '' };
		load();
		expect( mockStore.registerCommand ).toHaveBeenCalledTimes( 4 );
		expect( mockStore.registerCommandLoader ).toHaveBeenCalledTimes( 1 );
		const loader = mockStore.registerCommandLoader.mock.calls[ 0 ][ 0 ];
		expect( loader.name ).toBe( 'plume/current-post' );
		expect( loader.context ).toBe( 'entity-edit' );
		expect( typeof loader.hook ).toBe( 'function' );
	} );

	it( 'opens the sidebar through core/edit-post on a page with the change box', () => {
		window.plumeCommands = { urls: URLS, editorSidebar: '1' };
		window.plumeData = { pageEdit: {} };
		load();
		const ask = mockStore.registerCommand.mock.calls
			.map( ( [ c ] ) => c )
			.find( ( c ) => c.name === 'plume/ask' );
		ask.callback( { close: jest.fn() } );
		expect( mockStore.openGeneralSidebar ).toHaveBeenCalledWith(
			'plume/plume-sidebar'
		);
	} );

	it( 'records a command use as a command_palette next_step_click', () => {
		window.plumeCommands = { urls: URLS, editorSidebar: '1' };
		// The isolate loads its own api-fetch stub, the one index.js posts through.
		const { apiFetch } = load();
		mockStore.registerCommand.mock.calls
			.map( ( [ c ] ) => c )
			.find( ( c ) => c.name === 'plume/ask' )
			.callback( { close: jest.fn() } );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual( {
			event: 'next_step_click',
			props: {
				surface: 'command_palette',
				step: 'chat',
				trigger: 'command',
			},
		} );
	} );

	describe( 'usePlumePostCommands', () => {
		const runHook = ( { usePlumePostCommands, React, createRoot } ) => {
			let result;
			const Probe = () => {
				result = usePlumePostCommands();
				return null;
			};
			const root = createRoot( document.createElement( 'div' ) );
			React.act( () => root.render( React.createElement( Probe ) ) );
			React.act( () => root.unmount() );
			return result;
		};

		it( 'returns no commands where core/editor is absent', () => {
			window.plumeCommands = { urls: URLS };
			expect( runHook( load() ) ).toEqual( {
				commands: [],
				isLoading: false,
			} );
		} );

		it( 'returns the SEO command for the post being edited', () => {
			window.plumeCommands = { urls: URLS };
			mockStore.editor = {
				getCurrentPostId: () => 7,
				getCurrentPostType: () => 'page',
				getEditedPostAttribute: () => 'publish',
			};
			const { commands, isLoading } = runHook( load() );
			expect( isLoading ).toBe( false );
			expect( names( commands ) ).toEqual( [ 'plume/seo-current' ] );
			expect( commands[ 0 ].label ).toBe(
				'Write SEO fields for this page'
			);
		} );

		it( 'returns no commands for an unsaved new post', () => {
			window.plumeCommands = { urls: URLS };
			mockStore.editor = {
				getCurrentPostId: () => 8,
				getCurrentPostType: () => 'post',
				getEditedPostAttribute: () => 'auto-draft',
			};
			expect( runHook( load() ).commands ).toEqual( [] );
		} );
	} );
} );
