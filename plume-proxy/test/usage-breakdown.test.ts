/// <reference types="@cloudflare/workers-types" />

import { describe, it, expect, vi, afterEach } from 'vitest';
import worker from '../src/index';
import {
	BREAKDOWN_HISTORY_MONTHS,
	VALID_FEATURES,
	addToBreakdown,
	countsAsAction,
	monthKeyFor,
	parseUsageMetadata,
	recentMonthKeys,
	usageKey,
	type UsageMetadata,
} from '../src/usageBreakdown';
import { makeEnv } from './helpers/kv-mock';
import { currentMonthKey } from './helpers/month';
import {
	failCounterCharge,
	readUsage,
	seedUsage,
	spyCounterCharge,
} from './helpers/usage';
import { FREE_CLAUDE_WEIGHT } from './helpers/free-claude-weight';
import {
	GENERATOR_CREDITS,
	IMAGE_CREDITS,
	SEO_CREDITS,
	rawChatCreditUnits,
} from '../src/credits';
import { BLOB, DOUBLE } from '../src/metrics';
import { counterFor } from '../src/usageStore';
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

function makeCtx(): ExecutionContext {
	return {
		waitUntil() {},
		passThroughOnException() {},
		props: {},
	} as unknown as ExecutionContext;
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
const CONTINUATION = [
	...USER_TURN,
	{
		role: 'user',
		content: [ { type: 'tool_result', tool_use_id: 't1' } ],
	},
];

function featureBody(
	feature: string,
	messages: unknown[] = USER_TURN
): Record< string, unknown > {
	return { messages, provider: 'claude', feature };
}

function send( env: Env, request: Request ): Promise< Response > {
	return worker.fetch( request, env, makeCtx() );
}

function stored(
	env: Env,
	token = TOKEN_A,
	month = currentMonthKey()
) {
	return readUsage( env, token, month );
}

function spyKv( env: Env ) {
	const kv = env.USAGE_KV;
	return {
		get: vi.spyOn( kv, 'get' ),
		getWithMetadata: vi.spyOn( kv, 'getWithMetadata' ),
		put: vi.spyOn( kv, 'put' ),
		delete: vi.spyOn( kv, 'delete' ),
		list: vi.spyOn( kv, 'list' ),
	};
}

function opCounts( spies: ReturnType< typeof spyKv > ): Record< string, number > {
	return Object.fromEntries(
		Object.entries( spies ).map( ( [ op, spy ] ) => [
			op,
			spy.mock.calls.length,
		] )
	);
}

// site:, config:blocklist (authenticateRequest, read-only and edge-cached, #1034)
// and config:models. The counter holds the usage, so no usage key is read once
// the month has a row, and nothing is written.
const BILLED_CALL_OPS = {
	get: 3,
	getWithMetadata: 0,
	put: 0,
	delete: 0,
	list: 0,
};

// ── Pure helpers ─────────────────────────────────────────────────────────────

describe( 'usageBreakdown helpers', () => {
	it( 'VALID_FEATURES is pinned (UsageBreakdown::FEATURES in PHP, plus picture)', () => {
		expect( VALID_FEATURES ).toEqual( [
			'chat',
			'generator',
			'seo',
			'images',
			'picture',
		] );
	} );

	it( 'usageKey() is the key the counter copies a month from', () => {
		expect( usageKey( 'tok', '2026-11' ) ).toBe( 'usage:tok:2026-11' );
	} );

	it( 'monthKeyFor() matches the primary key month', () => {
		expect( monthKeyFor( new Date() ) ).toBe( currentMonthKey() );
	} );

	it( 'recentMonthKeys() returns the current and two previous months, newest first', () => {
		expect( BREAKDOWN_HISTORY_MONTHS ).toBe( 3 );
		expect( recentMonthKeys( new Date( Date.UTC( 2026, 6, 15 ) ) ) ).toEqual( [
			'2026-07',
			'2026-06',
			'2026-05',
		] );
		expect( recentMonthKeys( new Date( Date.UTC( 2026, 0, 31 ) ) ) ).toEqual( [
			'2026-01',
			'2025-12',
			'2025-11',
		] );
		expect( recentMonthKeys( new Date( Date.UTC( 2026, 1, 28 ) ) ) ).toEqual( [
			'2026-02',
			'2026-01',
			'2025-12',
		] );
	} );

	describe( 'month keys use UTC whatever the host time zone (#1108)', () => {
		const originalTz = process.env.TZ;

		afterEach( () => {
			if ( originalTz === undefined ) {
				delete process.env.TZ;
			} else {
				process.env.TZ = originalTz;
			}
		} );

		it( 'monthKeyFor() reads the UTC month, not the local one', () => {
			// 23:59 UTC on 30 November is already 1 December in Auckland.
			process.env.TZ = 'Pacific/Auckland';
			const lateNovemberUtc = new Date( Date.UTC( 2026, 10, 30, 23, 59 ) );
			expect( lateNovemberUtc.getMonth() ).toBe( 11 );
			expect( monthKeyFor( lateNovemberUtc ) ).toBe( '2026-11' );
		} );

		it( 'recentMonthKeys() crosses a year boundary in UTC', () => {
			// Midday UTC on 31 December is already 1 January 2026 in Auckland.
			process.env.TZ = 'Pacific/Auckland';
			const newYearsEveUtc = new Date( Date.UTC( 2025, 11, 31, 12 ) );
			expect( newYearsEveUtc.getFullYear() ).toBe( 2026 );
			expect( recentMonthKeys( newYearsEveUtc ) ).toEqual( [
				'2025-12',
				'2025-11',
				'2025-10',
			] );
			expect(
				recentMonthKeys( new Date( Date.UTC( 2026, 0, 1, 0, 30 ) ) )
			).toEqual( [ '2026-01', '2025-12', '2025-11' ] );
		} );

		it( 'the allowance check and the write use the UTC month key', async () => {
			process.env.TZ = 'Pacific/Auckland';
			vi.useFakeTimers( { toFake: [ 'Date' ] } );
			vi.setSystemTime( new Date( Date.UTC( 2026, 10, 30, 23, 59 ) ) );

			// The local (Auckland) month key is ignored by the rate check.
			const env = makeEnv();
			await seedSite( env, TOKEN_A );
			await seedUsage( env, TOKEN_A, 100, '2026-12' );
			stubClaude( 1500, 700 );
			expect(
				( await send( env, chatRequest( featureBody( 'chat' ) ) ) ).status
			).toBe( 200 );
			expect( ( await stored( env, TOKEN_A, '2026-11' ) ).total ).toBe(
				rawChatCreditUnits( 1500, 700, FREE_CLAUDE_WEIGHT )
			);
			expect( ( await stored( env, TOKEN_A, '2026-12' ) ).total ).toBe(
				100
			);

			// The UTC month key at the limit is enforced.
			const limited = makeEnv();
			await seedSite( limited, TOKEN_A );
			await seedUsage( limited, TOKEN_A, 100, '2026-11' );
			expect(
				( await send( limited, chatRequest( featureBody( 'chat' ) ) ) ).status
			).toBe( 429 );
		} );
	} );

	it( 'parseUsageMetadata() rejects missing, malformed and unknown-version metadata', () => {
		expect( parseUsageMetadata( null ) ).toBeNull();
		expect( parseUsageMetadata( undefined ) ).toBeNull();
		expect( parseUsageMetadata( [] ) ).toBeNull();
		expect( parseUsageMetadata( '{"v":1,"features":{}}' ) ).toBeNull();
		expect( parseUsageMetadata( { v: 2, features: {} } ) ).toBeNull();
		expect( parseUsageMetadata( { v: 1, features: [] } ) ).toBeNull();
		expect( parseUsageMetadata( { v: 1, features: 'chat' } ) ).toBeNull();
	} );

	it( 'parseUsageMetadata() zeroes bad numbers, floors fractions and drops unknown features', () => {
		expect(
			parseUsageMetadata( {
				v: 1,
				features: {
					chat: { credits: -4, actions: Number.NaN },
					seo: { credits: '7', actions: 2.9 },
					generator: { credits: 20, actions: 2 },
					unicorn: { credits: 99, actions: 99 },
				},
			} )
		).toEqual( {
			v: 1,
			features: {
				chat: { credits: 0, actions: 0 },
				seo: { credits: 0, actions: 2 },
				generator: { credits: 20, actions: 2 },
			},
		} );
	} );

	it( 'addToBreakdown() starts, accumulates and does not mutate its input', () => {
		const first = addToBreakdown( null, {
			feature: 'chat',
			creditsCharged: 3,
			isAction: true,
		} );
		expect( first ).toEqual( {
			v: 1,
			features: { chat: { credits: 3, actions: 1 } },
		} );

		const second = addToBreakdown( first, {
			feature: 'chat',
			creditsCharged: 2,
			isAction: false,
		} );
		const third = addToBreakdown( second, {
			feature: 'seo',
			creditsCharged: 1,
			isAction: true,
		} );
		expect( third ).toEqual( {
			v: 1,
			features: {
				chat: { credits: 5, actions: 1 },
				seo: { credits: 1, actions: 1 },
			},
		} );
		expect( first ).toEqual( {
			v: 1,
			features: { chat: { credits: 3, actions: 1 } },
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
		expect( countsAsAction( 'chat', CONTINUATION ) ).toBe( false );
	} );
} );

// ── KV operation budget (Workers Free plan) ──────────────────────────────────

/** A site whose counter already has this month's row. */
async function warmSite(
	env: Env,
	tier: SiteRecord[ 'tier' ] = 'free',
	total = 0
): Promise< void > {
	await seedSite( env, TOKEN_A, tier );
	await seedUsage( env, TOKEN_A, total );
}

describe( 'KV operation budget', () => {
	it( 'a billed chat call reads three keys and writes none', async () => {
		const env = makeEnv();
		await warmSite( env );
		stubClaude( 1500, 700 );
		const spies = spyKv( env );

		expect( ( await send( env, chatRequest( featureBody( 'chat' ) ) ) ).status ).toBe( 200 );
		expect( opCounts( spies ) ).toEqual( BILLED_CALL_OPS );
	} );

	it( 'a second billed call reads only the site record and charges the same', async () => {
		const env = makeEnv();
		await warmSite( env );
		stubClaude( 1500, 700 );
		const first = await ( await send( env, chatRequest( featureBody( 'chat' ) ) ) ).json() as { credits_used: number };
		const before = first.credits_used;
		const spies = spyKv( env );

		const second = await ( await send( env, chatRequest( featureBody( 'chat' ) ) ) ).json() as { credits_used: number; credits_charged: number };

		expect( second.credits_used ).toBe( before + second.credits_charged );
		expect( opCounts( spies ) ).toEqual( { ...BILLED_CALL_OPS, get: 1 } );
	} );

	it( 'the first call of a month adds one read, to copy the KV total in', async () => {
		const env = makeEnv();
		await seedSite( env, TOKEN_A );
		stubClaude( 1500, 700 );
		const spies = spyKv( env );

		expect( ( await send( env, chatRequest( featureBody( 'chat' ) ) ) ).status ).toBe( 200 );
		expect( opCounts( spies ) ).toEqual( {
			...BILLED_CALL_OPS,
			getWithMetadata: 1,
		} );
	} );

	it( 'a zero-credit tool continuation costs the same (no skip, no extra op)', async () => {
		const env = makeEnv();
		await warmSite( env, 'free', 0.5 );
		stubClaude( 1, 0 );
		const spies = spyKv( env );

		const response = await send(
			env,
			chatRequest( featureBody( 'chat', CONTINUATION ) )
		);
		expect( response.status ).toBe( 200 );
		expect(
			( ( await response.json() ) as { credits_charged: number } )
				.credits_charged
		).toBe( 0 );
		expect( opCounts( spies ) ).toEqual( BILLED_CALL_OPS );
	} );

	it.each( [ 'generator', 'seo', 'images' ] )(
		'a billed %s call costs the same',
		async ( feature ) => {
			const env = makeEnv();
			await warmSite( env, 'pro_managed' );
			stubClaude();
			const spies = spyKv( env );

			expect(
				( await send( env, chatRequest( featureBody( feature ) ) ) ).status
			).toBe( 200 );
			expect( opCounts( spies ) ).toEqual( BILLED_CALL_OPS );
		}
	);

	it( 'a 429 costs no writes, and no more reads than a billed call', async () => {
		const env = makeEnv();
		await warmSite( env, 'free', 100 );
		stubClaude();
		const spies = spyKv( env );

		expect( ( await send( env, chatRequest( featureBody( 'chat' ) ) ) ).status ).toBe( 429 );
		expect( opCounts( spies ) ).toEqual( BILLED_CALL_OPS );
	} );

	it( 'GET /v1/usage-breakdown costs 2 gets the first time and 1 after, plus one read per month not yet copied in', async () => {
		const env = makeEnv();
		await seedSite( env, TOKEN_A );
		const spies = spyKv( env );

		expect( ( await send( env, breakdownRequest() ) ).status ).toBe( 200 );
		expect( opCounts( spies ) ).toEqual( {
			...BILLED_CALL_OPS,
			get: 2,
			getWithMetadata: 3,
		} );

		// The blocklist is still kept from the first request, so only `site:` is read.
		vi.clearAllMocks();
		expect( ( await send( env, breakdownRequest() ) ).status ).toBe( 200 );
		expect( opCounts( spies ) ).toEqual( { ...BILLED_CALL_OPS, get: 1 } );
	} );
} );

// ── A failed usage write never fails the call (#1118) ───────────────────────

describe( 'a failed usage write still answers 200', () => {
	const SECRET = 'counter-error-detail-must-not-be-logged';

	function metricsEnv(): { env: Env; writeDataPoint: ReturnType< typeof vi.fn > } {
		const writeDataPoint = vi.fn();
		const env = makeEnv( {
			PLUME_METRICS: { writeDataPoint },
		} as unknown as Partial< Env > );
		return { env, writeDataPoint };
	}

	async function expectedBody(): Promise< unknown > {
		const env = makeEnv();
		await seedSite( env, TOKEN_A );
		return ( await send( env, chatRequest( featureBody( 'chat' ) ) ) ).json();
	}

	it( 'a rejected charge: content and credits_charged come back, logged by name only, no retry', async () => {
		stubClaude( 1500, 700 );
		const expected = await expectedBody();

		const { env, writeDataPoint } = metricsEnv();
		await warmSite( env );
		const spies = spyKv( env );
		const charge = failCounterCharge( env, new Error( SECRET ) );
		const error = vi.spyOn( console, 'error' ).mockImplementation( () => {} );

		const response = await send( env, chatRequest( featureBody( 'chat' ) ) );
		expect( response.status ).toBe( 200 );
		const body = ( await response.json() ) as {
			content: unknown;
			credits_charged: number;
		};
		// The site total was never saved, so it is left out (#1107 follow-up):
		// the plugin shows the latest report and would show a charge never saved.
		const { credits_used: _used, credits_month: _month, ...rest } =
			expected as Record< string, unknown >;
		expect( body ).toEqual( rest );
		expect( body ).not.toHaveProperty( 'credits_used' );
		expect( body ).not.toHaveProperty( 'credits_month' );
		expect( body.content ).toBeDefined();
		expect( body.credits_charged ).toBeGreaterThan( 0 );

		expect( error ).toHaveBeenCalledTimes( 1 );
		expect( error ).toHaveBeenCalledWith( 'usage: write failed', {
			name: 'Error',
		} );
		const logged = JSON.stringify( error.mock.calls );
		expect( logged ).not.toContain( SECRET );
		expect( logged ).not.toContain( TOKEN_A );
		expect( logged ).not.toContain( 'Hello' );

		expect( charge ).toHaveBeenCalledTimes( 1 );
		expect( opCounts( spies ) ).toEqual( BILLED_CALL_OPS );

		expect( writeDataPoint ).toHaveBeenCalledTimes( 1 );
		const point = writeDataPoint.mock.calls[ 0 ][ 0 ] as {
			blobs: string[];
			doubles: number[];
		};
		expect( point.blobs[ BLOB.ERROR_CODE ] ).toBe( 'usage_write_failed' );
		expect( point.blobs[ BLOB.OUTCOME ] ).toBe( 'ok' );
		expect( point.doubles[ DOUBLE.HTTP_STATUS ] ).toBe( 200 );
	} );

	it( 'a normal billed call records no error code and keeps the op budget', async () => {
		const { env, writeDataPoint } = metricsEnv();
		await warmSite( env );
		stubClaude( 1500, 700 );
		const spies = spyKv( env );

		expect( ( await send( env, chatRequest( featureBody( 'chat' ) ) ) ).status ).toBe( 200 );
		expect( opCounts( spies ) ).toEqual( BILLED_CALL_OPS );
		const point = writeDataPoint.mock.calls[ 0 ][ 0 ] as { blobs: string[] };
		expect( point.blobs[ BLOB.ERROR_CODE ] ).toBe( '' );
	} );
} );

// ── Month boundary ───────────────────────────────────────────────────────────

describe( 'a call straddling the month boundary', () => {
	it( 'is charged to the month it ends in, and the reply keeps the month that was read', async () => {
		// UTC dates, because getCurrentMonth() uses UTC getters (#1108).
		const before = new Date( Date.UTC( 2026, 10, 30, 23, 59, 59, 900 ) );
		const after = new Date( Date.UTC( 2026, 11, 1, 0, 0, 0, 100 ) );
		vi.useFakeTimers( { toFake: [ 'Date' ] } );
		vi.setSystemTime( before );

		const env = makeEnv();
		await seedSite( env, TOKEN_A );
		// The clock ticks past midnight during the provider call.
		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation( async () => {
				vi.setSystemTime( after );
				return new Response(
					JSON.stringify( {
						content: [ { type: 'text', text: 'ok' } ],
						usage: { input_tokens: 1500, output_tokens: 700 },
					} ),
					{ status: 200 }
				);
			} )
		);

		const response = await send( env, chatRequest( featureBody( 'chat' ) ) );

		expect( response.status ).toBe( 200 );
		expect( await response.json() ).toMatchObject( {
			credits_month: monthKeyFor( before ),
		} );
		expect( ( await stored( env, TOKEN_A, monthKeyFor( after ) ) ).total ).toBe(
			rawChatCreditUnits( 1500, 700, FREE_CLAUDE_WEIGHT )
		);
		expect( ( await stored( env, TOKEN_A, monthKeyFor( before ) ) ).total ).toBe( 0 );
	} );
} );

// ── The limit boundary ───────────────────────────────────────────────────────

describe( 'the monthly limit boundary', () => {
	const cases: Array< [ SiteRecord[ 'tier' ], number ] > = [
		[ 'free', 100 ],
		[ 'pro_managed', 500 ],
	];

	for ( const [ tier, limit ] of cases ) {
		it.each( [ 0, 0.5, limit - 1, limit - 0.0001, limit, limit + 0.5 ] )(
			`${ tier }: used = %s`,
			async ( used ) => {
				const env = makeEnv();
				await seedSite( env, TOKEN_A, tier );
				await seedUsage( env, TOKEN_A, used );
				stubClaude( 1500, 700 );

				const response = await send( env, chatRequest( featureBody( 'chat' ) ) );

				if ( used >= limit ) {
					expect( response.status ).toBe( 429 );
					expect( await response.json() ).toMatchObject( {
						used: Math.ceil( used ),
						limit,
					} );
				} else {
					expect( response.status ).toBe( 200 );
				}
			}
		);
	}
} );

// ── Accumulation through /v1/chat ────────────────────────────────────────────

describe( '/v1/chat records the breakdown', () => {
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

			expect(
				( await send( env, chatRequest( featureBody( feature ) ) ) ).status
			).toBe( 200 );
			expect( ( await stored( env ) ).breakdown ).toEqual( {
				v: 1,
				features: { [ feature ]: { credits, actions: 1 } },
			} );
		}
	);

	it( 'a zero-credit fresh turn adds an action; a continuation adds credits only', async () => {
		const env = makeEnv();
		await warmSite( env, 'free', 0.5 );

		stubClaude( 1, 0 );
		const zero = ( await (
			await send( env, chatRequest( featureBody( 'chat' ) ) )
		).json() ) as { credits_charged: number };
		expect( zero.credits_charged ).toBe( 0 );

		stubClaude( 1500, 700 );
		const continued = ( await (
			await send( env, chatRequest( featureBody( 'chat', CONTINUATION ) ) )
		).json() ) as { credits_charged: number };
		expect( continued.credits_charged ).toBeGreaterThan( 0 );

		expect( ( await stored( env ) ).breakdown ).toEqual( {
			v: 1,
			features: {
				chat: { credits: continued.credits_charged, actions: 1 },
			},
		} );
	} );

	it( 'mixed calls accumulate, and in a fresh month the credits sum to the rounded-up total', async () => {
		const env = makeEnv();
		await seedSite( env, TOKEN_A, 'pro_managed' );

		let chatCredits = 0;
		for ( const tokens of [ 333, 512, 1777 ] ) {
			stubClaude( tokens, 0 );
			const json = ( await (
				await send( env, chatRequest( featureBody( 'chat' ) ) )
			).json() ) as { credits_charged: number };
			chatCredits += json.credits_charged;
		}
		stubClaude();
		await send( env, chatRequest( featureBody( 'generator' ) ) );
		await send( env, chatRequest( featureBody( 'seo' ) ) );
		await send( env, chatRequest( featureBody( 'seo' ) ) );

		const { total, breakdown } = await stored( env );
		expect( breakdown ).toEqual( {
			v: 1,
			features: {
				chat: { credits: chatCredits, actions: 3 },
				generator: { credits: GENERATOR_CREDITS, actions: 1 },
				seo: { credits: 2 * SEO_CREDITS, actions: 2 },
			},
		} );
		const sum = Object.values( breakdown!.features ).reduce(
			( acc, tally ) => acc + ( tally?.credits ?? 0 ),
			0
		);
		expect( sum ).toBe( Math.ceil( total ) );
	} );

	it( 'counts nothing on 401, 403, 400, 413, 429 or 503', async () => {
		const env = makeEnv();
		await seedSite( env, TOKEN_A );
		await seedSite( env, TOKEN_B, 'pro_byok' );
		const put = vi.spyOn( env.USAGE_KV, 'put' );
		const charge = spyCounterCharge( env );
		vi.spyOn( console, 'error' ).mockImplementation( () => {} );
		stubClaude();

		// 401: unknown token.
		expect(
			( await send( env, chatRequest( featureBody( 'chat' ), 'nope' ) ) ).status
		).toBe( 401 );
		// 403: BYOK.
		expect(
			( await send( env, chatRequest( featureBody( 'chat' ), TOKEN_B ) ) ).status
		).toBe( 403 );
		// 400: bad feature.
		expect(
			( await send( env, chatRequest( featureBody( 'unicorn' ) ) ) ).status
		).toBe( 400 );
		// 413: body over 1 MB.
		expect(
			(
				await send(
					env,
					chatRequest(
						featureBody( 'chat', [
							{ role: 'user', content: 'x'.repeat( 1_048_577 ) },
						] )
					)
				)
			).status
		).toBe( 413 );
		// 503: upstream error.
		vi.stubGlobal(
			'fetch',
			vi.fn().mockResolvedValue( new Response( '{}', { status: 502 } ) )
		);
		expect(
			( await send( env, chatRequest( featureBody( 'chat' ) ) ) ).status
		).toBe( 503 );
		expect( ( await stored( env ) ).total ).toBe( 0 );

		// 429: at the limit.
		await seedUsage( env, TOKEN_A, 100 );
		stubClaude();
		expect(
			( await send( env, chatRequest( featureBody( 'chat' ) ) ) ).status
		).toBe( 429 );
		expect( ( await stored( env ) ).total ).toBe( 100 );

		expect( charge ).not.toHaveBeenCalled();
		expect( put ).not.toHaveBeenCalled();
	} );
} );

