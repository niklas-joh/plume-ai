// src/backgroundJobs.ts

/**
 * Background batch jobs: the lane's way of running unattended work at half the
 * price, on Anthropic's Message Batches API (see batch.ts).
 *
 * `POST /v1/chat/background/jobs` takes the same body as the synchronous lane,
 * sends it to Anthropic as a batch of one and answers 202 with a job id.
 * `GET /v1/chat/background/jobs/{id}` is how the plugin collects the reply,
 * usually under an hour later, never more than 24.
 *
 * Money. A job reserves credits against the pool and its run when it is
 * accepted, and is charged once, from its real usage, by the same function the
 * synchronous route uses (`rawCreditsFor`), so a batch call costs a site exactly
 * what the same call costs directly. A refused, failed, empty or expired job
 * charges nothing. Settlement is atomic in the site's Durable Object, so any
 * number of parallel polls charge once.
 *
 * Content. The Durable Object row holds identifiers and credit figures only.
 * The reply is fetched from Anthropic when asked for and is never stored here.
 *
 * @since NEXT_VERSION
 */

import {
	BATCH_POLL_SECONDS,
	BATCH_STALE_HOURS,
	type BackgroundCode,
} from './background';
import { createBatch, fetchJobResult, retrieveBatch } from './batch';
import {
	BATCH_CREDIT_FACTOR,
	getBackgroundLimits,
	rawCreditsFor,
} from './credits';
import { jsonResponse } from './http';
import {
	buildChatDataPoint,
	EMPTY_ANSWER_CODE,
	newChatMetric,
	recordMetric,
	siteKeyFromUrl,
	statsOptedOut,
	type ChatMetric,
} from './metrics';
import {
	buildClaudeParams,
	parseClaudeResult,
	refusalCategory,
	schemaEnforcementFailed,
	upstreamHttpError,
} from './providers';
import type {
	Env,
	NormalizedResponse,
	Provider,
	ProxyRequest,
	SiteTier,
} from './types';
import type { BackgroundJobRow } from './usageCounter';
import { counterFor } from './usageStore';

/** The lane value batch rows carry in the analytics `lane` slot. @since NEXT_VERSION */
export const BATCH_LANE = 'background_batch';

/** A job id is a UUID, which is what the Durable Object issues. */
const JOB_ID_PATTERN =
	/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;

/** Hours past the stale mark after which a job that cannot be read is released. */
const OVERDUE_EXTRA_HOURS = 1;

/** Hours past the stale mark after which a job Anthropic cannot be reached about is released. */
const UNREADABLE_EXTRA_HOURS = 72;

/** Milliseconds in one hour. */
const MS_PER_HOUR = 3_600_000;

/**
 * Whether a value is a job id this Worker could have issued.
 *
 * @since NEXT_VERSION
 * @param {unknown} value Candidate id from the address.
 * @return {boolean} True when well formed.
 */
export function isJobId( value: unknown ): value is string {
	return typeof value === 'string' && JOB_ID_PATTERN.test( value );
}

/**
 * Who a job belongs to, for the analytics row and the billing weights.
 *
 * @since NEXT_VERSION
 */
export interface JobContext {
	request: Request;
	siteToken: string;
	siteUrl?: string;
	tier: SiteTier;
	/** Resolved per-model token weights, read at collection time. */
	weights: Record< string, number >;
}

/**
 * How collecting a job turned out.
 *
 * @since NEXT_VERSION
 */
export type JobOutcome =
	| { state: 'pending'; retryAfter: number }
	| {
			state: 'succeeded';
			reply: Record< string, unknown > | null;
			creditsCharged: number;
			retryAfter: number;
	  }
	| {
			state: 'refused' | 'failed' | 'expired';
			code: string;
			creditsCharged: number;
	  };

/**
 * What submitting needs from the prepared call. Plain data, so this module
 * never imports from index.ts.
 *
 * @since NEXT_VERSION
 */
export interface JobSubmission {
	siteToken: string;
	jobId: string;
	model: string;
	upstreamBody: ProxyRequest;
	clampedMaxTokens: number;
}

/**
 * Send a job's request to Anthropic as a one-request batch and answer 202.
 * Throws when Anthropic refuses it; the caller releases the job then.
 *
 * @since NEXT_VERSION
 * @param {Env}           env    Worker environment.
 * @param {JobSubmission} job    Prepared job.
 * @param {ChatMetric}    metric Metric to fill.
 * @return {Promise<Response>} 202 with the job id.
 */
