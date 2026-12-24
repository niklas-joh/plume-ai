/// <reference types="@cloudflare/workers-types" />

import { describe, it, expect, vi, afterEach } from 'vitest';
import worker from '../src/index';
import { makeEnv } from './helpers/kv-mock';
import { FLAT_LIMITS, UNCHARGED_LIMIT } from '../src/flatFeatures';
import { counterFor } from '../src/usageStore';
import { currentMonthKey } from './helpers/month';
import { BLOB, DOUBLE } from '../src/metrics';
import {
	BATCH_CREDIT_FACTOR,
	getBackgroundLimits,
	rawCreditsFor,
} from '../src/credits';
import {
	BATCH_UNCHARGED_LIMIT,
	jobReservation,
} from '../src/background';
import type { Env, SiteRecord } from '../src/types';

const TOKEN =
	'bbbb1111bbbb2222cccc3333dddd4444eeee5555ffff6666aaaa1111bbbb2222';
const OTHER_TOKEN =
	'cccc1111bbbb2222cccc3333dddd4444eeee5555ffff6666aaaa1111bbbb2222';
const MONTH = currentMonthKey();
const SECRET_PROMPT = 'Zebra-quartz-prompt-that-must-never-be-stored';
const GAP_MS = 181_000;

afterEach( () => {
	vi.useRealTimers();
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
} );

function makeCtx(): ExecutionContext {
	return {
		waitUntil() {},
		passThroughOnException() {},
		props: {},
	} as unknown as ExecutionContext;
}

interface FakeBatch {
	customId: string;
	params: Record< string, unknown >;
	ended: boolean;
	line: Record< string, unknown > | null;
}

/** A stand-in for the Anthropic Message Batches API, with the calls it saw. */
function fakeAnthropic() {
	const batches = new Map< string, FakeBatch >();
	const calls: { method: string; url: string; body?: string }[] = [];
	let count = 0;
	let failCreate: number | null = null;
	let failStatus: number | null = null;
	let failResults: number | null = null;
	let gone = false;
	let beforeResults: ( () => Promise< void > ) | null = null;

	const handler = async (
		input: RequestInfo | URL,
		init?: RequestInit
	): Promise< Response > => {
		const url = String( input );
		const method = init?.method ?? 'GET';
		calls.push( { method, url, body: init?.body as string | undefined } );
		const json = ( value: unknown, status = 200 ) =>
			new Response( JSON.stringify( value ), { status } );
		if ( method === 'POST' && url.endsWith( '/v1/messages/batches' ) ) {
			if ( failCreate !== null ) {
				return json( { error: { type: 'api_error' } }, failCreate );
			}
			const sent = JSON.parse( init?.body as string ) as {
				requests: { custom_id: string; params: Record< string, unknown > }[];
			};
			count += 1;
			const id = `msgbatch_test${ count }`;
			batches.set( id, {
				customId: sent.requests[ 0 ].custom_id,
				params: sent.requests[ 0 ].params,
				ended: false,
				line: null,
			} );
			return json( { id, processing_status: 'in_progress' } );
		}
		const match = /\/v1\/messages\/batches\/(msgbatch_\w+)(\/results)?$/.exec(
			url
		);
		if ( method === 'POST' && url.endsWith( '/v1/messages' ) ) {
			return json( {
				content: [ { type: 'text', text: 'Hi' } ],
				usage: { input_tokens: 10, output_tokens: 1 },
			} );
		}
		const batch = match ? batches.get( match[ 1 ] ) : undefined;
		if ( ! match || ! batch || gone ) {
			return json( { error: { type: 'not_found_error' } }, 404 );
		}
		if ( match[ 2 ] ) {
			await beforeResults?.();
			if ( failResults !== null ) {
				return json( {}, failResults );
			}
			return new Response(
				batch.line
					? JSON.stringify( { custom_id: batch.customId, result: batch.line } ) +
					  '\n'
					: '',
				{ status: 200 }
			);
		}
		if ( failStatus !== null ) {
			return json( {}, failStatus );
		}
		return json( {
			id: match[ 1 ],
			processing_status: batch.ended ? 'ended' : 'in_progress',
		} );
	};

	return {
		handler,
		calls,
		batches,
		/** Finish the (only) batch with a normal answer. */
		succeed(
			id: string,
			options: {
				text?: string;
				input?: number;
				output?: number;
				stop?: string;
			} = {}
		) {
			const batch = batches.get( id )!;
			batch.ended = true;
			batch.line = {
				type: 'succeeded',
				message: {
					type: 'message',
					role: 'assistant',
					content: [ { type: 'text', text: options.text ?? 'Hello there' } ],
					stop_reason: options.stop ?? 'end_turn',
					usage: {
						input_tokens: options.input ?? 2000,
						output_tokens: options.output ?? 400,
					},
				},
			};
		},
		finish( id: string, line: Record< string, unknown > | null ) {
			const batch = batches.get( id )!;
			batch.ended = true;
			batch.line = line;
		},
		failCreate( status: number | null ) {
			failCreate = status;
		},
		failStatus( status: number | null ) {
			failStatus = status;
		},
		failResults( status: number | null ) {
			failResults = status;
		},
		forget() {
			gone = true;
		},
		/** Run something just before the results are read, as a parallel caller would. */
		onResults( fn: ( () => Promise< void > ) | null ) {
			beforeResults = fn;
		},
		posts() {
			return calls.filter( ( c ) => c.method === 'POST' );
		},
		reads() {
			return calls.filter( ( c ) => c.method === 'GET' );
		},
	};
}

