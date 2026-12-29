/**
 * Streamed Chat replies: the single message builder (contract C3), Stop,
 * connection lost, and the JSON path left alone.
 *
 * @see src/admin/components/Chat/ChatApp.jsx
 * @see src/shared/stream/useStreamingRun.js
 */
import fs from 'fs';
import path from 'path';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import ChatApp from '../../src/admin/components/Chat/ChatApp';
import * as turnResult from '../../src/admin/components/Chat/turnResult';
import { resetContentGapsCache } from '../../src/shared/contentGaps';
import { frame, sseResponse, jsonResponse } from './helpers/sseResponse';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );
const RUN_ID = '0b7e3c1a-1111-4222-8333-944455556666';
const SEND = '/plume/v1/conversations/1/messages';
const STREAMING_ON = { enabled: true, mode: 'auto', probe: false };

const DONE_BODY = {
	status: 'complete',
	content: 'Final reply.',
	model: 'claude-sonnet',
	model_label: 'Claude Sonnet',
	credits: 2,
	pending_plan: null,
	tools_called: [ 'generate_seo_meta' ],
	post_actions: [
		{
			action: 'seo_applied',
			post_id: 7,
			post_type: 'post',
			edit_url: '/wp-admin/post.php?post=7&action=edit',
			title: 'Launch',
		},
	],
	credit_status: null,
	run_id: RUN_ID,
};

/** Reads every non-test source file under src/. */
function sourceFiles( dir ) {
	return fs
		.readdirSync( dir, { withFileTypes: true } )
		.flatMap( ( entry ) => {
			const full = path.join( dir, entry.name );
			if ( entry.isDirectory() ) {
				return sourceFiles( full );
			}
			return /\.(js|jsx)$/.test( entry.name ) &&
				! /\.test\./.test( entry.name )
				? [ full ]
				: [];
		} );
}

