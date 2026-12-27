/// <reference types="@cloudflare/workers-types" />

import { describe, it, expect, vi, afterEach } from 'vitest';
import { createHmac } from 'crypto';
import worker from '../src/index';
import { makeEnv } from './helpers/kv-mock';
import { currentMonthKey } from './helpers/month';
import { claudeSseMessages, FIXTURES } from './fixtures/provider-usage';
import { makeCtx, readSse, readThenCancel, sseResponse, sseText } from './helpers/stream';
import { failCounterCharge, readUsage, seedUsage } from './helpers/usage';
import {
	freeClaudeTokensFor,
	rawFreeClaudeUnits,
} from './helpers/free-claude-weight';
import { MONTHLY_CREDIT_LIMITS } from '../src/credits';
import { recentMonthKeys, usageKey } from '../src/usageBreakdown';
import { MAX_CALLS_AT_ONCE } from '../src/usageCounter';
import type { Env, SiteRecord } from '../src/types';

afterEach( () => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
} );

const TOKEN =
	'dddd1111bbbb2222cccc3333dddd4444eeee5555ffff6666aaaa1111bbbb2222';
const SECRET =
	'abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789';
const MONTH = currentMonthKey();

const CHAT_BODY = JSON.stringify( {
	messages: [ { role: 'user', content: 'Hello' } ],
	provider: 'claude',
	feature: 'chat',
} );

async function makeCounterEnv(
	overrides: Partial< Env > = {},
	tier: SiteRecord[ 'tier' ] = 'free'
): Promise< Env > {
	const env = makeEnv( {
		DEV_ENDPOINTS_ENABLED: '1',
		DEV_ENDPOINTS_SITES: 'example.com',
		...overrides,
	} );
	const record: SiteRecord = {
		site_url: 'https://example.com',
		tier,
		created_at: Date.now(),
		tier_sync_secret: SECRET,
	};
	await env.USAGE_KV.put( `site:${ TOKEN }`, JSON.stringify( record ) );
	return env;
}

/** Each upstream call reports `inputTokens` input tokens; 2,000 tokens is one credit. */
function stubClaude( inputTokens = 600 ): void {
	vi.stubGlobal(
		'fetch',
		vi.fn().mockImplementation(
			async () =>
				new Response(
					JSON.stringify( {
						content: [ { type: 'text', text: 'Hi' } ],
						usage: { input_tokens: inputTokens, output_tokens: 0 },
					} ),
					{ status: 200 }
				)
		)
	);
}

function chat(
	extra: Record< string, unknown > = {},
	path = '/v1/chat'
): Request {
	return new Request( `https://worker.example.com${ path }`, {
		method: 'POST',
		headers: {
			Authorization: `Bearer ${ TOKEN }`,
			'Content-Type': 'application/json',
		},
		body: JSON.stringify( { ...JSON.parse( CHAT_BODY ), ...extra } ),
	} );
}

function authedGet( path: string ): Request {
	return new Request( `https://worker.example.com${ path }`, {
		headers: { Authorization: `Bearer ${ TOKEN }` },
	} );
}

function devPost( path: string, body: string ): Request {
	const ts = Math.floor( Date.now() / 1000 );
	return new Request( `https://worker.example.com${ path }`, {
		method: 'POST',
		headers: {
			'Content-Type': 'application/json',
			Authorization: `Bearer ${ TOKEN }`,
			'X-Dev-Signature': createHmac( 'sha256', SECRET )
				.update( `${ ts }.${ body }` )
				.digest( 'hex' ),
			'X-Dev-Timestamp': String( ts ),
		},
		body,
	} );
}

