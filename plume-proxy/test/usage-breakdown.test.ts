/// <reference types="@cloudflare/workers-types" />

import { describe, it, expect, vi, afterEach } from 'vitest';
import worker from '../src/index';
import {
	BREAKDOWN_HISTORY_MONTHS,
	VALID_FEATURES,
	breakdownExpiration,
	breakdownKey,
	countsAsAction,
	monthKeyFor,
	parseStoredBreakdown,
	recentMonthKeys,
	recordUsageBreakdown,
} from '../src/usageBreakdown';
import { makeEnv } from './helpers/kv-mock';
import { currentMonthKey } from './helpers/month';
import {
	GENERATOR_CREDITS,
	IMAGE_CREDITS,
	SEO_CREDITS,
	rawChatCreditUnits,
} from '../src/credits';
import type { Env, SiteRecord } from '../src/types';

afterEach( () => {
	vi.useRealTimers();
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
} );

const TOKEN_A =
	'aaaa000000000000000000000000000000000000000000000000000000000001';
const TOKEN_B =
	'bbbb000000000000000000000000000000000000000000000000000000000002';

function makeCtx(): { ctx: ExecutionContext; waited: Promise< unknown >[] } {
	const waited: Promise< unknown >[] = [];
	const ctx = {
		waitUntil( promise: Promise< unknown > ) {
			waited.push( promise );
		},
		passThroughOnException() {},
		props: {},
	} as unknown as ExecutionContext;
	return { ctx, waited };
}

async function seedSite(
	env: Env,
	token: string,
	tier: SiteRecord[ 'tier' ] = 'free'
): Promise< void > {
	const record: SiteRecord = {
		site_url: `https://${ token.slice( 0, 4 ) }.example.com`,
		tier,
		created_at: Date.now(),
	};
	await env.USAGE_KV.put( `site:${ token }`, JSON.stringify( record ) );
}

function chatRequest(
	body: Record< string, unknown >,
	token = TOKEN_A
): Request {
	return new Request( 'https://worker.example.com/v1/chat', {
		method: 'POST',
		headers: {
			Authorization: `Bearer ${ token }`,
			'Content-Type': 'application/json',
		},
		body: JSON.stringify( body ),
	} );
}

function breakdownRequest(
	token: string | null = TOKEN_A,
	query = '',
	method = 'GET'
): Request {
	const headers: Record< string, string > = {};
	if ( token !== null ) {
		headers.Authorization = `Bearer ${ token }`;
	}
	return new Request(
		`https://worker.example.com/v1/usage-breakdown${ query }`,
		{ method, headers }
	);
}

function stubClaude( inputTokens = 10, outputTokens = 5 ): void {
	vi.stubGlobal(
		'fetch',
		vi.fn().mockImplementation(
			async () =>
				new Response(
					JSON.stringify( {
						content: [ { type: 'text', text: 'ok' } ],
						usage: {
							input_tokens: inputTokens,
							output_tokens: outputTokens,
						},
					} ),
					{ status: 200 }
				)
		)
	);
}

const USER_TURN = [ { role: 'user', content: 'Hello' } ];

function featureBody(
	feature: string,
	messages: unknown[] = USER_TURN
): Record< string, unknown > {
	return { messages, provider: 'claude', feature };
}

async function storedBreakdown(
	env: Env,
	token = TOKEN_A,
	month = currentMonthKey()
): Promise< unknown > {
	const raw = ( await env.USAGE_KV.get( breakdownKey( token, month ) ) ) as
		| string
		| null;
	return raw === null ? null : JSON.parse( raw );
}

async function fetchWithCtx( env: Env, request: Request ): Promise< Response > {
	const { ctx, waited } = makeCtx();
	const response = await worker.fetch( request, env, ctx );
	await Promise.all( waited );
	return response;
}

// ── Pure helpers ─────────────────────────────────────────────────────────────

