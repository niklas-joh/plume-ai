/// <reference types="@cloudflare/workers-types" />

import { describe, it, expect, vi, afterEach } from 'vitest';
import worker from '../src/index';
import { makeCounterNamespace } from './helpers/counter-mock';
import { enableAllProviders, makeEnv } from './helpers/kv-mock';
import { currentMonthKey } from './helpers/month';
import { BLOB, DOUBLE } from '../src/metrics';
import {
	BACKGROUND_MAX_BODY_BYTES,
	BACKGROUND_MAX_TOKENS,
	BACKGROUND_MONTHLY_CREDITS,
	BACKGROUND_PRO_MONTHLY_CREDITS,
	BACKGROUND_PRO_RUN_CREDITS,
	BACKGROUND_RUN_CREDITS,
	getBackgroundLimits,
} from '../src/credits';
import { usageKey } from '../src/usageBreakdown';
import type { Env, SiteRecord } from '../src/types';

const TOKEN =
	'bbbb1111bbbb2222cccc3333dddd4444eeee5555ffff6666aaaa1111bbbb2222';
const MONTH = currentMonthKey();
const SONNET_5_5 = 'claude-sonnet-5-5';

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

interface Harness {
	env: Env;
	points: AnalyticsEngineDataPoint[];
}

async function setup(
	options: {
		tier?: SiteRecord[ 'tier' ];
		counter?: boolean;
		backend?: string;
		lane?: string;
	} = {}
): Promise< Harness > {
	const points: AnalyticsEngineDataPoint[] = [];
	const base = makeEnv( {
		DEV_ENDPOINTS_ENABLED: '1',
		PLUME_METRICS: {
			writeDataPoint: ( dp: AnalyticsEngineDataPoint ) => {
				points.push( dp );
			},
		} as AnalyticsEngineDataset,
		...( options.backend ? { USAGE_BACKEND: options.backend } : {} ),
	} );
	const env: Env =
		options.counter === false
			? base
			: { ...base, USAGE_COUNTER: makeCounterNamespace( base ) };
	const record: SiteRecord = {
		site_url: 'https://example.com',
		tier: options.tier ?? 'pro_managed',
		created_at: Date.now(),
		tier_sync_secret: 'a'.repeat( 64 ),
	};
	await env.USAGE_KV.put( `site:${ TOKEN }`, JSON.stringify( record ) );
	if ( options.lane !== undefined ) {
		await env.USAGE_KV.put( 'config:background', options.lane );
	}
	return { env, points };
}

/** Upstream reply with the given usage. Returns the mock so calls can be read. */
function stubClaude( inputTokens = 2000, outputTokens = 0 ) {
	const mock = vi.fn().mockImplementation(
		async () =>
			new Response(
				JSON.stringify( {
					content: [ { type: 'text', text: 'Hi' } ],
					usage: {
						input_tokens: inputTokens,
						output_tokens: outputTokens,
					},
				} ),
				{ status: 200 }
			)
	);
	vi.stubGlobal( 'fetch', mock );
	return mock;
}

function upstreamBodies( mock: ReturnType< typeof stubClaude > ) {
	return mock.mock.calls.map(
		( call ) => JSON.parse( ( call[ 1 ] as { body: string } ).body ) as {
			model: string;
			max_tokens: number;
		}
	);
}

function laneBody( extra: Record< string, unknown > = {} ): string {
	return JSON.stringify( {
		messages: [ { role: 'user', content: 'Hello' } ],
		provider: 'claude',
		feature: 'chat',
		run_id: 'run-1',
		...extra,
	} );
}

function post(
	path: string,
	body: BodyInit,
	headers: Record< string, string > = {},
	auth = true
): Request {
	return new Request( `https://worker.example.com${ path }`, {
		method: 'POST',
		headers: {
			...( auth ? { Authorization: `Bearer ${ TOKEN }` } : {} ),
			'Content-Type': 'application/json',
			...headers,
		},
		body,
	} );
}

const lane = ( body = laneBody(), headers = {} ) =>
	post( '/v1/chat/background', body, headers );

const interactive = ( body = laneBody() ) => post( '/v1/chat', body );

async function send( env: Env, request: Request ) {
	const response = await worker.fetch( request, env, makeCtx() );
	const text = await response.text();
	return {
		status: response.status,
		json: text ? ( JSON.parse( text ) as Record< string, unknown > ) : {},
	};
}

function counterOf( env: Env ) {
	const ns = env.USAGE_COUNTER!;
	return ns.get( ns.idFromName( TOKEN ) );
}

/** Pool and run totals for a month, read without opening a call. */
async function peek( env: Env, month: string, run = 'peek' ) {
	const { pool, run: spent } = await counterOf( env ).backgroundRead(
		month,
		run
	);
	return { pool, run: spent };
}