interface Harness {
	env: Env;
	points: AnalyticsEngineDataPoint[];
	anthropic: ReturnType< typeof fakeAnthropic >;
}

async function setup(
	options: {
		tier?: SiteRecord[ 'tier' ];
		lane?: string;
	} = {}
): Promise< Harness > {
	vi.useFakeTimers( { toFake: [ 'Date' ] } );
	const points: AnalyticsEngineDataPoint[] = [];
	const env = makeEnv( {
		PLUME_METRICS: {
			writeDataPoint: ( dp: AnalyticsEngineDataPoint ) => {
				points.push( dp );
			},
		} as AnalyticsEngineDataset,
	} );
	for ( const token of [ TOKEN, OTHER_TOKEN ] ) {
		const record: SiteRecord = {
			site_url: `https://${ token.slice( 0, 4 ) }.example.com`,
			tier: options.tier ?? 'pro_managed',
			created_at: Date.now(),
			tier_sync_secret: 'a'.repeat( 64 ),
		};
		await env.USAGE_KV.put( `site:${ token }`, JSON.stringify( record ) );
	}
	if ( options.lane !== undefined ) {
		await env.USAGE_KV.put( 'config:background', options.lane );
	}
	const anthropic = fakeAnthropic();
	vi.stubGlobal( 'fetch', vi.fn( anthropic.handler ) );
	return { env, points, anthropic };
}

function jobBody( extra: Record< string, unknown > = {} ): string {
	return JSON.stringify( {
		messages: [ { role: 'user', content: SECRET_PROMPT } ],
		provider: 'claude',
		feature: 'chat',
		run_id: 'run-1',
		...extra,
	} );
}

function submitRequest(
	body = jobBody(),
	token: string | null = TOKEN
): Request {
	return new Request( 'https://worker.example.com/v1/chat/background/jobs', {
		method: 'POST',
		headers: {
			...( token ? { Authorization: `Bearer ${ token }` } : {} ),
			'Content-Type': 'application/json',
		},
		body,
	} );
}

function pollRequest( jobId: string, token: string | null = TOKEN ): Request {
	return new Request(
		`https://worker.example.com/v1/chat/background/jobs/${ jobId }`,
		{
			method: 'GET',
			headers: token ? { Authorization: `Bearer ${ token }` } : {},
		}
	);
}

async function send( env: Env, request: Request ) {
	const response = await worker.fetch( request, env, makeCtx() );
	const text = await response.text();
	return {
		status: response.status,
		headers: response.headers,
		json: text ? ( JSON.parse( text ) as Record< string, unknown > ) : {},
	};
}

async function submit( env: Env, body = jobBody(), token = TOKEN ) {
	return send( env, submitRequest( body, token ) );
}

/** Submit and answer the job id, failing the test if it was refused. */
async function open( env: Env, body = jobBody(), token = TOKEN ) {
	const res = await submit( env, body, token );
	expect( res.status ).toBe( 202 );
	return res.json.job_id as string;
}

function advance( ms: number ) {
	vi.setSystemTime( new Date( Date.now() + ms ) );
}

function counterOf( env: Env, token = TOKEN ) {
	const ns = env.USAGE_COUNTER!;
	return ns.get( ns.idFromName( token ) );
}

async function poll( env: Env, jobId: string, token = TOKEN ) {
	return send( env, pollRequest( jobId, token ) );
}

const batchIdOf = ( n = 1 ) =>
	`msgbatch_test${ n }`;