export async function submitJob(
	env: Env,
	job: JobSubmission,
	metric: ChatMetric
): Promise< Response > {
	const params = buildClaudeParams(
		job.upstreamBody,
		job.model,
		job.clampedMaxTokens
	);
	const start = Date.now();
	let batchId: string;
	try {
		batchId = await createBatch( params, job.jobId, env );
	} finally {
		metric.upstreamMs = Date.now() - start;
	}
	const attached = await counterFor( env, job.siteToken ).jobAttach(
		job.jobId,
		batchId,
		Date.now()
	);
	if ( ! attached ) {
		// The job was released while Anthropic took the batch: nothing can collect it.
		throw upstreamHttpError( 'Claude batch error', 503, {} );
	}
	return jsonResponse(
		{
			job_id: job.jobId,
			state: 'pending',
			retry_after: BATCH_POLL_SECONDS,
		},
		202
	);
}

/**
 * How a job that was released without charge reads to the plugin.
 *
 * @since NEXT_VERSION
 * @param {BackgroundJobRow} row A released job.
 * @return {JobOutcome} The stored outcome, with no credits charged.
 */
function releasedOutcome( row: BackgroundJobRow ): JobOutcome {
	const known = {
		refused: [ 'refused', 'job_refused' ],
		expired: [ 'expired', 'job_expired' ],
		empty: [ 'failed', EMPTY_ANSWER_CODE ],
	} as const;
	const [ state, code ] = known[ row.outcome as keyof typeof known ] ?? [
		'failed',
		'job_failed',
	];
	return { state, code, creditsCharged: 0 } as JobOutcome;
}

/**
 * Check on one job and, when its batch has finished, settle it. Never throws:
 * a transient trouble reaching Anthropic answers `pending`, which never fails,
 * expires or releases a job on its own. A job unreadable for longer than the
 * batch can live is released as expired, so a stuck job cannot hold credits for
 * ever.
 *
 * Settled jobs can be collected again (the reply is fetched from Anthropic once
 * more and not charged again) until Anthropic drops the result after 29 days.
 *
 * @since NEXT_VERSION
 * @param {Env}              env Worker environment.
 * @param {BackgroundJobRow} row The job row, read when the poll was claimed.
 * @param {JobContext}       ctx Who the job belongs to.
 * @return {Promise<JobOutcome>} How it turned out.
 */
