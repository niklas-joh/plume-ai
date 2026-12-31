/**
 * Unit tests for ChatApp — the root chat shell component.
 *
 * @see src/admin/components/Chat/ChatApp.jsx
 */
import React from 'react';
import { act } from 'react';
import ChatApp from '../../src/admin/components/Chat/ChatApp';
import { resetContentGapsCache } from '../../src/shared/contentGaps';
import mountRoot from './helpers/mountRoot';

// @wordpress/element re-exports React hooks. Mock it to forward to React so
// useState/useEffect/useRef are available in the jsdom environment without
// needing the full WordPress build pipeline.
jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

/**
 * Open the chat screen at an address, as a page load would.
 *
 * @param {string} query Query string after `page=plume`.
 */
function visit( query = '' ) {
	window.history.replaceState(
		{},
		'',
		`/wp-admin/admin.php?page=plume${ query }`
	);
}

// Provide the global plumeData the component reads on initialisation.
beforeAll( () => {
	global.window.plumeData = {
		defaultProvider: 'claude',
		restUrl: 'http://localhost/wp-json/plume/v1',
		nonce: 'test-nonce',
	};
	// jsdom does not implement scrollIntoView; MessageList.jsx calls it whenever
	// the message list re-renders, which only the tests below actually trigger.
	window.HTMLElement.prototype.scrollIntoView = jest.fn();
} );

afterAll( () => {
	delete global.window.plumeData;
} );