describe( 'submitting a job', () => {
	it( 'sends one request as a batch of one and answers 202 with a job id', async () => {
		const { env, anthropic } = await setup();
		const res = await submit( env, jobBody( { stream: true } ) );
		expect( res.status ).toBe( 202 );
		expect( res.json.state ).toBe( 'pending' );
		expect( res.json.retry_after ).toBe( 180 );
		expect( typeof res.json.job_id ).toBe( 'string' );

		const [ post ] = anthropic.posts();
		const sent = JSON.parse( post.body! ) as {
			requests: { custom_id: string; params: Record< string, unknown > }[];
		};
		expect( sent.requests ).toHaveLength( 1 );
		expect( sent.requests[ 0 ].custom_id ).toBe( res.json.job_id );
		expect( sent.requests[ 0 ].params.stream ).toBeUndefined();
		expect( sent.requests[ 0 ].params.model ).toBe( 'claude-sonnet-5-5' );
		expect( sent.requests[ 0 ].params.max_tokens ).toBeLessThanOrEqual( 4096 );
	} );

	it( 'applies the fixed price limits to a generator job', async () => {
		vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		const { env, anthropic } = await setup();
		await open(
			env,
			jobBody( {
				feature: 'generator',
				tools: [ { name: 't', description: 'd', parameters: { type: 'object' } } ],
				max_tokens: 999_999,
			} )
		);

		const [ post ] = anthropic.posts();
		const { params } = (
			JSON.parse( post.body! ) as {
				requests: { params: Record< string, unknown > }[];
			}
		 ).requests[ 0 ];
		expect( params ).not.toHaveProperty( 'tools' );
		expect( params.max_tokens ).toBe( FLAT_LIMITS.generator.maxTokens );
	} );

	it( 'keeps no prompt or reply text in the counter row or in the logs', async () => {
		const { env, anthropic } = await setup();
		const logged: string[] = [];
		for ( const method of [ 'log', 'warn', 'error' ] as const ) {
			vi.spyOn( console, method ).mockImplementation( ( ...args ) => {
				logged.push( JSON.stringify( args ) );
			} );
		}
		const jobId = await open( env );
		anthropic.succeed( batchIdOf(), { text: 'Secret reply text' } );
		advance( GAP_MS );
		await poll( env, jobId );
		const row = await counterOf( env ).jobGet( jobId );
		expect( JSON.stringify( row ) ).not.toContain( SECRET_PROMPT );
		expect( JSON.stringify( row ) ).not.toContain( 'Secret reply text' );
		expect( logged.join( ' ' ) ).not.toContain( SECRET_PROMPT );
		expect( logged.join( ' ' ) ).not.toContain( 'Secret reply text' );
	} );

	it( 'refuses what the lane refuses: no run id, a feature outside the lane, oversize, a missing token', async () => {
		const { env, anthropic } = await setup();
		expect( ( await submit( env, jobBody( { run_id: '' } ) ) ).status ).toBe( 400 );
		const seo = await submit( env, jobBody( { feature: 'seo' } ) );
		expect( seo.status ).toBe( 400 );
		expect( seo.json.code ).toBe( 'background_feature_unsupported' );
		expect( ( await submit( env, 'x'.repeat( 40_000 ) ) ).status ).toBe( 413 );
		expect(
			( await send( env, submitRequest( jobBody(), null ) ) ).status
		).toBe( 401 );
		expect( anthropic.posts() ).toHaveLength( 0 );
	} );

	it( 'refuses the BYOK tier and a GET to the submit address', async () => {
		const { env } = await setup( { tier: 'pro_byok' } );
		expect( ( await submit( env ) ).status ).toBe( 403 );
		const get = await worker.fetch(
			new Request( 'https://worker.example.com/v1/chat/background/jobs' ),
			env,
			makeCtx()
		);
		expect( get.status ).toBe( 405 );
	} );

	it( 'refuses a free site, which has no background pool, before anything is sent to Anthropic', async () => {
		const { env, anthropic } = await setup( { tier: 'free' } );
		const res = await submit( env );
		expect( res.status ).toBe( 503 );
		expect( res.json.code ).toBe( 'background_unavailable' );
		expect( anthropic.posts() ).toHaveLength( 0 );
	} );

	it( 'never touches the interactive allowance', async () => {
		const { env, anthropic } = await setup();
		const jobId = await open( env );
		anthropic.succeed( batchIdOf() );
		advance( GAP_MS );
		await poll( env, jobId );
		expect( await counterOf( env ).read( TOKEN, MONTH ) ).toBe( 0 );
	} );

	it( 'releases the job and answers an error when Anthropic refuses the batch', async () => {
		const { env, anthropic } = await setup();
		anthropic.failCreate( 500 );
		const res = await submit( env );
		expect( res.status ).toBeGreaterThanOrEqual( 500 );
		anthropic.failCreate( null );
		// The slot and the reserved credits came back: three more jobs fit.
		for ( let i = 0; i < 3; i++ ) {
			await open(
				env,
				jobBody( { feature: 'generator', run_id: `run-${ i }` } )
			);
		}
	} );
} );

