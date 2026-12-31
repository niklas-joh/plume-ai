/**
 * Unit tests for the chat beside the post: when the column shows, that it holds
 * the post's own chat, and that nothing it does loses the person's work.
 *
 * @see src/editor/chat/EditorChat.jsx
 */
import React from 'react';
import { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import EditorChat from '../../src/editor/chat/EditorChat';
import { leaveFor } from '../../src/editor/navigation';
import { requestOpenChat } from '../../src/shared/openChat';
import mountRoot from './helpers/mountRoot';

const editor = require( '@wordpress/data' );

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
	createPortal: jest.requireActual( 'react-dom' ).createPortal,
} ) );
jest.mock( '@wordpress/data', () => require( './helpers/editorData' ), {
	virtual: true,
} );
jest.mock( '@wordpress/blocks', () => ( {} ), { virtual: true } );
jest.mock( '../../src/editor/page/store', () => ( {
	registerStore: jest.fn(),
} ) );
const mockPost = {
	picked: null,
	changing: false,
	change: jest.fn( () => Promise.resolve( null ) ),
	apply: jest.fn(),
	used: [],
};
jest.mock( '../../src/editor/chat/postChange', () => ( {
	applyHere: ( postId, change ) => mockPost.apply( postId, change ),
	usePickedPart: () => mockPost.picked,
	useIsChanging: () => mockPost.changing,
	useIsUsed: ( change ) => mockPost.used.includes( change ),
	changePost: ( asked ) => mockPost.change( asked ),
	PostChangeCard: ( { card } ) => <p>{ `Change for ${ card.run }` }</p>,
	PostChangeMarks: () => null,
} ) );
jest.mock( '@wordpress/plugins', () => ( { registerPlugin: jest.fn() } ), {
	virtual: true,
} );
jest.mock(
	'@wordpress/editor',
	() => ( {
		PluginDocumentSettingPanel: ( { children } ) => (
			<div data-testid="settings">{ children }</div>
		),
		PluginMoreMenuItem: () => null,
	} ),
	{ virtual: true }
);
jest.mock( '../../src/editor/navigation', () => ( { leaveFor: jest.fn() } ) );
jest.mock( '../../src/editor/page/useChangeDesign', () => () => ( {} ) );
jest.mock( '../../src/editor/page/DesignPanel', () => ( {
	__esModule: true,
	default: () => <p>Design settings</p>,
	DesignControl: () => <button type="button">Design button</button>,
	DesignStatus: () => null,
} ) );

const updatePlan = {
	id: 'bbb222',
	plan_type: 'update',
	post_id: 12,
	changes: 'Tightens the intro.',
	new_content: '<p>Short intro.</p>',
};

/**
 * Routes apiFetch the way the REST API would answer.
 *
 * @param {Object}  options
 * @param {Array}   options.list     The post's chats.
 * @param {Array}   options.messages Messages of the open chat.
 * @param {Object}  options.waiting  The plan waiting in the open chat.
 * @param {Object}  options.reply    Answer to a sent message.
 * @param {Object}  options.screen   What `/chat-screen` adds to plumeData.
 * @param {boolean} options.fails    Whether `/chat-screen` fails.
 */
function mockApi( {
	list = [],
	messages = [],
	waiting = null,
	reply = { content: 'Done.' },
	screen = {},
	fails = false,
} = {} ) {
	apiFetch.mockImplementation( ( { path, method } ) => {
		if ( path === '/plume/v1/chat-screen' ) {
			return fails
				? Promise.reject( new Error( 'down' ) )
				: Promise.resolve( screen );
		}
		if ( path.startsWith( '/plume/v1/conversations?post_id=' ) ) {
			return Promise.resolve( list );
		}
		if ( path.endsWith( '/pending-plan' ) ) {
			return Promise.resolve( { pending_plan: waiting } );
		}
		if ( path.includes( '/preview' ) ) {
			return Promise.resolve( {
				post: { type: 'post', content: '<p>A long intro.</p>' },
				changes: [],
				skipped: [],
			} );
		}
		if ( path.endsWith( '/execute' ) ) {
			return Promise.resolve( { post_id: 12, edit_url: '/edit-12' } );
		}
		if ( ! method ) {
			return Promise.resolve( messages );
		}
		if ( path === '/plume/v1/conversations' ) {
			return Promise.resolve( { id: 3 } );
		}
		return Promise.resolve( reply );
	} );
}

