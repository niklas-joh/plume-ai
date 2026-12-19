/// <reference types="@cloudflare/workers-types" />

import { describe, it, expect, vi, afterEach } from 'vitest';
import { createHmac } from 'crypto';
import worker from '../src/index';
import { makeCounterNamespace } from './helpers/counter-mock';
import { makeEnv } from './helpers/kv-mock';
import { currentMonthKey } from './helpers/month';
import {
	freeClaudeTokensFor,
	rawFreeClaudeUnits,
} from './helpers/free-claude-weight';
import { MONTHLY_CREDIT_LIMITS } from '../src/credits';
import { usageKey } from '../src/usageBreakdown';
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

function makeCtx(): ExecutionContext {
	return {
		waitUntil() {},
		passThroughOnException() {},
		props: {},
	} as unknown as ExecutionContext;
}

async function makeCounterEnv(
	overrides: Partial< Env > = {},
	tier: SiteRecord[ 'tier' ] = 'free'
): Promise< Env > {
	const base = makeEnv( { DEV_ENDPOINTS_ENABLED: '1', ...overrides } );
	const env: Env = {
		...base,
		USAGE_COUNTER: makeCounterNamespace( base ),
		...overrides,
	};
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

function chat(): Request {
	return new Request( 'https://worker.example.com/v1/chat', {
		method: 'POST',
		headers: {
			Authorization: `Bearer ${ TOKEN }`,
			'Content-Type': 'application/json',
		},
		body: CHAT_BODY,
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

function counterOf( env: Env ) {
	const ns = env.USAGE_COUNTER!;
	return ns.get( ns.idFromName( TOKEN ) );
}

describe( 'chat with the Durable Object counter', () => {
	it( 'charges the counter and leaves the KV usage key alone', async () => {
		const env = await makeCounterEnv();
		stubClaude( freeClaudeTokensFor( 1.2 ) ); // 1.2 credits at the free Claude weight
		const put = vi.spyOn( env.USAGE_KV, 'put' );

		const response = await worker.fetch( chat(), env, makeCtx() );

		expect( response.status ).toBe( 200 );
		const json = ( await response.json() ) as Record< string, unknown >;
		expect( json.credits_charged ).toBe( 2 );
		expect( json.credits_used ).toBe( 2 );
		expect( json.credits_month ).toBe( MONTH );
		expect( await counterOf( env ).read( TOKEN, MONTH ) ).toBeCloseTo( 1.2 );
		expect( put ).not.toHaveBeenCalled();
		expect( await env.USAGE_KV.get( usageKey( TOKEN, MONTH ) ) ).toBeNull();
	} );

	it( 'charges every call in a burst, so the credits add up exactly', async () => {
		const env = await makeCounterEnv();
		stubClaude( 500 ); // 500 x the free weight / 2,000 credits each
		// A weight that is not exact in binary makes 40 * each differ from the
		// running sum in the last digits, so add one call at a time, the way the
		// counter does, and the comparison stays exact whatever the weight. A lost
		// call (a whole 0.5 credits at Sonnet 5.5's weight of 2.0) still shows.
		let expectedTotal = 0;
		for ( let i = 0; i < 40; i++ ) {
			expectedTotal += rawFreeClaudeUnits( 500 );
		}

		const responses = await Promise.all(
			Array.from( { length: 40 }, () => worker.fetch( chat(), env, makeCtx() ) )
		);
		const bodies = ( await Promise.all(
			responses.map( ( r ) => r.json() )
		) ) as Array< { credits_charged: number } >;

		const total = await counterOf( env ).read( TOKEN, MONTH );
		expect( total ).toBe( expectedTotal );
		// Whole credits billed telescope to the ceiling of the running total.
		expect(
			bodies.reduce( ( sum, b ) => sum + b.credits_charged, 0 )
		).toBe( Math.ceil( expectedTotal ) );
	} );

	it( 'carries on from the total KV already held before the switch', async () => {
		const env = await makeCounterEnv();
		await env.USAGE_KV.put( usageKey( TOKEN, MONTH ), '41.5' );
		stubClaude( freeClaudeTokensFor( 0.6 ) ); // 0.6 credits

		const response = await worker.fetch( chat(), env, makeCtx() );

		const json = ( await response.json() ) as Record< string, unknown >;
		// 41.5 + 0.6 = 42.1, which rounds up to 43 whole credits.
		expect( json.credits_used ).toBe( 43 );
		expect( json.credits_charged ).toBe( 1 );
	} );

	it( 'answers 429 once the counter has reached the limit, without calling the provider', async () => {
		const env = await makeCounterEnv();
		await counterOf( env ).setTotal( MONTH, MONTHLY_CREDIT_LIMITS.free );
		stubClaude();

		const response = await worker.fetch( chat(), env, makeCtx() );

		expect( response.status ).toBe( 429 );
		expect( await response.json() ).toMatchObject( {
			used: MONTHLY_CREDIT_LIMITS.free,
			limit: MONTHLY_CREDIT_LIMITS.free,
			credits_month: MONTH,
		} );
		expect( fetch ).not.toHaveBeenCalled();
	} );

	it( 'still answers 200 when the charge fails, and leaves the total out', async () => {
		const env = await makeCounterEnv();
		stubClaude();
		const ns = env.USAGE_COUNTER!;
		const real = ns.get.bind( ns );
		vi.spyOn( ns, 'get' ).mockImplementation( ( id ) => {
			const stub = real( id );
			return new Proxy( stub, {
				get: ( target, prop ) =>
					prop === 'charge'
						? () => Promise.reject( new Error( 'counter down' ) )
						: ( target as never )[ prop as never ],
			} );
		} );
		vi.spyOn( console, 'error' ).mockImplementation( () => {} );

		const response = await worker.fetch( chat(), env, makeCtx() );

		expect( response.status ).toBe( 200 );
		const json = ( await response.json() ) as Record< string, unknown >;
		expect( json.credits_charged ).toBe( 1 );
		expect( json ).not.toHaveProperty( 'credits_used' );
	} );

	it( 'fails the request, not open, when the pre-call read fails', async () => {
		const env = await makeCounterEnv();
		await env.USAGE_KV.put( usageKey( TOKEN, MONTH ), '99' );
		vi.spyOn( env.USAGE_KV, 'getWithMetadata' ).mockRejectedValue(
			new Error( 'KV unavailable' )
		);
		vi.spyOn( console, 'error' ).mockImplementation( () => {} );
		stubClaude();

		const response = await worker.fetch( chat(), env, makeCtx() );

		expect( response.status ).toBeGreaterThanOrEqual( 500 );
		expect( fetch ).not.toHaveBeenCalled();
	} );

	it( 'uses KV when USAGE_BACKEND is kv, even with the binding present', async () => {
		const env = await makeCounterEnv( { USAGE_BACKEND: 'kv' } );
		stubClaude( freeClaudeTokensFor( 1.2 ) );
		const get = vi.spyOn( env.USAGE_COUNTER!, 'get' );

		const response = await worker.fetch( chat(), env, makeCtx() );

		expect( response.status ).toBe( 200 );
		expect(
			Number( await env.USAGE_KV.get( usageKey( TOKEN, MONTH ) ) )
		).toBeCloseTo( 1.2 );
		expect( get ).not.toHaveBeenCalled();
	} );
} );

describe( 'other readers and writers with the Durable Object counter', () => {
	it( 'serves /v1/usage-breakdown from the counter', async () => {
		const env = await makeCounterEnv();
		stubClaude( freeClaudeTokensFor( 1.2 ) );
		await worker.fetch( chat(), env, makeCtx() );

		const response = await worker.fetch(
			authedGet( '/v1/usage-breakdown' ),
			env,
			makeCtx()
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
		vi.spyOn( console, 'warn' ).mockImplementation( () => {} );

		const response = await worker.fetch(
			authedGet( '/v1/usage-breakdown' ),
			env,
			makeCtx()
		);

		expect( response.status ).toBe( 200 );
		const { months } = ( await response.json() ) as {
			months: Array< { recorded: boolean; used?: number } >;
		};
		expect( months.every( ( m ) => ! m.recorded && m.used === undefined ) ).toBe(
			true
		);
	} );

	it( '/dev/set-usage and /dev/reset-usage write the counter, not KV', async () => {
		const env = await makeCounterEnv();
		const put = vi.spyOn( env.USAGE_KV, 'put' );

		await worker.fetch(
			devPost( '/dev/set-usage', JSON.stringify( { usage: 100 } ) ),
			env,
			makeCtx()
		);
		expect( await counterOf( env ).read( TOKEN, MONTH ) ).toBe( 100 );

		await worker.fetch( devPost( '/dev/reset-usage', '{}' ), env, makeCtx() );
		expect( await counterOf( env ).read( TOKEN, MONTH ) ).toBe( 0 );
		expect( put ).not.toHaveBeenCalled();
	} );
} );