describe( 'what a job reserves and how many may wait', () => {
	it( 'refuses a fourth pending job with background_jobs_limit', async () => {
		const { env } = await setup();
		// Generator jobs hold 10 credits each, so the pool is not what stops the fourth.
		for ( let i = 0; i < 3; i++ ) {
			await open(
				env,
				jobBody( { feature: 'generator', run_id: `run-${ i }` } )
			);
		}
		const res = await submit(
			env,
			jobBody( { feature: 'generator', run_id: 'run-9' } )
		);
		expect( res.status ).toBe( 429 );
		expect( res.json.code ).toBe( 'background_jobs_limit' );
	} );

	it( 'counts held credits as spent for jobs and for synchronous calls alike', async () => {
		const { env } = await setup();
		// 235 of 240 charged, so one chat job (10 held) still fits, a second does not.
		await counterOf( env ).backgroundCharge( MONTH, 'seed', 'none', 235 );
		await open( env );
		const second = await submit( env, jobBody( { run_id: 'run-2' } ) );
		expect( second.json.code ).toBe( 'background_budget_exhausted' );

		const sync = await send(
			env,
			new Request( 'https://worker.example.com/v1/chat/background', {
				method: 'POST',
				headers: {
					Authorization: `Bearer ${ TOKEN }`,
					'Content-Type': 'application/json',
				},
				body: jobBody( { run_id: 'run-3' } ),
			} )
		);
		expect( sync.status ).toBe( 429 );
		expect( sync.json.code ).toBe( 'background_budget_exhausted' );
	} );

	it( 'holds a run to its cap with pending jobs counted', async () => {
		const { env } = await setup();
		// A chat job holds 10 credits and a run may spend 60. With 45 spent, a second
		// job fits (55 and 65 held), a third does not.
		await counterOf( env ).backgroundCharge( MONTH, 'run-1', 'none', 45 );
		await open( env );
		await open( env );
		const third = await submit( env );
		expect( third.status ).toBe( 429 );
		expect( third.json.code ).toBe( 'background_run_limit' );
	} );

	it( 'gives reserved credits back when a job is refused, so the pool is whole again', async () => {
		const { env, anthropic } = await setup();
		await counterOf( env ).backgroundCharge( MONTH, 'seed', 'none', 75 );
		const jobId = await open( env );
		anthropic.succeed( batchIdOf(), { stop: 'refusal' } );
		advance( GAP_MS );
		const res = await poll( env, jobId );
		expect( res.json.state ).toBe( 'refused' );
		await open( env, jobBody( { run_id: 'run-2' } ) );
	} );
} );