describe( 'usageBreakdown helpers', () => {
	it( 'VALID_FEATURES is pinned (mirrored by UsageBreakdown::FEATURES in PHP)', () => {
		expect( VALID_FEATURES ).toEqual( [ 'chat', 'generator', 'seo', 'images' ] );
	} );

	it( 'breakdownKey() uses the usage-breakdown prefix', () => {
		expect( breakdownKey( 'tok', '2026-11' ) ).toBe(
			'usage-breakdown:tok:2026-11'
		);
	} );

	it( 'monthKeyFor() matches the primary key month', () => {
		expect( monthKeyFor( new Date() ) ).toBe( currentMonthKey() );
	} );

	it( 'recentMonthKeys() returns the current and two previous months, newest first', () => {
		expect( BREAKDOWN_HISTORY_MONTHS ).toBe( 3 );
		expect( recentMonthKeys( new Date( 2026, 6, 15 ) ) ).toEqual( [
			'2026-07',
			'2026-06',
			'2026-05',
		] );
		expect( recentMonthKeys( new Date( 2026, 0, 31 ) ) ).toEqual( [
			'2026-01',
			'2025-12',
			'2025-11',
		] );
		expect( recentMonthKeys( new Date( 2026, 1, 28 ) ) ).toEqual( [
			'2026-02',
			'2026-01',
			'2025-12',
		] );
	} );

	it( 'breakdownExpiration() is 00:00 UTC on the 1st of month+3', () => {
		expect( breakdownExpiration( '2026-11' ) ).toBe(
			Date.UTC( 2027, 1, 1 ) / 1000
		);
		expect( breakdownExpiration( '2026-12' ) ).toBe(
			Date.UTC( 2027, 2, 1 ) / 1000
		);
	} );

	it( 'parseStoredBreakdown() rejects missing, corrupt and unknown-version values', () => {
		expect( parseStoredBreakdown( null ) ).toBeNull();
		expect( parseStoredBreakdown( 'not json' ) ).toBeNull();
		expect( parseStoredBreakdown( '{"v":2,"features":{}}' ) ).toBeNull();
		expect( parseStoredBreakdown( '[]' ) ).toBeNull();
		expect( parseStoredBreakdown( '{"v":1,"features":[]}' ) ).toBeNull();
	} );

	it( 'parseStoredBreakdown() zeroes bad numbers and drops unknown features', () => {
		const raw = JSON.stringify( {
			v: 1,
			features: {
				chat: { credits: -4, actions: 'NaN' },
				seo: { credits: '7', actions: 2 },
				generator: { credits: 20, actions: 2 },
				unicorn: { credits: 99, actions: 99 },
			},
		} );
		expect( parseStoredBreakdown( raw ) ).toEqual( {
			v: 1,
			features: {
				chat: { credits: 0, actions: 0 },
				seo: { credits: 0, actions: 2 },
				generator: { credits: 20, actions: 2 },
			},
		} );
	} );

	it( 'countsAsAction(): every non-chat call is an action', () => {
		for ( const feature of [ 'generator', 'seo', 'images' ] as const ) {
			expect( countsAsAction( feature, [ { role: 'tool' } ] ) ).toBe( true );
		}
	} );

	it( 'countsAsAction(): a fresh chat user turn is an action, a continuation is not', () => {
		expect( countsAsAction( 'chat', USER_TURN ) ).toBe( true );
		expect( countsAsAction( 'chat', [] ) ).toBe( true );
		expect( countsAsAction( 'chat', undefined ) ).toBe( true );
		// OpenAI.
		expect(
			countsAsAction( 'chat', [
				...USER_TURN,
				{ role: 'tool', tool_call_id: 'c1', content: '{}' },
			] )
		).toBe( false );
		// Claude.
		expect(
			countsAsAction( 'chat', [
				...USER_TURN,
				{
					role: 'user',
					content: [ { type: 'tool_result', tool_use_id: 't1' } ],
				},
			] )
		).toBe( false );
		// Gemini.
		expect(
			countsAsAction( 'chat', [
				...USER_TURN,
				{ role: 'user', parts: [ { functionResponse: {} } ] },
			] )
		).toBe( false );
	} );
} );

// ── recordUsageBreakdown() ───────────────────────────────────────────────────