describe( 'the background address and its marking', () => {
	it( 'answers 405 to a GET and 401 without a token, and marks the 401 row', async () => {
		const { env, points } = await setup();
		const get = await worker.fetch(
			new Request( 'https://worker.example.com/v1/chat/background' ),
			env,
			makeCtx()
		);
		expect( get.status ).toBe( 405 );

		const res = await send(
			env,
			post( '/v1/chat/background', laneBody(), {}, false )
		);
		expect( res.status ).toBe( 401 );
		expect( points ).toHaveLength( 1 );
		expect( points[ 0 ].blobs?.[ BLOB.LANE ] ).toBe( 'background' );
	} );

	it( 'marks the 400, 413 and 503 rows, and leaves an interactive row unmarked', async () => {
		const { env, points } = await setup( { lane: '{"enabled":false}' } );
		stubClaude();
		await send( env, lane( laneBody( { run_id: '' } ) ) );
		await send(
			env,
			lane( 'x'.repeat( BACKGROUND_MAX_BODY_BYTES + 1 ) )
		);
		await send( env, lane() );
		await send( env, interactive() );
		expect( points.map( ( p ) => p.blobs?.[ BLOB.LANE ] ) ).toEqual( [
			'background',
			'background',
			'background',
			'',
		] );
		expect( points.map( ( p ) => p.doubles?.[ DOUBLE.HTTP_STATUS ] ) ).toEqual( [
			400, 413, 503, 200,
		] );
		expect( points[ 2 ].blobs?.[ BLOB.ERROR_CODE ] ).toBe(
			'background_unavailable'
		);
	} );
} );