describe( 'collecting a job', () => {
	it( 'answers pending without asking Anthropic when asked again too soon', async () => {
		const { env, anthropic } = await setup();
		const jobId = await open( env );
		const res = await poll( env, jobId );
		expect( res.status ).toBe( 200 );
		expect( res.json.state ).toBe( 'pending' );
		expect( res.json.retry_after ).toBeGreaterThan( 0 );
		expect( anthropic.reads() ).toHaveLength( 0 );
	} );

	it( 'asks Anthropic once the gap has passed and stays pending while it runs, with no analytics row', async () => {
		const { env, anthropic, points } = await setup();
		const jobId = await open( env );
		advance( GAP_MS );
		const res = await poll( env, jobId );
		expect( res.json.state ).toBe( 'pending' );
		expect( anthropic.reads() ).toHaveLength( 1 );
		// Only the submit row so far.
		expect( points ).toHaveLength( 1 );
	} );

	it( 'settles a finished job once, for half the credits the synchronous route would charge', async () => {
		const { env, anthropic, points } = await setup();
		const jobId = await open( env );
		anthropic.succeed( batchIdOf(), { input: 2000, output: 400 } );
		advance( GAP_MS );
		const res = await poll( env, jobId );
		expect( res.json.state ).toBe( 'succeeded' );
		expect( res.json.content ).toBe( 'Hello there' );
		const expected = rawCreditsFor(
			'chat',
			{ input_tokens: 2000, output_tokens: 400 },
			'claude-sonnet-5-5',
			'claude',
			{ 'claude-sonnet-5-5': 2.1 },
			false
		);
		// The synchronous route would charge 2.52 (2,400 tokens at weight 2.1);
		// a batch job charges half of that, 1.26, rounded up to 2.
		expect( expected ).toBeCloseTo( 2.52 );
		expect( BATCH_CREDIT_FACTOR ).toBe( 0.5 );
		expect( res.json.credits_charged ).toBe( 2 );
		const read = await counterOf( env ).backgroundRead( MONTH, 'run-1' );
		expect( read.pool ).toBeCloseTo( 1.26 );
		expect( read.run ).toBeCloseTo( 1.26 );

		// One row at submit (202, no credits) and one at settlement.
		expect( points ).toHaveLength( 2 );
		expect( points[ 0 ].doubles?.[ DOUBLE.HTTP_STATUS ] ).toBe( 202 );
		expect( points[ 0 ].blobs?.[ BLOB.LANE ] ).toBe( 'background_batch' );
		expect( points[ 1 ].doubles?.[ DOUBLE.HTTP_STATUS ] ).toBe( 200 );
		expect( points[ 1 ].blobs?.[ BLOB.LANE ] ).toBe( 'background_batch' );
	} );

	it( 'charges a generator job half its flat fee', async () => {
		const { env, anthropic } = await setup();
		const jobId = await open( env, jobBody( { feature: 'generator' } ) );
		anthropic.succeed( batchIdOf() );
		advance( GAP_MS );
		const res = await poll( env, jobId );
		expect( res.json.credits_charged ).toBe( 5 );
	} );

	it( 'charges once however many polls arrive together', async () => {
		const { env, anthropic } = await setup();
		const jobId = await open( env );
		anthropic.succeed( batchIdOf() );
		advance( GAP_MS );
		const results = await Promise.all(
			Array.from( { length: 20 }, () => poll( env, jobId ) )
		);
		expect(
			results.filter( ( r ) => r.json.content !== undefined )
		).toHaveLength( 1 );
		const read = await counterOf( env ).backgroundRead( MONTH, 'run-1' );
		expect( read.pool ).toBeCloseTo( 1.26 );
	} );

	it( 'settles directly at most once, even called twice', async () => {
		const { env } = await setup();
		const jobId = await open( env );
		const counter = counterOf( env );
		// Move the job to pending by hand (the submit already did).
		const first = await counter.jobSettle( jobId, 3.6 );
		const second = await counter.jobSettle( jobId, 3.6 );
		expect( first.settled ).toBe( true );
		expect( second.settled ).toBe( false );
		expect( second.creditsCharged ).toBe( first.creditsCharged );
		expect( ( await counter.backgroundRead( MONTH, 'run-1' ) ).pool ).toBeCloseTo(
			3.6
		);
	} );

	it( 'lets a settled job be collected again without charging again', async () => {
		const { env, anthropic } = await setup();
		const jobId = await open( env );
		anthropic.succeed( batchIdOf() );
		advance( GAP_MS );
		await poll( env, jobId );
		advance( GAP_MS );
		const again = await poll( env, jobId );
		expect( again.json.state ).toBe( 'succeeded' );
		expect( again.json.content ).toBe( 'Hello there' );
		expect( again.json.credits_charged ).toBe( 2 );
		expect(
			( await counterOf( env ).backgroundRead( MONTH, 'run-1' ) ).pool
		).toBeCloseTo( 1.26 );
	} );

	it( 'answers expired, with the stored credits and no new charge, once Anthropic has dropped the result', async () => {
		const { env, anthropic } = await setup();
		const jobId = await open( env );
		anthropic.succeed( batchIdOf() );
		advance( GAP_MS );
		await poll( env, jobId );
		anthropic.forget();
		advance( GAP_MS );
		const res = await poll( env, jobId );
		expect( res.json.state ).toBe( 'expired' );
		expect( res.json.credits_charged ).toBe( 2 );
	} );

	it.each( [
		[ 'errored', { type: 'errored' }, 'failed' ],
		[ 'canceled', { type: 'canceled' }, 'failed' ],
		[ 'expired', { type: 'expired' }, 'expired' ],
		[ 'missing', null, 'failed' ],
	] )(
		'charges nothing for a %s result',
		async ( _name, line, state ) => {
			const { env, anthropic } = await setup();
			const jobId = await open( env );
			anthropic.finish( batchIdOf(), line );
			advance( GAP_MS );
			const res = await poll( env, jobId );
			expect( res.json.state ).toBe( state );
			expect( res.json.credits_charged ).toBe( 0 );
			expect(
				( await counterOf( env ).backgroundRead( MONTH, 'run-1' ) ).pool
			).toBe( 0 );
		}
	);

	it( 'charges nothing for a refusal and for an empty generator answer', async () => {
		const { env, anthropic } = await setup();
		const refused = await open( env );
		anthropic.succeed( batchIdOf( 1 ), { stop: 'refusal', text: '' } );
		advance( GAP_MS );
		expect( ( await poll( env, refused ) ).json.state ).toBe( 'refused' );

		const empty = await open(
			env,
			jobBody( { feature: 'generator', run_id: 'run-2' } )
		);
		anthropic.succeed( batchIdOf( 2 ), { text: '   ' } );
		advance( GAP_MS );
		const res = await poll( env, empty );
		expect( res.json.state ).toBe( 'failed' );
		expect( res.json.code ).toBe( 'empty_answer' );
		expect(
			( await counterOf( env ).backgroundRead( MONTH, 'run-2' ) ).pool
		).toBe( 0 );
	} );

	it( 'stays pending through a trouble reaching Anthropic and never releases the job', async () => {
		const { env, anthropic } = await setup();
		const jobId = await open( env );
		anthropic.failStatus( 503 );
		advance( GAP_MS );
		expect( ( await poll( env, jobId ) ).json.state ).toBe( 'pending' );
		anthropic.failStatus( 429 );
		advance( GAP_MS );
		expect( ( await poll( env, jobId ) ).json.state ).toBe( 'pending' );
		anthropic.failStatus( null );
		anthropic.succeed( batchIdOf() );
		anthropic.failResults( 500 );
		advance( GAP_MS );
		expect( ( await poll( env, jobId ) ).json.state ).toBe( 'pending' );
		anthropic.failResults( null );
		advance( GAP_MS );
		expect( ( await poll( env, jobId ) ).json.state ).toBe( 'succeeded' );
	} );

	it( 'charges the month the gate read when the job settles in a later one', async () => {
		const { env, anthropic } = await setup();
		vi.setSystemTime( new Date( Date.UTC( 2031, 0, 31, 23, 59, 0 ) ) );
		const jobId = await open( env );
		anthropic.succeed( batchIdOf() );
		vi.setSystemTime( new Date( Date.UTC( 2031, 1, 1, 0, 5, 0 ) ) );
		await poll( env, jobId );
		const counter = counterOf( env );
		expect( ( await counter.backgroundRead( '2031-01', 'run-1' ) ).pool ).toBeCloseTo(
			1.26
		);
		expect( ( await counter.backgroundRead( '2031-02', 'run-1' ) ).pool ).toBe( 0 );
	} );
} );

