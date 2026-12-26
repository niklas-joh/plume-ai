/**
 * A send that outlives its chat, fails before the chat exists, loses its
 * connection, or meets a history that will not load.
 *
 * @see src/admin/components/Chat/ChatApp.jsx
 */
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import ChatApp from '../../src/admin/components/Chat/ChatApp';
import { resetContentGapsCache } from '../../src/shared/contentGaps';
import { frame, sseResponse } from './helpers/sseResponse';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );
jest.mock(
	'lucide-react',
	() => new Proxy( {}, { get: () => () => <span /> } )
);

const CHATS = [
	{ id: 1, title: 'First chat' },
	{ id: 2, title: 'Second chat' },
];

async function flush( times = 8 ) {
	for ( let i = 0; i < times; i++ ) {
		await Promise.resolve();
	}
}

const deferred = () => {
	let resolve;
	let reject;
	const promise = new Promise( ( yes, no ) => {
		resolve = yes;
		reject = no;
	} );
	return { promise, resolve, reject };
};

describe( 'ChatApp — sending', () => {
	let container;
	let root;
	let routes;

	beforeEach( () => {
		resetContentGapsCache();
		window.history.replaceState( {}, '', '/wp-admin/admin.php?page=plume' );
		window.plumeData = { defaultProvider: 'claude' };
		window.HTMLElement.prototype.scrollIntoView = jest.fn();
		routes = {};
		apiFetch.mockReset();
		apiFetch.mockImplementation( ( options ) => {
			const key = `${ options.method ?? 'GET' } ${ options.path }`;
			if ( routes[ key ] ) {
				return routes[ key ]( options );
			}
			if ( 'GET /plume/v1/conversations' === key ) {
				return Promise.resolve( CHATS );
			}
			return Promise.resolve( [] );
		} );
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		document.body.removeChild( container );
		jest.useRealTimers();
		delete window.plumeData;
	} );

	const mount = async () => {
		await act( async () => {
			root.render( <ChatApp /> );
			await flush();
		} );
	};

	const openChat = async ( title ) => {
		await act( async () => {
			container.querySelector( '[aria-label="History"]' ).click();
		} );
		const row = [
			...container.querySelectorAll( '.plume-conv-item__body' ),
		].find( ( el ) => el.title === title );
		await act( async () => {
			row.click();
			await flush();
		} );
	};

	const submit = async ( text ) => {
		const textarea = container.querySelector( '.plume-composer__input' );
		const setter = Object.getOwnPropertyDescriptor(
			window.HTMLTextAreaElement.prototype,
			'value'
		).set;
		await act( async () => {
			setter.call( textarea, text );
			textarea.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			textarea.dispatchEvent(
				new KeyboardEvent( 'keydown', { key: 'Enter', bubbles: true } )
			);
			await flush();
		} );
	};

	const tryAgain = () =>
		[ ...container.querySelectorAll( 'button' ) ].find( ( el ) =>
			el.textContent.includes( 'Try again' )
		);

	const sends = () =>
		apiFetch.mock.calls.filter(
			( [ o ] ) => 'POST' === o.method && o.path.endsWith( '/messages' )
		);

	it( 'keeps a reply out of the chat opened while it was on its way', async () => {
		const reply = deferred();
		routes[ 'POST /plume/v1/conversations/1/messages' ] = () =>
			reply.promise;
		await mount();
		await openChat( 'First chat' );
		await submit( 'For the first chat' );

		await openChat( 'Second chat' );
		expect( container.textContent ).toContain(
			'Plume is still working in another chat'
		);
		await submit( 'For the second chat' );
		expect( sends() ).toHaveLength( 1 );

		await act( async () => {
			reply.resolve( {
				content: 'Reply to the first chat',
				pending_plan: { id: 'p1', plan_type: 'update' },
			} );
			await flush();
		} );

		expect( container.textContent ).not.toContain(
			'Reply to the first chat'
		);
		expect( container.querySelector( '.plume-review-drawer' ) ).toBeNull();
		expect( container.textContent ).not.toContain(
			'Plume is still working in another chat'
		);
	} );

	it( 'keeps an error out of the chat opened while the send was on its way', async () => {
		const reply = deferred();
		routes[ 'POST /plume/v1/conversations/1/messages' ] = () =>
			reply.promise;
		await mount();
		await openChat( 'First chat' );
		await submit( 'For the first chat' );
		await openChat( 'Second chat' );

		await act( async () => {
			reply.reject( { message: 'The first chat failed' } );
			await flush();
		} );

		expect( container.textContent ).not.toContain(
			'The first chat failed'
		);
	} );

	it.each( [ 'page_creation_off', 'page_block_editor_off' ] )(
		'offers no second try for a page this site cannot make (%s)',
		async ( code ) => {
			routes[ 'POST /plume/v1/conversations/1/messages' ] = () =>
				Promise.reject( { code, message: 'No pages here' } );
			await mount();
			await openChat( 'First chat' );

			await submit( 'Make me a contact page' );

			expect( container.textContent ).toContain( 'No pages here' );
			expect( tryAgain() ).toBeUndefined();
		}
	);

	it( 'shows a failure to create the chat, with the text ready to send again', async () => {
		let creates = 0;
		routes[ 'POST /plume/v1/conversations' ] = () => {
			creates++;
			return 1 === creates
				? Promise.reject( { message: 'Could not start a chat' } )
				: Promise.resolve( { id: 3, title: 'New conversation' } );
		};
		routes[ 'POST /plume/v1/conversations/3/messages' ] = () =>
			Promise.resolve( { content: 'Here it is' } );
		await mount();

		await submit( 'Write about rain' );

		expect( container.textContent ).toContain( 'Could not start a chat' );
		expect( container.textContent ).toContain( 'Write about rain' );
		const retry = [ ...container.querySelectorAll( 'button' ) ].find(
			( el ) => el.textContent.includes( 'Try again' )
		);
		await act( async () => {
			retry.click();
			await flush();
		} );

		expect( sends()[ 0 ][ 0 ].data.content ).toBe( 'Write about rain' );
		expect( container.textContent ).toContain( 'Here it is' );
	} );

	it( 'does not show the home while a chat opened before is read again', async () => {
		await mount();
		await openChat( 'First chat' );
		await act( async () => {
			container.querySelector( '[aria-label="New chat"]' ).click();
			await flush();
		} );
		routes[ 'GET /plume/v1/conversations/1/messages' ] = () =>
			deferred().promise;

		await openChat( 'First chat' );

		expect( container.querySelector( '.plume-home' ) ).toBeNull();
	} );

	it( 'asks for the chat model chosen in Settings', async () => {
		window.plumeData.chatModel = 'claude-opus-5-5';
		routes[ 'POST /plume/v1/conversations/1/messages' ] = () =>
			Promise.resolve( { content: 'Done' } );
		await mount();
		await openChat( 'First chat' );
		await submit( 'Hello' );

		expect( sends()[ 0 ][ 0 ].data.model ).toBe( 'claude-opus-5-5' );
	} );

	it( 'says a history could not be loaded and loads it on another try', async () => {
		let loads = 0;
		routes[ 'GET /plume/v1/conversations/1/messages' ] = () => {
			loads++;
			return 1 === loads
				? Promise.reject( new Error( 'offline' ) )
				: Promise.resolve( [
						{ id: 9, role: 'user', content: 'Stored question' },
					] );
		};
		await mount();
		await openChat( 'First chat' );

		expect( container.textContent ).toContain(
			'This conversation could not be loaded.'
		);
		await act( async () => {
			container.querySelector( '.plume-load-error button' ).click();
			await flush();
		} );

		expect( container.textContent ).toContain( 'Stored question' );
		expect( container.querySelector( '.plume-load-error' ) ).toBeNull();
	} );

	it( 'shows a failure when its chat is opened again, ready to send again', async () => {
		const reply = deferred();
		routes[ 'POST /plume/v1/conversations/1/messages' ] = () =>
			reply.promise;
		await mount();
		await openChat( 'First chat' );
		await submit( 'For the first chat' );
		await openChat( 'Second chat' );

		await act( async () => {
			reply.reject( { message: 'The first chat failed' } );
			await flush();
		} );
		await openChat( 'First chat' );

		expect( container.textContent ).toContain( 'For the first chat' );
		expect( container.textContent ).toContain( 'The first chat failed' );

		routes[ 'POST /plume/v1/conversations/1/messages' ] = () =>
			Promise.resolve( { content: 'Second time lucky' } );
		await act( async () => {
			tryAgain().click();
			await flush();
		} );

		expect( sends() ).toHaveLength( 2 );
		expect( sends()[ 1 ][ 0 ].data.content ).toBe( 'For the first chat' );
		expect( container.textContent ).toContain( 'Second time lucky' );

		// Sent: the old failure does not come back.
		await openChat( 'Second chat' );
		await openChat( 'First chat' );
		expect( container.textContent ).not.toContain(
			'The first chat failed'
		);
	} );

	it( 'keeps a failure already on screen when the chat is left and reopened', async () => {
		routes[ 'POST /plume/v1/conversations/1/messages' ] = () =>
			Promise.reject( { message: 'The first chat failed' } );
		await mount();
		await openChat( 'First chat' );
		await submit( 'For the first chat' );
		await openChat( 'Second chat' );
		await openChat( 'First chat' );

		expect( container.textContent ).toContain( 'The first chat failed' );
		expect( tryAgain() ).toBeDefined();
	} );

	it( 'does not leave a chat started by a failed send looking empty', async () => {
		const reply = deferred();
		routes[ 'POST /plume/v1/conversations' ] = () =>
			Promise.resolve( { id: 3, title: 'Write about rain' } );
		routes[ 'POST /plume/v1/conversations/3/messages' ] = () =>
			reply.promise;
		await mount();
		await submit( 'Write about rain' );
		await openChat( 'First chat' );

		await act( async () => {
			reply.reject( { message: 'The new chat failed' } );
			await flush();
		} );
		await openChat( 'Write about rain' );

		expect( container.querySelector( '.plume-home' ) ).toBeNull();
		expect( container.textContent ).toContain( 'The new chat failed' );
		expect( tryAgain() ).toBeDefined();
	} );

	it( 'shows on New chat that a chat could not be started', async () => {
		const create = deferred();
		routes[ 'POST /plume/v1/conversations' ] = () => create.promise;
		await mount();
		await submit( 'Write about rain' );
		await openChat( 'First chat' );
		await act( async () => {
			create.reject( { message: 'Could not start a chat' } );
			await flush();
		} );
		expect( container.textContent ).not.toContain(
			'Could not start a chat'
		);

		await act( async () => {
			container.querySelector( '[aria-label="New chat"]' ).click();
		} );

		expect( container.textContent ).toContain( 'Write about rain' );
		expect( container.textContent ).toContain( 'Could not start a chat' );
		expect( tryAgain() ).toBeDefined();
	} );

	it( 'keeps a failed message while another chat is still working', async () => {
		const reply = deferred();
		routes[ 'POST /plume/v1/conversations/1/messages' ] = () =>
			Promise.reject( { message: 'The first chat failed' } );
		routes[ 'POST /plume/v1/conversations/2/messages' ] = () =>
			reply.promise;
		await mount();
		await openChat( 'First chat' );
		await submit( 'For the first chat' );
		await openChat( 'Second chat' );
		await submit( 'For the second chat' );
		await openChat( 'First chat' );

		await act( async () => {
			tryAgain().click();
			await flush();
		} );

		expect( container.textContent ).toContain( 'For the first chat' );
		expect( container.textContent ).toContain( 'The first chat failed' );
		expect( sends() ).toHaveLength( 2 );
		await act( async () => {
			reply.resolve( { content: 'Done' } );
			await flush();
		} );
	} );

	it( 'gives focus to History when the control that opened it is gone', async () => {
		await mount();
		await act( async () => {
			[ ...container.querySelectorAll( 'button' ) ]
				.find( ( el ) => el.textContent === 'All chats' )
				.click();
		} );
		for ( const { title } of CHATS ) {
			for ( const label of [ 'Delete', 'Confirm delete' ] ) {
				await act( async () => {
					container
						.querySelector(
							`[aria-label="${ label } conversation: ${ title }"]`
						)
						.click();
					await flush();
				} );
			}
		}
		// The dialog's own focus return finds no "All chats" button to go to.
		await act( async () => {
			container.querySelector( '[aria-label="Close"]' ).click();
		} );

		expect( document.activeElement.getAttribute( 'aria-label' ) ).toBe(
			'History'
		);
	} );

	it( 'opens the review that waits behind a recovered reply', async () => {
		jest.useFakeTimers();
		window.plumeData.streaming = {
			enabled: true,
			mode: 'auto',
			probe: false,
		};
		routes[ 'POST /plume/v1/conversations/1/messages' ] = ( options ) =>
			Promise.resolve(
				sseResponse(
					[
						frame( 'run.open', {
							run_id: 'r',
							user_message_id: 5,
						} ),
					],
					{ signal: options.signal }
				)
			);
		let plans = 0;
		let arrived = false;
		const sentId = () =>
			apiFetch.mock.calls.find( ( [ o ] ) => o.data?.request_id )[ 0 ]
				.data.request_id;
		routes[ 'GET /plume/v1/conversations/1/messages' ] = () =>
			Promise.resolve(
				arrived
					? [
							{
								id: 5,
								role: 'user',
								content: 'Rewrite it',
								request_id: sentId(),
							},
							{ id: 6, role: 'assistant', content: 'Done.' },
						]
					: []
			);
		routes[ 'GET /plume/v1/conversations/1/pending-plan' ] = () => {
			plans++;
			return Promise.resolve( {
				pending_plan: arrived
					? {
							id: 'p1',
							plan_type: 'seo',
							summary: 'SEO plan waits',
							items: [],
						}
					: null,
			} );
		};
		await mount();
		await openChat( 'First chat' );
		await submit( 'Rewrite it' );
		const before = plans;
		arrived = true;

		await act( async () => {
			jest.advanceTimersByTime( 5000 );
			await flush( 16 );
		} );

		expect( container.textContent ).toContain( 'Done.' );
		expect( plans ).toBe( before + 1 );
	} );
} );

