/**
 * Unit tests for MiniChat — the chat panel in the block editor sidebar.
 *
 * @see src/editor/components/MiniChat.jsx
 */
import React from 'react';
import { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import MiniChat from '../../src/editor/components/MiniChat';
import mountRoot from './helpers/mountRoot';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

// The block editor's store, a webpack external.
jest.mock( '@wordpress/data', () => require( './helpers/editorData' ), {
	virtual: true,
} );

/**
 * Types a message into the sidebar chat and sends it.
 *
 * @param {HTMLElement} container Rendered component root.
 * @param {string}      text      Message to send.
 */
async function send( container, text ) {
	const input = container.querySelector( '.plume-editor-mini-chat__input' );
	const setter = Object.getOwnPropertyDescriptor(
		window.HTMLInputElement.prototype,
		'value'
	).set;
	await act( async () => {
		setter.call( input, text );
		input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	} );
	await act( async () => {
		container.querySelector( '.plume-editor-mini-chat__send' ).click();
	} );
}

const LOW = {
	percent_used: 85,
	is_low: true,
	reset_at: '2026-12-01T00:00:00Z',
};

/**
 * Routes mocked apiFetch calls the way the REST API would answer them.
 *
 * @param {Object}         options
 * @param {Array|Function} options.list     Rows for `GET /conversations?post_id=`, or a function returning a promise.
 * @param {Array}          options.messages Rows for `GET /conversations/{id}/messages`.
 * @param {Object}         options.create   Body for `POST /conversations`.
 * @param {*}              options.reply    Body for `POST …/messages`, or a function returning a promise.
 */
function mockApi( {
	list = [],
	messages = [],
	create = { id: 3 },
	reply = { content: 'Done.' },
} = {} ) {
	const answer = ( value ) =>
		typeof value === 'function' ? value() : Promise.resolve( value );
	apiFetch.mockImplementation( ( { path, method } ) => {
		if (
			! method &&
			path.startsWith( '/plume/v1/conversations?post_id=' )
		) {
			return answer( list );
		}
		if ( ! method && path.endsWith( '/messages' ) ) {
			return answer( messages );
		}
		if ( method === 'POST' && path === '/plume/v1/conversations' ) {
			return Promise.resolve( create );
		}
		return answer( reply );
	} );
}

/**
 * A promise the test resolves or rejects by hand.
 *
 * @return {{promise: Promise, resolve: Function, reject: Function}} The deferred.
 */
function deferred() {
	let resolve;
	let reject;
	const promise = new Promise( ( res, rej ) => {
		resolve = res;
		reject = rej;
	} );
	return { promise, resolve, reject };
}

const THREAD = [
	{ id: 1, role: 'user', content: 'Tighten the intro', model: '' },
	{
		id: 2,
		role: 'assistant',
		content: 'Here is a tighter intro.',
		model: 'claude-sonnet-4-5',
		post_actions: [],
	},
];

describe( 'MiniChat', () => {
	let container;
	let root;

	beforeAll( () => {
		window.HTMLElement.prototype.scrollIntoView = jest.fn();
	} );

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		apiFetch.mockReset();
	} );

	afterEach( () => {
		delete window.plumeData;
		window.sessionStorage.clear();
	} );

	it( 'shows the reply', async () => {
		mockApi( { reply: { content: 'Here is a tighter intro.' } } );
		await act( async () => {
			root.render( <MiniChat postId={ 12 } /> );
		} );

		await send( container, 'Tighten the intro' );

		expect( container.textContent ).toContain( 'Here is a tighter intro.' );
		const [ [ request ] ] = apiFetch.mock.calls.filter(
			( [ args ] ) => args.path === '/plume/v1/conversations/3/messages'
		);
		expect( request.data ).toEqual( {
			content: 'Tighten the intro',
			context_post_id: 12,
			surface: 'editor_chat',
		} );
	} );

	it( 'shows why a message failed instead of going silent', async () => {
		mockApi( {
			reply: () =>
				Promise.reject( {
					message: 'Connecting this site. Please try again.',
				} ),
		} );
		await act( async () => {
			root.render( <MiniChat postId={ 12 } /> );
		} );

		await send( container, 'Tighten the intro' );

		const error = container.querySelector(
			'.plume-editor-mini-chat__bubble--error'
		);
		expect( error ).not.toBeNull();
		expect( error.textContent ).toContain(
			'Connecting this site. Please try again.'
		);
	} );

	it( 'shows the credits notice when credits run out', async () => {
		mockApi( {
			reply: () =>
				Promise.reject( {
					code: 'rate_limit_exceeded',
					message: 'Monthly usage limit reached.',
				} ),
		} );
		await act( async () => {
			root.render( <MiniChat postId={ 12 } /> );
		} );

		await send( container, 'Tighten the intro' );

		expect(
			container.querySelector( '.plume-out-of-credits-banner' )
		).not.toBeNull();
	} );

	it( 'shows the low-credits hint directly above the composer', async () => {
		window.plumeData = { creditStatus: LOW, settingsUrl: '' };
		mockApi();
		await act( async () => {
			root.render( <MiniChat postId={ 12 } /> );
		} );

		const hint = container.querySelector( '.plume-low-credits' );
		expect( hint ).not.toBeNull();
		expect(
			hint.nextElementSibling.classList.contains(
				'plume-editor-mini-chat__composer'
			)
		).toBe( true );
		expect( hint.textContent ).toContain(
			'Ask your site administrator to add an API key.'
		);
	} );

	it( 'refreshes the hint from the reply', async () => {
		mockApi( {
			reply: {
				content: 'Done.',
				credit_status: { ...LOW, percent_used: 92 },
			},
		} );
		await act( async () => {
			root.render( <MiniChat postId={ 12 } /> );
		} );
		expect( container.querySelector( '.plume-low-credits' ) ).toBeNull();

		await send( container, 'Tighten the intro' );

		expect(
			container.querySelector( '.plume-low-credits' ).textContent
		).toContain( 'You’ve used 92% of this month’s credits.' );
	} );

	it( 'replaces the hint with the credits notice when credits run out', async () => {
		window.plumeData = { creditStatus: LOW };
		mockApi( {
			reply: () => Promise.reject( { code: 'rate_limit_exceeded' } ),
		} );
		await act( async () => {
			root.render( <MiniChat postId={ 12 } /> );
		} );

		await send( container, 'Tighten the intro' );

		expect( container.querySelector( '.plume-low-credits' ) ).toBeNull();
		expect(
			container.querySelector( '.plume-out-of-credits-banner' )
				.textContent
		).toContain( 'Credits reset on 1 December.' );
	} );
	describe( "resuming the post's chat", () => {
		const posts = ( method ) =>
			apiFetch.mock.calls.filter(
				( [ args ] ) =>
					args.method === 'POST' &&
					args.path === '/plume/v1/conversations' &&
					method
			);

		it( "asks for this post's conversations on mount", async () => {
			mockApi();
			await act( async () => {
				root.render( <MiniChat postId={ 12 } /> );
			} );

			const [ [ first ] ] = apiFetch.mock.calls;
			expect( first.path ).toBe( '/plume/v1/conversations?post_id=12' );
			expect( first.method ).toBeUndefined();
		} );

		it( 'resumes the latest conversation', async () => {
			mockApi( { list: [ { id: 9 }, { id: 4 } ], messages: THREAD } );
			await act( async () => {
				root.render( <MiniChat postId={ 12 } /> );
			} );

			expect(
				apiFetch.mock.calls.some(
					( [ args ] ) =>
						args.path === '/plume/v1/conversations/9/messages'
				)
			).toBe( true );
			expect(
				container.querySelector(
					'.plume-editor-mini-chat__bubble--user'
				).textContent
			).toBe( 'Tighten the intro' );
			expect(
				container.querySelector( '.plume-editor-mini-chat__bubble--ai' )
					.textContent
			).toContain( 'Here is a tighter intro.' );
			expect( container.textContent ).not.toContain(
				'Ask anything about this post'
			);
		} );

		it( 'continues the resumed conversation', async () => {
			mockApi( { list: [ { id: 9 } ], messages: THREAD } );
			await act( async () => {
				root.render( <MiniChat postId={ 12 } /> );
			} );

			await send( container, 'Shorter still' );

			expect( posts( true ) ).toHaveLength( 0 );
			expect(
				apiFetch.mock.calls.some(
					( [ args ] ) =>
						args.method === 'POST' &&
						args.path === '/plume/v1/conversations/9/messages'
				)
			).toBe( true );
		} );

		it( 'starts a new conversation when the post has none', async () => {
			mockApi();
			await act( async () => {
				root.render( <MiniChat postId={ 12 } /> );
			} );
			expect( container.textContent ).toContain(
				'Ask anything about this post'
			);

			await send( container, 'Tighten the intro' );

			const [ [ create ] ] = posts( true );
			expect( create.data ).toEqual( {
				title: 'Tighten the intro',
				post_id: 12,
			} );
		} );

		it( 'shows a way on again, with the words as they were given', async () => {
			mockApi( {
				list: [ { id: 9 } ],
				messages: [
					{
						id: 2,
						role: 'assistant',
						content: 'Change *Mill* Lane',
						link_card: {
							title: 'Change *Mill* Lane',
							from: '',
							to: '',
							button: 'Check where it is used',
							url: 'https://example.test/wp-admin/admin.php?page=plume-keep',
							note: '',
						},
					},
				],
			} );
			await act( async () => {
				root.render( <MiniChat postId={ 12 } /> );
			} );

			expect(
				container.querySelector( '.plume-bubble__plain' ).textContent
			).toBe( 'Change *Mill* Lane' );
			expect( container.querySelector( 'a' ).textContent ).toContain(
				'Check where it is used'
			);
		} );

		it( 'ignores rows the sidebar does not show', async () => {
			mockApi( {
				list: [ { id: 9 } ],
				messages: [
					...THREAD,
					{ id: 3, role: 'tool', content: 'raw tool output' },
				],
			} );
			await act( async () => {
				root.render( <MiniChat postId={ 12 } /> );
			} );

			expect( container.textContent ).not.toContain( 'raw tool output' );
			expect(
				container.querySelectorAll( '.plume-editor-mini-chat__bubble' )
			).toHaveLength( 2 );
		} );

		it( 'shows a loading line and holds the composer while restoring', async () => {
			mockApi( { list: () => new Promise( () => {} ) } );
			await act( async () => {
				root.render( <MiniChat postId={ 12 } /> );
			} );

			const status = container.querySelector( '[role="status"]' );
			expect( status.textContent ).toContain(
				'Loading your earlier chat'
			);
			expect( container.textContent ).not.toContain(
				'Ask anything about this post'
			);
			expect(
				container.querySelector( '.plume-editor-mini-chat__input' )
					.disabled
			).toBe( true );
			expect(
				container
					.querySelector( '.plume-editor-mini-chat__messages' )
					.getAttribute( 'aria-busy' )
			).toBe( 'true' );
		} );

		it( 'shows a load error with retry', async () => {
			let fail = true;
			mockApi( {
				list: () =>
					fail
						? Promise.reject( { message: 'Down' } )
						: Promise.resolve( [ { id: 9 } ] ),
				messages: THREAD,
			} );
			await act( async () => {
				root.render( <MiniChat postId={ 12 } /> );
			} );

			const alert = container.querySelector( '[role="alert"]' );
			expect( alert.textContent ).toContain(
				'Couldn’t load your earlier chat for this post.'
			);
			expect(
				container.querySelector( '.plume-editor-mini-chat__input' )
					.disabled
			).toBe( false );

			fail = false;
			await act( async () => {
				alert.querySelector( 'button' ).click();
			} );

			expect( container.querySelector( '[role="alert"]' ) ).toBeNull();
			expect( container.textContent ).toContain(
				'Here is a tighter intro.'
			);
		} );

		it( 'does not fetch without a post', async () => {
			mockApi();
			await act( async () => {
				root.render( <MiniChat postId={ 0 } /> );
			} );

			expect( apiFetch ).not.toHaveBeenCalled();
			expect( container.textContent ).toContain(
				'Ask anything about this post'
			);
		} );

		it( 'drops a late reply after the post changes', async () => {
			const first = deferred();
			apiFetch.mockImplementation( ( { path } ) => {
				if ( path === '/plume/v1/conversations?post_id=1' ) {
					return first.promise;
				}
				if ( path === '/plume/v1/conversations?post_id=2' ) {
					return Promise.resolve( [] );
				}
				return Promise.resolve( THREAD );
			} );
			await act( async () => {
				root.render( <MiniChat postId={ 1 } /> );
			} );
			await act( async () => {
				root.render( <MiniChat postId={ 2 } /> );
			} );

			await act( async () => {
				first.resolve( [ { id: 9 } ] );
			} );

			expect( container.textContent ).not.toContain(
				'Here is a tighter intro.'
			);
			expect( container.textContent ).toContain(
				'Ask anything about this post'
			);
		} );
	} );
} );
