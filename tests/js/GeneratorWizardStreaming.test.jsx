/**
 * Streamed Generator: live preview, word count, Stop, the partial draft, a lost
 * connection, and the JSON path left alone when the site does not stream.
 *
 * @see src/generator/components/GeneratorWizard.jsx
 * @see src/shared/stream/useStreamingRun.js
 */
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import GeneratorWizard from '../../src/generator/components/GeneratorWizard';
import { frame, sseResponse, jsonResponse } from './helpers/sseResponse';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );
jest.mock(
	'lucide-react',
	() => new Proxy( {}, { get: () => () => <span /> } )
);

const RUN_ID = '0b7e3c1a-1111-4222-8333-944455556666';
const STREAMING_ON = { enabled: true, mode: 'auto', probe: false };

const DONE_BODY = {
	run_status: 'complete',
	post_id: 77,
	edit_url: '/wp-admin/post.php?post=77&action=edit',
	content: '<p>The finished post.</p>',
	credits_used: 3,
	credit_status: null,
	status: 'draft',
	run_id: RUN_ID,
};

async function flush( times = 8 ) {
	for ( let i = 0; i < times; i++ ) {
		await Promise.resolve();
	}
}

const buttonByText = ( container, text ) =>
	Array.from( container.querySelectorAll( 'button, a' ) ).find( ( b ) =>
		b.textContent.includes( text )
	);