describe( 'chat with the Durable Object counter', () => {
	it( 'charges the counter and writes nothing to KV', async () => {
		const env = await makeCounterEnv();
		stubClaude( freeClaudeTokensFor( 1.2 ) ); // 1.2 credits at the free Claude weight
		const put = vi.spyOn( env.USAGE_KV, 'put' );

		const response = await worker.fetch( chat(), env, makeCtx().ctx );

		expect( response.status ).toBe( 200 );
		const json = ( await response.json() ) as Record< string, unknown >;
		expect( json.credits_charged ).toBe( 2 );
		expect( json.credits_used ).toBe( 2 );
		expect( json.credits_month ).toBe( MONTH );
		expect( ( await readUsage( env, TOKEN ) ).total ).toBeCloseTo( 1.2 );
		expect( put ).not.toHaveBeenCalled();
	} );

	it( 'charges every call in a burst, so the credits add up exactly', async () => {
		const env = await makeCounterEnv();
		stubClaude( 500 ); // 500 x the free weight / 2,000 credits each
		// A weight that is not exact in binary makes 40 * each differ from the
		// running sum in the last digits, so add one call at a time, the way the
		// counter does, and the comparison stays exact whatever the weight. A lost
		// call (0.525 credits at Sonnet 5.5's weight of 2.1) still shows. The burst is as
		// large as one site may run.
		let expectedTotal = 0;
		for ( let i = 0; i < MAX_CALLS_AT_ONCE; i++ ) {
			expectedTotal += rawFreeClaudeUnits( 500 );
		}

		const responses = await Promise.all(
			Array.from( { length: MAX_CALLS_AT_ONCE }, () =>
				worker.fetch( chat(), env, makeCtx().ctx )
			)
		);
		const bodies = ( await Promise.all(
			responses.map( ( r ) => r.json() )
		) ) as Array< { credits_charged: number } >;

		const { total } = await readUsage( env, TOKEN );
		expect( total ).toBe( expectedTotal );
		// Whole credits billed telescope to the ceiling of the running total.
		expect(
			bodies.reduce( ( sum, b ) => sum + b.credits_charged, 0 )
		).toBe( Math.ceil( expectedTotal ) );
	} );

	it( 'answers 429 once the counter has reached the limit, without calling the provider', async () => {
		const env = await makeCounterEnv();
		await seedUsage( env, TOKEN, MONTHLY_CREDIT_LIMITS.free );
		stubClaude();

		const response = await worker.fetch( chat(), env, makeCtx().ctx );

		expect( response.status ).toBe( 429 );
		expect( await response.json() ).toMatchObject( {
			used: MONTHLY_CREDIT_LIMITS.free,
			limit: MONTHLY_CREDIT_LIMITS.free,
			credits_month: MONTH,
		} );
		expect( fetch ).not.toHaveBeenCalled();
	} );

	it( 'still answers 200 when the charge fails, leaves the total out and does not retry', async () => {
		const env = await makeCounterEnv();
		stubClaude();
		const charge = failCounterCharge( env );
		vi.spyOn( console, 'error' ).mockImplementation( () => {} );

		const response = await worker.fetch( chat(), env, makeCtx().ctx );

		expect( response.status ).toBe( 200 );
		const json = ( await response.json() ) as Record< string, unknown >;
		expect( json.credits_charged ).toBe( 1 );
		expect( json ).not.toHaveProperty( 'credits_used' );
		expect( charge ).toHaveBeenCalledTimes( 1 );
	} );
} );

