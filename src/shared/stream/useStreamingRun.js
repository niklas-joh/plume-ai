/**
 * State and control of one streamed run (spec §6, §7 and §8).
 *
 * Stop versus drop: stop() is the only way to end a run early. It calls
 * POST /plume/v1/runs/{run_id}/stop, keeps reading until `done` (at most
 * STOP_WAIT_MS), and only then aborts the request. Any other abort (unmount,
 * a new run) never calls the stop route, so the server treats it as a dropped
 * connection: the run finishes, is stored and is charged in full.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { readEventStream } from './readEventStream';

/** How long Stop waits for `done` (or for `run.open`) before aborting. */
export const STOP_WAIT_MS = 5000;

/** Step status values shared between {@link startStep}/{@link endStep} and StepList. */
export const STEP_STATUS = {
	RUNNING: 'running',
	DONE: 'done',
	ERROR: 'error',
};

/** Streamed text reaches React at most this often. */
export const TEXT_FLUSH_MS = 100;

/** Maximum open delay (ms) to still count as streaming rather than buffered. */
const OPEN_DELAY_MAX_MS = 1500;
/** Minimum tail duration (ms) for a streaming classification. */
const TAIL_MIN_MS = 250;
/** Minimum total duration (ms) for a buffered classification. */
const TOTAL_MIN_MS = 3000;

const IDLE = {
	phase: 'idle',
	runId: null,
	stepLabel: '',
	steps: [],
	text: '',
};

/**
 * The key of one tool call: its loop iteration, tool and call number.
 *
 * @param {Object} data `step.start` or `step.end` payload.
 * @return {string} Key shared by the two events of one call.
 */
function stepKey( data ) {
	return `${ data?.step ?? 0 }:${ data?.tool ?? '' }:${ data?.call ?? 1 }`;
}

/**
 * Add a started step, once per call.
 *
 * @param {Array}  steps Steps so far.
 * @param {Object} data  `step.start` payload.
 * @return {Array} The steps, with this call running at the end.
 */
export function startStep( steps, data ) {
	const key = stepKey( data );
	if ( steps.some( ( s ) => s.key === key ) ) {
		return steps;
	}
	return [
		...steps,
		{ key, label: data?.label ?? '', status: STEP_STATUS.RUNNING },
	];
}

/**
 * Mark a step finished, with the label that names what it was about.
 *
 * @param {Array}  steps Steps so far.
 * @param {Object} data  `step.end` payload.
 * @return {Array} The steps, with this call done or failed.
 */
export function endStep( steps, data ) {
	const key = stepKey( data );
	return steps.map( ( s ) =>
		s.key === key
			? {
					...s,
					label: data?.label || s.label,
					status:
						data?.ok === false
							? STEP_STATUS.ERROR
							: STEP_STATUS.DONE,
				}
			: s
	);
}

/**
 * Classify a finished run as streamed, buffered or inconclusive (spec §7).
 *
 * @param {Object} times
 * @param {number} times.requestedAt When the request was sent.
 * @param {number} times.openAt      When `run.open` arrived.
 * @param {number} times.doneAt      When `done` arrived.
 * @return {?string} 'streaming', 'buffered', or null when inconclusive.
 */
export function streamingVerdict( { requestedAt, openAt, doneAt } ) {
	const openDelay = openAt - requestedAt;
	const tail = doneAt - openAt;
	if (
		openDelay > OPEN_DELAY_MAX_MS &&
		tail < TAIL_MIN_MS &&
		doneAt - requestedAt > TOTAL_MIN_MS
	) {
		return 'buffered';
	}
	if ( openDelay <= OPEN_DELAY_MAX_MS && tail >= TAIL_MIN_MS ) {
		return 'streaming';
	}
	return null;
}

/**
 * Whether Chat should ask for a stream, from the localised `plumeData.streaming`.
 *
 * @param {?{enabled: boolean, mode: string, probe: boolean}} streaming Localised state.
 * @return {boolean} True to send `Accept: text/event-stream`.
 */
export function shouldStream( streaming ) {
	return (
		!! streaming?.enabled &&
		( streaming.mode !== 'buffered' || !! streaming.probe )
	);
}

/**
 * Run one streamed request at a time and expose its live state.
 *
 * `start()` resolves with the outcome; the raw `done` body is returned as is
 * and never turned into a message here (see turnResult.js).
 *
 * @return {{run: {phase: string, runId: ?string, stepLabel: string, steps: Array<{key: string, label: string, status: string}>, text: string}, start: function({path: string, data: Object}): Promise<Object>, stop: function(): void}}
 *         `run.phase` is idle, open, streaming or stopping. `run.steps` lists every
 *         tool call of the run in order, each running, done or error; `run.stepLabel`
 *         is the label of the newest started step (it changes only on `step.start`,
 *         so the status region announces each step once). `start()` resolves with
 *         `{ status: 'done', body }`, `{ status: 'lost', userMessageId }` or
 *         `{ status: 'aborted' }`, and rejects with the REST error.
 *
 * @example
 * const { run, start, stop } = useStreamingRun();
 * const outcome = await start( { path, data } );
 * if ( outcome.status === 'done' ) {
 * 	setMessages( ( prev ) => [ ...prev, toAssistantMessage( outcome.body ) ] );
 * }
 */