function typeAndSubmit( container, text ) {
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

async function flush( times = 8 ) {
	for ( let i = 0; i < times; i++ ) {
		await Promise.resolve();
	}
}

const replies = ( container ) =>
	container.querySelectorAll( '.plume-bubble--ai:not(.plume-waiting)' );

describe( 'the done event reaches the client only through toAssistantMessage()', () => {
	it( 'no other source file builds an assistant message', () => {
		const root = path.resolve( __dirname, '../../src' );
		const offenders = sourceFiles( root ).filter( ( file ) => {
			const text = fs.readFileSync( file, 'utf8' );
			return (
				/role:\s*['"]assistant['"]/.test( text ) &&
				! file.endsWith( path.join( 'Chat', 'turnResult.js' ) )
			);
		} );
		expect( offenders ).toEqual( [] );

		const streamDir = path.join( root, 'shared', 'stream' );
		for ( const file of sourceFiles( streamDir ) ) {
			expect( fs.readFileSync( file, 'utf8' ) ).not.toMatch(
				/post_actions\s*:/
			);
		}
	} );
} );

describe( 'ChatApp streaming', () => {
	let container;
	let root;
	let spy;
	let messageHandler;
	let pollHandler;

	beforeEach( () => {
		resetContentGapsCache();
		window.history.replaceState( {}, '', '/wp-admin/admin.php?page=plume' );
		jest.useFakeTimers();
		window.plumeData = {
			defaultProvider: 'claude',
			streaming: STREAMING_ON,
		};
		window.HTMLElement.prototype.scrollIntoView = jest.fn();
		spy = jest.spyOn( turnResult, 'toAssistantMessage' );
		messageHandler = null;
		pollHandler = () => Promise.resolve( [] );
		apiFetch.mockReset();
		apiFetch.mockImplementation( ( options ) => {
			const { path: p, method = 'GET' } = options;
			if ( p === '/plume/v1/conversations' && method === 'POST' ) {
				return Promise.resolve( { id: 1, title: 'New conversation' } );
			}
			if ( p === SEND && method === 'POST' ) {
				return messageHandler( options );
			}
			if ( p === SEND ) {
				return pollHandler( options );
			}
			if ( p === '/plume/v1/conversations/1/pending-plan' ) {
				return Promise.resolve( { pending_plan: null } );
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
		spy.mockRestore();
		jest.useRealTimers();
		delete window.plumeData;
	} );

	async function send( text = 'Hi there' ) {
		await act( async () => root.render( <ChatApp /> ) );
		await act( async () => {
			typeAndSubmit( container, text );
			await flush();
		} );
	}

	const streamOf =
		( chunks, extra = {} ) =>
		( options ) =>
			Promise.resolve(
				sseResponse( chunks, { ...extra, signal: options.signal } )
			);

	it( 'asks for a stream and builds the reply from done, once, never from the deltas', async () => {
		messageHandler = streamOf( [
			frame( 'run.open', { run_id: RUN_ID, user_message_id: 41 } ),
			frame( 'text.delta', { delta: 'streamed draft text' } ),
			frame( 'done', DONE_BODY ),
		] );
		await send();
		await act( async () => {
			jest.advanceTimersByTime( 200 );
			await flush();
		} );

		const call = apiFetch.mock.calls.find(
			( [ o ] ) => o.path === SEND && o.method === 'POST'
		)[ 0 ];
		expect( call.parse ).toBe( false );
		expect( call.headers ).toEqual( { Accept: 'text/event-stream' } );

		expect( spy ).toHaveBeenCalledTimes( 1 );
		expect( spy ).toHaveBeenCalledWith( DONE_BODY );
		expect( replies( container ) ).toHaveLength( 1 );
		expect( container.textContent ).toContain( 'Final reply.' );
		expect( container.textContent ).not.toContain( 'streamed draft text' );
		expect(
			container.querySelector( '.plume-bubble--streaming' )
		).toBeNull();
		expect( container.textContent ).toContain( 'SEO fields saved' );
		expect(
			container.querySelector( '.plume-waiting__text' ).textContent
		).toBe( 'Reply ready' );
	} );

	it( 'renders the same message as the JSON path for the same body', async () => {
		messageHandler = streamOf( [
			frame( 'run.open', { run_id: RUN_ID } ),
			frame( 'done', DONE_BODY ),
		] );
		await send();
		const streamed = replies( container )[ 0 ].outerHTML;

		act( () => root.unmount() );
		window.plumeData.streaming = { ...STREAMING_ON, enabled: false };
		messageHandler = () => Promise.resolve( DONE_BODY );
		root = createRoot( container );
		await send();

		expect( replies( container )[ 0 ].outerHTML ).toBe( streamed );
	} );

	it( 'shows the streaming bubble and Stop while the reply is written', async () => {
		messageHandler = streamOf(
			[
				frame( 'run.open', { run_id: RUN_ID } ),
				frame( 'step.start', { label: 'Reading your post…' } ),
				frame( 'text.delta', { delta: 'Half a reply' } ),
			],
			{ hold: true }
		);
		await send();
		await act( async () => {
			jest.advanceTimersByTime( 200 );
			await flush();
		} );

		const bubble = container.querySelector( '.plume-bubble--streaming' );
		expect( bubble.getAttribute( 'aria-busy' ) ).toBe( 'true' );
		expect( bubble.hasAttribute( 'role' ) ).toBe( false );
		expect( bubble.hasAttribute( 'aria-live' ) ).toBe( false );
		expect( bubble.textContent ).toContain( 'Half a reply' );
		expect( container.querySelectorAll( '[role="status"]' ) ).toHaveLength(
			1
		);
		expect(
			container.querySelector( '.plume-waiting__text' ).textContent
		).toBe( 'Reading your post…' );
		expect( spy ).not.toHaveBeenCalled();

		const stop = container.querySelector( '.plume-composer__stop' );
		await act( async () => {
			stop.click();
			await flush();
		} );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: `/plume/v1/runs/${ RUN_ID }/stop`,
			method: 'POST',
		} );
	} );

	it.each( [
		[ 'leaves the focus where the person has moved to', false ],
		[ 'returns the focus to the box from the Stop button', true ],
	] )( 'when the reply ends, %s', async ( rule, staysInChat ) => {
		let release;
		const held = new Promise( ( r ) => ( release = r ) );
		messageHandler = streamOf(
			[
				frame( 'run.open', { run_id: RUN_ID } ),
				frame( 'done', DONE_BODY ),
			],
			{ gates: [ , () => held ] }
		);
		await send();
		await act( async () => {
			jest.advanceTimersByTime( 200 );
			await flush();
		} );
		const elsewhere = container.appendChild(
			document.createElement( 'input' )
		);
		const target = staysInChat
			? container.querySelector( '.plume-composer__stop' )
			: elsewhere;
		target.focus();

		await act( async () => {
			release();
			await flush( 20 );
		} );
		await act( async () => {
			jest.advanceTimersByTime( 200 );
			await flush();
		} );

		expect( replies( container ) ).toHaveLength( 1 );
		expect( document.activeElement ).toBe(
			staysInChat
				? container.querySelector( '.plume-composer__input' )
				: elsewhere
		);
		elsewhere.remove();
	} );

	it( 'lists each step live, then folds them into the finished reply', async () => {
		const STEPS = [
			{ tool: 'get_post_content', label: 'Reading “Launch”', ok: true },
			{
				tool: 'generate_seo_meta',
				label: 'Writing SEO details',
				ok: true,
			},
		];
		let release;
		const held = new Promise( ( r ) => ( release = r ) );
		messageHandler = streamOf(
			[
				frame( 'run.open', { run_id: RUN_ID } ),
				frame( 'step.start', {
					step: 1,
					tool: 'get_post_content',
					call: 1,
					label: 'Reading your post',
				} ),
				frame( 'step.end', {
					step: 1,
					tool: 'get_post_content',
					call: 1,
					ok: true,
					label: 'Reading “Launch”',
				} ),
				frame( 'step.start', {
					step: 2,
					tool: 'generate_seo_meta',
					call: 1,
					label: 'Writing SEO details',
				} ),
				frame( 'done', { ...DONE_BODY, id: 9, steps: STEPS } ),
			],
			{ gates: [ , , , , () => held ] }
		);
		await send();
		await act( async () => {
			jest.advanceTimersByTime( 200 );
			await flush();
		} );

		const live = container.querySelector( '.plume-steps--live' );
		expect(
			Array.from( live.querySelectorAll( 'li' ) ).map( ( li ) => [
				li.textContent,
				li.className.replace( 'plume-steps__step ', '' ),
			] )
		).toEqual( [
			[ 'Reading “Launch”', 'is-done' ],
			[ 'Writing SEO details', 'is-running' ],
		] );

		await act( async () => {
			release();
			await flush( 16 );
		} );

		expect( container.querySelector( '.plume-steps--live' ) ).toBeNull();
		const folded = replies( container )[ 0 ].querySelector(
			'details.plume-steps'
		);
		expect( folded.open ).toBe( false );
		expect( folded.querySelector( 'summary' ).textContent ).toBe(
			'Finished 2 steps'
		);
		expect( folded.querySelectorAll( 'li' ) ).toHaveLength( 2 );
	} );

	it( 'a stopped done goes through the same builder and shows the Stopped note', async () => {
		messageHandler = streamOf( [
			frame( 'run.open', { run_id: RUN_ID } ),
			frame( 'done', {
				...DONE_BODY,
				status: 'stopped',
				content: 'Half',
				post_actions: [],
			} ),
		] );
		await send();
		expect( spy ).toHaveBeenCalledTimes( 1 );
		expect( spy.mock.calls[ 0 ][ 0 ].status ).toBe( 'stopped' );
		expect(
			container.querySelector( '.plume-stream-note--stopped' ).textContent
		).toBe( 'Stopped' );
	} );

	it( 'an interrupted done shows the reply and its link, with no Try again', async () => {
		messageHandler = streamOf( [
			frame( 'run.open', { run_id: RUN_ID } ),
			frame( 'text.delta', { delta: 'Half' } ),
			frame( 'text.reset', {} ),
			frame( 'done', {
				...DONE_BODY,
				status: 'interrupted',
				content: 'I saved the SEO details for “Launch”.',
			} ),
		] );
		await send();

		expect( container.textContent ).toContain(
			'I saved the SEO details for “Launch”.'
		);
		expect( container.textContent ).toContain( 'SEO fields saved' );
		expect( container.querySelector( '.plume-bubble--error' ) ).toBeNull();
		expect( container.textContent ).not.toContain( 'Try again' );
		expect( container.querySelector( '.plume-stream-note' ) ).toBeNull();
	} );

	// The id the chat sent its message with, as the server stores and returns it.
	const sentIds = () =>
		apiFetch.mock.calls
			.filter( ( [ o ] ) => o.path === SEND && o.method === 'POST' )
			.map( ( [ o ] ) => o.data.request_id );
	const question = () => ( {
		id: '41',
		role: 'user',
		content: 'Hi there',
		request_id: sentIds()[ 0 ],
	} );
	const answer = {
		id: '42',
		role: 'assistant',
		content: 'Stored reply',
		model_label: 'Claude Sonnet',
		post_actions: [],
	};
	const droppedStream = () =>
		streamOf( [ frame( 'run.open', { run_id: RUN_ID } ), 'unused' ], {
			gates: [
				null,
				() => Promise.reject( new TypeError( 'network error' ) ),
			],
		} );

	async function wait( polls = 1 ) {
		for ( let i = 0; i < polls; i++ ) {
			await act( async () => {
				jest.advanceTimersByTime( 5000 );
				await flush();
			} );
		}
	}

	const button = ( label ) =>
		Array.from( container.querySelectorAll( 'button' ) ).find( ( el ) =>
			el.textContent.includes( label )
		);
	const lostNote = () =>
		container.querySelector( '.plume-stream-note--lost' );

	it.each( [
		[ 'the stream breaks', () => droppedStream() ],
		[ 'the stream ends early', () => streamOf( [] ) ],
		[
			'a gateway answers instead',
			() => () =>
				Promise.reject( { code: 'invalid_json', message: 'Not JSON' } ),
		],
		[
			'the request fails',
			() => () =>
				Promise.reject( { code: 'fetch_error', message: 'No reply' } ),
		],
	] )(
		'when %s, waits for the stored reply and does not offer to send again',
		async ( _, handler ) => {
			messageHandler = handler();
			let polls = 0;
			pollHandler = () => {
				polls++;
				return Promise.resolve(
					polls < 5 ? [ question() ] : [ question(), answer ]
				);
			};
			await send();
			expect( lostNote().textContent ).toContain( 'Connection lost' );
			expect( button( 'Try again' ) ).toBeUndefined();

			await wait( 4 );
			expect( container.textContent ).not.toContain( 'Stored reply' );

			await wait();
			expect( container.textContent ).toContain( 'Stored reply' );
			expect( replies( container ) ).toHaveLength( 1 );
			expect( lostNote() ).toBeNull();
			expect( sentIds() ).toHaveLength( 1 );
		}
	);

	it( 'offers the message again, with the same id, when the server does not have it', async () => {
		messageHandler = droppedStream();
		await send();
		await wait( 2 );
		expect( button( 'Try again' ) ).toBeUndefined();
		await wait();
		expect( container.textContent ).toContain(
			'no reply to this message was found'
		);
		expect( lostNote() ).toBeNull();

		messageHandler = () =>
			Promise.reject( {
				code: 'message_already_received',
				message: 'Plume already has this message.',
			} );
		pollHandler = () => Promise.resolve( [ question(), answer ] );
		await act( async () => {
			button( 'Try again' ).click();
			await flush();
		} );
		await wait();

		expect( sentIds() ).toHaveLength( 2 );
		expect( sentIds()[ 1 ] ).toBe( sentIds()[ 0 ] );
		expect( container.textContent ).toContain( 'Stored reply' );
		expect( container.querySelector( '.plume-bubble--error' ) ).toBeNull();
	} );

	it( 'offers the message again when the site cannot be asked', async () => {
		messageHandler = droppedStream();
		let polls = 0;
		pollHandler = () => {
			polls++;
			return Promise.reject( { code: 'fetch_error' } );
		};
		await send();
		await wait( 26 );

		expect( polls ).toBe( 24 );
		expect( button( 'Try again' ) ).toBeDefined();
	} );

	it( 'never offers to send again while the question has no answer yet', async () => {
		messageHandler = droppedStream();
		let polls = 0;
		pollHandler = () => {
			polls++;
			return Promise.resolve( [ question() ] );
		};
		await send();
		await wait( 26 );

		expect( polls ).toBe( 24 );
		expect( lostNote().textContent ).toContain( 'not ready yet' );
		expect(
			container.querySelector( '.plume-waiting__text' ).textContent
		).toContain( 'not ready yet' );
		expect( button( 'Try again' ) ).toBeUndefined();
	} );

	it( 'sends again as a new message after a fatal error on the site', async () => {
		messageHandler = () =>
			Promise.reject( {
				code: 'internal_server_error',
				message: 'There has been a critical error on this website.',
			} );
		await send();
		await act( async () => {
			button( 'Try again' ).click();
			await flush();
		} );

		expect( sentIds() ).toHaveLength( 2 );
		expect( sentIds()[ 1 ] ).not.toBe( sentIds()[ 0 ] );
	} );

	it( 'gives a new message a new id', async () => {
		messageHandler = streamOf( [ frame( 'done', DONE_BODY ) ] );
		await send();
		await act( async () => {
			typeAndSubmit( container, 'Hi there' );
			await flush();
		} );

		expect( sentIds() ).toHaveLength( 2 );
		expect( sentIds()[ 1 ] ).not.toBe( sentIds()[ 0 ] );
	} );

	it( 'keeps looking for a lost reply after New chat is pressed', async () => {
		messageHandler = droppedStream();
		let polls = 0;
		pollHandler = () => {
			polls++;
			return Promise.resolve( [ question() ] );
		};
		await send();
		await act( async () => {
			button( 'New chat' ).click();
			await flush();
		} );
		await wait();
		expect( polls ).toBe( 1 );
	} );

	it( 'retries a streamed not_registered once, as the JSON path does', async () => {
		let sends = 0;
		messageHandler = ( options ) => {
			sends++;
			if ( sends === 1 ) {
				return Promise.reject(
					jsonResponse( 503, {
						code: 'not_registered',
						message: 'Connecting…',
					} )
				);
			}
			return streamOf( [
				frame( 'run.open', { run_id: RUN_ID } ),
				frame( 'done', DONE_BODY ),
			] )( options );
		};
		await send();
		await act( async () => {
			jest.advanceTimersByTime( 3000 );
			await flush( 20 );
		} );
		expect( sends ).toBe( 2 );
		expect( container.querySelector( '.plume-bubble--error' ) ).toBeNull();
		expect( container.textContent ).toContain( 'Final reply.' );
	} );

	it( 'a mid-stream error removes the draft and offers Try again', async () => {
		messageHandler = streamOf( [
			frame( 'run.open', { run_id: RUN_ID } ),
			frame( 'text.delta', { delta: 'Half' } ),
			frame( 'error', {
				code: 'provider_error',
				message: 'The provider failed.',
				http_status: 502,
			} ),
		] );
		await send();
		expect(
			container.querySelector( '.plume-bubble--streaming' )
		).toBeNull();
		expect(
			container.querySelector( '.plume-bubble--error' ).textContent
		).toContain( 'The provider failed.' );
		expect( container.textContent ).toContain( 'Try again' );
		expect( spy ).not.toHaveBeenCalled();
	} );

	it( 'leaves the JSON path untouched when streaming is off', async () => {
		window.plumeData.streaming = { ...STREAMING_ON, enabled: false };
		messageHandler = () => Promise.resolve( DONE_BODY );
		await send();
		const call = apiFetch.mock.calls.find(
			( [ o ] ) => o.path === SEND && o.method === 'POST'
		)[ 0 ];
		expect( Object.keys( call ).sort() ).toEqual( [
			'data',
			'method',
			'path',
		] );
		expect( container.querySelector( '.plume-stream-note' ) ).toBeNull();
	} );

	it( 'a buffered site probes once per page when its verdict is old', async () => {
		window.plumeData.streaming = {
			enabled: true,
			mode: 'buffered',
			probe: true,
		};
		messageHandler = ( options ) =>
			options.parse === false
				? streamOf( [
						frame( 'run.open', { run_id: RUN_ID } ),
						frame( 'done', DONE_BODY ),
					] )( options )
				: Promise.resolve( DONE_BODY );
		await send();
		await act( async () => {
			typeAndSubmit( container, 'Again' );
			await flush();
		} );
		const sends = apiFetch.mock.calls.filter(
			( [ o ] ) => o.path === SEND && o.method === 'POST'
		);
		expect( sends ).toHaveLength( 2 );
		expect( sends[ 0 ][ 0 ].parse ).toBe( false );
		expect( sends[ 1 ][ 0 ].parse ).toBeUndefined();
	} );
} );