describe( 'jobs left alone', () => {
	it( 'settles a finished job nobody collected, on the same site next submit', async () => {
		const { env, anthropic } = await setup();
		const jobId = await open( env );
		anthropic.succeed( batchIdOf() );
		advance( 25 * 3_600_000 );
		await open( env, jobBody( { run_id: 'run-2' } ) );
		const row = await counterOf( env ).jobGet( jobId );
		expect( row?.state ).toBe( 'settled' );
		expect(
			( await counterOf( env ).backgroundRead( MONTH, 'run-1' ) ).pool
		).toBeCloseTo( 1.26 );
	} );

	it( 'releases a job whose batch never finished, once it is well past 24 hours', async () => {
		const { env } = await setup();
		const jobId = await open( env );
		advance( 26 * 3_600_000 );
		await open( env, jobBody( { run_id: 'run-2' } ) );
		const row = await counterOf( env ).jobGet( jobId );
		expect( row?.state ).toBe( 'released' );
		expect( row?.outcome ).toBe( 'expired' );
	} );
} );

describe( 'whose job it is', () => {
	it( 'answers 404 for another site, an unknown id and a malformed id', async () => {
		const { env } = await setup();
		const jobId = await open( env );
		advance( GAP_MS );
		for ( const id of [ jobId, crypto.randomUUID(), 'not-a-job' ] ) {
			const res = await poll( env, id, id === jobId ? OTHER_TOKEN : TOKEN );
			expect( res.status ).toBe( 404 );
			expect( res.json.code ).toBe( 'background_job_not_found' );
		}
	} );

	it( 'answers 401 without a token and 405 to a POST on the poll address', async () => {
		const { env } = await setup();
		const jobId = await open( env );
		expect( ( await send( env, pollRequest( jobId, null ) ) ).status ).toBe( 401 );
		const post = await worker.fetch(
			new Request(
				`https://worker.example.com/v1/chat/background/jobs/${ jobId }`,
				{ method: 'POST' }
			),
			env,
			makeCtx()
		);
		expect( post.status ).toBe( 405 );
	} );

	it( 'never returns the batch id or an upstream error body', async () => {
		const { env, anthropic } = await setup();
		const jobId = await open( env );
		anthropic.failStatus( 500 );
		advance( GAP_MS );
		const res = await poll( env, jobId );
		expect( JSON.stringify( res.json ) ).not.toContain( 'msgbatch' );
	} );
} );