export async function collectJob(
	env: Env,
	row: BackgroundJobRow,
	ctx: JobContext
): Promise< JobOutcome > {
	const stub = counterFor( env, ctx.siteToken );
	const overdue =
		Date.now() - row.created_at >
		( BATCH_STALE_HOURS + OVERDUE_EXTRA_HOURS ) * MS_PER_HOUR;
	// Trouble reaching Anthropic (not an answer from it) releases a job only
	// after days, so a short outage can never turn a paid reply into a loss.
	const unreadable =
		Date.now() - row.created_at >
		( BATCH_STALE_HOURS + UNREADABLE_EXTRA_HOURS ) * MS_PER_HOUR;
	const pending: JobOutcome = {
		state: 'pending',
		retryAfter: BATCH_POLL_SECONDS,
	};

	/** Release a live job without charge; record one analytics row if this call did it. */
	const release = async (
		outcome: 'failed' | 'refused' | 'empty' | 'unusable' | 'expired',
		code: string
	): Promise< JobOutcome > => {
		const changed = await stub.jobRelease( row.job_id, outcome );
		const state =
			outcome === 'empty' || outcome === 'unusable' ? 'failed' : outcome;
		if ( changed ) {
			recordJobRow( env, ctx, row, { status: 200, errorCode: code } );
		}
		return { state, code, creditsCharged: 0 };
	};

	if ( row.state === 'released' ) {
		return releasedOutcome( row );
	}
	if ( row.batch_id === null ) {
		return release( 'failed', 'job_not_submitted' );
	}
	const batchId = row.batch_id;

	let line;
	try {
		if ( row.state === 'pending' ) {
			const status = await retrieveBatch( batchId, env );
			if ( status !== 'ended' ) {
				return overdue ? release( 'expired', 'job_expired' ) : pending;
			}
		}
		line = await fetchJobResult( batchId, row.job_id, env );
	} catch ( error ) {
		const status = ( error as { status?: number } )?.status;
		if ( status === 404 || status === 410 ) {
			// Anthropic no longer has the batch (29 days) or never did.
			return row.state === 'settled'
				? {
						state: 'expired',
						code: 'job_expired',
						creditsCharged: row.credits,
				  }
				: release( 'expired', 'job_expired' );
		}
		return unreadable && row.state === 'pending'
			? release( 'expired', 'job_expired' )
			: pending;
	}

	if ( line === null ) {
		return row.state === 'settled'
			? { state: 'expired', code: 'job_expired', creditsCharged: row.credits }
			: release( 'failed', 'job_no_result' );
	}
	if ( line.type !== 'succeeded' ) {
		if ( row.state === 'settled' ) {
			return {
				state: 'expired',
				code: 'job_expired',
				creditsCharged: row.credits,
			};
		}
		return line.type === 'expired'
			? release( 'expired', 'job_expired' )
			: release( 'failed', `job_${ line.type }` );
	}

	const { message } = line;
	if ( message.stop_reason === 'refusal' && row.state !== 'settled' ) {
		// Category only: never the prompt or the reply.
		// eslint-disable-next-line no-console
		console.log( 'claude_batch_refusal', {
			model: row.model,
			category: refusalCategory( message.stop_details ),
		} );
		return release( 'refused', 'job_refused' );
	}
	if (
		schemaEnforcementFailed( message.stop_reason ) &&
		row.state !== 'settled'
	) {
		// Billed to us and not to the site, so it counts towards the uncharged limit.
		return release( 'unusable', 'job_failed' );
	}
	const normalized: NormalizedResponse = parseClaudeResult( message );
	const reply = ( credits: number ): Record< string, unknown > => ( {
		content: normalized.content,
		usage: normalized.usage,
		credits_charged: credits,
		model: row.model,
		...( ( normalized.tool_calls?.length ?? 0 ) > 0
			? { tool_calls: normalized.tool_calls }
			: {} ),
	} );

	if ( row.state === 'settled' ) {
		return {
			state: 'succeeded',
			reply: reply( row.credits ),
			creditsCharged: row.credits,
			retryAfter: BATCH_POLL_SECONDS,
		};
	}
	if (
		row.feature === 'generator' &&
		normalized.content.trim() === '' &&
		( normalized.tool_calls?.length ?? 0 ) === 0
	) {
		return release( 'empty', EMPTY_ANSWER_CODE );
	}

	// The same credits as the synchronous route, times the batch factor.
	const raw =
		rawCreditsFor(
			row.feature as ProxyRequest[ 'feature' ],
			normalized.usage,
			row.model,
			row.provider as Provider,
			ctx.weights,
			false
		) * BATCH_CREDIT_FACTOR;
	let settled;
	try {
		settled = await stub.jobSettle( row.job_id, raw );
	} catch ( error ) {
		// Not charged: the settlement is one atomic block. The next poll tries again.
		// eslint-disable-next-line no-console
		console.error( 'background job: settle failed', {
			name: ( error as { name?: unknown } )?.name,
		} );
		return pending;
	}
	if ( ! settled.settled && settled.state === 'released' ) {
		// A sweep released the job while this poll held its reply: no charge, so no reply.
		const fresh = await stub.jobGet( row.job_id );
		return fresh === null ? pending : releasedOutcome( fresh );
	}
	if ( settled.settled ) {
		recordJobRow( env, ctx, row, {
			status: 200,
			creditsCharged: settled.creditsCharged,
			poolUsed: settled.total,
			usage: normalized.usage,
			toolCalls: normalized.tool_calls?.length ?? 0,
		} );
	}
	return {
		state: 'succeeded',
		reply: reply( settled.creditsCharged ),
		creditsCharged: settled.creditsCharged,
		retryAfter: BATCH_POLL_SECONDS,
	};
}

/**
 * Write one analytics row for a job that settled or was released. A pending
 * poll writes none. Sites that opted out of statistics write none either.
 *
 * @since NEXT_VERSION
 * @param {Env}              env  Worker environment.
 * @param {JobContext}       ctx  Who the job belongs to.
 * @param {BackgroundJobRow} row  The job.
 * @param {object}           fact What happened.
 * @return {void}
 */
function recordJobRow(
	env: Env,
	ctx: JobContext,
	row: BackgroundJobRow,
	fact: {
		status: number;
		errorCode?: string;
		creditsCharged?: number;
		poolUsed?: number;
		usage?: NormalizedResponse[ 'usage' ];
		toolCalls?: number;
	}
): void {
	if ( statsOptedOut( ctx.request ) ) {
		return;
	}
	const metric = newChatMetric();
	metric.lane = BATCH_LANE;
	metric.siteKey = siteKeyFromUrl( ctx.siteUrl );
	metric.tier = ctx.tier;
	metric.feature = row.feature;
	metric.provider = row.provider;
	metric.requestedProvider = row.provider;
	metric.model = row.model;
	metric.errorCode = fact.errorCode ?? '';
	metric.creditsCharged = fact.creditsCharged ?? 0;
	metric.creditsUsedAfter = Math.ceil( fact.poolUsed ?? 0 );
	metric.creditLimit = getBackgroundLimits( ctx.tier ).monthlyCredits;
	metric.inputTokens = fact.usage?.input_tokens ?? 0;
	metric.outputTokens = fact.usage?.output_tokens ?? 0;
	metric.cacheReadTokens = fact.usage?.cache_read_input_tokens ?? 0;
	metric.cacheWriteTokens = fact.usage?.cache_creation_input_tokens ?? 0;
	metric.toolCalls = fact.toolCalls ?? 0;
	recordMetric( env, () =>
		buildChatDataPoint( {
			...metric,
			status: fact.status,
			latencyMs: Date.now() - row.created_at,
		} )
	);
}

