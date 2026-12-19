// src/background.ts

/**
 * Helpers for the background lane, `POST /v1/chat/background`.
 *
 * The lane lets unattended work (Plume Pro's Plan my week, a scheduled agent) use the
 * managed service from its own monthly pool, kept apart from the credits a
 * site spends by hand. The address is the flag: the interactive route never
 * reads a `background` field, so nothing a plugin forgets or fakes can move a
 * call between pools.
 *
 * The pool, the per-run totals and the in-flight mark live in the site's
 * `UsageCounter` Durable Object (see `usageCounter.ts`).
 *
 * @since NEXT_VERSION
 */

import {
	BATCH_CREDIT_FACTOR,
	GENERATOR_CREDITS,
	getBackgroundLimits,
	TOKENS_PER_CREDIT,
	type BackgroundLimits,
} from './credits';
import type { Env, SiteTier, ProxyRequest } from './types';
import type { CounterEnv } from './usageStore';

/** KV key holding the lane's kill switch. @since NEXT_VERSION */
export const BACKGROUND_CONFIG_KEY = 'config:background';

/** Features the lane serves. Flat or size-blind features such as `seo` and `images` are left out. @since NEXT_VERSION */
export const BACKGROUND_FEATURES: readonly string[] = [ 'chat', 'generator' ];

/** Pending background batch jobs a site may have at once. @since NEXT_VERSION */
export const BATCH_PENDING_LIMIT = 3;

/** Fewest seconds between two status calls to Anthropic for one job. @since NEXT_VERSION */
export const BATCH_POLL_SECONDS = 180;

/** Hours after which a pending job is checked one last time and then released. @since NEXT_VERSION */
export const BATCH_STALE_HOURS = 24;

/**
 * Token equivalents (input plus output, before the model's weight) of the worst
 * chat call on the lane: 13,600 for the largest body plus the 4,096 output cap.
 * A chat job reserves this many tokens at its own model's weight, so the pool
 * ends past its limit by about one call. Prompt cache writes cost 1.25 times,
 * so a worst call can bill a little above the hold; the overshoot stays small.
 *
 * @since NEXT_VERSION
 */
export const BATCH_WORST_CHAT_TOKENS = 17_696;

/**
 * Jobs a site may have refused or answered empty in a month. Anthropic bills
 * the tokens of such a job and the site is charged nothing, so without a cap a
 * site could keep sending prompts that are refused at Plume's cost.
 *
 * @since NEXT_VERSION
 */
export const BATCH_UNCHARGED_LIMIT = 10;

const RUN_ID_PATTERN = /^[A-Za-z0-9_-]{1,40}$/;

/**
 * Refusal codes the lane answers with. The plugin maps on these, never on text.
 *
 * @since NEXT_VERSION
 */
export type BackgroundCode =
	| 'background_run_required'
	| 'background_feature_unsupported'
	| 'background_bad_request'
	| 'background_unavailable'
	| 'background_budget_exhausted'
	| 'background_run_limit'
	| 'background_runs_limit'
	| 'background_busy'
	| 'background_jobs_limit'
	| 'background_unbilled_limit'
	| 'background_batch_unavailable'
	| 'background_job_not_found';

/**
 * Whether a value is a usable run id: a string of 1 to 40 characters from
 * `A-Z a-z 0-9 _ -`. Anything else, a number included, is refused.
 *
 * @since NEXT_VERSION
 * @param {unknown} value Raw `run_id` from the request body.
 * @return {boolean} True when usable.
 */
export function isValidRunId( value: unknown ): value is string {
	return typeof value === 'string' && RUN_ID_PATTERN.test( value );
}

/**
 * Whether the lane may serve calls right now. The one helper behind both the
 * lane's 503 and `/v1/config`'s `lane` flag, so the two can never disagree.
 *
 * It fails closed, like `getModelConfig()`: the lane is on only when the
 * `USAGE_COUNTER` binding exists and `config:background` is absent, or is an
 * object whose `enabled` is absent or `true`. A KV read error, unparseable
 * JSON, a value that is not an object, or `enabled` set to anything else
 * switches it off. Never throws.
 *
 * @since NEXT_VERSION
 * @param {Env} env Worker environment.
 * @return {Promise<boolean>} True when the lane is on.
 */