describe( 'GeneratorWizard streaming', () => {
	let container;
	let root;
	let generateHandler;

	async function generate() {
		await act( async () => root.render( <GeneratorWizard /> ) );
		const input = container.querySelector( 'input' );
		const setter = Object.getOwnPropertyDescriptor(
			window.HTMLInputElement.prototype,
			'value'
		).set;
		await act( async () => {
			setter.call( input, 'Ten tips for better sleep' );
			input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
		await act( async () => {
			buttonByText( container, 'Generate Post' ).click();
			await flush();
		} );
	}

	const streamOf =
		( chunks, extra = {} ) =>
		( options ) =>
			Promise.resolve(
				sseResponse( chunks, { ...extra, signal: options.signal } )
			);

	beforeEach( () => {
		jest.useFakeTimers();
		window.plumeData = {
			websiteUrl: 'https://example.test',
			settingsUrl: '',
			streaming: STREAMING_ON,
		};
		apiFetch.mockReset();
		generateHandler = null;
		apiFetch.mockImplementation( ( options ) => {
			if ( options.path === '/plume/v1/generate' ) {
				return generateHandler( options );
			}
			return Promise.resolve( {} );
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

	it( 'asks for a stream and shows the draft and a word count while it is written', async () => {
		generateHandler = streamOf(
			[
				frame( 'run.open', { run_id: RUN_ID } ),
				frame( 'text.delta', { delta: '## Sleep\n\nGo to bed early' } ),
			],
			{ hold: true }
		);
		await generate();
		await act( async () => {
			jest.advanceTimersByTime( 200 );
			await flush();
		} );
		// The text renders on the next flush tick, and the word count after that.
		for ( let i = 0; i < 2; i++ ) {
			await act( async () => {
				jest.advanceTimersByTime( 200 );
				await flush();
			} );
		}

		const call = apiFetch.mock.calls.find(
			( [ o ] ) => o.path === '/plume/v1/generate'
		)[ 0 ];
		expect( call.parse ).toBe( false );
		expect( call.headers ).toEqual( { Accept: 'text/event-stream' } );

		const live = container.querySelector( '.plume-generator__live' );
		expect( live.getAttribute( 'aria-busy' ) ).toBe( 'true' );
		expect( live.hasAttribute( 'role' ) ).toBe( false );
		expect( live.querySelector( 'h2' ).textContent ).toBe( 'Sleep' );
		expect( live.textContent ).toContain( 'Go to bed early' );
		expect( container.querySelector( '[role="status"]' ).textContent ).toBe(
			'6 words so far'
		);
		expect( buttonByText( container, 'Stop' ) ).toBeTruthy();
	} );

	it( 'changes the word count at most every five seconds', async () => {
		let release;
		const gate = new Promise( ( resolve ) => {
			release = resolve;
		} );
		generateHandler = streamOf(
			[
				frame( 'run.open', { run_id: RUN_ID } ),
				frame( 'text.delta', { delta: 'one two' } ),
				frame( 'text.delta', { delta: ' three four five' } ),
			],
			{ hold: true, gates: [ null, null, () => gate ] }
		);
		await generate();
		await act( async () => {
			jest.advanceTimersByTime( 200 );
			await flush();
		} );
		// The text renders on the next flush tick, and the word count after that.
		for ( let i = 0; i < 2; i++ ) {
			await act( async () => {
				jest.advanceTimersByTime( 200 );
				await flush();
			} );
		}
		const status = () =>
			container.querySelector( '[role="status"]' ).textContent;
		expect( status() ).toBe( '2 words so far' );

		await act( async () => {
			release();
			await flush();
			jest.advanceTimersByTime( 200 );
			await flush();
		} );
		expect( status() ).toBe( '2 words so far' );

		await act( async () => {
			jest.advanceTimersByTime( 5000 );
			await flush();
		} );
		expect( status() ).toBe( '5 words so far' );
	} );

	it( 'shows the finished post exactly as the JSON path does', async () => {
		generateHandler = streamOf( [
			frame( 'run.open', { run_id: RUN_ID } ),
			frame( 'text.delta', { delta: 'Draft' } ),
			frame( 'done', DONE_BODY ),
		] );
		await generate();

		expect( container.textContent ).toContain( 'Post Generated!' );
		expect( container.textContent ).toContain( '3 credits used' );
		expect( container.textContent ).toContain( 'The finished post.' );
		expect( container.textContent ).toContain( 'Open in editor' );
		expect( container.textContent ).not.toContain( 'Delete draft' );
	} );

	it( 'Stop asks the server to stop, then offers Open draft and Delete draft', async () => {
		let release;
		const gate = new Promise( ( resolve ) => {
			release = resolve;
		} );
		generateHandler = streamOf(
			[
				frame( 'run.open', { run_id: RUN_ID } ),
				frame( 'text.delta', { delta: 'Half a post' } ),
				frame( 'done', {
					...DONE_BODY,
					run_status: 'stopped',
					credits_used: 2,
				} ),
			],
			{ gates: [ null, null, () => gate ] }
		);
		await generate();
		await act( async () => {
			jest.advanceTimersByTime( 200 );
			await flush();
		} );
		// The text renders on the next flush tick, and the word count after that.
		for ( let i = 0; i < 2; i++ ) {
			await act( async () => {
				jest.advanceTimersByTime( 200 );
				await flush();
			} );
		}

		await act( async () => {
			buttonByText( container, 'Stop' ).click();
			await flush();
		} );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: `/plume/v1/runs/${ RUN_ID }/stop`,
			method: 'POST',
		} );
		expect( container.textContent ).toContain( 'Stopping' );
		expect( buttonByText( container, 'Stop' ).disabled ).toBe( true );

		await act( async () => {
			release();
			await flush();
		} );
		expect( container.querySelector( 'h2' ).textContent ).toBe( 'Stopped' );
		expect( document.activeElement ).toBe(
			container.querySelector( 'h2' )
		);
		expect( container.textContent ).toContain(
			'The part that was written is saved as a draft.'
		);
		expect( container.textContent ).toContain( '2 credits used' );
		expect(
			buttonByText( container, 'Open draft' ).getAttribute( 'href' )
		).toBe( DONE_BODY.edit_url );
		expect( container.textContent ).not.toContain( 'Write SEO fields' );
	} );

	it( 'Delete draft removes the post through core and returns to the brief', async () => {
		generateHandler = streamOf( [
			frame( 'run.open', { run_id: RUN_ID } ),
			frame( 'done', { ...DONE_BODY, run_status: 'stopped' } ),
		] );
		await generate();

		await act( async () => {
			buttonByText( container, 'Delete draft' ).click();
			await flush();
		} );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wp/v2/posts/77',
			method: 'DELETE',
		} );
		expect( container.textContent ).toContain(
			'The partial draft was moved to the bin.'
		);
		expect( buttonByText( container, 'Generate Post' ) ).toBeTruthy();
	} );

	it( 'a failed delete keeps the draft and says so', async () => {
		generateHandler = streamOf( [
			frame( 'run.open', { run_id: RUN_ID } ),
			frame( 'done', { ...DONE_BODY, run_status: 'stopped' } ),
		] );
		await generate();
		apiFetch.mockImplementation( () =>
			Promise.reject( { message: 'Sorry, you are not allowed.' } )
		);

		await act( async () => {
			buttonByText( container, 'Delete draft' ).click();
			await flush();
		} );
		expect( container.textContent ).toContain(
			'Sorry, you are not allowed.'
		);
		expect( buttonByText( container, 'Open draft' ) ).toBeTruthy();
	} );

	it( 'a Stop before anything was written saves no draft and says so', async () => {
		generateHandler = streamOf( [
			frame( 'run.open', { run_id: RUN_ID } ),
			frame( 'done', {
				...DONE_BODY,
				run_status: 'stopped',
				post_id: null,
				edit_url: null,
				content: '',
				credits_used: 0,
			} ),
		] );
		await generate();

		expect( container.textContent ).toContain(
			'Stopped before anything was written, so no draft was saved.'
		);
		expect( buttonByText( container, 'Generate Post' ) ).toBeTruthy();
		expect( container.textContent ).not.toContain( 'Open draft' );
	} );

	it( 'a lost connection says the draft will still be saved', async () => {
		generateHandler = streamOf( [
			frame( 'run.open', { run_id: RUN_ID } ),
			frame( 'text.delta', { delta: 'Half' } ),
		] );
		await generate();

		expect( container.textContent ).toContain( 'The connection was lost' );
		expect( container.textContent ).toContain( 'saved as a draft' );
		expect( buttonByText( container, 'Generate Post' ) ).toBeTruthy();
	} );

	it( 'an error event is shown like the JSON error and returns to the brief', async () => {
		generateHandler = streamOf( [
			frame( 'run.open', { run_id: RUN_ID } ),
			frame( 'error', {
				code: 'provider_error',
				message: 'Upstream provider unavailable.',
				http_status: 502,
			} ),
		] );
		await generate();

		expect( container.textContent ).toContain(
			'Upstream provider unavailable.'
		);
		expect( buttonByText( container, 'Generate Post' ) ).toBeTruthy();
	} );

	it( 'an out-of-credits error event shows the out-of-credits notice', async () => {
		generateHandler = streamOf( [
			frame( 'run.open', { run_id: RUN_ID } ),
			frame( 'error', {
				code: 'rate_limit_exceeded',
				message: 'Monthly usage limit reached.',
				http_status: 429,
			} ),
		] );
		await generate();

		expect(
			container.querySelector( '.plume-out-of-credits' ) ||
				container.textContent.includes( 'credits' )
		).toBeTruthy();
	} );

	it( 'a buffered site keeps the plain JSON request with no stream header', async () => {
		window.plumeData.streaming = {
			enabled: true,
			mode: 'buffered',
			probe: false,
		};
		generateHandler = () =>
			Promise.resolve( { ...DONE_BODY, run_status: undefined } );
		await generate();

		const call = apiFetch.mock.calls.find(
			( [ o ] ) => o.path === '/plume/v1/generate'
		)[ 0 ];
		expect( call.parse ).toBeUndefined();
		expect( call.headers ).toBeUndefined();
		expect( container.textContent ).toContain( 'Post Generated!' );
	} );

	it( 'a server that answers a stream request in JSON still shows the post', async () => {
		generateHandler = () =>
			Promise.resolve(
				jsonResponse( 201, { ...DONE_BODY, run_status: undefined } )
			);
		await generate();

		expect( container.textContent ).toContain( 'Post Generated!' );
	} );
} );