describe( 'a served background call', () => {
	it( 'charges only the pool and leaves the interactive allowance alone', async () => {
		const { env, points } = await setup();
		stubClaude( 2000 ); // 2,000 input tokens on Sonnet 5.5 (weight 2.1): 2.1 credits, billed as 3
		const res = await send( env, lane() );

		expect( res.status ).toBe( 200 );
		expect( res.json.credits_charged ).toBe( 3 );
		expect( res.json ).not.toHaveProperty( 'credits_used' );
		expect( res.json ).not.toHaveProperty( 'credits_month' );
		expect( await env.USAGE_KV.get( usageKey( TOKEN, MONTH ) ) ).toBeNull();
		expect( await counterOf( env ).read( TOKEN, MONTH ) ).toBe( 0 );
		// The pool holds the raw 2.1, which is what is billed from.
		expect( await peek( env, MONTH, 'run-1' ) ).toEqual( {
			pool: 2.1,
			run: 2.1,
		} );
		// Pool figures, not the interactive allowance, on the event.
		expect( points[ 0 ].doubles?.[ DOUBLE.CREDITS_CHARGED ] ).toBe( 3 );
		expect( points[ 0 ].doubles?.[ DOUBLE.CREDITS_USED_AFTER ] ).toBe( 3 );
		expect( points[ 0 ].doubles?.[ DOUBLE.CREDIT_LIMIT ] ).toBe(
			BACKGROUND_PRO_MONTHLY_CREDITS
		);
	} );

	it( 'charges the same credits as the interactive route for the same call', async () => {
		const { env } = await setup();
		stubClaude( 2000 );
		const background = await send( env, lane() );
		const hand = await send( env, interactive() );
		expect( background.json.credits_charged ).toBe(
			hand.json.credits_charged
		);
	} );

	it.each( [ 'kv', undefined ] )(
		'still works when the interactive allowance is used up (backend %s)',
		async ( backend ) => {
			const { env } = await setup( { backend } );
			stubClaude();
			if ( backend === 'kv' ) {
				await env.USAGE_KV.put( usageKey( TOKEN, MONTH ), '500' );
			} else {
				await counterOf( env ).setTotal( MONTH, 500 );
			}
			expect( ( await send( env, interactive() ) ).status ).toBe( 429 );
			const res = await send( env, lane() );
			expect( res.status ).toBe( 200 );
			expect( res.json ).not.toHaveProperty( 'credits_used' );
		}
	);

	it.each( [ 'kv', undefined ] )(
		'leaves the interactive route working when the pool is used up (backend %s)',
		async ( backend ) => {
			const { env } = await setup( { backend } );
			stubClaude();
			const stub = counterOf( env );
			await stub.backgroundCharge( MONTH, 'x', 'none', 240 );
			const res = await send( env, lane() );
			expect( res.status ).toBe( 429 );
			expect( res.json.code ).toBe( 'background_budget_exhausted' );
			expect( ( await send( env, interactive() ) ).status ).toBe( 200 );
		}
	);

	it( 'serves the lane from the counter while interactive credits stay on KV', async () => {
		const { env } = await setup( { backend: 'kv' } );
		stubClaude();
		expect( ( await send( env, lane() ) ).status ).toBe( 200 );
		await send( env, interactive() );
		expect( await env.USAGE_KV.get( usageKey( TOKEN, MONTH ) ) ).not.toBeNull();
		expect( ( await peek( env, MONTH ) ).pool ).toBeGreaterThan( 0 );
	} );

	it( 'gives only pro_managed a pool and a run cap; every other plan has none', async () => {
		const free = {
			monthlyCredits: 0,
			runCredits: 0,
			runsPerMonth: 30,
			maxTokens: 4096,
			maxBodyBytes: 32768,
			inflightSeconds: 180,
		};
		expect( getBackgroundLimits() ).toEqual( free );
		expect( getBackgroundLimits( 'free' ) ).toEqual( free );
		expect( getBackgroundLimits( 'pro_byok' ) ).toEqual( free );
		expect( getBackgroundLimits( 'pro_managed' ) ).toEqual( {
			...free,
			monthlyCredits: 240,
			runCredits: 60,
		} );
		expect( BACKGROUND_MONTHLY_CREDITS ).toBe( 0 );
		expect( BACKGROUND_RUN_CREDITS ).toBe( 0 );
		expect( BACKGROUND_PRO_MONTHLY_CREDITS ).toBe( 240 );
		expect( BACKGROUND_PRO_RUN_CREDITS ).toBe( 60 );
		const { env, points } = await setup( { tier: 'pro_managed' } );
		stubClaude();
		await send( env, lane() );
		expect( points[ 0 ].doubles?.[ DOUBLE.CREDIT_LIMIT ] ).toBe( 240 );
	} );

	it( 'lets a pro_managed site use its larger pool, and refuses at 240', async () => {
		const { env } = await setup( { tier: 'pro_managed' } );
		stubClaude();
		await counterOf( env ).backgroundCharge( MONTH, 'fill', 'none', 239 );
		expect( ( await send( env, lane() ) ).status ).toBe( 200 );
		const refused = await send( env, lane() );
		expect( refused.status ).toBe( 429 );
		expect( refused.json.code ).toBe( 'background_budget_exhausted' );
	} );

	it( 'refuses a free site at once, because the free plan has no background pool', async () => {
		const { env, points } = await setup( { tier: 'free' } );
		const fetchMock = stubClaude();
		const refused = await send( env, lane() );
		expect( refused.status ).toBe( 503 );
		expect( refused.json.code ).toBe( 'background_unavailable' );
		expect( fetchMock ).not.toHaveBeenCalled();
		expect( await counterOf( env ).backgroundRead( MONTH, 'run-1' ) ).toEqual( {
			pool: 0,
			run: 0,
			runs: 0,
			inflight: false,
		} );
		expect( points.at( -1 )!.blobs?.[ BLOB.ERROR_CODE ] ).toBe(
			'background_unavailable'
		);
	} );

	it( 'gives a pro_managed run 60 credits: six generator posts, then the run cap', async () => {
		const { env } = await setup( { tier: 'pro_managed' } );
		const fetchMock = stubClaude();
		const generator = () => lane( laneBody( { feature: 'generator' } ) );
		for ( let i = 0; i < 6; i++ ) {
			expect( ( await send( env, generator() ) ).status ).toBe( 200 );
		}
		const seventh = await send( env, generator() );
		expect( seventh.status ).toBe( 429 );
		expect( seventh.json.code ).toBe( 'background_run_limit' );
		expect( fetchMock ).toHaveBeenCalledTimes( 6 );
	} );

	it( 'reads the tier at each call: a site lowered to free after using 100 is refused at once', async () => {
		const { env } = await setup( { tier: 'pro_managed' } );
		stubClaude();
		await counterOf( env ).backgroundCharge( MONTH, 'fill', 'none', 100 );
		expect( ( await send( env, lane() ) ).status ).toBe( 200 );
		const record: SiteRecord = {
			site_url: 'https://example.com',
			tier: 'free',
			created_at: Date.now(),
			tier_sync_secret: 'a'.repeat( 64 ),
		};
		await env.USAGE_KV.put( `site:${ TOKEN }`, JSON.stringify( record ) );
		const refused = await send( env, lane() );
		expect( refused.status ).toBe( 503 );
		expect( refused.json.code ).toBe( 'background_unavailable' );
	} );

	it( 'stops a run in flight at once when the site is lowered to free', async () => {
		const { env } = await setup( { tier: 'pro_managed' } );
		const fetchMock = stubClaude();
		const generator = () => lane( laneBody( { feature: 'generator' } ) );
		for ( let i = 0; i < 2; i++ ) {
			expect( ( await send( env, generator() ) ).status ).toBe( 200 );
		}
		const record: SiteRecord = {
			site_url: 'https://example.com',
			tier: 'free',
			created_at: Date.now(),
			tier_sync_secret: 'a'.repeat( 64 ),
		};
		await env.USAGE_KV.put( `site:${ TOKEN }`, JSON.stringify( record ) );
		const third = await send( env, generator() );
		expect( third.status ).toBe( 503 );
		expect( third.json.code ).toBe( 'background_unavailable' );
		expect( fetchMock ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'refuses a pro_byok site as the interactive route does', async () => {
		const { env } = await setup( { tier: 'pro_byok' } );
		const fetchMock = stubClaude();
		const res = await send( env, lane() );
		expect( res.status ).toBe( 403 );
		expect( fetchMock ).not.toHaveBeenCalled();
	} );
} );

describe( 'model, size, feature and stream rules', () => {
	it.each( [ 'pro_managed' ] as const )(
		'serves Sonnet 5.5 for chat and for the generator on %s, even when Opus is asked for',
		async ( tier ) => {
			const { env } = await setup( { tier } );
			const mock = stubClaude();
			await send( env, lane( laneBody( { model: 'claude-opus-4-6' } ) ) );
			await send(
				env,
				lane( laneBody( { feature: 'generator', run_id: 'run-2' } ) )
			);
			expect( upstreamBodies( mock ).map( ( b ) => b.model ) ).toEqual( [
				SONNET_5_5,
				SONNET_5_5,
			] );
		}
	);

	it( 'serves a generator call that carries tools on the chat default, Sonnet 5.5 (no chat effort, as the feature is not chat)', async () => {
		const { env } = await setup( { tier: 'pro_managed' } );
		const mock = stubClaude();
		await send(
			env,
			lane(
				laneBody( {
					feature: 'generator',
					tools: [
						{
							name: 'write',
							description: 'Write',
							input_schema: { type: 'object', properties: {} },
						},
					],
				} )
			)
		);
		const [ upstream ] = upstreamBodies( mock );
		// A request with tools never takes the feature's own model; it takes the
		// chat default, Sonnet 5.5. Only a chat feature sends the chat effort.
		expect( upstream.model ).toBe( SONNET_5_5 );
		expect( upstream ).toMatchObject( { thinking: { type: 'between_tools' } } );
		expect( upstream ).not.toHaveProperty( 'output_config' );
	} );

	it( 'clamps max_tokens to the lane cap', async () => {
		const { env } = await setup( { tier: 'pro_managed' } );
		const mock = stubClaude();
		await send( env, lane( laneBody( { max_tokens: 8000 } ) ) );
		expect( upstreamBodies( mock )[ 0 ].max_tokens ).toBe(
			BACKGROUND_MAX_TOKENS
		);
	} );

	it.each( [ 0, -5, 0.5, 'lots', null ] )(
		'refuses max_tokens %j with 400 before anything is marked',
		async ( value ) => {
			const { env } = await setup();
			const fetchMock = stubClaude();
			const res = await send( env, lane( laneBody( { max_tokens: value } ) ) );
			expect( res.status ).toBe( 400 );
			expect( fetchMock ).not.toHaveBeenCalled();
			expect( await counterOf( env ).backgroundRead( MONTH, 'run-1' ) ).toEqual( {
				pool: 0,
				run: 0,
				runs: 0,
				inflight: false,
			} );
		}
	);

	it( 'ignores stream: true and answers JSON', async () => {
		const { env } = await setup();
		stubClaude();
		const res = await send( env, lane( laneBody( { stream: true } ) ) );
		expect( res.status ).toBe( 200 );
		expect( res.json.content ).toBeDefined();
	} );

	it.each( [ 'images', 'seo' ] )(
		'refuses the %s feature',
		async ( feature ) => {
			const { env } = await setup();
			const fetchMock = stubClaude();
			const res = await send( env, lane( laneBody( { feature } ) ) );
			expect( res.status ).toBe( 400 );
			expect( res.json.code ).toBe( 'background_feature_unsupported' );
			expect( fetchMock ).not.toHaveBeenCalled();
		}
	);

	it( 'refuses a provider other than Claude with 503 and no upstream call', async () => {
		const { env } = await setup();
		await enableAllProviders( env );
		const fetchMock = stubClaude();
		const res = await send( env, lane( laneBody( { provider: 'openai' } ) ) );
		expect( res.status ).toBe( 503 );
		expect( res.json.code ).toBe( 'background_unavailable' );
		expect( fetchMock ).not.toHaveBeenCalled();
		expect( await counterOf( env ).backgroundRead( MONTH, 'run-1' ) ).toEqual( {
			pool: 0,
			run: 0,
			runs: 0,
			inflight: false,
		} );
	} );

	it( 'accepts a body of exactly 32 KB and refuses one byte more, by header and by text', async () => {
		const { env } = await setup();
		stubClaude();
		const padded = ( size: number ): string => {
			const base = laneBody( { pad: '' } );
			return laneBody( { pad: 'x'.repeat( size - base.length ) } );
		};
		const exact = padded( BACKGROUND_MAX_BODY_BYTES );
		expect( new TextEncoder().encode( exact ).length ).toBe(
			BACKGROUND_MAX_BODY_BYTES
		);
		expect( ( await send( env, lane( exact ) ) ).status ).toBe( 200 );

		const over = padded( BACKGROUND_MAX_BODY_BYTES + 1 );
		expect( ( await send( env, lane( over ) ) ).status ).toBe( 413 );
		const byHeader = await send(
			env,
			lane( laneBody(), {
				'Content-Length': String( BACKGROUND_MAX_BODY_BYTES + 1 ),
			} )
		);
		expect( byHeader.status ).toBe( 413 );
		// The interactive route still takes the same body.
		expect( ( await send( env, interactive( over ) ) ).status ).toBe( 200 );
	} );

	it( 'refuses a Content-Length that is not a plain count', async () => {
		const { env } = await setup();
		stubClaude();
		const res = await send(
			env,
			lane( laneBody(), { 'Content-Length': 'abc' } )
		);
		expect( res.status ).toBe( 400 );
	} );

	it( 'stops reading a chunked body without a Content-Length at the limit', async () => {
		const { env } = await setup();
		const fetchMock = stubClaude();
		let pulled = 0;
		const chunk = new Uint8Array( 8192 ).fill( 120 );
		const stream = new ReadableStream< Uint8Array >( {
			pull( controller ) {
				pulled += 1;
				if ( pulled > 1000 ) {
					controller.close();
					return;
				}
				controller.enqueue( chunk );
			},
		} );
		const request = new Request(
			'https://worker.example.com/v1/chat/background',
			{
				method: 'POST',
				headers: { Authorization: `Bearer ${ TOKEN }` },
				body: stream,
				// @ts-expect-error Node's Request needs this for a stream body.
				duplex: 'half',
			}
		);
		const res = await send( env, request );
		expect( res.status ).toBe( 413 );
		expect( pulled ).toBeLessThan( 20 );
		expect( fetchMock ).not.toHaveBeenCalled();
	} );
} );

describe( 'run ids and run rules', () => {
	it.each( [
		[ '' ],
		[ 'a'.repeat( 41 ) ],
		[ 'has space' ],
		[ 'semi;colon' ],
		[ 12 ],
		[ null ],
		[ undefined ],
		[ [ 'x' ] ],
	] )( 'refuses run_id %j with 400 background_run_required', async ( id ) => {
		const { env } = await setup();
		const fetchMock = stubClaude();
		const res = await send( env, lane( laneBody( { run_id: id } ) ) );
		expect( res.status ).toBe( 400 );
		expect( res.json.code ).toBe( 'background_run_required' );
		expect( fetchMock ).not.toHaveBeenCalled();
	} );

	it( 'accepts a 40 character run id with letters, digits, underscores and hyphens', async () => {
		const { env } = await setup();
		stubClaude();
		const id = 'aZ09_-'.repeat( 6 ) + 'abcd';
		expect( id ).toHaveLength( 40 );
		expect( ( await send( env, lane( laneBody( { run_id: id } ) ) ) ).status ).toBe(
			200
		);
	} );

	it( 'stops a run at its credit cap, one call past it, and refuses further calls', async () => {
		const { env } = await setup();
		const fetchMock = stubClaude();
		const generator = () => lane( laneBody( { feature: 'generator' } ) );
		for ( let i = 0; i < 6; i++ ) {
			expect( ( await send( env, generator() ) ).status ).toBe( 200 ); // 10 each
		}
		const seventh = await send( env, generator() );
		expect( seventh.status ).toBe( 429 );
		expect( seventh.json.code ).toBe( 'background_run_limit' );
		expect( fetchMock ).toHaveBeenCalledTimes( 6 );
		expect( BACKGROUND_PRO_RUN_CREDITS ).toBe( 60 );
	} );

	it( 'accepts 30 run ids a month, refuses the 31st, still accepts an existing id', async () => {
		const { env } = await setup();
		const fetchMock = stubClaude( 100 );
		for ( let i = 0; i < 30; i++ ) {
			expect(
				( await send( env, lane( laneBody( { run_id: `r${ i }` } ) ) ) ).status
			).toBe( 200 );
		}
		const calls = fetchMock.mock.calls.length;
		const thirtyFirst = await send( env, lane( laneBody( { run_id: 'r30' } ) ) );
		expect( thirtyFirst.status ).toBe( 429 );
		expect( thirtyFirst.json.code ).toBe( 'background_runs_limit' );
		expect( fetchMock ).toHaveBeenCalledTimes( calls );
		expect(
			( await send( env, lane( laneBody( { run_id: 'r3' } ) ) ) ).status
		).toBe( 200 );
	} );

	it( 'does not count a run whose call failed, so failing ids cannot use up the 30 runs', async () => {
		const { env } = await setup();
		vi.stubGlobal(
			'fetch',
			vi.fn().mockRejectedValue(
				Object.assign( new Error( 'boom' ), { status: 500 } )
			)
		);
		for ( let i = 0; i < 35; i++ ) {
			expect(
				( await send( env, lane( laneBody( { run_id: `bad${ i }` } ) ) ) ).status
			).toBe( 503 );
		}
		const read = await counterOf( env ).backgroundRead( MONTH, 'bad0' );
		expect( read ).toEqual( { pool: 0, run: 0, runs: 0, inflight: false } );
		// A new run still works, and only it is counted.
		stubClaude();
		expect(
			( await send( env, lane( laneBody( { run_id: 'good' } ) ) ) ).status
		).toBe( 200 );
		expect( ( await counterOf( env ).backgroundRead( MONTH, 'good' ) ).runs ).toBe( 1 );
	} );

	it( 'shares one pool between run ids', async () => {
		const { env } = await setup();
		stubClaude();
		const generator = ( id: string ) =>
			lane( laneBody( { feature: 'generator', run_id: id } ) );
		for ( const id of [ 'a', 'b', 'c', 'd' ] ) {
			for ( let i = 0; i < 6; i++ ) {
				expect( ( await send( env, generator( id ) ) ).status ).toBe( 200 );
			}
		}
		const refused = await send( env, generator( 'e' ) );
		expect( refused.status ).toBe( 429 );
		expect( refused.json.code ).toBe( 'background_budget_exhausted' );
	} );
} );

describe( 'refused calls change nothing', () => {
	it.each( [
		[ 'pool used up', 'background_budget_exhausted' ],
		[ 'run at its cap', 'background_run_limit' ],
		[ 'one run too many', 'background_runs_limit' ],
		[ 'another call in flight', 'background_busy' ],
	] )( '%s', async ( name, code ) => {
		const { env, points } = await setup();
		const fetchMock = stubClaude();
		const stub = counterOf( env );
		if ( code === 'background_budget_exhausted' ) {
			await stub.backgroundCharge( MONTH, 'other', 'none', 240 );
		} else if ( code === 'background_run_limit' ) {
			await stub.backgroundCharge( MONTH, 'run-1', 'none', 60 );
		} else if ( code === 'background_runs_limit' ) {
			for ( let i = 0; i < 30; i++ ) {
				await stub.backgroundCharge( MONTH, `r${ i }`, 'none', 0.1 );
			}
		} else {
			await stub.backgroundOpen(
				MONTH,
				'other',
				getBackgroundLimits( 'pro_managed' )
			);
		}
		const before = await counterOf( env ).backgroundRead( MONTH, 'run-1' );
		const res = await send( env, lane() );

		expect( res.status ).toBe( 429 );
		expect( res.json.code ).toBe( code );
		expect( fetchMock ).not.toHaveBeenCalled();
		expect( await counterOf( env ).backgroundRead( MONTH, 'run-1' ) ).toEqual( before );
		const point = points.at( -1 )!;
		expect( point.blobs?.[ BLOB.LANE ] ).toBe( 'background' );
		expect( point.blobs?.[ BLOB.ERROR_CODE ] ).toBe( code );
		expect( point.doubles?.[ DOUBLE.CREDIT_LIMIT ] ).toBe( 240 );
		expect( point.doubles?.[ DOUBLE.CREDITS_CHARGED ] ).toBe( 0 );
		expect( name ).toBeTruthy();
	} );
} );

describe( 'the in-flight guard', () => {
	it( 'refuses a second call while one is open', async () => {
		const { env } = await setup();
		stubClaude();
		await counterOf( env ).backgroundOpen( MONTH, 'x', getBackgroundLimits( 'pro_managed' ) );
		const res = await send( env, lane() );
		expect( res.status ).toBe( 429 );
		expect( res.json.code ).toBe( 'background_busy' );
	} );

	it( 'releases the mark when the upstream call throws', async () => {
		const { env } = await setup();
		vi.stubGlobal(
			'fetch',
			vi.fn().mockRejectedValue(
				Object.assign( new Error( 'boom' ), { status: 500 } )
			)
		);
		const res = await send( env, lane() );
		expect( res.status ).toBe( 503 );
		stubClaude();
		expect( ( await send( env, lane() ) ).status ).toBe( 200 );
	} );

	it( 'releases the mark and charges nothing when the generator answers with no text', async () => {
		const { env, points } = await setup();
		vi.spyOn( console, 'warn' ).mockImplementation( () => {} );
		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation(
				async () =>
					new Response(
						JSON.stringify( {
							content: [ { type: 'text', text: '' } ],
							stop_reason: 'max_tokens',
							usage: { input_tokens: 2000, output_tokens: 4096 },
						} ),
						{ status: 200 }
					)
			)
		);
		const before = await peek( env, MONTH );
		const res = await send(
			env,
			lane( laneBody( { feature: 'generator' } ) )
		);
		expect( res.status ).toBe( 502 );
		expect( res.json.code ).toBe( 'empty_answer' );
		expect( await peek( env, MONTH ) ).toEqual( before );
		const point = points.at( -1 )!;
		expect( point.blobs?.[ BLOB.LANE ] ).toBe( 'background' );
		expect( point.blobs?.[ BLOB.OUTCOME ] ).toBe( 'empty_answer' );
		expect( point.doubles?.[ DOUBLE.CREDITS_CHARGED ] ).toBe( 0 );
		// The in-flight mark is gone: the next call is not refused as busy.
		stubClaude();
		expect(
			( await send( env, lane( laneBody( { feature: 'generator' } ) ) ) ).status
		).toBe( 200 );
	} );

	it( 'releases the mark when the charge fails and still answers with the estimate', async () => {
		const { env } = await setup();
		stubClaude( 2000 );
		const real = env.USAGE_COUNTER!;
		const ns = {
			idFromName: real.idFromName.bind( real ),
			get: ( id: DurableObjectId ) => {
				const stub = real.get( id ) as unknown as Record<
					string,
					unknown
				>;
				return new Proxy( stub, {
					get( target, key: string ) {
						if ( key === 'backgroundCharge' ) {
							return async () => {
								throw new Error( 'down' );
							};
						}
						return target[ key ];
					},
				} );
			},
		} as unknown as DurableObjectNamespace;
		const failing = { ...env, USAGE_COUNTER: ns } as Env;
		const logged = vi.spyOn( console, 'error' ).mockImplementation( () => {} );
		const res = await send( failing, lane() );
		expect( res.status ).toBe( 200 );
		expect( res.json.credits_charged ).toBe( 3 );
		expect( logged ).toHaveBeenCalledWith( 'usage: write failed', {
			name: 'Error',
		} );
		// The mark is gone, so the next call is not busy.
		expect( ( await send( env, lane() ) ).status ).toBe( 200 );
	} );

	it( 'ignores a mark older than 180 seconds', async () => {
		const { env } = await setup();
		stubClaude();
		vi.useFakeTimers( { toFake: [ 'Date' ] } );
		vi.setSystemTime( new Date( Date.now() ) );
		await counterOf( env ).backgroundOpen( MONTH, 'x', getBackgroundLimits( 'pro_managed' ) );
		expect( ( await send( env, lane() ) ).json.code ).toBe(
			'background_busy'
		);
		vi.setSystemTime( Date.now() + 181_000 );
		expect( ( await send( env, lane() ) ).status ).toBe( 200 );
	} );

	it( 'charges a slow call that ends after a newer one opened, and keeps the newer mark', async () => {
		const { env } = await setup();
		vi.useFakeTimers( { toFake: [ 'Date' ] } );
		vi.setSystemTime( new Date( '2026-12-10T10:00:00Z' ) );
		const gates: Array< () => void > = [];
		const fetchMock = vi.fn().mockImplementation( async () => {
			await new Promise< void >( ( resolve ) => gates.push( resolve ) );
			return new Response(
				JSON.stringify( {
					content: [ { type: 'text', text: 'Hi' } ],
					usage: { input_tokens: 2000, output_tokens: 0 },
				} ),
				{ status: 200 }
			);
		} );
		vi.stubGlobal( 'fetch', fetchMock );
		const slow = send( env, lane( laneBody( { run_id: 'slow' } ) ) );
		await vi.waitFor( () => expect( gates ).toHaveLength( 1 ) );

		vi.setSystemTime( new Date( '2026-12-10T10:03:01Z' ) );
		const newer = send( env, lane( laneBody( { run_id: 'newer' } ) ) );
		await vi.waitFor( () => expect( gates ).toHaveLength( 2 ) );

		// The slow call ends first: it is charged, but the newer call stays marked.
		gates[ 0 ]();
		expect( ( await slow ).status ).toBe( 200 );
		const stub = counterOf( env );
		expect( ( await stub.backgroundRead( '2026-12', 'slow' ) ).pool ).toBe( 2.1 );
		expect( ( await stub.backgroundRead( '2026-12', 'slow' ) ).inflight ).toBe( true );
		expect( ( await send( env, lane( laneBody( { run_id: 'third' } ) ) ) ).json.code ).toBe(
			'background_busy'
		);

		gates[ 1 ]();
		expect( ( await newer ).status ).toBe( 200 );
		// Two calls of 2.1 raw. Added one at a time, as the pool does.
		expect( ( await stub.backgroundRead( '2026-12', 'newer' ) ).pool ).toBe( 2.1 + 2.1 );
		expect( ( await stub.backgroundRead( '2026-12', 'newer' ) ).inflight ).toBe( false );
	} );

	it( 'lets exactly one of 20 parallel calls through when the pool is nearly full', async () => {
		const { env } = await setup();
		const mock = stubClaude( 2000 );
		await counterOf( env ).backgroundCharge( MONTH, 'fill', 'none', 79 );
		const results = await Promise.all(
			Array.from( { length: 20 }, () => send( env, lane() ) )
		);
		expect( results.filter( ( r ) => r.status === 200 ) ).toHaveLength( 1 );
		expect( mock ).toHaveBeenCalledTimes( 1 );
	} );
} );

describe( 'what stays out of logs and replies', () => {
	it( 'never writes the run id or month to a log, a reply or an event', async () => {
		const { env, points } = await setup();
		const errors = vi.spyOn( console, 'error' ).mockImplementation( () => {} );
		const logs = vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		stubClaude();
		const runId = 'secret-run-id-7';
		const replies = [
			await send( env, lane( laneBody( { run_id: runId } ) ) ), // served
			await send( env, lane( laneBody( { run_id: runId, feature: 'seo' } ) ) ), // refused
		];
		// A refusal by the gate, and a failed charge.
		await counterOf( env ).backgroundCharge( MONTH, 'fill', 'none', 80 );
		replies.push( await send( env, lane( laneBody( { run_id: runId } ) ) ) );
		const seen = JSON.stringify( [
			errors.mock.calls,
			logs.mock.calls,
			replies,
			points,
		] );
		expect( seen ).not.toContain( runId );
		expect( seen ).not.toContain( MONTH );
	} );

	it( 'logs only the error name when a release fails', async () => {
		const { env } = await setup();
		stubClaude( 2000 );
		const real = env.USAGE_COUNTER!;
		const ns = {
			idFromName: real.idFromName.bind( real ),
			get: ( id: DurableObjectId ) => {
				const stub = real.get( id ) as unknown as Record< string, unknown >;
				return new Proxy( stub, {
					get( target, key: string ) {
						if ( key === 'backgroundCharge' || key === 'backgroundRelease' ) {
							return async () => {
								throw Object.assign( new Error( 'secret detail' ), {
									name: 'DownError',
								} );
							};
						}
						return target[ key ];
					},
				} );
			},
		} as unknown as DurableObjectNamespace;
		const errors = vi.spyOn( console, 'error' ).mockImplementation( () => {} );
		const res = await send( { ...env, USAGE_COUNTER: ns } as Env, lane() );
		expect( res.status ).toBe( 200 );
		const logged = JSON.stringify( errors.mock.calls );
		expect( logged ).toContain( 'DownError' );
		expect( logged ).not.toContain( 'secret detail' );
	} );
} );

describe( 'the month the gate read', () => {
	it( 'charges the old month for a call that settles after midnight', async () => {
		const { env } = await setup();
		vi.useFakeTimers( { toFake: [ 'Date' ] } );
		vi.setSystemTime( new Date( '2026-11-30T23:59:58Z' ) );
		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation( async () => {
				vi.setSystemTime( new Date( '2026-12-01T00:00:03Z' ) );
				return new Response(
					JSON.stringify( {
						content: [ { type: 'text', text: 'Hi' } ],
						usage: { input_tokens: 2000, output_tokens: 0 },
					} ),
					{ status: 200 }
				);
			} )
		);
		expect( ( await send( env, lane() ) ).status ).toBe( 200 );
		expect( await peek( env, '2026-11', 'run-1' ) ).toEqual( { pool: 2.1, run: 2.1 } );
		expect( ( await counterOf( env ).backgroundRead( '2026-11', 'run-1' ) ).inflight ).toBe( false );
		expect( ( await peek( env, '2026-12', 'other' ) ).pool ).toBe( 0 );
		// The mark was cleared, so the next call is not busy.
		stubClaude();
		expect( ( await send( env, lane() ) ).status ).toBe( 200 );
	} );
} );