describe( 'the batch switch', () => {
	it.each( [
		[ undefined, true ],
		[ '{"enabled":true,"batch":true}', true ],
		[ '{"batch":false}', false ],
		[ '{"batch":"no"}', false ],
		[ '{"enabled":false}', false ],
		[ '{"enabled":false,"batch":true}', false ],
		[ 'not json', false ],
		[ '[]', false ],
	] )(
		'with config:background %s the config flag and the submit agree (%s)',
		async ( lane, on ) => {
			const { env } = await setup( { lane } );
			const config = await send(
				env,
				new Request( 'https://worker.example.com/v1/config', {
					headers: { Authorization: `Bearer ${ TOKEN }` },
				} )
			);
			const block = config.json.background as { batch: boolean } | null;
			expect( block?.batch ).toBe( on );
			const res = await submit( env );
			if ( on ) {
				expect( res.status ).toBe( 202 );
			} else {
				expect( res.status ).toBe( 503 );
			}
		}
	);

	it( 'names the refusal and leaves the synchronous lane running when only batch is off', async () => {
		const { env } = await setup( { lane: '{"batch":false}' } );
		const res = await submit( env );
		expect( res.json.code ).toBe( 'background_batch_unavailable' );
		const sync = await send(
			env,
			new Request( 'https://worker.example.com/v1/chat/background', {
				method: 'POST',
				headers: {
					Authorization: `Bearer ${ TOKEN }`,
					'Content-Type': 'application/json',
				},
				body: jobBody(),
			} )
		);
		expect( sync.status ).not.toBe( 503 );
	} );

	it( 'keeps collecting and charging a job already submitted when batch is switched off', async () => {
		const { env, anthropic } = await setup();
		const jobId = await open( env );
		await env.USAGE_KV.put( 'config:background', '{"batch":false}' );
		anthropic.succeed( batchIdOf() );
		advance( GAP_MS );
		const res = await poll( env, jobId );
		expect( res.json.state ).toBe( 'succeeded' );
		expect( res.json.credits_charged ).toBe( 2 );
	} );
} );

describe( 'review findings', () => {
	it( 'reserves the worst call at the job model weight', () => {
		// Half of the worst synchronous call (17.7, 18.6, 26.5 and 44.2 credits), rounded up.
		expect( jobReservation( 'chat', 2 ) ).toBe( 9 );
		expect( jobReservation( 'chat', 2.1 ) ).toBe( 10 );
		expect( jobReservation( 'chat', 3 ) ).toBe( 14 );
		expect( jobReservation( 'chat', 5 ) ).toBe( 23 );
		expect( jobReservation( 'generator', 5 ) ).toBe( 5 );
	} );

	it.each( [
		[ 230, 'background_budget_exhausted' ],
		[ 229, undefined ],
	] )(
		'with %s of 240 charged a second chat job is refused by the pool only when 10 more would not fit',
		async ( charged, code ) => {
			const { env } = await setup();
			await counterOf( env ).backgroundCharge( MONTH, 'seed', 'none', charged );
			await open( env );
			const second = await submit( env, jobBody( { run_id: 'run-2' } ) );
			expect( second.json.code ).toBe( code );
		}
	);

	it( 'stops a site that keeps sending prompts that are refused or answered empty', async () => {
		const { env, anthropic } = await setup();
		for ( let i = 1; i <= BATCH_UNCHARGED_LIMIT; i++ ) {
			const jobId = await open( env );
			anthropic.succeed( batchIdOf( i ), { stop: 'refusal' } );
			advance( GAP_MS );
			expect( ( await poll( env, jobId ) ).json.state ).toBe( 'refused' );
		}
		const res = await submit( env );
		expect( res.status ).toBe( 429 );
		expect( res.json.code ).toBe( 'background_unbilled_limit' );
		// Another site is not affected.
		await open( env, jobBody(), OTHER_TOKEN );
	} );

	it( 'does not count expired or errored jobs towards that cap', async () => {
		const { env, anthropic } = await setup();
		for ( let i = 1; i <= BATCH_UNCHARGED_LIMIT; i++ ) {
			const jobId = await open( env );
			anthropic.finish( batchIdOf( i ), { type: 'errored' } );
			advance( GAP_MS );
			expect( ( await poll( env, jobId ) ).json.state ).toBe( 'failed' );
		}
		await open( env );
	} );

	it( 'gives every call to Anthropic a time limit', async () => {
		const { env, anthropic } = await setup();
		const jobId = await open( env );
		anthropic.succeed( batchIdOf() );
		advance( GAP_MS );
		await poll( env, jobId );
		const calls = ( fetch as unknown as ReturnType< typeof vi.fn > ).mock
			.calls as [ string, RequestInit ][];
		const batchCalls = calls.filter( ( [ url ] ) => url.includes( '/batches' ) );
		expect( batchCalls.length ).toBeGreaterThanOrEqual( 3 );
		for ( const [ , init ] of batchCalls ) {
			expect( init.signal ).toBeInstanceOf( AbortSignal );
		}
	} );

	it( 'reports a job that was released before its batch could be attached', async () => {
		const { env } = await setup();
		const counter = counterOf( env );
		const opened = await counter.jobOpen(
			{
				month: MONTH,
				run: 'run-1',
				feature: 'chat',
				model: 'claude-sonnet-4-6',
				provider: 'claude',
				reserved: 14,
			},
			getBackgroundLimits( 'pro_managed' ),
			3,
			10,
			Date.now()
		);
		expect( opened.ok ).toBe( true );
		const jobId = opened.ok ? opened.jobId : '';
		await counter.jobAbort( jobId );
		expect( await counter.jobAttach( jobId, 'msgbatch_late', Date.now() ) ).toBe(
			false
		);
		expect( ( await counter.jobGet( jobId) )?.state ).toBe( 'released' );
	} );

	it( 'does not give a free reply when the job was released while its result was being read', async () => {
		const { env, anthropic } = await setup();
		const jobId = await open( env );
		anthropic.succeed( batchIdOf(), { text: 'Free reply?' } );
		anthropic.onResults( async () => {
			await counterOf( env ).jobRelease( jobId, 'expired' );
		} );
		advance( GAP_MS );
		const res = await poll( env, jobId );
		expect( res.json.state ).toBe( 'expired' );
		expect( res.json.credits_charged ).toBe( 0 );
		expect( JSON.stringify( res.json ) ).not.toContain( 'Free reply?' );
		expect(
			( await counterOf( env ).backgroundRead( MONTH, 'run-1' ) ).pool
		).toBe( 0 );
	} );

	it( 'keeps a job pending through a day of trouble reaching Anthropic and releases it only after days', async () => {
		const { env, anthropic } = await setup();
		const jobId = await open( env );
		anthropic.failStatus( 503 );
		advance( 30 * 3_600_000 );
		expect( ( await poll( env, jobId ) ).json.state ).toBe( 'pending' );
		advance( 100 * 3_600_000 );
		const res = await poll( env, jobId );
		expect( res.json.state ).toBe( 'expired' );
		expect( res.json.credits_charged ).toBe( 0 );
	} );

	it( 'asks Anthropic about an abandoned job at most once per poll gap, however often the site submits', async () => {
		const { env, anthropic } = await setup();
		await open( env );
		advance( 24.5 * 3_600_000 );
		await open( env, jobBody( { run_id: 'run-2', feature: 'generator' } ) );
		const first = anthropic.reads().length;
		expect( first ).toBeGreaterThanOrEqual( 1 );
		advance( 1_000 );
		await open( env, jobBody( { run_id: 'run-3', feature: 'generator' } ) );
		expect( anthropic.reads() ).toHaveLength( first );
	} );
} );