describe( 'ChatApp', () => {
	let container;
	let root;

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		// The content-gaps request is memoised per page load; reset it so each
		// test fetches afresh. The open chat lives in the address.
		resetContentGapsCache();
		visit();
		// apiFetch resolves with empty arrays by default so the component does
		// not enter an error state during mount.
		const apiFetch = require( '@wordpress/api-fetch' );
		apiFetch.mockResolvedValue( [] );
	} );

	it( 'opens on the home, with one heading and the box', async () => {
		await act( async () => {
			root.render( <ChatApp /> );
		} );

		const headings = container.querySelectorAll( 'h1' );
		expect( headings ).toHaveLength( 1 );
		expect( headings[ 0 ].textContent ).toBe( 'Plume' );
		expect( container.querySelector( '.plume-home' ) ).not.toBeNull();
		expect(
			container.querySelector( '.plume-composer__input' ).tagName
		).toBe( 'TEXTAREA' );
		// The screen sits inside the app layout so it fills the viewport.
		expect(
			container.querySelector( '.plume-screen--app .plume-chat' )
		).not.toBeNull();
	} );

	it( 'asks for no provider list and has no side panels', async () => {
		const apiFetch = require( '@wordpress/api-fetch' );
		apiFetch.mockClear();
		await act( async () => {
			root.render( <ChatApp /> );
		} );

		expect(
			apiFetch.mock.calls.map( ( [ args ] ) => args.path )
		).not.toContain( '/plume/v1/providers' );
		expect( container.querySelector( 'aside' ) ).toBeNull();
	} );

	describe( 'registration-retry on send', () => {
		// Controlled <textarea> — React tracks its own value setter, so a plain
		// `textarea.value = …` is invisible to it. Bypassing via the native
		// prototype setter and dispatching `input` is the standard workaround
		// for driving a React-controlled field without @testing-library.
		function typeAndSubmit( container, text ) {
			const textarea = container.querySelector(
				'.plume-composer__input'
			);
			const setter = Object.getOwnPropertyDescriptor(
				window.HTMLTextAreaElement.prototype,
				'value'
			).set;
			setter.call( textarea, text );
			textarea.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			textarea.dispatchEvent(
				new KeyboardEvent( 'keydown', {
					key: 'Enter',
					bubbles: true,
				} )
			);
		}

		afterEach( () => {
			jest.useRealTimers();
		} );

		it( 'silently retries once on a not_registered error and shows no error bubble when the retry succeeds', async () => {
			jest.useFakeTimers();
			const apiFetch = require( '@wordpress/api-fetch' );
			let messageCalls = 0;
			apiFetch.mockImplementation( ( { path, method } ) => {
				if ( path === '/plume/v1/conversations' && method === 'POST' ) {
					return Promise.resolve( {
						id: 1,
						title: 'New conversation',
					} );
				}
				if (
					path === '/plume/v1/conversations/1/messages' &&
					method === 'POST'
				) {
					messageCalls += 1;
					if ( 1 === messageCalls ) {
						return Promise.reject( {
							code: 'not_registered',
							message: 'Connecting…',
						} );
					}
					return Promise.resolve( {
						content: 'Hello back',
						model: 'claude',
						credits: 1,
					} );
				}
				return Promise.resolve( [] );
			} );

			await act( async () => {
				root.render( <ChatApp /> );
			} );

			await act( async () => {
				typeAndSubmit( container, 'Hi there' );
			} );

			// The first attempt has failed and the 3s retry timer is pending —
			// advance it and let the retried apiFetch promise settle.
			await act( async () => {
				jest.advanceTimersByTime( 3000 );
				await Promise.resolve();
				await Promise.resolve();
			} );

			expect( messageCalls ).toBe( 2 );
			expect(
				container.querySelector( '.plume-bubble--error' )
			).toBeNull();
			expect( container.textContent ).toContain( 'Hello back' );
			const sends = apiFetch.mock.calls.filter(
				( [ args ] ) =>
					args.path === '/plume/v1/conversations/1/messages' &&
					args.method === 'POST'
			);
			expect( sends ).toHaveLength( 2 );
			for ( const [ args ] of sends ) {
				expect( args.data.surface ).toBe( 'admin_chat' );
			}
		} );

		it( 'shows exactly one error bubble when the retry also fails, without retrying a second time', async () => {
			jest.useFakeTimers();
			const apiFetch = require( '@wordpress/api-fetch' );
			let messageCalls = 0;
			apiFetch.mockImplementation( ( { path, method } ) => {
				if ( path === '/plume/v1/conversations' && method === 'POST' ) {
					return Promise.resolve( {
						id: 1,
						title: 'New conversation',
					} );
				}
				if (
					path === '/plume/v1/conversations/1/messages' &&
					method === 'POST'
				) {
					messageCalls += 1;
					return Promise.reject( {
						code: 'not_registered',
						message: 'Connecting this site to Plume AI.',
					} );
				}
				return Promise.resolve( [] );
			} );

			await act( async () => {
				root.render( <ChatApp /> );
			} );

			await act( async () => {
				typeAndSubmit( container, 'Hi there' );
			} );

			await act( async () => {
				jest.advanceTimersByTime( 3000 );
				await Promise.resolve();
				await Promise.resolve();
			} );

			expect( messageCalls ).toBe( 2 );
			expect(
				container.querySelectorAll( '.plume-bubble--error' ).length
			).toBe( 1 );
		} );

		it( 'shows exactly one error bubble immediately for a site_unreachable error, without retrying', async () => {
			jest.useFakeTimers();
			const apiFetch = require( '@wordpress/api-fetch' );
			let messageCalls = 0;
			apiFetch.mockImplementation( ( { path, method } ) => {
				if ( path === '/plume/v1/conversations' && method === 'POST' ) {
					return Promise.resolve( {
						id: 1,
						title: 'New conversation',
					} );
				}
				if (
					path === '/plume/v1/conversations/1/messages' &&
					method === 'POST'
				) {
					messageCalls += 1;
					// Contrast with 'not_registered': this code is a permanent
					// verification failure and must never be silently retried.
					return Promise.reject( {
						code: 'site_unreachable',
						message: 'Could not reach this site from the internet.',
					} );
				}
				return Promise.resolve( [] );
			} );

			await act( async () => {
				root.render( <ChatApp /> );
			} );

			await act( async () => {
				typeAndSubmit( container, 'Hi there' );
			} );

			// Advance well past the retry delay to confirm no retry ever fires.
			await act( async () => {
				jest.advanceTimersByTime( 3000 );
				await Promise.resolve();
				await Promise.resolve();
			} );

			expect( messageCalls ).toBe( 1 );
			expect(
				container.querySelectorAll( '.plume-bubble--error' ).length
			).toBe( 1 );
			expect( container.textContent ).toContain(
				'Could not reach this site from the internet.'
			);
		} );

		it( 'retries a failed message without duplicating it', async () => {
			const apiFetch = require( '@wordpress/api-fetch' );
			let messageCalls = 0;
			apiFetch.mockImplementation( ( { path, method } ) => {
				if ( path === '/plume/v1/conversations' && method === 'POST' ) {
					return Promise.resolve( {
						id: 1,
						title: 'New conversation',
					} );
				}
				if (
					path === '/plume/v1/conversations/1/messages' &&
					method === 'POST'
				) {
					messageCalls += 1;
					return messageCalls === 1
						? Promise.reject( {
								code: 'provider_error',
								message: 'Upstream unavailable.',
							} )
						: Promise.resolve( { content: 'Here you go.' } );
				}
				return Promise.resolve( [] );
			} );

			await act( async () => {
				root.render( <ChatApp /> );
			} );
			await act( async () => {
				typeAndSubmit( container, 'Five post ideas' );
			} );

			const retry = Array.from(
				container.querySelectorAll( 'button' )
			).find( ( b ) => b.textContent.includes( 'Try again' ) );
			expect( retry ).toBeDefined();

			await act( async () => {
				retry.click();
			} );

			expect( messageCalls ).toBe( 2 );
			expect(
				container.querySelectorAll( '.plume-bubble--error' ).length
			).toBe( 0 );
			const userBubbles = Array.from(
				container.querySelectorAll( '.plume-bubble--user' )
			).filter( ( b ) => b.textContent.includes( 'Five post ideas' ) );
			expect( userBubbles.length ).toBe( 1 );
			expect( container.textContent ).toContain( 'Here you go.' );
		} );

		it( 'shows the credits notice with next steps, not a bare error, when credits run out', async () => {
			const apiFetch = require( '@wordpress/api-fetch' );
			apiFetch.mockImplementation( ( { path, method } ) => {
				if ( path === '/plume/v1/conversations' && method === 'POST' ) {
					return Promise.resolve( {
						id: 1,
						title: 'New conversation',
					} );
				}
				if (
					path === '/plume/v1/conversations/1/messages' &&
					method === 'POST'
				) {
					// The body the chat route sends when the managed service's
					// monthly credits are exhausted.
					return Promise.reject( {
						code: 'rate_limit_exceeded',
						message: 'Monthly usage limit reached.',
					} );
				}
				return Promise.resolve( [] );
			} );

			await act( async () => {
				root.render( <ChatApp /> );
			} );

			await act( async () => {
				typeAndSubmit( container, 'Hi there' );
			} );

			expect(
				container.querySelector( '.plume-out-of-credits-banner' )
			).not.toBeNull();
			expect(
				container.querySelectorAll( '.plume-bubble--error' ).length
			).toBe( 0 );
		} );

		it( 'offers next steps under a reply that changed a post', async () => {
			const apiFetch = require( '@wordpress/api-fetch' );
			apiFetch.mockImplementation( ( { path, method } ) => {
				if ( path === '/plume/v1/conversations' && method === 'POST' ) {
					return Promise.resolve( {
						id: 1,
						title: 'New conversation',
					} );
				}
				if (
					path === '/plume/v1/conversations/1/messages' &&
					method === 'POST'
				) {
					return Promise.resolve( {
						content: 'SEO done.',
						tools_called: [ 'generate_seo_meta' ],
						post_actions: [
							{
								action: 'seo_applied',
								post_id: 7,
								post_type: 'post',
								title: 'Launch post',
								edit_url:
									'https://example.test/wp-admin/post.php?post=7&action=edit',
							},
						],
					} );
				}
				return Promise.resolve( [] );
			} );

			await act( async () => {
				root.render( <ChatApp /> );
			} );
			await act( async () => {
				typeAndSubmit( container, 'Write SEO for my launch post' );
			} );

			const group = container.querySelector(
				'.plume-bubble__next-steps [role="group"]'
			);
			expect( group ).not.toBeNull();
			expect( group.textContent ).toContain(
				'SEO fields saved for ‘Launch post’.'
			);
			expect( group.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
				'https://example.test/wp-admin/post.php?post=7&action=edit&plume_chat=1&plume_conversation=1'
			);
		} );
	} );

	it( 'keeps the credits notice of an opened chat in line with the box', async () => {
		visit( '&chat=5' );
		window.plumeData.credits = { left: 0, limit: 100 };
		const apiFetch = require( '@wordpress/api-fetch' );
		apiFetch.mockImplementation( ( { path } ) =>
			Promise.resolve(
				path === '/plume/v1/conversations/5/messages'
					? [ { role: 'user', content: 'Write about herbs' } ]
					: []
			)
		);

		try {
			await act( async () => {
				root.render( <ChatApp /> );
			} );

			expect(
				container.querySelector(
					'.plume-chat__notices .plume-out-of-credits-banner'
				)
			).not.toBeNull();
		} finally {
			delete window.plumeData.credits;
		}
	} );

	it( 'keeps next steps on a reply after a reload', async () => {
		visit( '&chat=5' );
		const apiFetch = require( '@wordpress/api-fetch' );
		apiFetch.mockImplementation( ( { path } ) => {
			if ( path === '/plume/v1/conversations/5/messages' ) {
				// Rebuilt server-side from the stored { action, post_id }.
				return Promise.resolve( [
					{ role: 'user', content: 'Write about herbs' },
					{
						role: 'assistant',
						content: 'Here is a plan.',
						post_actions: [
							{
								action: 'post_created',
								post_id: 9,
								post_type: 'post',
								title: 'Spring herbs',
								edit_url:
									'https://example.test/wp-admin/post.php?post=9&action=edit',
							},
						],
					},
				] );
			}
			return Promise.resolve( [] );
		} );

		await act( async () => {
			root.render( <ChatApp /> );
		} );

		const group = container.querySelector(
			'.plume-bubble__next-steps [role="group"]'
		);
		expect( group ).not.toBeNull();
		expect( group.textContent ).toContain( 'Post created.' );
		expect( group.textContent ).toContain( 'Open in editor' );
		expect( group.querySelector( 'a' ).className ).toBe(
			'plume-next-step-chip'
		);
	} );

	it( 'shows a pending "New post" plan again after a reload', async () => {
		visit( '&chat=5' );
		const apiFetch = require( '@wordpress/api-fetch' );
		apiFetch.mockImplementation( ( { path } ) => {
			if ( path === '/plume/v1/conversations/5/pending-plan' ) {
				return Promise.resolve( {
					pending_plan: {
						id: 'abc123',
						plan_type: 'create',
						title: 'Spring herbs',
						outline: 'Basil, mint, chives.',
						post_status: 'draft',
						post_type: 'post',
					},
				} );
			}
			if ( path === '/plume/v1/conversations/5/messages' ) {
				return Promise.resolve( [
					{ role: 'user', content: 'Write about herbs' },
					{ role: 'assistant', content: 'Here is a plan.' },
				] );
			}
			if ( path.includes( '/preview' ) ) {
				return Promise.resolve( {
					post: null,
					proposed: '<p>Basil, mint, chives.</p>',
					changes: [],
					skipped: [],
				} );
			}
			return Promise.resolve( [] );
		} );

		await act( async () => {
			root.render( <ChatApp /> );
		} );

		// Opens in the side drawer, so the whole post can be read, not as a card.
		const drawer = container.querySelector( '.plume-review-drawer' );
		expect( drawer ).not.toBeNull();
		expect( drawer.textContent ).toContain( 'Review New Post' );
		expect( drawer.textContent ).toContain( 'Spring herbs' );
		expect( container.querySelector( '.plume-plan-card' ) ).toBeNull();
	} );

	it( 'keeps a dismissed restored plan away after the next reply', async () => {
		visit( '&chat=5' );
		const apiFetch = require( '@wordpress/api-fetch' );
		apiFetch.mockImplementation( ( { path, method } ) => {
			if ( path === '/plume/v1/conversations/5/pending-plan' ) {
				return Promise.resolve( {
					pending_plan: {
						id: 'abc123',
						plan_type: 'seo',
						post_id: 7,
						post_title: 'Spring herbs',
						meta_title: 'Spring herbs guide',
					},
				} );
			}
			if ( path === '/plume/v1/conversations/5/messages' ) {
				return method === 'POST'
					? Promise.resolve( { content: 'Anything else?' } )
					: Promise.resolve( [
							{ role: 'user', content: 'Write about herbs' },
							{ role: 'assistant', content: 'Here is a plan.' },
						] );
			}
			return Promise.resolve( [] );
		} );

		await act( async () => {
			root.render( <ChatApp /> );
		} );
		await act( async () => {
			container
				.querySelector( '.plume-plan-card__dismiss' )
				.dispatchEvent( new MouseEvent( 'click', { bubbles: true } ) );
		} );
		expect( container.querySelector( '.plume-plan-card' ) ).toBeNull();

		const textarea = container.querySelector( '.plume-composer__input' );
		Object.getOwnPropertyDescriptor(
			window.HTMLTextAreaElement.prototype,
			'value'
		).set.call( textarea, 'Thanks' );
		textarea.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		await act( async () => {
			textarea.dispatchEvent(
				new KeyboardEvent( 'keydown', { key: 'Enter', bubbles: true } )
			);
		} );

		expect( container.textContent ).toContain( 'Anything else?' );
		expect( container.querySelector( '.plume-plan-card' ) ).toBeNull();
	} );

	it( 'shows a restored plan once after the next reply', async () => {
		visit( '&chat=5' );
		const apiFetch = require( '@wordpress/api-fetch' );
		apiFetch.mockImplementation( ( { path, method } ) => {
			if ( path === '/plume/v1/conversations/5/pending-plan' ) {
				return Promise.resolve( {
					pending_plan: {
						id: 'abc123',
						plan_type: 'seo',
						post_id: 7,
						post_title: 'Spring herbs',
						meta_title: 'Spring herbs guide',
					},
				} );
			}
			if ( path === '/plume/v1/conversations/5/messages' ) {
				return method === 'POST'
					? Promise.resolve( { content: 'Anything else?' } )
					: Promise.resolve( [
							{ role: 'user', content: 'Write about herbs' },
							{ role: 'assistant', content: 'Here is a plan.' },
						] );
			}
			return Promise.resolve( [] );
		} );

		await act( async () => {
			root.render( <ChatApp /> );
		} );

		const textarea = container.querySelector( '.plume-composer__input' );
		Object.getOwnPropertyDescriptor(
			window.HTMLTextAreaElement.prototype,
			'value'
		).set.call( textarea, 'Thanks' );
		textarea.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		await act( async () => {
			textarea.dispatchEvent(
				new KeyboardEvent( 'keydown', { key: 'Enter', bubbles: true } )
			);
		} );

		expect( container.textContent ).toContain( 'Anything else?' );
		const cards = container.querySelectorAll( '.plume-plan-card' );
		expect( cards ).toHaveLength( 1 );
		expect( cards[ 0 ].closest( '.plume-bubble' ).textContent ).toContain(
			'Here is a plan.'
		);
	} );

	describe( 'the open chat in the address', () => {
		const CHATS = [ { id: 5, title: 'Spring herbs' } ];

		function mockChats( messages ) {
			const apiFetch = require( '@wordpress/api-fetch' );
			apiFetch.mockClear();
			apiFetch.mockImplementation( ( { path, method } ) => {
				if ( path === '/plume/v1/conversations' && ! method ) {
					return Promise.resolve( CHATS );
				}
				if ( path === '/plume/v1/conversations/5/messages' ) {
					return messages();
				}
				return Promise.resolve( [] );
			} );
			return apiFetch;
		}

		const button = ( name ) =>
			[ ...container.querySelectorAll( 'button' ) ].find(
				( el ) => el.getAttribute( 'aria-label' ) === name
			);

		it( 'is added when a chat is opened and removed by New chat', async () => {
			mockChats( () =>
				Promise.resolve( [ { role: 'user', content: 'Stored' } ] )
			);
			await act( async () => {
				root.render( <ChatApp /> );
			} );

			await act( async () => {
				container.querySelector( '.plume-home-recent__chat' ).click();
			} );
			expect( window.location.search ).toContain( 'chat=5' );
			expect( container.textContent ).toContain( 'Stored' );

			await act( async () => {
				button( 'New chat' ).click();
			} );
			expect( window.location.search ).not.toContain( 'chat=' );
			expect( container.querySelector( '.plume-home' ) ).not.toBeNull();
		} );

		it.each( [ '0', '-3', '5abc', '1.5' ] )(
			'ignores chat=%s and takes it out',
			async ( value ) => {
				const apiFetch = mockChats( () => Promise.resolve( [] ) );
				visit( `&chat=${ value }` );
				await act( async () => {
					root.render( <ChatApp /> );
				} );

				expect( window.location.search ).not.toContain( 'chat=' );
				expect(
					apiFetch.mock.calls.filter( ( [ args ] ) =>
						args.path.endsWith( '/messages' )
					)
				).toHaveLength( 0 );
			}
		);

		it.each( [
			// The route's answer for a chat that is not the person's.
			[ { message: 'Forbidden.' } ],
			[ { code: 'not_found', data: { status: 404 } } ],
		] )( 'shows the home for a chat that is gone (%o)', async ( error ) => {
			mockChats( () => Promise.reject( error ) );
			visit( '&chat=5' );
			await act( async () => {
				root.render( <ChatApp /> );
			} );

			expect( window.location.search ).not.toContain( 'chat=' );
			expect( container.querySelector( '.plume-home' ) ).not.toBeNull();
			expect( container.querySelector( '.plume-load-error' ) ).toBeNull();
		} );
	} );

	it( 'falls back to host.lastChat when the post has no conversations of its own', async () => {
		const { ChatHostContext, OWN_SCREEN } = require(
			'../../src/admin/components/Chat/ChatHost'
		);
		const apiFetch = require( '@wordpress/api-fetch' );
		// apiFetch is already mocked to resolve with [] in beforeEach, so the
		// conversations list returns [] and the ?? operator falls back to lastChat.

		const editorHost = {
			...OWN_SCREEN,
			post: { id: 1, title: 'Test post', type: 'post' },
			lastChat: 42,
		};

		await act( async () => {
			root.render(
				<ChatHostContext.Provider value={ editorHost }>
					<ChatApp />
				</ChatHostContext.Provider>
			);
		} );

		const fetched = apiFetch.mock.calls
			.map( ( [ args ] ) => args )
			.filter(
				( a ) =>
					a.path === '/plume/v1/conversations/42/messages' &&
					! a.method
			);
		expect( fetched ).toHaveLength( 1 );
	} );

	it( 'sends the default provider and the chat model, whatever the browser kept', async () => {
		window.localStorage.setItem( 'plume-selected-provider', 'gemini' );
		window.localStorage.setItem(
			'plume-selected-model',
			'gemini-3.6-flash'
		);
		window.localStorage.setItem( 'plume-active-conv', '9' );
		window.plumeData.chatModel = 'claude-opus-5-5';
		const apiFetch = require( '@wordpress/api-fetch' );
		apiFetch.mockClear();
		const posted = [];
		apiFetch.mockImplementation( ( { path, method, data } ) => {
			if ( path === '/plume/v1/conversations' && method === 'POST' ) {
				return Promise.resolve( { id: 1, title: 'New conversation' } );
			}
			if (
				path === '/plume/v1/conversations/1/messages' &&
				method === 'POST'
			) {
				posted.push( data );
				return Promise.resolve( { content: 'Hello back' } );
			}
			return Promise.resolve( [] );
		} );

		await act( async () => {
			root.render( <ChatApp /> );
		} );
		const textarea = container.querySelector( '.plume-composer__input' );
		await act( async () => {
			Object.getOwnPropertyDescriptor(
				window.HTMLTextAreaElement.prototype,
				'value'
			).set.call( textarea, 'Hi there' );
			textarea.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			textarea.dispatchEvent(
				new KeyboardEvent( 'keydown', { key: 'Enter', bubbles: true } )
			);
		} );

		expect( posted ).toHaveLength( 1 );
		expect( posted[ 0 ].provider ).toBe( 'claude' );
		expect( posted[ 0 ].model ).toBe( 'claude-opus-5-5' );
		expect(
			apiFetch.mock.calls.map( ( [ args ] ) => args.path )
		).not.toContain( '/plume/v1/conversations/9/messages' );
		delete window.plumeData.chatModel;
		window.localStorage.clear();
	} );
} );