// ── GET /v1/usage-breakdown ──────────────────────────────────────────────────

describe( 'GET /v1/usage-breakdown', () => {
	type Body = {
		months: Array< {
			month: string;
			recorded: boolean;
			used?: number;
			features: Record< string, { credits: number; actions: number } >;
		} >;
	};

	const ZERO = { credits: 0, actions: 0 };
	const zeros = {
		chat: ZERO,
		generator: ZERO,
		seo: ZERO,
		images: ZERO,
		picture: ZERO,
	};

	async function getBreakdown( env: Env, request: Request ): Promise< Body > {
		const response = await send( env, request );
		expect( response.status ).toBe( 200 );
		return ( await response.json() ) as Body;
	}

	async function chargeUsage(
		env: Env,
		token: string,
		month: string,
		feature: 'chat' | 'seo',
		raw: number
	): Promise< void > {
		await counterFor( env, token ).charge( token, month, raw, {
			feature,
			isAction: true,
		} );
	}

	it( 'returns 401 for a missing or unknown token', async () => {
		const env = makeEnv();
		expect( ( await send( env, breakdownRequest( null ) ) ).status ).toBe( 401 );
		expect( ( await send( env, breakdownRequest( 'nope' ) ) ).status ).toBe( 401 );
	} );

	it( 'returns 405 for POST', async () => {
		const env = makeEnv();
		await seedSite( env, TOKEN_A );
		expect(
			( await send( env, breakdownRequest( TOKEN_A, '', 'POST' ) ) ).status
		).toBe( 405 );
	} );

	it( 'returns three dense months, newest first, with no total', async () => {
		vi.useFakeTimers( { toFake: [ 'Date' ] } );
		vi.setSystemTime( new Date( Date.UTC( 2026, 0, 15, 12 ) ) );
		const env = makeEnv();
		await seedSite( env, TOKEN_A );
		await chargeUsage( env, TOKEN_A, '2026-01', 'chat', 1.5 );
		await chargeUsage( env, TOKEN_A, '2025-12', 'seo', 4 );

		const body = await getBreakdown( env, breakdownRequest() );
		expect( body ).toEqual( {
			months: [
				{
					month: '2026-01',
					recorded: true,
					// #1107: ceil of the 1.5 running total; current month only.
					used: 2,
					features: { ...zeros, chat: { credits: 2, actions: 1 } },
				},
				{
					month: '2025-12',
					recorded: true,
					features: { ...zeros, seo: { credits: 4, actions: 1 } },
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
		await chargeUsage( env, TOKEN_A, month, 'chat', 1 );
		await chargeUsage( env, TOKEN_B, month, 'chat', 9 );

		const a = await getBreakdown( env, breakdownRequest( TOKEN_A ) );
		const b = await getBreakdown( env, breakdownRequest( TOKEN_B ) );
		expect( a.months[ 0 ].features.chat ).toEqual( { credits: 1, actions: 1 } );
		expect( b.months[ 0 ].features.chat ).toEqual( { credits: 9, actions: 1 } );

		for ( const query of [
			`?token=${ TOKEN_B }`,
			`?site_token=${ TOKEN_B }`,
			`?month=${ month }&token=${ TOKEN_B }`,
		] ) {
			expect(
				await getBreakdown( env, breakdownRequest( TOKEN_A, query ) )
			).toEqual( a );
		}
	} );

	it( 'reports a legacy value without metadata as unrecorded zeros', async () => {
		const env = makeEnv();
		await seedSite( env, TOKEN_A );
		await env.USAGE_KV.put( usageKey( TOKEN_A, currentMonthKey() ), '42.5' );
		const body = await getBreakdown( env, breakdownRequest() );
		expect( body.months[ 0 ] ).toEqual( {
			month: currentMonthKey(),
			recorded: false,
			// The running total is reported even without a breakdown.
			used: 43,
			features: zeros,
		} );
	} );

	it( 'reports malformed metadata as unrecorded zeros', async () => {
		const env = makeEnv();
		await seedSite( env, TOKEN_A );
		await env.USAGE_KV.put( usageKey( TOKEN_A, currentMonthKey() ), '1', {
			metadata: { v: 2, features: {} },
		} );
		const body = await getBreakdown( env, breakdownRequest() );
		expect( body.months[ 0 ].recorded ).toBe( false );
	} );

	it( '#1107: reports the current month’s rounded-up running total as used, and only for that month', async () => {
		const env = makeEnv();
		await seedSite( env, TOKEN_A );
		const [ current, previous ] = recentMonthKeys( new Date() );
		await seedUsage( env, TOKEN_A, 87.2, current );
		await seedUsage( env, TOKEN_A, 300, previous );

		const body = await getBreakdown( env, breakdownRequest() );
		expect( body.months[ 0 ].month ).toBe( current );
		expect( body.months[ 0 ].used ).toBe( 88 );
		expect( body.months[ 1 ] ).not.toHaveProperty( 'used' );
		expect( body.months[ 2 ] ).not.toHaveProperty( 'used' );
	} );

	it( '#1107: reports used 0 for a current month with no usage yet', async () => {
		const env = makeEnv();
		await seedSite( env, TOKEN_A );
		const body = await getBreakdown( env, breakdownRequest() );
		expect( body.months[ 0 ].used ).toBe( 0 );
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