describe( 'the kill switch', () => {
	it.each( [
		[ '{"enabled":false}', 503 ],
		[ '{"enabled":"false"}', 503 ],
		[ '{"enabled":0}', 503 ],
		[ '{"enabled":null}', 503 ],
		[ '[]', 503 ],
		[ '"on"', 503 ],
		[ 'null', 503 ],
		[ 'not json', 503 ],
		[ '', 503 ],
		[ '{"enabled":true}', 200 ],
		[ '{}', 200 ],
		[ '{"monthly_credits":9999}', 200 ],
	] )( 'config:background %j gives %i', async ( value, status ) => {
		const { env } = await setup( { lane: value } );
		const fetchMock = stubClaude();
		const res = await send( env, lane() );
		expect( res.status ).toBe( status );
		if ( status === 503 ) {
			expect( res.json.code ).toBe( 'background_unavailable' );
			expect( fetchMock ).not.toHaveBeenCalled();
		}
	} );

	it( 'is on when the key is absent', async () => {
		const { env } = await setup();
		stubClaude();
		expect( ( await send( env, lane() ) ).status ).toBe( 200 );
	} );

	it( 'fails closed when the KV read throws, and /v1/config does not throw', async () => {
		const { env } = await setup();
		const kv = env.USAGE_KV;
		const realGet = kv.get.bind( kv );
		kv.get = ( async ( key: string, ...rest: unknown[] ) => {
			if ( key === 'config:background' ) {
				throw new Error( 'kv down' );
			}
			return ( realGet as ( ...a: unknown[] ) => unknown )( key, ...rest );
		} ) as typeof kv.get;
		stubClaude();
		expect( ( await send( env, lane() ) ).status ).toBe( 503 );
		const config = await send(
			env,
			new Request( 'https://worker.example.com/v1/config', {
				headers: { Authorization: `Bearer ${ TOKEN }` },
			} )
		);
		expect( config.status ).toBe( 200 );
		expect( ( config.json.background as { lane: boolean } ).lane ).toBe(
			false
		);
	} );

	it( 'answers 503 and makes no upstream call when the counter is not bound', async () => {
		const { env } = await setup( { counter: false } );
		const fetchMock = stubClaude();
		const res = await send( env, lane() );
		expect( res.status ).toBe( 503 );
		expect( fetchMock ).not.toHaveBeenCalled();
	} );
} );