/**
 * Give a site's abandoned jobs their one last check before a new job is
 * accepted: any job still pending after the stale mark is looked at once more,
 * charged if its batch succeeded, and otherwise released. Without this a site
 * could submit jobs, never collect them, and leave Plume paying for batches that
 * charged nothing. There is no cron: the site's own next submit does the sweep.
 *
 * Best effort. A failure here never stops the submit.
 *
 * @since NEXT_VERSION
 * @param {Env}        env Worker environment.
 * @param {JobContext} ctx Who the jobs belong to.
 * @return {Promise<void>}
 */
export async function sweepStaleJobs(
	env: Env,
	ctx: JobContext
): Promise< void > {
	try {
		const stale = await counterFor( env, ctx.siteToken ).jobsStale(
			Date.now() - BATCH_STALE_HOURS * MS_PER_HOUR
		);
		const stub = counterFor( env, ctx.siteToken );
		// All stale jobs at once (a site has at most three), so the wait before
		// the new job is one Anthropic round trip, not one per job. Each goes
		// through the same poll gap as a plugin poll, so a stuck job is not asked
		// about on every submit.
		await Promise.allSettled(
			stale.map( async ( row ) => {
				const claim = await stub.jobClaimPoll(
					row.job_id,
					Date.now(),
					BATCH_POLL_SECONDS * 1000
				);
				if ( claim.found && claim.claim ) {
					await collectJob( env, claim.row, ctx );
				}
			} )
		);
	} catch ( error ) {
		// eslint-disable-next-line no-console
		console.error( 'background job: sweep failed', {
			name: ( error as { name?: unknown } )?.name,
		} );
	}
}

/**
 * Answer `GET /v1/chat/background/jobs/{id}`. The caller is already
 * authenticated and is not on the BYOK tier. The job is looked up only in the
 * caller's own counter, so an unknown id and another site's id both answer 404.
 *
 * @since NEXT_VERSION
 * @param {Env}        env   Worker environment.
 * @param {string}     jobId Job id from the address.
 * @param {JobContext} ctx   Who is asking.
 * @return {Promise<Response>} The job's state as JSON.
 */
export async function pollJob(
	env: Env,
	jobId: string,
	ctx: JobContext
): Promise< Response > {
	const notFound = (): Response =>
		jsonResponse(
			{
				error: 'No such background job',
				code: 'background_job_not_found' satisfies BackgroundCode,
			},
			404
		);
	if ( ! isJobId( jobId ) ) {
		return notFound();
	}
	const stub = counterFor( env, ctx.siteToken );
	const claim = await stub.jobClaimPoll(
		jobId,
		Date.now(),
		BATCH_POLL_SECONDS * 1000
	);
	if ( ! claim.found ) {
		return notFound();
	}
	const { row } = claim;
	if ( ! claim.claim && row.state !== 'released' ) {
		// Too soon to ask Anthropic again, for any live or settled job: the
		// stored state, no upstream call. A settled job's reply is fetched
		// again only by a poll after the gap (it is never stored here).
		return jsonResponse( {
			state: row.state === 'settled' ? 'succeeded' : 'pending',
			...( row.state === 'settled'
				? { credits_charged: row.credits }
				: {} ),
			retry_after: claim.retryAfter,
		} );
	}
	const outcome = await collectJob( env, row, ctx );
	return jsonResponse( outcomeBody( outcome ) );
}

function outcomeBody( outcome: JobOutcome ): Record< string, unknown > {
	if ( outcome.state === 'pending' ) {
		return { state: 'pending', retry_after: outcome.retryAfter };
	}
	if ( outcome.state === 'succeeded' ) {
		return { state: 'succeeded', ...( outcome.reply ?? {} ) };
	}
	return {
		state: outcome.state,
		code: outcome.code,
		credits_charged: outcome.creditsCharged,
	};
}