// The counter copies a month's KV total in on first touch. These tests go when
// that seed does.
describe( 'carrying over the totals KV holds', () => {
	const BREAKDOWN = {
		v: 1,
		features: { chat: { credits: 42, actions: 9 } },
	};

	function seedKv(
		env: Env,
		value: string,
		month = MONTH,
		metadata: unknown = BREAKDOWN
	): Promise< void > {
		return env.USAGE_KV.put( usageKey( TOKEN, month ), value, { metadata } );
	}

	it( 'carries on from the KV total and breakdown, and leaves KV as it was', async () => {
		const env = await makeCounterEnv();
		await seedKv( env, '41.5' );
		stubClaude( freeClaudeTokensFor( 0.6 ) ); // 0.6 credits

		const response = await worker.fetch( chat(), env, makeCtx().ctx );

		const json = ( await response.json() ) as Record< string, unknown >;
		// 41.5 + 0.6 = 42.1, which rounds up to 43 whole credits.
		expect( json.credits_used ).toBe( 43 );
		expect( json.credits_charged ).toBe( 1 );
		const stored = await readUsage( env, TOKEN );
		expect( stored.total ).toBe(
			41.5 + rawFreeClaudeUnits( freeClaudeTokensFor( 0.6 ) )
		);
		expect( stored.breakdown?.features.chat ).toEqual( {
			credits: 43,
			actions: 10,
		} );
		expect(
			await env.USAGE_KV.getWithMetadata( usageKey( TOKEN, MONTH ) )
		).toMatchObject( { value: '41.5', metadata: BREAKDOWN } );
	} );

	it.each( [
		[ 'free', MONTHLY_CREDIT_LIMITS.free ],
		[ 'free', MONTHLY_CREDIT_LIMITS.free + 0.5 ],
		[ 'pro_managed', MONTHLY_CREDIT_LIMITS.pro_managed ],
		[ 'pro_managed', MONTHLY_CREDIT_LIMITS.pro_managed + 0.5 ],
	] as const )(
		'keeps a %s site that KV holds at %s refused, on the first call and the next',
		async ( tier, used ) => {
			const env = await makeCounterEnv( {}, tier );
			await seedKv( env, String( used ) );
			stubClaude();

			for ( let call = 0; call < 2; call++ ) {
				const response = await worker.fetch( chat(), env, makeCtx().ctx );

				expect( response.status ).toBe( 429 );
				expect( await response.json() ).toMatchObject( {
					used: Math.ceil( used ),
					limit: MONTHLY_CREDIT_LIMITS[ tier ],
					credits_month: MONTH,
				} );
			}
			expect( fetch ).not.toHaveBeenCalled();
		}
	);

	it( 'seeds once and counts every call of a burst on top', async () => {
		const env = await makeCounterEnv();
		await seedKv( env, '10' );
		stubClaude( 500 );
		const seed = vi.spyOn( env.USAGE_KV, 'getWithMetadata' );
		let expectedTotal = 10;
		for ( let i = 0; i < MAX_CALLS_AT_ONCE; i++ ) {
			expectedTotal += rawFreeClaudeUnits( 500 );
		}

		const responses = await Promise.all(
			Array.from( { length: MAX_CALLS_AT_ONCE }, () =>
				worker.fetch( chat(), env, makeCtx().ctx )
			)
		);
		const bodies = ( await Promise.all(
			responses.map( ( r ) => r.json() )
		) ) as Array< { credits_charged: number } >;

		expect( seed ).toHaveBeenCalledTimes( 1 );
		expect( ( await readUsage( env, TOKEN ) ).total ).toBe( expectedTotal );
		expect(
			bodies.reduce( ( sum, b ) => sum + b.credits_charged, 0 )
		).toBe( Math.ceil( expectedTotal ) - 10 );
	} );

	it( 'fails the request, not open, when KV cannot be read at the seed', async () => {
		const env = await makeCounterEnv();
		await seedKv( env, '98.5' );
		vi.spyOn( env.USAGE_KV, 'getWithMetadata' ).mockRejectedValueOnce(
			new Error( 'KV unavailable' )
		);
		vi.spyOn( console, 'error' ).mockImplementation( () => {} );
		stubClaude( freeClaudeTokensFor( 0.6 ) );

		const failed = await worker.fetch( chat(), env, makeCtx().ctx );

		expect( failed.status ).toBeGreaterThanOrEqual( 500 );
		expect( fetch ).not.toHaveBeenCalled();

		const next = await worker.fetch( chat(), env, makeCtx().ctx );
		expect( await next.json() ).toMatchObject( { credits_used: 100 } );
	} );

	it( 'ignores what an older Worker writes to KV after the seed', async () => {
		const env = await makeCounterEnv();
		await seedKv( env, '41.5' );
		stubClaude( freeClaudeTokensFor( 0.6 ) );
		const each = rawFreeClaudeUnits( freeClaudeTokensFor( 0.6 ) );

		await worker.fetch( chat(), env, makeCtx().ctx );
		await seedKv( env, '80' );
		await worker.fetch( chat(), env, makeCtx().ctx );

		expect( ( await readUsage( env, TOKEN ) ).total ).toBe(
			41.5 + each + each
		);
	} );

	it( 'shows the months KV holds in the history', async () => {
		const env = await makeCounterEnv();
		const [ current, previous, oldest ] = recentMonthKeys( new Date() );
		await seedKv( env, '41.5', current );
		await seedKv( env, '300', previous, {
			v: 1,
			features: { seo: { credits: 300, actions: 300 } },
		} );
		await seedKv( env, '7', oldest, {
			v: 1,
			features: { generator: { credits: 7, actions: 1 } },
		} );

		const response = await worker.fetch(
			authedGet( '/v1/usage-breakdown' ),
			env,
			makeCtx().ctx
		);

		const { months } = ( await response.json() ) as {
			months: Array< Record< string, unknown > >;
		};
		expect( months ).toMatchObject( [
			{
				month: current,
				recorded: true,
				used: 42,
				features: { chat: { credits: 42, actions: 9 } },
			},
			{
				month: previous,
				recorded: true,
				features: { seo: { credits: 300, actions: 300 } },
			},
			{
				month: oldest,
				recorded: true,
				features: { generator: { credits: 7, actions: 1 } },
			},
		] );
	} );
} );