describe( 'recordUsageBreakdown()', () => {
	const month = '2026-11';

	it( 'creates the value on first write and accumulates after', async () => {
		const env = makeEnv();
		await recordUsageBreakdown( env, TOKEN_A, month, 'chat', 3, true );
		expect( await storedBreakdown( env, TOKEN_A, month ) ).toEqual( {
			v: 1,
			features: { chat: { credits: 3, actions: 1 } },
		} );

		await recordUsageBreakdown( env, TOKEN_A, month, 'chat', 2, true );
		await recordUsageBreakdown( env, TOKEN_A, month, 'seo', 1, true );
		expect( await storedBreakdown( env, TOKEN_A, month ) ).toEqual( {
			v: 1,
			features: {
				chat: { credits: 5, actions: 2 },
				seo: { credits: 1, actions: 1 },
			},
		} );
	} );

	it( 'a zero-credit call still adds an action; a continuation adds credits only', async () => {
		const env = makeEnv();
		await recordUsageBreakdown( env, TOKEN_A, month, 'chat', 0, true );
		await recordUsageBreakdown( env, TOKEN_A, month, 'chat', 4, false );
		expect( await storedBreakdown( env, TOKEN_A, month ) ).toEqual( {
			v: 1,
			features: { chat: { credits: 4, actions: 1 } },
		} );
	} );

	it( 'skips the KV round trip for a zero-credit continuation', async () => {
		const env = makeEnv();
		const get = vi.spyOn( env.USAGE_KV, 'get' );
		const put = vi.spyOn( env.USAGE_KV, 'put' );
		await recordUsageBreakdown( env, TOKEN_A, month, 'chat', 0, false );
		expect( get ).not.toHaveBeenCalled();
		expect( put ).not.toHaveBeenCalled();
	} );

	it( 'overwrites a corrupt value', async () => {
		const env = makeEnv();
		await env.USAGE_KV.put( breakdownKey( TOKEN_A, month ), '{broken' );
		await recordUsageBreakdown( env, TOKEN_A, month, 'generator', 10, true );
		expect( await storedBreakdown( env, TOKEN_A, month ) ).toEqual( {
			v: 1,
			features: { generator: { credits: 10, actions: 1 } },
		} );
	} );

	it( 'puts with the absolute month+3 expiration', async () => {
		const env = makeEnv();
		const put = vi.spyOn( env.USAGE_KV, 'put' );
		await recordUsageBreakdown( env, TOKEN_A, month, 'seo', 1, true );
		expect( put ).toHaveBeenCalledWith(
			breakdownKey( TOKEN_A, month ),
			expect.any( String ),
			{ expiration: breakdownExpiration( month ) }
		);
	} );

	it.each( [ 'get', 'put' ] as const )(
		'resolves and logs without the token when KV %s rejects',
		async ( method ) => {
			const env = makeEnv();
			vi.spyOn( env.USAGE_KV, method ).mockRejectedValue(
				new Error( `boom ${ TOKEN_A }` )
			);
			const warn = vi
				.spyOn( console, 'warn' )
				.mockImplementation( () => {} );

			await expect(
				recordUsageBreakdown( env, TOKEN_A, month, 'chat', 1, true )
			).resolves.toBeUndefined();

			expect( warn ).toHaveBeenCalledTimes( 1 );
			expect( JSON.stringify( warn.mock.calls[ 0 ] ) ).not.toContain(
				TOKEN_A
			);
		}
	);
} );

// ── Write path through /v1/chat ──────────────────────────────────────────────