describe( 'ChatApp: the WordPress AI provider', () => {
	let container;
	let root;

	const CONNECTION = {
		canChoose: true,
		usesPlume: false,
		usesConnected: true,
		providerReady: true,
		route: 'connected',
		connectorsUrl: '/wp-admin/options-connectors.php',
	};

	beforeEach( () => {
		resetContentGapsCache();
		window.history.replaceState( {}, '', '/wp-admin/admin.php?page=plume' );
		window.HTMLElement.prototype.scrollIntoView = jest.fn();
		apiFetch.mockReset();
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		document.body.removeChild( container );
		delete window.plumeData;
	} );

	const mount = async ( connection, failure ) => {
		window.plumeData = {
			settingsUrl: '/wp-admin/admin.php?page=plume-settings',
			connection,
		};
		apiFetch.mockImplementation( ( { method, path } ) => {
			if ( 'POST' === method && path.endsWith( '/messages' ) ) {
				return Promise.reject( failure );
			}
			if ( 'POST' === method ) {
				return Promise.resolve( { id: 3, title: 'New conversation' } );
			}
			return Promise.resolve( [] );
		} );
		await act( async () => {
			root.render( <ChatApp /> );
			await flush();
		} );
	};

	const box = () => container.querySelector( '.plume-composer__input' );

	const submit = async ( text ) => {
		const setter = Object.getOwnPropertyDescriptor(
			window.HTMLTextAreaElement.prototype,
			'value'
		).set;
		await act( async () => {
			setter.call( box(), text );
			box().dispatchEvent( new Event( 'input', { bubbles: true } ) );
			box().dispatchEvent(
				new KeyboardEvent( 'keydown', { key: 'Enter', bubbles: true } )
			);
			await flush();
		} );
	};

	const hrefs = () =>
		[ ...container.querySelectorAll( '.components-notice a, [role="alert"] a' ) ].map(
			( a ) => a.getAttribute( 'href' )
		);

	it( 'says the provider is not available and keeps the question in the box', async () => {
		await mount( CONNECTION, {
			code: 'ai_client_unavailable',
			message: 'Server words.',
		} );

		await submit( 'Write about rain' );

		expect( container.textContent ).toContain(
			'Claude is not available through WordPress right now.'
		);
		expect( box().value ).toBe( 'Write about rain' );
		expect( container.querySelector( '.plume-bubble' ) ).toBeNull();
		expect( hrefs() ).toEqual( [
			'/wp-admin/options-connectors.php',
			'/wp-admin/admin.php?page=plume-settings',
		] );
	} );

	it( 'says so before anything is sent when no provider is ready', async () => {
		await mount( { ...CONNECTION, providerReady: '' } );

		expect( container.textContent ).toContain(
			'Claude is not available through WordPress right now.'
		);
	} );

	it( 'shows no out of credits notice for a provider limit', async () => {
		await mount( CONNECTION, {
			code: 'rate_limit_exceeded',
			message: 'Your provider is busy.',
		} );

		await submit( 'Write about rain' );

		expect( container.textContent ).toContain( 'Your provider is busy.' );
		expect( container.querySelector( '.plume-out-of-credits-banner' ) ).toBeNull();
	} );
} );
