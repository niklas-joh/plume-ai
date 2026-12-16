/**
 * Unit tests for ChatApp — the root chat shell component.
 *
 * @see src/admin/components/Chat/ChatApp.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import ChatApp from '../../src/admin/components/Chat/ChatApp';
import { resetContentGapsCache } from '../../src/shared/contentGaps';

// @wordpress/element re-exports React hooks. Mock it to forward to React so
// useState/useEffect/useRef are available in the jsdom environment without
// needing the full WordPress build pipeline.
jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

// lucide-react icons — stub every named export as a no-op span so the component
// can render without importing the full SVG bundle.
jest.mock(
	'lucide-react',
	() => new Proxy( {}, { get: () => () => <span /> } )
);

// Storage utility used by ChatApp to persist sidebar collapse state.
jest.mock( '../../src/admin/utils/storage', () => ( {
	storageGet: jest.fn( () => null ),
	storageSet: jest.fn(),
} ) );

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

	beforeEach( () => {
		// The content-gaps request is memoised per page load; reset it so each
		// test fetches afresh.
		resetContentGapsCache();
		// apiFetch resolves with empty arrays by default so the component does
		// not enter an error state during mount.
		const apiFetch = require( '@wordpress/api-fetch' );
		apiFetch.mockResolvedValue( [] );

		container = document.createElement( 'div' );
		document.body.appendChild( container );
		// React 18 createRoot — avoids the deprecated ReactDOM.render warning
		// that @wordpress/jest-console treats as a test failure.
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => {
			root.unmount();
		} );
		document.body.removeChild( container );
	} );

	it( 'renders without throwing', async () => {
		// The component makes apiFetch calls on mount; wrap in act so React
		// flushes effects and state updates before we make assertions.
		await act( async () => {
			root.render( <ChatApp /> );
		} );

		// .plume-shell holds the three-column chat layout.
		expect( container.querySelector( '.plume-shell' ) ).not.toBeNull();
	} );

	it( 'renders the compact page header with exactly one h1', async () => {
		await act( async () => {
			root.render( <ChatApp /> );
		} );

		const headings = container.querySelectorAll( 'h1' );
		expect( headings ).toHaveLength( 1 );
		expect( headings[ 0 ].textContent ).toBe( 'Chat' );
		expect(
			container.querySelector( '.plume-page-header--compact' )
		).not.toBeNull();
		// The shell sits inside the app layout so it fills what the header leaves.
		expect(
			container.querySelector( '.plume-screen--app .plume-shell' )
		).not.toBeNull();
	} );

	it( 'renders the composer input in the DOM', async () => {
		await act( async () => {
			root.render( <ChatApp /> );
		} );

		// The launch view's Composer always renders .plume-composer__input
		// (Composer.jsx line 98 — a <textarea>).
		const input = container.querySelector( '.plume-composer__input' );
		expect( input ).not.toBeNull();
		expect( input.tagName.toLowerCase() ).toBe( 'textarea' );
	} );

	it( 'renders the sidebar element', async () => {
		await act( async () => {
			root.render( <ChatApp /> );
		} );

		// ChatApp.jsx line 301 — <aside className="plume-sidebar">.
		expect( container.querySelector( '.plume-sidebar' ) ).not.toBeNull();
	} );

	it( 'renders the full quick-actions list without an isPro split', async () => {
		await act( async () => {
			root.render( <ChatApp /> );
		} );

		const {
			QUICK_ACTIONS,
		} = require( '../../src/admin/components/Chat/actions' );
		const buttons = container.querySelectorAll( '.plume-quick-action' );
		expect( buttons.length ).toBe( QUICK_ACTIONS.length );
		expect( container.querySelector( '.plume-pro-teaser' ) ).toBeNull();
	} );

	it( 'enables the model Advanced toggle on every tier', async () => {
		// Model selection is never tier-gated (WP.org Guideline 5) — the managed
		// proxy enforces each plan's model catalogue service-side.
		await act( async () => {
			root.render( <ChatApp /> );
		} );

		const toggle = container.querySelector(
			'.plume-model-advanced-toggle'
		);
		expect( toggle.disabled ).toBe( false );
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
				'https://example.test/wp-admin/post.php?post=7&action=edit'
			);
		} );
	} );

	it( 'keeps next steps on a reply after a reload', async () => {
		const storage = require( '../../src/admin/utils/storage' );
		storage.storageGet.mockImplementation( ( key ) =>
			key === 'plume-active-conv' ? '5' : null
		);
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
		storage.storageGet.mockImplementation( () => null );
	} );

	it( 'shows a pending "New post" plan again after a reload', async () => {
		const storage = require( '../../src/admin/utils/storage' );
		storage.storageGet.mockImplementation( ( key ) =>
			key === 'plume-active-conv' ? '5' : null
		);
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
		storage.storageGet.mockImplementation( () => null );
	} );

	it( 'keeps a dismissed restored plan away after the next reply', async () => {
		const storage = require( '../../src/admin/utils/storage' );
		storage.storageGet.mockImplementation( ( key ) =>
			key === 'plume-active-conv' ? '5' : null
		);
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
		storage.storageGet.mockImplementation( () => null );
	} );

	describe( 'provider/model persistence', () => {
		const PROVIDERS = [
			{
				slug: 'claude',
				is_available: true,
				models: { 'claude-sonnet-4-6': 'Sonnet' },
			},
			{
				slug: 'gemini',
				is_available: true,
				models: { 'gemini-3.6-flash': 'Gemini 3.6 Flash' },
			},
		];

		afterEach( () => {
			const { storageGet } = require( '../../src/admin/utils/storage' );
			storageGet.mockReset().mockReturnValue( null );
		} );

		it( 'restores the last-selected provider/model from storage instead of the plugin default', async () => {
			const apiFetch = require( '@wordpress/api-fetch' );
			apiFetch.mockImplementation( ( { path } ) =>
				path === '/plume/v1/providers'
					? Promise.resolve( PROVIDERS )
					: Promise.resolve( [] )
			);
			const { storageGet } = require( '../../src/admin/utils/storage' );
			storageGet.mockImplementation( ( key ) => {
				if ( 'plume-selected-provider' === key ) {
					return 'gemini';
				}
				if ( 'plume-selected-model' === key ) {
					return 'gemini-3.6-flash';
				}
				return null;
			} );

			await act( async () => {
				root.render( <ChatApp /> );
			} );

			const toggle = container.querySelector(
				'.plume-model-advanced-toggle'
			);
			await act( async () => {
				toggle.click();
			} );

			const providerSelect = container.querySelector(
				'select[aria-label="AI provider"]'
			);
			const modelSelect = container.querySelector(
				'select[aria-label="Model"]'
			);
			// window.plumeData.defaultProvider is 'claude' (see beforeAll above) —
			// this asserts the stored 'gemini' choice wins over that default.
			expect( providerSelect.value ).toBe( 'gemini' );
			expect( modelSelect.value ).toBe( 'gemini-3.6-flash' );
		} );

		it( 'persists the provider to storage when changed via the selector', async () => {
			const apiFetch = require( '@wordpress/api-fetch' );
			apiFetch.mockImplementation( ( { path } ) =>
				path === '/plume/v1/providers'
					? Promise.resolve( PROVIDERS )
					: Promise.resolve( [] )
			);
			const { storageSet } = require( '../../src/admin/utils/storage' );

			await act( async () => {
				root.render( <ChatApp /> );
			} );

			const toggle = container.querySelector(
				'.plume-model-advanced-toggle'
			);
			await act( async () => {
				toggle.click();
			} );

			const providerSelect = container.querySelector(
				'select[aria-label="AI provider"]'
			);
			const setter = Object.getOwnPropertyDescriptor(
				window.HTMLSelectElement.prototype,
				'value'
			).set;
			await act( async () => {
				setter.call( providerSelect, 'gemini' );
				providerSelect.dispatchEvent(
					new Event( 'change', { bubbles: true } )
				);
			} );

			expect( storageSet ).toHaveBeenCalledWith(
				'plume-selected-provider',
				'gemini'
			);
		} );

		it( 'falls back to the plugin default and posts that provider when the stored provider is no longer listed', async () => {
			const apiFetch = require( '@wordpress/api-fetch' );
			const posted = [];
			apiFetch.mockImplementation( ( { path, method, data } ) => {
				if ( path === '/plume/v1/providers' ) {
					// Managed site: the server no longer lists openai.
					return Promise.resolve( [ PROVIDERS[ 0 ] ] );
				}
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
					posted.push( data );
					return Promise.resolve( {
						content: 'Hello back',
						model: 'claude',
						credits: 1,
					} );
				}
				return Promise.resolve( [] );
			} );
			const { storageGet } = require( '../../src/admin/utils/storage' );
			storageGet.mockImplementation( ( key ) =>
				'plume-selected-provider' === key ? 'openai' : null
			);

			await act( async () => {
				root.render( <ChatApp /> );
			} );

			const textarea = container.querySelector(
				'.plume-composer__input'
			);
			const setter = Object.getOwnPropertyDescriptor(
				window.HTMLTextAreaElement.prototype,
				'value'
			).set;
			await act( async () => {
				setter.call( textarea, 'Hi there' );
				textarea.dispatchEvent(
					new Event( 'input', { bubbles: true } )
				);
				textarea.dispatchEvent(
					new KeyboardEvent( 'keydown', {
						key: 'Enter',
						bubbles: true,
					} )
				);
			} );

			expect( posted ).toHaveLength( 1 );
			expect( posted[ 0 ].provider ).toBe( 'claude' );
		} );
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
		expect(
			hint.nextElementSibling.classList.contains( 'plume-composer' )
		).toBe( true );
	}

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
		delete window.plumeData.creditStatus;
		window.sessionStorage.clear();
	} );

	it( 'shows the hint directly above the composer in the launch and thread views', async () => {
		window.plumeData.creditStatus = LOW;
		mockChat( () =>
			Promise.resolve( { content: 'Hello.', credit_status: LOW } )
		);

		await act( async () => {
			root.render( <ChatApp /> );
		} );
		expect( container.querySelector( '.plume-launch' ) ).not.toBeNull();
		expectHintBeforeComposer();

		await act( async () => {
			typeAndSubmit( 'Hi there' );
		} );
		expect( container.querySelector( '.plume-launch' ) ).toBeNull();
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

describe( 'ChatApp — site-aware starter chip', () => {
	const GAPS = {
		scope: 'site',
		total: 5,
		gaps: {
			seo_fields: {
				count: 2,
				screen: 'seo',
				first_post: {
					id: 42,
					type: 'post',
					title: 'Spring ideas',
					edit_url:
						'http://localhost/wp-admin/post.php?post=42&action=edit',
				},
			},
		},
	};
	let container;
	let root;
	let posted;

	function mockApi( gaps = GAPS ) {
		const apiFetch = require( '@wordpress/api-fetch' );
		apiFetch.mockClear();
		posted = [];
		apiFetch.mockImplementation( ( { path, method, data } ) => {
			if ( path === '/plume/v1/content-gaps' ) {
				return Promise.resolve( gaps );
			}
			if ( path === '/plume/v1/conversations' && method === 'POST' ) {
				return Promise.resolve( { id: 1, title: 'New conversation' } );
			}
			if (
				path === '/plume/v1/conversations/1/messages' &&
				method === 'POST'
			) {
				posted.push( data );
				return Promise.resolve( { content: 'Done.', credits: 1 } );
			}
			return Promise.resolve( [] );
		} );
		return apiFetch;
	}

	const gapChip = () =>
		container.querySelector( '.plume-suggestion-chip--gap' );

	beforeEach( () => {
		resetContentGapsCache();
		window.plumeData.flowUrls = {
			seo: 'http://localhost/wp-admin/admin.php?page=plume-seo',
			images: '',
		};
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => {
			root.unmount();
		} );
		document.body.removeChild( container );
		delete window.plumeData.flowUrls;
	} );

	it( 'shows the chip, attaches the post and sends with its id on click', async () => {
		const apiFetch = mockApi();
		await act( async () => {
			root.render( <ChatApp /> );
		} );

		const chip = gapChip();
		expect( chip.textContent ).toBe(
			'Write SEO fields for “Spring ideas”'
		);
		expect( chip.getAttribute( 'title' ) ).toBe( chip.textContent );
		expect(
			apiFetch.mock.calls.filter(
				( [ args ] ) => args.path === '/plume/v1/content-gaps'
			)
		).toHaveLength( 1 );

		await act( async () => {
			chip.click();
		} );

		expect( posted ).toHaveLength( 1 );
		expect( posted[ 0 ].context_post_id ).toBe( 42 );
		expect( posted[ 0 ].content ).toBe(
			'Write an SEO title and meta description for this post.'
		);
		expect(
			container.querySelector( '.plume-composer__attachment-pill' )
				.textContent
		).toContain( 'Spring ideas' );
	} );

	it( 'keeps the generic chips when the SEO flow is unavailable', async () => {
		mockApi();
		window.plumeData.flowUrls = { seo: '', images: '' };
		await act( async () => {
			root.render( <ChatApp /> );
		} );

		expect( gapChip() ).toBeNull();
		expect(
			container.querySelectorAll( '.plume-suggestion-chip' )
		).toHaveLength( 3 );
	} );

	it( 'keeps the generic chips when the request fails', async () => {
		const apiFetch = mockApi();
		apiFetch.mockImplementation( ( { path } ) =>
			path === '/plume/v1/content-gaps'
				? Promise.reject( { code: 'rest_forbidden' } )
				: Promise.resolve( [] )
		);
		await act( async () => {
			root.render( <ChatApp /> );
		} );

		expect( gapChip() ).toBeNull();
		expect(
			container.querySelectorAll( '.plume-suggestion-chip' )
		).toHaveLength( 3 );
	} );

	it( 'keeps the generic chips when a post is already attached', async () => {
		mockApi();
		await act( async () => {
			root.render( <ChatApp /> );
		} );

		// Click the gap chip — sets attachedPost and starts a send.
		await act( async () => {
			gapChip().click();
		} );

		// We're in the thread view now. Click "New conversation" to reset
		// messages without clearing attachedPost.
		await act( async () => {
			container
				.querySelector( '[aria-label="New conversation"]' )
				.click();
		} );

		// Back in the launch view but hasAttachedPost is true, so
		// buildLaunchSuggestions suppresses the gap chip.
		expect( gapChip() ).toBeNull();
	} );
} );