export async function backgroundAvailable( env: Env ): Promise< boolean > {
	return ( await readLaneSwitches( env ) ).lane;
}

/**
 * Whether the lane may take background batch jobs right now: the lane is on
 * and `config:background` does not set `batch` to anything but `true`. Fails
 * closed exactly as the lane does, and is the one helper behind both the job
 * address's 503 and `/v1/config`'s `batch` flag. Never throws.
 *
 * Only submitting is switched off: a job already submitted keeps being
 * collected and charged, so a kill switch can never strand paid work.
 *
 * @since NEXT_VERSION
 * @param {Env} env Worker environment.
 * @return {Promise<boolean>} True when new batch jobs are accepted.
 */
export async function batchAvailable( env: Env ): Promise< boolean > {
	return ( await readLaneSwitches( env ) ).batch;
}

/**
 * Read `config:background` once and answer both switches. Fails closed: a KV
 * read error, unparseable JSON, a value that is not an object, `enabled` set to
 * anything but `true`, or `batch` set to anything but `true` switches off.
 *
 * @since NEXT_VERSION
 * @param {Env} env Worker environment.
 * @return {Promise<{lane: boolean, batch: boolean}>} The two switches.
 */
async function readLaneSwitches(
	env: Env
): Promise< { lane: boolean; batch: boolean } > {
	const off = { lane: false, batch: false };
	if ( env.USAGE_COUNTER === undefined ) {
		return off;
	}
	try {
		const raw = await env.USAGE_KV.get( BACKGROUND_CONFIG_KEY );
		if ( raw === null ) {
			return { lane: true, batch: true };
		}
		const parsed: unknown = JSON.parse( raw );
		if (
			typeof parsed !== 'object' ||
			parsed === null ||
			Array.isArray( parsed )
		) {
			return off;
		}
		const { enabled, batch } = parsed as {
			enabled?: unknown;
			batch?: unknown;
		};
		const lane = enabled === undefined || enabled === true;
		return {
			lane,
			batch: lane && ( batch === undefined || batch === true ),
		};
	} catch {
		return off;
	}
}

/**
 * Credits a background batch job holds back from the pool and its run while it
 * is pending: what its worst case would be charged. A generator job holds its
 * flat fee and a chat job holds the worst call at the job model's weight, both
 * times the batch credit factor (a chat call can cost more than a whole run is
 * allowed, and the pool must still have room for it).
 *
 * @since NEXT_VERSION
 * @param {string} feature `chat` or `generator`.
 * @param {number} weight  The job model's token weight.
 * @return {number} Credits to reserve.
 */
export function jobReservation( feature: string, weight: number ): number {
	const worst =
		feature === 'generator'
			? GENERATOR_CREDITS
			: ( BATCH_WORST_CHAT_TOKENS * weight ) / TOKENS_PER_CREDIT;
	return Math.ceil( worst * BATCH_CREDIT_FACTOR );
}

/**
 * The `background` block of `GET /v1/config`: whether the lane is on and the
 * amounts, or null for a tier that never uses the Worker. The plugin reads only
 * `lane`; no screen may print the amounts.
 *
 * @since NEXT_VERSION
 * @param {Env}      env  Worker environment.
 * @param {SiteTier} tier Site tier.
 * @return {Promise<{lane: boolean, monthly_credits: number, run_credits: number} | null>} Block, or null.
 */
export async function backgroundConfigBlock(
	env: Env,
	tier: SiteTier
): Promise< {
	lane: boolean;
	batch: boolean;
	monthly_credits: number;
	run_credits: number;
} | null > {
	if ( tier === 'pro_byok' ) {
		return null;
	}
	const limits = getBackgroundLimits( tier );
	const switches = await readLaneSwitches( env );
	// A plan with no pool has no lane, whatever the switches say.
	const pool = limits.monthlyCredits > 0;
	return {
		lane: switches.lane && pool,
		batch: switches.batch && pool,
		monthly_credits: limits.monthlyCredits,
		run_credits: limits.runCredits,
	};
}