const sent = ( method, path ) =>
	apiFetch.mock.calls
		.map( ( [ args ] ) => args )
		.filter( ( a ) => a.method === method && a.path.endsWith( path ) );
const asked = ( path ) =>
	apiFetch.mock.calls.filter( ( [ args ] ) => args.path === path );

describe( 'the chat beside the post', () => {
	let root;

	beforeAll( () => {
		window.HTMLElement.prototype.scrollIntoView = jest.fn();
	} );

	mountRoot( ( view ) => ( { root } = view ) );

	beforeEach( () => {
		editor.reset();
		apiFetch.mockReset();
		leaveFor.mockReset();
		// The parts of the editor's frame the column and its button go into.
		document.body.insertAdjacentHTML(
			'beforeend',
			`<div id="frame">
				<div class="editor-header__settings"><div class="interface-pinned-items"></div></div>
				<div class="interface-interface-skeleton"></div>
			</div>`
		);
		window.plumeData = { chatReady: true, chatUrl: '/chat' };
	} );

	afterEach( () => {
		document.getElementById( 'frame' ).remove();
		delete window.plumeData;
	} );

	const column = () => document.getElementById( 'plume-chat-column' );
	const box = () => column().querySelector( '.plume-composer__input' );
	const dialog = () => document.querySelector( '[role="dialog"]' );
	const find = ( label, within = document ) =>
		Array.from( within.querySelectorAll( 'button, a' ) ).find(
			( el ) =>
				el.getAttribute( 'aria-label' ) === label ||
				el.textContent.trim() === label
		);
	const click = async ( label, within ) => {
		await act( async () => {
			find( label, within ).click();
		} );
	};
	const type = async ( value ) => {
		const setter = Object.getOwnPropertyDescriptor(
			window.HTMLTextAreaElement.prototype,
			'value'
		).set;
		await act( async () => {
			setter.call( box(), value );
			box().dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
	};
	const send = async ( text ) => {
		await type( text );
		await act( async () => {
			box().dispatchEvent(
				new window.KeyboardEvent( 'keydown', {
					key: 'Enter',
					bubbles: true,
				} )
			);
		} );
	};

	async function mount( { open = true, ...options } = {} ) {
		if ( open ) {
			editor.setState( { preferences: { 'plume/chatOpen': true } } );
		}
		mockApi( options );
		await act( async () => {
			root.render( <EditorChat /> );
		} );
	}

	it( 'stays closed, asking for nothing, until the person opens it', async () => {
		await mount( { open: false } );

		expect( column().hidden ).toBe( true );
		expect( apiFetch ).not.toHaveBeenCalled();

		await click( 'Chat with Plume' );

		expect( column().hidden ).toBe( false );
		expect( editor.state.preferences[ 'plume/chatOpen' ] ).toBe( true );
		expect( asked( '/plume/v1/chat-screen' ) ).toHaveLength( 1 );
		expect( document.activeElement ).toBe( box() );
		expect( document.body.classList ).toContain( 'plume-chat-open' );
	} );

	it( "opens the post's latest chat and writes nothing in the address", async () => {
		const address = window.location.href;
		await mount( {
			list: [ { id: 9, title: 'Intro', post_id: 12 } ],
			messages: [ { id: 1, role: 'user', content: 'Tighten it' } ],
		} );

		expect( column().textContent ).toContain( 'Tighten it' );
		expect( window.location.href ).toBe( address );
		expect( column().querySelector( 'h1' ) ).toBeNull();
	} );

	describe( 'the chat the person came from', () => {
		const MESSAGES = [
			{ id: 1, role: 'user', content: 'Suggest a contact page' },
			{ id: 2, role: 'assistant', content: 'Here is **Contact**.' },
		];
		const peek = () => column().querySelector( '.plume-chat__peek' );
		const read = ( id ) =>
			asked( `/plume/v1/conversations/${ id }/messages` );
		const arriveFrom = ( query ) =>
			window.history.replaceState( null, '', `?post=12&${ query }` );
		const onPhone = () => {
			window.matchMedia = () => ( {
				matches: true,
				addEventListener() {},
				removeEventListener() {},
			} );
		};

		beforeEach( () => window.sessionStorage.clear() );
		afterEach( () => {
			window.sessionStorage.clear();
			window.history.replaceState( null, '', '/' );
			delete window.matchMedia;
		} );

		it( 'is the one the link names, though the post is not its first', async () => {
			arriveFrom( 'plume_chat=1&plume_conversation=42' );

			await mount( { messages: MESSAGES } );

			expect( read( 42 ) ).toHaveLength( 1 );
			expect( column().textContent ).toContain(
				'Suggest a contact page'
			);
		} );

		it( 'comes back after a reload, which drops the address', async () => {
			window.sessionStorage.setItem( 'plume_chat_12', '42' );

			await mount( { messages: MESSAGES } );

			expect( read( 42 ) ).toHaveLength( 1 );
		} );

		it( 'gives way to the post’s own newer chat after a reload', async () => {
			window.sessionStorage.setItem( 'plume_chat_12', '42' );

			await mount( { list: [ { id: 9 } ], messages: MESSAGES } );

			expect( read( 9 ) ).toHaveLength( 1 );
			expect( read( 42 ) ).toHaveLength( 0 );
		} );

		it( 'shows its last reply above the box on a phone, a tap opening it all', async () => {
			onPhone();
			arriveFrom( 'plume_page=1&plume_conversation=42' );

			await mount( { open: false, messages: MESSAGES } );

			expect( peek().textContent ).toBe( 'Here is Contact.' );
			expect( column().classList ).toContain( 'is-dock' );
			expect( document.activeElement ).not.toBe( box() );

			await act( async () => peek().click() );

			expect( column().classList ).not.toContain( 'is-dock' );
			expect( peek() ).toBeNull();
		} );

		it( 'shows the box for this visit to a person who had put it away', async () => {
			onPhone();
			editor.setState( { preferences: { 'plume/chatDocked': false } } );
			arriveFrom( 'plume_chat=1&plume_conversation=42' );

			await mount( { open: false, messages: MESSAGES } );

			expect( column().classList ).toContain( 'is-dock' );
			expect( editor.state.preferences[ 'plume/chatDocked' ] ).toBe(
				false
			);

			await click( 'Close', column() );

			expect( column().classList ).not.toContain( 'is-dock' );
		} );

		it( 'shows no last reply to a person who did not come from a chat', async () => {
			onPhone();

			await mount( {
				open: false,
				list: [ { id: 9 } ],
				messages: MESSAGES,
			} );

			expect( peek() ).toBeNull();
		} );
	} );

	it( "offers another try when the post's earlier chat cannot be read", async () => {
		editor.setState( { preferences: { 'plume/chatOpen': true } } );
		mockApi();
		const answer = apiFetch.getMockImplementation();
		apiFetch.mockImplementation( ( args ) =>
			args.path.includes( '?post_id=' )
				? Promise.reject( new Error( 'down' ) )
				: answer( args )
		);
		await act( async () => {
			root.render( <EditorChat /> );
		} );

		expect( column().textContent ).toContain(
			'Couldn’t load your earlier chat for this post.'
		);

		mockApi( {
			list: [ { id: 9, title: 'Intro', post_id: 12 } ],
			messages: [ { id: 1, role: 'user', content: 'Tighten it' } ],
		} );
		await click( 'Try again', column() );

		expect( column().textContent ).toContain( 'Tighten it' );
	} );

	it( 'sends an Elementor change to Plume, with no page squeezed beside the chat', async () => {
		await mount( {
			list: [ { id: 9, title: 'Heading', post_id: 12 } ],
			messages: [
				{
					id: 2,
					role: 'assistant',
					content: 'Here it is.',
					edit_card: {
						id: 7,
						title: 'Home',
						change: 'c1',
						elementor: { state: 'waiting' },
						preview: {
							answer: '',
							removed: [],
							lines: [ { label: 'Heading', after: 'Flowers' } ],
						},
					},
				},
			],
		} );

		expect(
			find( 'Open Plume to see it', column() ).getAttribute( 'href' )
		).toBe( 'admin.php?page=plume&chat=9' );
		expect( column().querySelector( '.plume-chat__draft' ) ).toBeNull();
	} );

	it( 'offers things to ask on an empty chat, and sends about this post', async () => {
		await mount();

		expect( box().placeholder ).toBe(
			'Ask about this post, or say what to change…'
		);
		expect(
			column().querySelectorAll( '.plume-home-chip' ).length
		).toBeGreaterThan( 0 );

		await send( 'Shorter please' );

		expect( sent( 'POST', '/conversations' )[ 0 ].data.post_id ).toBe( 12 );
		const message = sent( 'POST', '/messages' )[ 0 ].data;
		expect( message.surface ).toBe( 'editor_chat' );
		expect( message.context_post_id ).toBe( 12 );
	} );

	it( 'offers another try when the chat cannot be loaded', async () => {
		await mount( { fails: true } );

		expect( column().textContent ).toContain(
			'The chat could not be loaded.'
		);

		mockApi();
		await click( 'Try again', column() );

		expect( box() ).not.toBeNull();
	} );

	it( 'points to set-up on a site that has not been set up', async () => {
		await mount( { screen: { connection: { showCard: true } } } );

		expect( find( 'Set up Plume', column() ).getAttribute( 'href' ) ).toBe(
			'/chat'
		);
		expect( box() ).toBeNull();
	} );

	it( 'shows a waiting change as a card, and holds Review while there is unsaved work', async () => {
		editor.setState( { dirty: true } );
		await mount( { list: [ { id: 9 } ], waiting: updatePlan } );

		expect( dialog() ).toBeNull();
		expect(
			column().querySelector( 'p.screen-reader-text[role="status"]' )
				.textContent
		).toBe( 'An update is ready to review' );
		expect( find( 'Review', column() ).disabled ).toBe( true );
		expect( column().textContent ).toContain(
			'Plume reads the last saved version of this post.'
		);

		await act( async () => editor.setState( { dirty: false } ) );

		expect( find( 'Review', column() ).disabled ).toBe( false );
	} );

	it( 'sends nothing when the post turns unsaved after Review is open', async () => {
		await mount( { list: [ { id: 9 } ], waiting: updatePlan } );
		await click( 'Review', column() );
		editor.state.dirty = true;
		await click( 'Apply update' );

		expect( sent( 'POST', '/execute' ) ).toHaveLength( 0 );
		expect( dialog().textContent ).toContain(
			'You have changes that are not saved yet.'
		);
	} );

	it( 'holds SEO details until the post is saved, then applies them with saving locked', async () => {
		editor.setState( { dirty: true } );
		await mount( {
			list: [ { id: 9 } ],
			messages: [ { id: 1, role: 'assistant', content: 'Here.' } ],
			waiting: {
				id: 'ccc333',
				plan_type: 'seo',
				post_id: 12,
				post_title: 'Widgets',
				meta_title: 'Widgets guide',
			},
		} );

		expect( find( 'Apply SEO details', column() ).disabled ).toBe( true );

		await act( async () => editor.setState( { dirty: false } ) );
		await click( 'Apply SEO details', column() );

		expect( sent( 'POST', '/execute' )[ 0 ].data.meta_title ).toBe(
			'Widgets guide'
		);
		expect( editor.state.log[ 0 ] ).toMatch( /^lockSaving:plume-apply-/ );
		expect( leaveFor ).toHaveBeenCalledWith( '/edit-12' );
	} );

	it( 'discards SEO details that are dismissed', async () => {
		await mount( {
			list: [ { id: 9 } ],
			messages: [ { id: 1, role: 'assistant', content: 'Here.' } ],
			waiting: { id: 'ccc333', plan_type: 'seo', post_id: 12 },
		} );

		await click( 'Dismiss plan', column() );

		expect( sent( 'DELETE', '/plans/ccc333' ) ).toHaveLength( 1 );
		expect( find( 'Apply SEO details', column() ) ).toBeUndefined();
	} );

	it( 'opens the chat a waiting change came from, and puts that change in the post', async () => {
		window.sessionStorage.setItem(
			'plume_ask_12',
			JSON.stringify( {
				request: '',
				plan: 'bbb222',
				chat: 5,
			} )
		);
		editor.setState( { blocks: [ {} ] } );
		await mount( {
			open: false,
			list: [ { id: 9 } ],
			messages: [ { id: 1, role: 'user', content: 'Tighten it' } ],
			waiting: updatePlan,
		} );

		expect( editor.state.log ).toContain( 'applyPlan:12:bbb222' );
		expect( column().hidden ).toBe( false );
		expect( asked( '/plume/v1/conversations/5/messages' ) ).toHaveLength(
			1
		);
		expect( asked( '/plume/v1/conversations/9/messages' ) ).toHaveLength(
			0
		);
		expect( column().textContent ).toContain( 'Tighten it' );
		// It is in the post already, so there is nothing left to review here.
		expect( find( 'Review', column() ) ).toBeUndefined();
	} );

	it( 'applies an approved change to the open post with saving locked, then reloads', async () => {
		await mount( { list: [ { id: 9 } ], waiting: updatePlan } );
		await click( 'Review', column() );
		await click( 'Apply update' );

		expect( editor.state.log[ 0 ] ).toMatch( /^lockSaving:plume-apply-/ );
		expect( leaveFor ).toHaveBeenCalledWith( '/edit-12' );
	} );

	it( 'says when a waiting change is for another post', async () => {
		await mount( {
			list: [ { id: 9 } ],
			waiting: { ...updatePlan, post_id: 99 },
		} );

		expect( column().textContent ).toContain(
			'This change is for another post (ID 99)'
		);
	} );

	it( 'discards a cancelled change and returns to the message box', async () => {
		await mount( { list: [ { id: 9 } ], waiting: updatePlan } );
		await click( 'Review', column() );
		await click( 'Cancel', dialog() );

		expect( find( 'Review', column() ) ).toBeUndefined();
		expect( sent( 'DELETE', '/plans/bbb222' ) ).toHaveLength( 1 );
		expect( document.activeElement ).toBe( box() );
	} );

	it( 'keeps a revised change for the next look at it', async () => {
		await mount( {
			list: [ { id: 9 } ],
			waiting: updatePlan,
			reply: {
				content: 'Revised.',
				pending_plan: {
					...updatePlan,
					id: 'ddd444',
					changes: 'Even shorter.',
				},
			},
		} );
		await click( 'Review', column() );
		const feedback = dialog().querySelector(
			'.plume-review-drawer__feedback textarea'
		);
		await act( async () => {
			Object.getOwnPropertyDescriptor(
				window.HTMLTextAreaElement.prototype,
				'value'
			).set.call( feedback, 'Shorter' );
			feedback.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
		await click( 'Request revision', dialog() );

		expect( sent( 'POST', '/messages' )[ 0 ].data.surface ).toBe(
			'editor_chat'
		);

		await act( async () => {
			dialog().dispatchEvent(
				new window.KeyboardEvent( 'keydown', {
					key: 'Escape',
					bubbles: true,
					cancelable: true,
				} )
			);
		} );
		expect( dialog() ).toBeNull();
		await click( 'Review', column() );

		expect( dialog().textContent ).toContain( 'Even shorter.' );
	} );

	it( 'counts an upgrade click from here as the editor', async () => {
		await mount();
		mockApi();
		const answer = apiFetch.getMockImplementation();
		apiFetch.mockImplementation( ( args ) =>
			args.path.endsWith( '/messages' ) && args.method
				? Promise.reject( { code: 'rate_limit_exceeded' } )
				: answer( args )
		);

		await send( 'One more' );

		expect(
			column().querySelector(
				'.plume-out-of-credits-banner a[href*="/pricing"]'
			).href
		).toContain( 'utm_medium=editor' );
	} );

	it( 'offers no "Open in editor" for the post already open', async () => {
		await mount( {
			list: [ { id: 9 } ],
			messages: [ 12, 99 ].map( ( postId ) => ( {
				id: postId,
				role: 'assistant',
				content: 'Updated.',
				post_actions: [
					{
						action: 'post_updated',
						post_id: postId,
						edit_url: `/edit-${ postId }`,
					},
				],
			} ) ),
		} );

		const links = Array.from( column().querySelectorAll( 'a' ) )
			.filter( ( a ) => a.textContent.includes( 'Open in editor' ) )
			.map( ( a ) => a.getAttribute( 'href' ) );
		expect( links ).toEqual( [
			'http://localhost/edit-99?plume_chat=1&plume_conversation=9',
		] );
	} );

	it( 'offers no "Open the page" for the page already open', async () => {
		await mount( {
			list: [ { id: 9 } ],
			messages: [ 12, 99 ].map( ( postId ) => ( {
				id: postId,
				role: 'assistant',
				content: 'Made.',
				page_card: {
					id: `list-${ postId }`,
					title: `Page ${ postId }`,
					sections: 3,
					state: 'made',
					edit_url: `/wp-admin/post.php?post=${ postId }&action=edit`,
				},
			} ) ),
		} );

		const links = Array.from( column().querySelectorAll( 'a' ) )
			.filter( ( a ) => a.textContent === 'Open the page' )
			.map( ( a ) => a.getAttribute( 'href' ) );
		expect( links ).toHaveLength( 1 );
		expect( links[ 0 ] ).toContain( 'post=99' );
	} );

	it( 'applies a carried change to the page already open', async () => {
		await mount( {
			list: [ { id: 9 } ],
			messages: [
				{
					id: 1,
					role: 'assistant',
					content: 'Ready.',
					edit_card: {
						id: 12,
						title: 'Visit us',
						request: 'New hours',
						edit_url: '/wp-admin/post.php?post=12&action=edit',
						change: 'kept-1',
						preview: {
							answer: '',
							changes: [
								{ op: 'text', before: 'Daily', after: '10' },
							],
							addresses: { added: [], removed: [] },
						},
					},
				},
			],
		} );

		await click( 'Apply it', column() );

		expect( mockPost.apply ).toHaveBeenCalledWith( 12, 'kept-1' );
	} );

	it( 'locks saving when a reply says the open post was already changed', async () => {
		await mount( {
			reply: {
				content: 'Done.',
				post_actions: [ { action: 'post_updated', post_id: 12 } ],
			},
		} );
		await send( 'Change it' );

		expect( editor.state.savingLocks.has( 'plume-stale' ) ).toBe( true );
	} );

	it( 'keeps the typed words through closing and opening', async () => {
		await mount();
		await type( 'Half a thought' );

		await click( 'Close', column() );
		expect( column().hidden ).toBe( true );
		await click( 'Chat with Plume' );

		expect( box().value ).toBe( 'Half a thought' );
		expect( asked( '/plume/v1/chat-screen' ) ).toHaveLength( 1 );
	} );

	it( 'gives another post its own chat, and a template none', async () => {
		await mount();
		await type( 'About the first post' );

		await act( async () => editor.setState( { postId: 13 } ) );

		expect( box().value ).toBe( '' );
		expect( asked( '/plume/v1/conversations?post_id=13' ) ).toHaveLength(
			1
		);

		await act( async () => editor.setState( { postId: 'theme//single' } ) );

		expect( column() ).toBeNull();
		expect( find( 'Chat with Plume' ) ).toBeUndefined();
		expect( requestOpenChat() ).toBe( false );
	} );

	it( "stays out of the site editor's preview, which has no header", async () => {
		document.querySelector( '.editor-header__settings' ).remove();
		await mount();

		expect( column().hidden ).toBe( true );
		expect( document.body.classList ).not.toContain( 'plume-chat-open' );
	} );

	it( 'opens when the command asks for it', async () => {
		await mount( { open: false } );

		let taken;
		await act( async () => {
			taken = requestOpenChat();
		} );

		expect( taken ).toBe( true );
		expect( column().hidden ).toBe( false );
		expect( document.activeElement ).toBe( box() );
	} );

	it( 'opens when the address asks for it', async () => {
		window.history.replaceState( null, '', '?post=12&plume_chat=1' );
		try {
			await mount( { open: false } );

			expect( column().hidden ).toBe( false );
			expect( editor.state.preferences[ 'plume/chatOpen' ] ).toBe( true );
			expect( document.activeElement ).toBe( box() );
		} finally {
			window.history.replaceState( null, '', '/' );
		}
	} );

	it( 'leaves the focus in the post when the person moves there before the chat arrives', async () => {
		let arrive;
		mockApi();
		const answer = apiFetch.getMockImplementation();
		apiFetch.mockImplementation( ( args ) =>
			args.path === '/plume/v1/chat-screen'
				? new Promise( ( resolve ) => {
						arrive = () => resolve( {} );
					} )
				: answer( args )
		);
		await act( async () => {
			root.render( <EditorChat /> );
		} );
		await click( 'Chat with Plume' );
		expect( document.activeElement ).toBe( column() );

		const title = document.body.appendChild(
			document.createElement( 'input' )
		);
		title.focus();
		await act( async () => arrive() );

		expect( box() ).not.toBeNull();
		expect( document.activeElement ).toBe( title );

		// Asking again, with the chat already open, goes straight to the box.
		await act( async () => requestOpenChat() );
		expect( document.activeElement ).toBe( box() );

		title.focus();
		await act( async () => editor.setState( { dirty: true } ) );
		expect( document.activeElement ).toBe( title );
		title.remove();
	} );

	it( 'keeps undo and redo in the box away from the post', async () => {
		await mount();
		const editorShortcuts = jest.fn();
		document.addEventListener( 'keydown', editorShortcuts );
		const press = ( key ) =>
			box().dispatchEvent(
				new window.KeyboardEvent( 'keydown', {
					key,
					ctrlKey: true,
					bubbles: true,
				} )
			);

		press( 'z' );
		press( 'y' );
		expect( editorShortcuts ).not.toHaveBeenCalled();
		press( 's' );
		expect( editorShortcuts ).toHaveBeenCalledTimes( 1 );
		document.removeEventListener( 'keydown', editorShortcuts );
	} );

	it( "puts this post's chats first in History, and searches them", async () => {
		const now = new Date().toISOString();
		await mount( {
			list: [
				{ id: 9, title: 'About widgets', post_id: 12, updated_at: now },
				{ id: 8, title: 'Spring sale', post_id: null, updated_at: now },
			],
		} );

		await click( 'History', column() );

		const headings = Array.from(
			column().querySelectorAll( '.plume-conv-list__heading' )
		).map( ( el ) => el.textContent );
		expect( headings ).toEqual( [ 'This post', 'Everything else' ] );

		const search = column().querySelector( 'input[type="search"]' );
		const setter = Object.getOwnPropertyDescriptor(
			window.HTMLInputElement.prototype,
			'value'
		).set;
		await act( async () => {
			setter.call( search, 'spring' );
			search.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );

		const panel = column().querySelector( '.plume-history-panel' );
		expect( panel.textContent ).toContain( 'Spring sale' );
		expect( panel.textContent ).not.toContain( 'About widgets' );

		await act( async () => {
			Array.from( panel.querySelectorAll( 'button' ) )
				.find( ( b ) => b.textContent.includes( 'Spring sale' ) )
				.click();
		} );
		expect( document.activeElement ).toBe( box() );
	} );

	describe( 'beside a page', () => {
		const PAGE = { id: 12, post: true, title: 'Widgets' };
		const settings = () =>
			document.querySelector( '[data-testid="settings"]' );

		beforeEach( () => {
			editor.setState( { postType: 'page', blocks: [ {} ] } );
			mockPost.change.mockClear();
			window.sessionStorage.clear();
		} );

		it( 'words the box and what it offers for a page', async () => {
			await mount( { reply: { content: 'Done.', edit_card: PAGE } } );

			expect( box().getAttribute( 'placeholder' ) ).toBe(
				'Ask about this page, or say what to change…'
			);
			expect( find( 'Another layout', column() ) ).toBeDefined();
		} );

		it( 'names the picked section in the box', async () => {
			mockPost.picked = {
				id: 'block-b',
				words: 'Our prices',
				label: 'Section: What we make',
			};
			try {
				await mount();

				expect( column().textContent ).toContain(
					'Section: What we make'
				);
				expect( column().textContent ).not.toContain( 'Only change' );
			} finally {
				mockPost.picked = null;
			}
		} );

		it( 'shows a change sent from Plume’s screen above the box', async () => {
			window.sessionStorage.setItem(
				'plume_ask_12',
				JSON.stringify( { request: 'New hours', change: 'kept-1' } )
			);
			await mount( { open: false } );

			expect( editor.state.log ).toContain( 'apply:12:kept-1' );
			expect( column().hidden ).toBe( false );

			await act( async () =>
				editor.setState( {
					change: { tag: 'kept', result: null, controller: null },
				} )
			);
			expect( column().textContent ).toContain( 'Change for kept' );
		} );

		it( 'puts words left on Plume’s screen in the box, sending nothing', async () => {
			window.sessionStorage.setItem( 'plume_ask_12', 'New hours' );
			await mount( { open: false } );

			expect( box().value ).toBe( 'New hours' );
			expect( sent( 'POST', '/messages' ) ).toHaveLength( 0 );
			expect( mockPost.change ).not.toHaveBeenCalled();
		} );

		const changed = ( added, fields ) =>
			act( async () =>
				editor.setState( {
					change: {
						tag: 'run',
						controller: null,
						result: {
							after: 'changed',
							addresses: { added, removed: [] },
							fields,
						},
					},
				} )
			);

		it( 'opens the chat when a change brought an address, so it is read', async () => {
			await mount( { open: false } );

			await changed( [ 'https://example.test/new/' ] );

			expect( column().hidden ).toBe( false );
			expect( editor.state.log ).not.toContain( 'closeSidebar' );
		} );

		it( 'makes room on a phone after a change with no address', async () => {
			window.matchMedia = () => ( {
				matches: true,
				addEventListener() {},
				removeEventListener() {},
			} );
			try {
				await mount( { open: false } );

				await changed( [] );

				expect( editor.state.log ).toContain( 'closeSidebar' );
			} finally {
				delete window.matchMedia;
			}
		} );

		it( 'opens the chat on a phone when fields are left to set', async () => {
			window.matchMedia = () => ( {
				matches: true,
				addEventListener() {},
				removeEventListener() {},
			} );
			try {
				await mount( { open: false } );

				await changed( [], { changes: [], skipped: [] } );

				expect( column().hidden ).toBe( false );
			} finally {
				delete window.matchMedia;
			}
		} );

		it( 'puts a page’s design in the message box and in its settings', async () => {
			window.plumeData.pageDesign = { postId: 12, kept: true };
			await mount();

			expect( find( 'Design button', column() ) ).toBeDefined();
			expect( settings().textContent ).toContain( 'Design settings' );
		} );

		it( 'keeps the design in the settings while the chat is closed', async () => {
			window.plumeData.pageDesign = { postId: 12, kept: false };
			await mount( { open: false } );

			expect( document.body.textContent ).not.toContain(
				'Design button'
			);
			expect( settings().textContent ).toContain( 'Design settings' );
		} );

		it.each( [
			[ 'opens on a wide screen', 1600, true ],
			[ 'opens on a smaller computer screen', 1200, true ],
			[ 'stays closed where the page would be squeezed', 1000, false ],
		] )(
			'for a page opened from its card, %s',
			async ( _, width, open ) => {
				const before = window.innerWidth;
				window.innerWidth = width;
				// The address a page card gives.
				window.history.replaceState(
					null,
					'',
					'?post=12&plume_page=1&plume_chat=1'
				);
				try {
					await mount( { open: false } );

					expect( column().hidden ).toBe( ! open );
				} finally {
					window.history.replaceState( null, '', '/' );
					window.innerWidth = before;
				}
			}
		);
	} );

	describe( 'a change to the post', () => {
		const REPLY = {
			content: 'I will make that change.',
			edit_card: { id: 12, post: true, title: 'Widgets' },
		};
		const posted = () =>
			sent( 'POST', '/messages' ).map( ( call ) => call.data );

		beforeEach( () => {
			mockPost.picked = null;
			mockPost.changing = false;
			mockPost.change.mockClear();
		} );

		it( 'is asked for once, limited to the part picked when sent', async () => {
			mockPost.picked = { id: 'block-b', words: 'Opening hours' };
			await mount( { reply: REPLY } );

			expect( column().textContent ).toContain(
				'Only change: Opening hours'
			);

			await send( 'Shorten it' );

			const run = posted()[ 0 ].request_id;
			expect( posted()[ 0 ].quote ).toBe( 'Opening hours' );
			expect( posted()[ 0 ].open_post_id ).toBe( 12 );
			expect( mockPost.change ).toHaveBeenCalledTimes( 1 );
			expect( mockPost.change ).toHaveBeenCalledWith( {
				postId: 12,
				request: 'Shorten it',
				blockId: 'block-b',
				onCost: expect.any( Function ),
				history: [],
				tag: run,
			} );
			expect( column().textContent ).toContain( `Change for ${ run }` );
			expect(
				column().querySelector( '.plume-bubble__quote' ).textContent
			).toBe( 'Opening hours' );
		} );

		it( 'covers the whole post where nothing was picked', async () => {
			await mount( { reply: REPLY } );

			await send( 'Fix the spelling' );

			expect( posted()[ 0 ] ).not.toHaveProperty( 'quote' );
			expect( mockPost.change.mock.calls[ 0 ][ 0 ].blockId ).toBeNull();
		} );

		it( 'goes with the exchanges before it, so that "yes" is understood', async () => {
			await mount( { reply: REPLY } );

			await send( 'Shall I shorten it?' );
			await send( 'Yes, do that' );

			expect( mockPost.change.mock.calls[ 1 ][ 0 ].history ).toEqual( [
				{ asked: 'Shall I shorten it?', answered: REPLY.content },
			] );
		} );

		it( 'is not asked for when the reply was stopped', async () => {
			await mount( { reply: { ...REPLY, status: 'stopped' } } );

			await send( 'Shorten it' );

			expect( mockPost.change ).not.toHaveBeenCalled();
		} );

		it( 'holds the next message until it is in the post', async () => {
			mockPost.changing = true;
			await mount( { reply: REPLY } );

			await send( 'And the title' );

			expect( posted() ).toHaveLength( 0 );
			expect( box().value ).toBe( 'And the title' );
		} );
	} );
} );