describe( '/v1/chat records the breakdown', () => {
	it( 'a successful chat call records credits_charged and one action', async () => {
		const env = makeEnv();
		await seedSite( env, TOKEN_A );
		stubClaude( 1500, 700 );

		const response = await fetchWithCtx(
			env,
			chatRequest( featureBody( 'chat' ) )
		);
		expect( response.status ).toBe( 200 );
		const json = ( await response.json() ) as { credits_charged: number };
		expect( json.credits_charged ).toBeGreaterThan( 0 );

		expect( await storedBreakdown( env ) ).toEqual( {
			v: 1,
			features: {
				chat: { credits: json.credits_charged, actions: 1 },
			},
		} );
	} );

	it( 'a tool-result continuation adds credits but no action', async () => {
		const env = makeEnv();
		await seedSite( env, TOKEN_A );
		stubClaude( 1500, 700 );

		await fetchWithCtx( env, chatRequest( featureBody( 'chat' ) ) );
		await fetchWithCtx(
			env,
			chatRequest(
				featureBody( 'chat', [
					...USER_TURN,
					{
						role: 'user',
						content: [ { type: 'tool_result', tool_use_id: 't1' } ],
					},
				] )
			)
		);

		const stored = ( await storedBreakdown( env ) ) as {
			features: { chat: { actions: number } };
		};
		expect( stored.features.chat.actions ).toBe( 1 );
	} );

	it.each( [
		[ 'generator', GENERATOR_CREDITS ],
		[ 'seo', SEO_CREDITS ],
		[ 'images', IMAGE_CREDITS ],
	] as const )(
		'%s records its flat credits with one action',
		async ( feature, credits ) => {
			const env = makeEnv();
			await seedSite( env, TOKEN_A, 'pro_managed' );
			stubClaude();

			const response = await fetchWithCtx(
				env,
				chatRequest( featureBody( feature ) )
			);
			expect( response.status ).toBe( 200 );
			expect( await storedBreakdown( env ) ).toEqual( {
				v: 1,
				features: { [ feature ]: { credits, actions: 1 } },
			} );
		}
	);

	it( 'writes nothing on 401, 403, 400, 429 or 503', async () => {
		const env = makeEnv();
		await seedSite( env, TOKEN_A );
		await seedSite( env, TOKEN_B, 'pro_byok' );
		const put = vi.spyOn( env.USAGE_KV, 'put' );
		vi.spyOn( console, 'error' ).mockImplementation( () => {} );
		stubClaude();

		// 401: unknown token.
		expect(
			( await fetchWithCtx( env, chatRequest( featureBody( 'chat' ), 'nope' ) ) )
				.status
		).toBe( 401 );
		// 403: BYOK.
		expect(
			( await fetchWithCtx( env, chatRequest( featureBody( 'chat' ), TOKEN_B ) ) )
				.status
		).toBe( 403 );
		// 400: bad feature.
		expect(
			( await fetchWithCtx( env, chatRequest( featureBody( 'unicorn' ) ) ) )
				.status
		).toBe( 400 );
		// 503: upstream error.
		vi.stubGlobal(
			'fetch',
			vi.fn().mockResolvedValue( new Response( '{}', { status: 502 } ) )
		);
		expect(
			( await fetchWithCtx( env, chatRequest( featureBody( 'chat' ) ) ) )
				.status
		).toBe( 503 );
		// 429: at the limit.
		await env.USAGE_KV.put( `usage:${ TOKEN_A }:${ currentMonthKey() }`, '100' );
		stubClaude();
		expect(
			( await fetchWithCtx( env, chatRequest( featureBody( 'chat' ) ) ) )
				.status
		).toBe( 429 );

		const breakdownPuts = put.mock.calls.filter( ( [ key ] ) =>
			String( key ).startsWith( 'usage-breakdown:' )
		);
		expect( breakdownPuts ).toHaveLength( 0 );
	} );

	it( 'keeps the primary key a plain float that the rate check reads alone', async () => {
		const env = makeEnv();
		await seedSite( env, TOKEN_A );

		const reads: string[] = [];
		let upstreamCalled = false;
		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation( async () => {
				upstreamCalled = true;
				return new Response(
					JSON.stringify( {
						content: [ { type: 'text', text: 'ok' } ],
						usage: { input_tokens: 333, output_tokens: 0 },
					} ),
					{ status: 200 }
				);
			} )
		);
		const realGet = env.USAGE_KV.get.bind( env.USAGE_KV );
		env.USAGE_KV.get = ( async ( key: string, opts?: unknown ) => {
			if ( ! upstreamCalled ) {
				reads.push( key );
			}
			return realGet( key, opts as never );
		} ) as KVNamespace[ 'get' ];

		await fetchWithCtx( env, chatRequest( featureBody( 'chat' ) ) );
		upstreamCalled = false;
		await fetchWithCtx( env, chatRequest( featureBody( 'chat' ) ) );

		expect( reads ).toContain( `usage:${ TOKEN_A }:${ currentMonthKey() }` );
		expect(
			reads.some( ( key ) => key.startsWith( 'usage-breakdown:' ) )
		).toBe( false );

		// Exactly the float string updateUsage() has always written for these calls.
		const raw = rawChatCreditUnits( 333, 0, 1 );
		expect(
			await env.USAGE_KV.get( `usage:${ TOKEN_A }:${ currentMonthKey() }` )
		).toBe( String( raw + raw ) );
	} );

	it( 'a failing breakdown write leaves the response unchanged', async () => {
		const plain = makeEnv();
		const failing = makeEnv();
		await seedSite( plain, TOKEN_A );
		await seedSite( failing, TOKEN_A );
		const realPut = failing.USAGE_KV.put.bind( failing.USAGE_KV );
		failing.USAGE_KV.put = ( async ( key: string, ...rest: unknown[] ) => {
			if ( key.startsWith( 'usage-breakdown:' ) ) {
				throw new Error( 'kv down' );
			}
			return realPut( key, ...( rest as [ string ] ) );
		} ) as KVNamespace[ 'put' ];
		vi.spyOn( console, 'warn' ).mockImplementation( () => {} );
		stubClaude( 1500, 700 );

		const a = await fetchWithCtx( plain, chatRequest( featureBody( 'chat' ) ) );
		const b = await fetchWithCtx(
			failing,
			chatRequest( featureBody( 'chat' ) )
		);
		expect( b.status ).toBe( 200 );
		expect( await b.json() ).toEqual( await a.json() );
		expect( await storedBreakdown( failing ) ).toBeNull();
	} );

	it( 'the breakdown credits sum to the rounded-up primary total', async () => {
		const env = makeEnv();
		await seedSite( env, TOKEN_A, 'pro_managed' );

		for ( const tokens of [ 333, 512, 1777 ] ) {
			stubClaude( tokens, 0 );
			await fetchWithCtx( env, chatRequest( featureBody( 'chat' ) ) );
		}
		stubClaude();
		await fetchWithCtx( env, chatRequest( featureBody( 'generator' ) ) );
		await fetchWithCtx( env, chatRequest( featureBody( 'seo' ) ) );

		const stored = ( await storedBreakdown( env ) ) as {
			features: Record< string, { credits: number } >;
		};
		const sum = Object.values( stored.features ).reduce(
			( total, tally ) => total + tally.credits,
			0
		);
		const primary = await env.USAGE_KV.get(
			`usage:${ TOKEN_A }:${ currentMonthKey() }`
		);
		expect( sum ).toBe( Math.ceil( Number( primary ) ) );
	} );

	it( 'still returns 200 when fetch() is called without ctx', async () => {
		const env = makeEnv();
		await seedSite( env, TOKEN_A );
		stubClaude();
		const response = await worker.fetch(
			chatRequest( featureBody( 'chat' ) ),
			env
		);
		expect( response.status ).toBe( 200 );
	} );
} );