describe( 'a poll before the gap', () => {
	it( 'never asks Anthropic, for a pending job or a settled one', async () => {
		const { env, anthropic } = await setup();
		const jobId = await open( env );
		anthropic.succeed( batchIdOf() );
		advance( GAP_MS );
		expect( ( await poll( env, jobId ) ).json.state ).toBe( 'succeeded' );
		const reads = anthropic.reads().length;
		for ( let i = 0; i < 5; i++ ) {
			const res = await poll( env, jobId );
			expect( res.json.state ).toBe( 'succeeded' );
			expect( res.json.credits_charged ).toBeGreaterThan( 0 );
		}
		expect( anthropic.reads() ).toHaveLength( reads );
	} );

	it( 'leaves a job that is still being submitted alone', async () => {
		const { env } = await setup();
		const counter = counterOf( env );
		const opened = await counter.jobOpen(
			{
				month: MONTH,
				run: 'run-1',
				feature: 'chat',
				model: 'claude-sonnet-4-6',
				provider: 'claude',
				reserved: 14,
			},
			getBackgroundLimits( 'pro_managed' ),
			3,
			10,
			Date.now()
		);
		const jobId = opened.ok ? opened.jobId : '';
		const res = await poll( env, jobId );
		expect( res.json.state ).toBe( 'pending' );
		expect( ( await counter.jobGet( jobId ) )?.state ).toBe( 'submitting' );
	} );
} );

describe( 'what a job does not share with a direct call', () => {
	it( 'is not stopped by the flat fee limit', async () => {
		const { env } = await setup();
		await counterFor( env, TOKEN ).unchargedSettle( '', MONTH, UNCHARGED_LIMIT );

		const res = await submit( env, jobBody( { feature: 'generator' } ) );

		expect( res.status ).toBe( 202 );
	} );

	it( 'sends nothing when the gate cannot be opened', async () => {
		vi.spyOn( console, 'error' ).mockImplementation( () => {} );
		const { env, anthropic } = await setup();
		const namespace = env.USAGE_COUNTER!;
		env.USAGE_COUNTER = {
			idFromName: ( name: string ) => namespace.idFromName( name ),
			get: ( id: DurableObjectId ) =>
				new Proxy( namespace.get( id ), {
					get( target, method: string ) {
						if ( method === 'jobOpen' ) {
							return async () => {
								throw new Error( 'unavailable' );
							};
						}
						return ( target as unknown as Record< string, unknown > )[ method ];
					},
				} ),
		} as unknown as typeof namespace;

		const res = await submit( env );

		expect( res.status ).toBe( 500 );
		expect( res.json.code ).toBe( 'internal_error' );
		expect( anthropic.posts() ).toHaveLength( 0 );
	} );
} );
