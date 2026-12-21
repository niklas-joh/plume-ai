/**
 * @see src/shared/stream/useStreamingRun.js
 */
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import {
	STOP_WAIT_MS,
	shouldStream,
	streamingVerdict,
	useStreamingRun,
} from '../../src/shared/stream/useStreamingRun';
import { frame, sseResponse } from './helpers/sseResponse';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

const RUN_ID = '0b7e3c1a-1111-4222-8333-944455556666';
const PATH = '/plume/v1/conversations/3/messages';

let hook;
function Harness() {
	hook = useStreamingRun();
	return null;
}

/** Calls to the stop route. */
const stopCalls = () =>
	apiFetch.mock.calls.filter( ( [ o ] ) =>
		/\/runs\/.+\/stop$/.test( o.path )
	);

/** A deferred promise, to hold a chunk back until the test releases it. */
function deferred() {
	let resolve;
	const promise = new Promise( ( r ) => ( resolve = r ) );
	return { promise, resolve };
}

describe( 'useStreamingRun', () => {
	let container;
	let root;
	let streamSignal;

	/** Serve `chunks` for the message POST; everything else resolves to {}. */
	function serve( chunks, options = {} ) {
		apiFetch.mockImplementation( ( o ) => {
			if ( o.path === PATH ) {
				streamSignal = o.signal;
				return Promise.resolve(
					sseResponse( chunks, { ...options, signal: o.signal } )
				);
			}
			return Promise.resolve( {} );
		} );
	}

	beforeEach( () => {
		jest.useFakeTimers();
		apiFetch.mockReset();
		container = document.createElement( 'div' );
		root = createRoot( container );
		act( () => root.render( <Harness /> ) );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		jest.useRealTimers();
	} );

	it( 'captures the run id and returns the raw done body, never a message', async () => {
		serve( [
			frame( 'run.open', { run_id: RUN_ID, user_message_id: 41 } ),
			frame( 'step.start', { label: 'Reading your post…' } ),
			frame( 'text.delta', { delta: 'Hel' } ),
			frame( 'done', { content: 'Hello', post_actions: [] } ),
		] );
		let outcome;
		await act( async () => {
			outcome = await hook.start( { path: PATH, data: {} } );
		} );
		expect( outcome ).toEqual( {
			status: 'done',
			body: { content: 'Hello', post_actions: [] },
		} );
		expect( outcome.body ).not.toHaveProperty( 'role' );
		expect( hook.run.phase ).toBe( 'idle' );
	} );

	it( 'shows step labels and throttled text while the run streams', async () => {
		const gate = deferred();
		serve(
			[
				frame( 'run.open', { run_id: RUN_ID } ),
				frame( 'step.start', { label: 'Reading your post…' } ),
				frame( 'text.delta', { delta: 'Hello ' } ),
				frame( 'text.delta', { delta: 'world' } ),
				frame( 'text.reset', {} ),
				frame( 'text.delta', { delta: 'Again' } ),
			],
			{ gates: [ , , , , , , () => gate.promise ] }
		);
		let pending;
		await act( async () => {
			pending = hook.start( { path: PATH, data: {} } );
		} );
		expect( hook.run.phase ).toBe( 'streaming' );
		expect( hook.run.runId ).toBe( RUN_ID );
		expect( hook.run.stepLabel ).toBe( 'Reading your post…' );
		await act( async () => jest.advanceTimersByTime( 100 ) );
		expect( hook.run.text ).toBe( 'Again' );
		await act( async () => {
			gate.resolve();
			await pending;
		} );
	} );

	it( 'lists every step, keeps them across text.reset and finishes each with its label', async () => {
		const gate = deferred();
		serve(
			[
				frame( 'run.open', { run_id: RUN_ID } ),
				frame( 'step.start', {
					step: 1,
					tool: 'get_post_content',
					call: 1,
					label: 'Reading your post',
				} ),
				frame( 'step.start', {
					step: 1,
					tool: 'get_post_content',
					call: 2,
					label: 'Reading your post',
				} ),
				// A repeat of a started call adds nothing.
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
					label: 'Reading “Spring”',
				} ),
				frame( 'step.end', {
					step: 1,
					tool: 'get_post_content',
					call: 2,
					ok: false,
					label: 'Reading your post',
				} ),
				frame( 'text.reset', {} ),
				frame( 'step.start', {
					step: 2,
					tool: 'plan_post',
					call: 1,
					label: 'Drafting a new post',
				} ),
			],
			{ gates: [ , , , , , , , , () => gate.promise ] }
		);
		let pending;
		await act( async () => {
			pending = hook.start( { path: PATH, data: {} } );
		} );
		expect( hook.run.steps ).toEqual( [
			{
				key: '1:get_post_content:1',
				label: 'Reading “Spring”',
				status: 'done',
			},
			{
				key: '1:get_post_content:2',
				label: 'Reading your post',
				status: 'error',
			},
			{
				key: '2:plan_post:1',
				label: 'Drafting a new post',
				status: 'running',
			},
		] );
		// The status region's label changes on step.start only.
		expect( hook.run.stepLabel ).toBe( 'Drafting a new post' );
		await act( async () => {
			gate.resolve();
			await pending;
		} );
		expect( hook.run.steps ).toEqual( [] );
	} );

	it( 'Stop calls the stop route with the run id, then reads on to done', async () => {
		const gate = deferred();
		serve(
			[
				frame( 'run.open', { run_id: RUN_ID } ),
				frame( 'done', { content: 'Partial', status: 'stopped' } ),
			],
			{ gates: [ , () => gate.promise ] }
		);
		let pending;
		await act( async () => {
			pending = hook.start( { path: PATH, data: {} } );
		} );
		await act( async () => hook.stop() );
		expect( hook.run.phase ).toBe( 'stopping' );
		expect( stopCalls() ).toEqual( [
			[ { path: `/plume/v1/runs/${ RUN_ID }/stop`, method: 'POST' } ],
		] );
		expect( streamSignal.aborted ).toBe( false );
		let outcome;
		await act( async () => {
			gate.resolve();
			outcome = await pending;
		} );
		expect( outcome.body.status ).toBe( 'stopped' );
	} );

	it( 'Stop aborts the request when done does not arrive within the wait', async () => {
		serve(
			[ frame( 'run.open', { run_id: RUN_ID, user_message_id: 7 } ) ],
			{
				hold: true,
			}
		);
		let pending;
		await act( async () => {
			pending = hook.start( { path: PATH, data: {} } );
		} );
		await act( async () => hook.stop() );
		await act( async () => jest.advanceTimersByTime( STOP_WAIT_MS - 1 ) );
		expect( streamSignal.aborted ).toBe( false );
		let outcome;
		await act( async () => {
			jest.advanceTimersByTime( 1 );
			outcome = await pending;
		} );
		expect( streamSignal.aborted ).toBe( true );
		expect( outcome ).toEqual( { status: 'lost', userMessageId: 7 } );
	} );

	it( 'queues a Stop pressed before run.open and sends it once the id arrives', async () => {
		const open = deferred();
		const end = deferred();
		serve(
			[
				frame( 'run.open', { run_id: RUN_ID } ),
				frame( 'done', { content: 'x', status: 'stopped' } ),
			],
			{ gates: [ () => open.promise, () => end.promise ] }
		);
		let pending;
		await act( async () => {
			pending = hook.start( { path: PATH, data: {} } );
		} );
		await act( async () => hook.stop() );
		expect( stopCalls() ).toHaveLength( 0 );
		expect( streamSignal.aborted ).toBe( false );

		await act( async () => open.resolve() );
		expect( stopCalls() ).toHaveLength( 1 );
		expect( streamSignal.aborted ).toBe( false );

		await act( async () => {
			end.resolve();
			await pending;
		} );
	} );

	it( 'falls back to a plain abort only if run.open never arrives', async () => {
		serve( [], { hold: true } );
		let pending;
		await act( async () => {
			pending = hook.start( { path: PATH, data: {} } );
		} );
		await act( async () => hook.stop() );
		await act( async () => {
			jest.advanceTimersByTime( STOP_WAIT_MS );
			await pending;
		} );
		expect( streamSignal.aborted ).toBe( true );
		expect( stopCalls() ).toHaveLength( 0 );
	} );

	it( 'an abort without Stop (unmount) never calls the stop route', async () => {
		serve( [ frame( 'run.open', { run_id: RUN_ID } ) ], { hold: true } );
		let pending;
		await act( async () => {
			pending = hook.start( { path: PATH, data: {} } );
		} );
		act( () => root.unmount() );
		await expect( pending ).resolves.toEqual( { status: 'aborted' } );
		expect( streamSignal.aborted ).toBe( true );
		expect( stopCalls() ).toHaveLength( 0 );
		// Re-mount so afterEach can unmount cleanly.
		root = createRoot( container );
		act( () => root.render( <Harness /> ) );
	} );

	it( 'posts a conclusive verdict only', async () => {
		serve( [
			frame( 'run.open', { run_id: RUN_ID } ),
			frame( 'done', { content: 'x' } ),
		] );
		await act( async () => {
			await hook.start( { path: PATH, data: {} } );
		} );
		// Everything arrived at once and quickly: inconclusive.
		expect(
			apiFetch.mock.calls.filter(
				( [ o ] ) => o.path === '/plume/v1/streaming-capability'
			)
		).toHaveLength( 0 );

		const gate = deferred();
		serve(
			[
				frame( 'run.open', { run_id: RUN_ID } ),
				frame( 'done', { content: 'x' } ),
			],
			{ gates: [ , () => gate.promise ] }
		);
		let pending;
		await act( async () => {
			pending = hook.start( { path: PATH, data: {} } );
		} );
		await act( async () => {
			jest.advanceTimersByTime( 400 );
			gate.resolve();
			await pending;
		} );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/plume/v1/streaming-capability',
			method: 'POST',
			data: { verdict: 'streaming' },
		} );
	} );
} );

describe( 'streamingVerdict', () => {
	it( 'classifies buffered, streaming and inconclusive runs', () => {
		expect(
			streamingVerdict( { requestedAt: 0, openAt: 4000, doneAt: 4100 } )
		).toBe( 'buffered' );
		expect(
			streamingVerdict( { requestedAt: 0, openAt: 300, doneAt: 6000 } )
		).toBe( 'streaming' );
		expect(
			streamingVerdict( { requestedAt: 0, openAt: 1600, doneAt: 1700 } )
		).toBeNull();
		expect(
			streamingVerdict( { requestedAt: 0, openAt: 200, doneAt: 300 } )
		).toBeNull();
	} );
} );

describe( 'shouldStream', () => {
	it( 'streams when enabled, unless buffered without a probe', () => {
		expect( shouldStream( undefined ) ).toBe( false );
		expect( shouldStream( { enabled: false, mode: 'auto' } ) ).toBe(
			false
		);
		expect( shouldStream( { enabled: true, mode: 'auto' } ) ).toBe( true );
		expect(
			shouldStream( { enabled: true, mode: 'buffered', probe: false } )
		).toBe( false );
		expect(
			shouldStream( { enabled: true, mode: 'buffered', probe: true } )
		).toBe( true );
	} );
} );