export function useStreamingRun() {
	const [ run, setRun ] = useState( IDLE );
	const current = useRef( null );

	// Leaving the screen is a drop, not a Stop: abort without the stop route.
	useEffect(
		() => () => {
			current.current?.controller.abort();
		},
		[]
	);

	const sendStop = useCallback( ( state ) => {
		clearTimeout( state.stopTimer );
		state.stopTimer = setTimeout(
			() => state.controller.abort(),
			STOP_WAIT_MS
		);
		apiFetch( {
			path: `/plume/v1/runs/${ state.runId }/stop`,
			method: 'POST',
		} ).catch( () => {} );
	}, [] );

	const start = useCallback(
		async ( { path, data } ) => {
			current.current?.controller.abort();
			const state = {
				controller: new AbortController(),
				runId: null,
				userMessageId: null,
				stopRequested: false,
				stopTimer: null,
				flushTimer: null,
				text: '',
				requestedAt: performance.now(),
				openAt: null,
			};
			current.current = state;
			setRun( { ...IDLE, phase: 'open' } );

			const flushText = () => {
				clearTimeout( state.flushTimer );
				state.flushTimer = null;
				setRun( ( prev ) => ( { ...prev, text: state.text } ) );
			};
			const scheduleText = () => {
				if ( state.flushTimer === null ) {
					state.flushTimer = setTimeout( flushText, TEXT_FLUSH_MS );
				}
			};

			try {
				for await ( const event of readEventStream( {
					path,
					data,
					signal: state.controller.signal,
				} ) ) {
					switch ( event.type ) {
						case 'run.open':
							state.runId = event.data?.run_id ?? null;
							state.userMessageId =
								event.data?.user_message_id ?? null;
							state.openAt = performance.now();
							setRun( ( prev ) => ( {
								...prev,
								phase: state.stopRequested
									? 'stopping'
									: 'streaming',
								runId: state.runId,
							} ) );
							// A Stop pressed before the run id was known is sent now.
							if ( state.stopRequested && state.runId ) {
								sendStop( state );
							}
							break;
						case 'step.start':
							setRun( ( prev ) => ( {
								...prev,
								stepLabel: event.data?.label ?? '',
								steps: startStep( prev.steps, event.data ),
							} ) );
							break;
						case 'step.end':
							setRun( ( prev ) => ( {
								...prev,
								steps: endStep( prev.steps, event.data ),
							} ) );
							break;
						case 'text.delta':
							state.text += event.data?.delta ?? '';
							scheduleText();
							break;
						case 'text.reset':
							state.text = '';
							flushText();
							break;
						case 'done': {
							const doneAt = performance.now();
							if ( state.openAt !== null ) {
								const verdict = streamingVerdict( {
									requestedAt: state.requestedAt,
									openAt: state.openAt,
									doneAt,
								} );
								if ( verdict ) {
									apiFetch( {
										path: '/plume/v1/streaming-capability',
										method: 'POST',
										data: { verdict },
									} ).catch( () => {} );
								}
							}
							return { status: 'done', body: event.data };
						}
						case 'lost':
							return {
								status: 'lost',
								userMessageId: state.userMessageId,
							};
						default:
							break;
					}
				}
				return { status: 'lost', userMessageId: state.userMessageId };
			} catch ( error ) {
				if ( error?.name === 'AbortError' ) {
					// Stop timed out without `done`: the run may still store its reply.
					return state.stopRequested && current.current === state
						? { status: 'lost', userMessageId: state.userMessageId }
						: { status: 'aborted' };
				}
				throw error;
			} finally {
				clearTimeout( state.stopTimer );
				clearTimeout( state.flushTimer );
				if ( current.current === state ) {
					current.current = null;
					setRun( IDLE );
				}
			}
		},
		[ sendStop ]
	);

	const stop = useCallback( () => {
		const state = current.current;
		if ( ! state || state.stopRequested ) {
			return;
		}
		state.stopRequested = true;
		setRun( ( prev ) => ( { ...prev, phase: 'stopping' } ) );
		if ( state.runId ) {
			sendStop( state );
			return;
		}
		// Queued until `run.open` supplies the id. If it never arrives, this
		// plain abort is all that is left, and the server sees a drop.
		state.stopTimer = setTimeout(
			() => state.controller.abort(),
			STOP_WAIT_MS
		);
	}, [ sendStop ] );

	return { run, start, stop };
}