describe( 'GET /v1/config background block', () => {
	const config = ( env: Env ) =>
		send(
			env,
			new Request( 'https://worker.example.com/v1/config', {
				headers: { Authorization: `Bearer ${ TOKEN }` },
			} )
		);

	it.each( [
		[ 'free', false, 0, 0 ],
		[ 'pro_managed', true, 240, 60 ],
	] as const )(
		'reports the lane and its amounts on %s',
		async ( tier, on, monthly, run ) => {
			const { env } = await setup( { tier } );
			expect( ( await config( env ) ).json.background ).toEqual( {
				lane: on,
				batch: on,
				monthly_credits: monthly,
				run_credits: run,
			} );
		}
	);

	it( 'reports null on pro_byok', async () => {
		const { env } = await setup( { tier: 'pro_byok' } );
		expect( ( await config( env ) ).json.background ).toBeNull();
	} );

	it.each( [
		[ true, undefined ],
		[ true, '{"enabled":false}' ],
		[ false, undefined ],
		[ false, '{"enabled":false}' ],
	] )(
		'says lane true exactly when the lane answers anything but 503 (binding %s, switch %s)',
		async ( bound, laneValue ) => {
			const { env } = await setup( { counter: bound, lane: laneValue } );
			stubClaude();
			const reported = (
				( await config( env ) ).json.background as { lane: boolean }
			 ).lane;
			const status = ( await send( env, lane() ) ).status;
			expect( reported ).toBe( status !== 503 );
			expect( reported ).toBe( bound && laneValue === undefined );
		}
	);
} );

describe( 'dev endpoints', () => {
	it( 'leave the pool, runs and in-flight mark alone', async () => {
		const { env } = await setup();
		stubClaude();
		await send( env, lane() );
		const before = await peek( env, MONTH, 'run-1' );
		const { createHmac } = await import( 'crypto' );
		const devPost = ( path: string, body: string ) => {
			const ts = Math.floor( Date.now() / 1000 );
			return post( path, body, {
				'X-Dev-Signature': createHmac( 'sha256', 'a'.repeat( 64 ) )
					.update( `${ ts }.${ body }` )
					.digest( 'hex' ),
				'X-Dev-Timestamp': String( ts ),
			} );
		};
		expect(
			( await send( env, devPost( '/dev/set-usage', '{"usage":50}' ) ) ).status
		).toBe( 200 );
		expect(
			( await send( env, devPost( '/dev/reset-usage', '{}' ) ) ).status
		).toBe( 200 );
		expect( await peek( env, MONTH, 'run-1' ) ).toEqual( before );
	} );
} );
