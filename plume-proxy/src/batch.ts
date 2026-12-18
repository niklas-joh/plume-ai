// src/batch.ts

/**
 * A small client for Anthropic's Message Batches API, used by the background
 * lane's batch jobs (see backgroundJobs.ts).
 *
 * One job is one batch of one request: the 50 percent batch price does not
 * depend on a batch's size, so the Worker needs no collector, no cron and no
 * stored prompt. The reply stays with Anthropic (kept 29 days) until the
 * plugin asks for it. Streaming, fast mode and the refusal fallback do not
 * exist in a batch.
 *
 * Nothing here logs a prompt, a reply or an upstream error body.
 *
 * @since NEXT_VERSION
 */

import { upstreamHttpError } from './providers';
import type { Env } from './types';

const BATCHES_URL = 'https://api.anthropic.com/v1/messages/batches';

/** Anthropic batch ids look like `msgbatch_` plus letters and digits. */
const BATCH_ID_PATTERN = /^msgbatch_[A-Za-z0-9]{1,64}$/;

/** Largest results body read, far above one capped reply. */
const MAX_RESULT_BYTES = 2_000_000;

/** Longest the Worker waits for Anthropic, per call, in milliseconds. A hung call must not outlast the job's in-flight mark. */
const CREATE_TIMEOUT_MS = 30_000;
const READ_TIMEOUT_MS = 20_000;

/**
 * Where a batch is in its life, as far as the Worker cares.
 *
 * @since NEXT_VERSION
 */
export type BatchStatus = 'in_progress' | 'canceling' | 'ended';

/**
 * The one result line a one-request batch holds.
 *
 * @since NEXT_VERSION
 */
export type BatchResult =
	| { type: 'succeeded'; message: Record< string, unknown > }
	| { type: 'errored' | 'canceled' | 'expired' };

function headers( env: Env ): Record< string, string > {
	return {
		'x-api-key': env.ANTHROPIC_API_KEY,
		'anthropic-version': '2023-06-01',
		'content-type': 'application/json',
	};
}

/**
 * Whether a value is a batch id Anthropic could have issued. Checked before a
 * stored id is put into a URL.
 *
 * @since NEXT_VERSION
 * @param {unknown} value Candidate id.
 * @return {boolean} True when it is a plausible batch id.
 */
export function isBatchId( value: unknown ): value is string {
	return typeof value === 'string' && BATCH_ID_PATTERN.test( value );
}

/**
 * Send one request as its own batch.
 *
 * @since NEXT_VERSION
 * @param {Record<string, unknown>} params Messages API parameters for the request.
 * @param {string}                  jobId  Job id, used as the request's `custom_id`.
 * @param {Env}                     env    Worker environment.
 * @return {Promise<string>} Anthropic's batch id.
 */
export async function createBatch(
	params: Record< string, unknown >,
	jobId: string,
	env: Env
): Promise< string > {
	const response = await fetch( BATCHES_URL, {
		method: 'POST',
		headers: headers( env ),
		body: JSON.stringify( {
			requests: [ { custom_id: jobId, params } ],
		} ),
		signal: AbortSignal.timeout( CREATE_TIMEOUT_MS ),
	} );
	const body = ( await response.json().catch( () => ( {} ) ) ) as {
		id?: unknown;
	};
	if ( ! response.ok ) {
		throw upstreamHttpError(
			'Claude batch error',
			response.status,
			body
		);
	}
	if ( ! isBatchId( body.id ) ) {
		throw upstreamHttpError( 'Claude batch error', 502, {} );
	}
	return body.id;
}

/**
 * Ask Anthropic where a batch is.
 *
 * @since NEXT_VERSION
 * @param {string} batchId Stored batch id.
 * @param {Env}    env     Worker environment.
 * @return {Promise<BatchStatus>} The batch's processing status.
 */
export async function retrieveBatch(
	batchId: string,
	env: Env
): Promise< BatchStatus > {
	if ( ! isBatchId( batchId ) ) {
		throw upstreamHttpError( 'Claude batch error', 404, {} );
	}
	const response = await fetch( `${ BATCHES_URL }/${ batchId }`, {
		method: 'GET',
		headers: headers( env ),
		signal: AbortSignal.timeout( READ_TIMEOUT_MS ),
	} );
	const body = ( await response.json().catch( () => ( {} ) ) ) as {
		processing_status?: unknown;
	};
	if ( ! response.ok ) {
		throw upstreamHttpError( 'Claude batch error', response.status, body );
	}
	const status = body.processing_status;
	if ( status === 'ended' || status === 'canceling' ) {
		return status;
	}
	return 'in_progress';
}

/**
 * Read a finished job's result line. The address is built from the stored batch
 * id, never from the `results_url` Anthropic returns, and the line must carry
 * the job's own id.
 *
 * @since NEXT_VERSION
 * @param {string} batchId Stored batch id.
 * @param {string} jobId   Job id the line must carry as `custom_id`.
 * @param {Env}    env     Worker environment.
 * @return {Promise<BatchResult|null>} The result, or null when the batch holds no line for the job.
 */
export async function fetchJobResult(
	batchId: string,
	jobId: string,
	env: Env
): Promise< BatchResult | null > {
	if ( ! isBatchId( batchId ) ) {
		throw upstreamHttpError( 'Claude batch error', 404, {} );
	}
	const response = await fetch( `${ BATCHES_URL }/${ batchId }/results`, {
		method: 'GET',
		headers: headers( env ),
		signal: AbortSignal.timeout( READ_TIMEOUT_MS ),
	} );
	if ( ! response.ok ) {
		throw upstreamHttpError( 'Claude batch error', response.status, {} );
	}
	if ( Number( response.headers.get( 'content-length' ) ) > MAX_RESULT_BYTES ) {
		return { type: 'errored' };
	}
	const bytes = await response.arrayBuffer();
	if ( bytes.byteLength > MAX_RESULT_BYTES ) {
		return { type: 'errored' };
	}
	const text = new TextDecoder().decode( bytes );
	for ( const line of text.split( '\n' ) ) {
		if ( line.trim() === '' ) {
			continue;
		}
		let parsed: {
			custom_id?: unknown;
			result?: { type?: unknown; message?: unknown };
		};
		try {
			parsed = JSON.parse( line );
		} catch {
			continue;
		}
		if ( parsed.custom_id !== jobId || ! parsed.result ) {
			continue;
		}
		const { type, message } = parsed.result;
		if (
			type === 'succeeded' &&
			typeof message === 'object' &&
			message !== null
		) {
			return {
				type: 'succeeded',
				message: message as Record< string, unknown >,
			};
		}
		if ( type === 'canceled' || type === 'expired' ) {
			return { type };
		}
		return { type: 'errored' };
	}
	return null;
}