// ── GET /v1/usage-breakdown ──────────────────────────────────────────────────

describe( 'GET /v1/usage-breakdown', () => {
	type Body = {
		months: Array< {
			month: string;
			recorded: boolean;
			features: Record< string, { credits: number; actions: number } >;
		} >;
	};

	const ZERO = { credits: 0, actions: 0 };
	const zeros = { chat: ZERO, generator: ZERO, seo: ZERO, images: ZERO };

	async function getBreakdown( env: Env, request: Request ): Promise< Body > {
		const response = await worker.fetch( request, env, makeCtx().ctx );
		expect( response.status ).toBe( 200 );
		return ( await response.json() ) as Body;
	}

	it( 'returns 401 for a missing or unknown token', async () => {
		const env = makeEnv();
		expect(
			( await worker.fetch( breakdownRequest( null ), env, makeCtx().ctx ) )
				.status
		).toBe( 401 );
		expect(
			( await worker.fetch( breakdownRequest( 'nope' ), env, makeCtx().ctx ) )
				.status
		).toBe( 401 );
	} );

	it( 'returns 405 for POST', async () => {
		const env = makeEnv();
		await seedSite( env, TOKEN_A );
		const response = await worker.fetch(
			breakdownRequest( TOKEN_A, '', 'POST' ),
			env,
			makeCtx().ctx
		);
		expect( response.status ).toBe( 405 );
	} );

	it( 'returns three dense months, newest first, with no total', async () => {
		vi.useFakeTimers( { toFake: [ 'Date' ] } );
		vi.setSystemTime( new Date( 2026, 0, 15, 12 ) );
		const env = makeEnv();
		await seedSite( env, TOKEN_A );
		await env.USAGE_KV.put(
			breakdownKey( TOKEN_A, '2026-01' ),
			JSON.stringify( {
				v: 1,
				features: { chat: { credits: 42, actions: 17 } },
			} )
		);
		await env.USAGE_KV.put(
			breakdownKey( TOKEN_A, '2025-12' ),
			JSON.stringify( {
				v: 1,
				features: { seo: { credits: 4, actions: 4 } },
			} )
		);

		const body = await getBreakdown( env, breakdownRequest() );
		expect( body ).toEqual( {
			months: [
				{
					month: '2026-01',
					recorded: true,
					features: { ...zeros, chat: { credits: 42, actions: 17 } },
				},
				{
					month: '2025-12',
					recorded: true,
					features: { ...zeros, seo: { credits: 4, actions: 4 } },
				},
				{ month: '2025-11', recorded: false, features: zeros },
			],
		} );
		for ( const month of body.months ) {
			expect( month ).not.toHaveProperty( 'total' );
		}
	} );

	it( 'never returns another site’s figures, whatever the query says', async () => {
		const env = makeEnv();
		const month = currentMonthKey();
		await seedSite( env, TOKEN_A );
		await seedSite( env, TOKEN_B );
		await env.USAGE_KV.put(
			breakdownKey( TOKEN_A, month ),
			JSON.stringify( { v: 1, features: { chat: { credits: 1, actions: 1 } } } )
		);
		await env.USAGE_KV.put(
			breakdownKey( TOKEN_B, month ),
			JSON.stringify( { v: 1, features: { chat: { credits: 9, actions: 9 } } } )
		);

		const a = await getBreakdown( env, breakdownRequest( TOKEN_A ) );
		const b = await getBreakdown( env, breakdownRequest( TOKEN_B ) );
		expect( a.months[ 0 ].features.chat ).toEqual( { credits: 1, actions: 1 } );
		expect( b.months[ 0 ].features.chat ).toEqual( { credits: 9, actions: 9 } );

		for ( const query of [
			`?token=${ TOKEN_B }`,
			`?site_token=${ TOKEN_B }`,
			`?month=${ month }&token=${ TOKEN_B }`,
		] ) {
			const viaQuery = await getBreakdown(
				env,
				breakdownRequest( TOKEN_A, query )
			);
			expect( viaQuery ).toEqual( a );
		}
	} );

	it( 'reports a corrupt value as unrecorded zeros', async () => {
		const env = makeEnv();
		await seedSite( env, TOKEN_A );
		await env.USAGE_KV.put(
			breakdownKey( TOKEN_A, currentMonthKey() ),
			'not json'
		);
		const body = await getBreakdown( env, breakdownRequest() );
		expect( body.months[ 0 ] ).toEqual( {
			month: currentMonthKey(),
			recorded: false,
			features: zeros,
		} );
	} );

	it( 'reports a failed read as unrecorded and logs without the token', async () => {
		const env = makeEnv();
		await seedSite( env, TOKEN_A );
		const realGet = env.USAGE_KV.get.bind( env.USAGE_KV );
		env.USAGE_KV.get = ( async ( key: string, opts?: unknown ) => {
			if ( key === breakdownKey( TOKEN_A, currentMonthKey() ) ) {
				throw new Error( `boom ${ key }` );
			}
			return realGet( key, opts as never );
		} ) as KVNamespace[ 'get' ];
		const warn = vi.spyOn( console, 'warn' ).mockImplementation( () => {} );

		const body = await getBreakdown( env, breakdownRequest() );
		expect( body.months ).toHaveLength( 3 );
		expect( body.months[ 0 ].recorded ).toBe( false );
		expect( warn ).toHaveBeenCalledTimes( 1 );
		expect( JSON.stringify( warn.mock.calls ) ).not.toContain( TOKEN_A );
	} );

	it( 'answers a pro_byok site with unrecorded months', async () => {
		const env = makeEnv();
		await seedSite( env, TOKEN_A, 'pro_byok' );
		const body = await getBreakdown( env, breakdownRequest() );
		expect( body.months.map( ( m ) => m.recorded ) ).toEqual( [
			false,
			false,
			false,
		] );
	} );
} );