describe( 'no path writes a usage key to KV', () => {
	it( 'across chat, stream, cancel, generator, background, 429, history and the dev routes', async () => {
		const env = await makeCounterEnv( {}, 'pro_managed' );
		const put = vi.spyOn( env.USAGE_KV, 'put' );
		vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		const run = async ( request: Request, status = 200 ) => {
			const { ctx, flushWaitUntil } = makeCtx();
			const response = await worker.fetch( request, env, ctx );
			expect( response.status ).toBe( status );
			await response.text();
			await flushWaitUntil();
		};
		const counted = async () => ( await readUsage( env, TOKEN ) ).total;

		stubClaude();
		await run( chat() );
		await run( chat( { feature: 'generator' } ) );
		await run( chat( { run_id: 'run-1' }, '/v1/chat/background' ) );
		await run( authedGet( '/v1/usage-breakdown' ) );
		const afterJson = await counted();

		vi.stubGlobal(
			'fetch',
			vi.fn( async () =>
				sseResponse( sseText( claudeSseMessages( FIXTURES.plain ) ) )
			)
		);
		const streamed = makeCtx();
		const events = await readSse(
			await worker.fetch( chat( { stream: true } ), env, streamed.ctx )
		);
		await streamed.flushWaitUntil();
		expect( events.at( -1 )?.event ).toBe( 'done' );
		const afterStream = await counted();
		expect( afterStream ).toBeGreaterThan( afterJson );

		vi.stubGlobal(
			'fetch',
			vi.fn( async ( _url: string, init: RequestInit ) =>
				sseResponse( sseText( claudeSseMessages( FIXTURES.plain ) ), {
					hang: true,
					signal: init.signal,
				} )
			)
		);
		const cancelled = makeCtx();
		await readThenCancel(
			await worker.fetch( chat( { stream: true } ), env, cancelled.ctx ),
			2
		);
		await cancelled.flushWaitUntil();
		expect( await counted() ).toBeGreaterThan( afterStream );

		await run(
			devPost(
				'/dev/set-usage',
				JSON.stringify( { usage: MONTHLY_CREDIT_LIMITS.pro_managed } )
			)
		);
		await run( chat(), 429 );
		await run( devPost( '/dev/reset-usage', '{}' ) );

		expect(
			put.mock.calls.filter( ( [ key ] ) =>
				String( key ).startsWith( 'usage:' )
			)
		).toEqual( [] );
	} );
} );

describe( 'other readers and writers with the Durable Object counter', () => {
	it( 'serves /v1/usage-breakdown from the counter', async () => {
		const env = await makeCounterEnv();
		stubClaude( freeClaudeTokensFor( 1.2 ) );
		await worker.fetch( chat(), env, makeCtx().ctx );

		const response = await worker.fetch(
			authedGet( '/v1/usage-breakdown' ),
			env,
			makeCtx().ctx
		);

		const { months } = ( await response.json() ) as {
			months: Array< {
				month: string;
				recorded: boolean;
				used?: number;
				features: Record< string, { credits: number; actions: number } >;
			} >;
		};
		expect( months[ 0 ] ).toMatchObject( {
			month: MONTH,
			recorded: true,
			used: 2,
		} );
		expect( months[ 0 ].features.chat ).toEqual( { credits: 2, actions: 1 } );
	} );

	it( 'reports every month as unrecorded when the counter cannot be read', async () => {
		const env = await makeCounterEnv();
		vi.spyOn( env.USAGE_KV, 'getWithMetadata' ).mockRejectedValue(
			new Error( 'KV unavailable' )
		);
		const warn = vi.spyOn( console, 'warn' ).mockImplementation( () => {} );

		const response = await worker.fetch(
			authedGet( '/v1/usage-breakdown' ),
			env,
			makeCtx().ctx
		);

		expect( response.status ).toBe( 200 );
		const { months } = ( await response.json() ) as {
			months: Array< { recorded: boolean; used?: number } >;
		};
		// An unknown total is left out, never reported as 0.
		expect( months ).toHaveLength( 3 );
		expect( months.every( ( m ) => ! m.recorded && m.used === undefined ) ).toBe(
			true
		);
		expect( warn.mock.calls ).toEqual( [
			[ 'usage_breakdown: counter read failed' ],
		] );
	} );

	it( '/dev/set-usage and /dev/reset-usage write the counter, not KV', async () => {
		const env = await makeCounterEnv();
		const put = vi.spyOn( env.USAGE_KV, 'put' );

		await worker.fetch(
			devPost( '/dev/set-usage', JSON.stringify( { usage: 100 } ) ),
			env,
			makeCtx().ctx
		);
		expect( ( await readUsage( env, TOKEN ) ).total ).toBe( 100 );

		await worker.fetch( devPost( '/dev/reset-usage', '{}' ), env, makeCtx().ctx );
		expect( ( await readUsage( env, TOKEN ) ).total ).toBe( 0 );
		expect( put ).not.toHaveBeenCalled();
	} );
} );