/**
 * The lane's own checks on a parsed body, in the order the plan fixes. None of
 * them spends or marks anything.
 *
 * @since NEXT_VERSION
 * @param {ProxyRequest} body  Parsed request body.
 * @param {Env}          env   Worker environment.
 * @param {boolean}      batch Whether the call is a batch job submit, which also needs the batch switch on.
 * @return {Promise<{status: number, code: BackgroundCode, error: string} | null>} A refusal, or null to carry on.
 */
export async function backgroundChecks(
	body: ProxyRequest,
	env: Env,
	batch = false
): Promise< { status: number; code: BackgroundCode; error: string } | null > {
	if ( ! isValidRunId( body.run_id ) ) {
		return {
			status: 400,
			code: 'background_run_required',
			error: 'A run_id of 1 to 40 letters, digits, underscores or hyphens is required',
		};
	}
	if ( ! BACKGROUND_FEATURES.includes( body.feature ) ) {
		return {
			status: 400,
			code: 'background_feature_unsupported',
			error: 'The background lane serves the chat and generator features only',
		};
	}
	const { max_tokens: maxTokens } = body as { max_tokens?: unknown };
	if (
		maxTokens !== undefined &&
		( typeof maxTokens !== 'number' ||
			! Number.isInteger( maxTokens ) ||
			maxTokens <= 0 )
	) {
		return {
			status: 400,
			code: 'background_bad_request',
			error: 'max_tokens must be a positive whole number',
		};
	}
	const switches = await readLaneSwitches( env );
	if ( ! switches.lane ) {
		return unavailable();
	}
	if ( batch && ! switches.batch ) {
		return {
			status: 503,
			code: 'background_batch_unavailable',
			error: 'Background batch jobs are not available right now',
		};
	}
	return null;
}

/**
 * The refusal for a lane that is off or cannot serve this call.
 *
 * @since NEXT_VERSION
 * @return {{status: number, code: BackgroundCode, error: string}} The 503 refusal.
 */
export function unavailable(): {
	status: number;
	code: BackgroundCode;
	error: string;
} {
	return {
		status: 503,
		code: 'background_unavailable',
		error: 'Background requests are not available right now',
	};
}

/**
 * Read a request body while counting bytes, and stop at the limit. A chunked
 * body has no Content-Length, so reading it whole before measuring it would not
 * bound memory.
 *
 * @since NEXT_VERSION
 * @param {Request} request  Incoming request.
 * @param {number}  maxBytes Largest body to accept.
 * @return {Promise<string | null>} The body text, or null when it is larger than the limit.
 */
export async function readBodyLimited(
	request: Request,
	maxBytes: number
): Promise< string | null > {
	if ( request.body === null ) {
		return '';
	}
	const reader = request.body.getReader();
	const chunks: Uint8Array[] = [];
	let total = 0;
	for ( ;; ) {
		const { done, value } = await reader.read();
		if ( done ) {
			break;
		}
		total += value.byteLength;
		if ( total > maxBytes ) {
			await reader.cancel().catch( () => undefined );
			return null;
		}
		chunks.push( value );
	}
	const joined = new Uint8Array( total );
	let offset = 0;
	for ( const chunk of chunks ) {
		joined.set( chunk, offset );
		offset += chunk.byteLength;
	}
	return new TextDecoder().decode( joined );
}

/**
 * Narrow an Env to one with the counter bound. The gate has already checked
 * the binding, so a missing one here is a bug and throws.
 *
 * @since NEXT_VERSION
 * @param {Env} env Worker environment.
 * @return {CounterEnv} The same env, typed with the binding.
 */
export function requireCounterEnv( env: Env ): CounterEnv {
	if ( env.USAGE_COUNTER === undefined ) {
		throw new Error( 'background_counter_missing' );
	}
	return env as CounterEnv;
}