describe( 'ChatApp — low-credits hint', () => {
	const LOW = {
		percent_used: 85,
		is_low: true,
		reset_at: '2026-12-01T00:00:00Z',
	};
	let container;
	let root;

	function typeAndSubmit( text ) {
		const textarea = container.querySelector( '.plume-composer__input' );
		const setter = Object.getOwnPropertyDescriptor(
			window.HTMLTextAreaElement.prototype,
			'value'
		).set;
		setter.call( textarea, text );
		textarea.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		textarea.dispatchEvent(
			new KeyboardEvent( 'keydown', { key: 'Enter', bubbles: true } )
		);
	}

	function mockChat( reply ) {
		const apiFetch = require( '@wordpress/api-fetch' );
		apiFetch.mockImplementation( ( { path, method } ) => {
			if ( path === '/plume/v1/conversations' && method === 'POST' ) {
				return Promise.resolve( { id: 1, title: 'New conversation' } );
			}
			if (
				path === '/plume/v1/conversations/1/messages' &&
				method === 'POST'
			) {
				return reply();
			}
			return Promise.resolve( [] );
		} );
	}

	function expectHintBeforeComposer() {
		const hint = container.querySelector( '.plume-low-credits' );
		expect( hint ).not.toBeNull();
		// In a chat the notices share a wrapper that lines them up with the box.
		const block = hint.closest( '.plume-chat__notices' ) ?? hint;
		expect(
			block.nextElementSibling.classList.contains( 'plume-composer' )
		).toBe( true );
	}

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		visit();
	} );

	afterEach( () => {
		delete window.plumeData.creditStatus;
		window.sessionStorage.clear();
	} );

	it( 'shows the hint directly above the composer on the home and in the chat', async () => {
		window.plumeData.creditStatus = LOW;
		mockChat( () =>
			Promise.resolve( { content: 'Hello.', credit_status: LOW } )
		);

		await act( async () => {
			root.render( <ChatApp /> );
		} );
		expect( container.querySelector( '.plume-home' ) ).not.toBeNull();
		expectHintBeforeComposer();

		await act( async () => {
			typeAndSubmit( 'Hi there' );
		} );
		expect( container.querySelector( '.plume-home' ) ).toBeNull();
		expectHintBeforeComposer();
	} );

	it( 'shows the hint after a reply reports low credits', async () => {
		mockChat( () =>
			Promise.resolve( { content: 'Hello.', credit_status: LOW } )
		);

		await act( async () => {
			root.render( <ChatApp /> );
		} );
		expect( container.querySelector( '.plume-low-credits' ) ).toBeNull();

		await act( async () => {
			typeAndSubmit( 'Hi there' );
		} );
		expect(
			container.querySelector( '.plume-low-credits' ).textContent
		).toContain( 'You’ve used 85% of this month’s credits.' );
	} );

	it( 'drops the hint once credits run out', async () => {
		window.plumeData.creditStatus = LOW;
		mockChat( () => Promise.reject( { code: 'rate_limit_exceeded' } ) );

		await act( async () => {
			root.render( <ChatApp /> );
		} );
		await act( async () => {
			typeAndSubmit( 'Hi there' );
		} );

		expect(
			container.querySelector( '.plume-out-of-credits-banner' )
		).not.toBeNull();
		expect( container.querySelector( '.plume-low-credits' ) ).toBeNull();
	} );
} );
