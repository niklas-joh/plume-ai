/// <reference types="@cloudflare/workers-types" />

import { describe, it, expect, vi } from 'vitest';
import { makeCounterNamespace } from './helpers/counter-mock';
import { makeEnv } from './helpers/kv-mock';
import { currentMonthKey } from './helpers/month';
import { recentMonthKeys, usageKey } from '../src/usageBreakdown';
import { getBackgroundLimits } from '../src/credits';
import { UNCHARGED_HOLD_MS } from '../src/flatFeatures';

const TOKEN =
	'cccc0000000000000000000000000000000000000000000000000000000000c1';
const MONTH = currentMonthKey();
const CHAT = { feature: 'chat', isAction: true } as const;

function setup() {
	const env = makeEnv();
	const counter = makeCounterNamespace( env );
	const stub = counter.get( counter.idFromName( TOKEN ) );
	return { env, stub };
}

describe( 'UsageCounter', () => {
	it( 'adds each call to the total and reports the whole credits it cost', async () => {
		const { stub } = setup();

		const first = await stub.charge( TOKEN, MONTH, 0.6, CHAT );
		const second = await stub.charge( TOKEN, MONTH, 0.6, CHAT );

		expect( first ).toEqual( {
			previousTotal: 0,
			total: 0.6,
			creditsCharged: 1,
		} );
		expect( second.previousTotal ).toBe( 0.6 );
		expect( second.total ).toBeCloseTo( 1.2 );
		expect( second.creditsCharged ).toBe( 1 );
		expect( await stub.read( TOKEN, MONTH ) ).toBeCloseTo( 1.2 );
	} );

	it( 'loses no increment when many calls finish together', async () => {
		const { stub } = setup();

		const results = await Promise.all(
			Array.from( { length: 50 }, () =>
				stub.charge( TOKEN, MONTH, 0.3, CHAT )
			)
		);

		const total = await stub.read( TOKEN, MONTH );
		expect( total ).toBeCloseTo( 15 );
		// Whole credits charged add up to the stored total, rounded up once.
		const charged = results.reduce(
			( sum, result ) => sum + result.creditsCharged,
			0
		);
		expect( charged ).toBe( Math.ceil( total ) );
		const [ { breakdown } ] = await stub.months( TOKEN, [ MONTH ] );
		expect( breakdown?.features.chat ).toEqual( {
			credits: charged,
			actions: 50,
		} );
	} );

	it( 'counts a tool continuation as credits but not as an action', async () => {
		const { stub } = setup();

		await stub.charge( TOKEN, MONTH, 1, CHAT );
		await stub.charge( TOKEN, MONTH, 1, { feature: 'chat', isAction: false } );

		const [ { breakdown } ] = await stub.months( TOKEN, [ MONTH ] );
		expect( breakdown?.features.chat ).toEqual( { credits: 2, actions: 1 } );
	} );

	describe( 'copying the legacy KV total', () => {
		it( 'starts from the KV total and breakdown, and never writes KV', async () => {
			const { env, stub } = setup();
			await env.USAGE_KV.put( usageKey( TOKEN, MONTH ), '12.5', {
				metadata: {
					v: 1,
					features: { chat: { credits: 13, actions: 4 } },
				},
			} );
			const put = vi.spyOn( env.USAGE_KV, 'put' );

			expect( await stub.read( TOKEN, MONTH ) ).toBe( 12.5 );
			const result = await stub.charge( TOKEN, MONTH, 0.6, CHAT );

			expect( result.previousTotal ).toBe( 12.5 );
			expect( result.creditsCharged ).toBe( 1 );
			const [ { breakdown } ] = await stub.months( TOKEN, [ MONTH ] );
			expect( breakdown?.features.chat ).toEqual( {
				credits: 14,
				actions: 5,
			} );
			expect( put ).not.toHaveBeenCalled();
		} );

		it( 'reads KV once for a month, however many calls arrive together', async () => {
			const { env, stub } = setup();
			await env.USAGE_KV.put( usageKey( TOKEN, MONTH ), '10' );
			const get = vi.spyOn( env.USAGE_KV, 'getWithMetadata' );

			await Promise.all(
				Array.from( { length: 20 }, () =>
					stub.charge( TOKEN, MONTH, 1, CHAT )
				)
			);

			expect( get ).toHaveBeenCalledTimes( 1 );
			expect( await stub.read( TOKEN, MONTH ) ).toBe( 30 );
		} );

		it( 'does not seed zero when KV cannot be read, so no fresh allowance', async () => {
			const { env, stub } = setup();
			await env.USAGE_KV.put( usageKey( TOKEN, MONTH ), '99' );
			const get = vi
				.spyOn( env.USAGE_KV, 'getWithMetadata' )
				.mockRejectedValueOnce( new Error( 'KV unavailable' ) );

			await expect( stub.read( TOKEN, MONTH ) ).rejects.toThrow();
			get.mockRestore();

			expect( await stub.read( TOKEN, MONTH ) ).toBe( 99 );
		} );

		it( 'fails only the caller whose KV read failed, not calls queued behind it', async () => {
			const { env, stub } = setup();
			await env.USAGE_KV.put( usageKey( TOKEN, MONTH ), '99' );
			vi.spyOn( env.USAGE_KV, 'getWithMetadata' ).mockRejectedValueOnce(
				new Error( 'KV unavailable' )
			);

			const results = await Promise.allSettled( [
				stub.read( TOKEN, MONTH ),
				stub.read( TOKEN, MONTH ),
			] );

			expect( results.map( ( r ) => r.status ) ).toEqual( [
				'rejected',
				'fulfilled',
			] );
			expect( results[ 1 ] ).toMatchObject( { value: 99 } );
		} );

		it( 'refuses a KV value that is not a number', async () => {
			const { env, stub } = setup();
			await env.USAGE_KV.put( usageKey( TOKEN, MONTH ), 'abc' );

			await expect( stub.read( TOKEN, MONTH ) ).rejects.toThrow(
				'usage_seed_invalid'
			);
		} );

		it( 'keeps each site in its own object', async () => {
			const env = makeEnv();
			const counter = makeCounterNamespace( env );
			const a = counter.get( counter.idFromName( 'site-a' ) );
			const b = counter.get( counter.idFromName( 'site-b' ) );

			await a.charge( 'site-a', MONTH, 5, CHAT );

			expect( await b.read( 'site-b', MONTH ) ).toBe( 0 );
		} );
	} );

	describe( 'months and housekeeping', () => {
		it( 'returns the months asked for in order, with breakdowns', async () => {
			const { stub } = setup();
			await stub.charge( TOKEN, MONTH, 2, CHAT );
			const keys = recentMonthKeys( new Date() );

			const months = await stub.months( TOKEN, keys );

			expect( months.map( ( m ) => m.month ) ).toEqual( keys );
			expect( months[ 0 ].total ).toBe( 2 );
			expect( months[ 0 ].breakdown?.features.chat?.credits ).toBe( 2 );
			expect( months[ 1 ] ).toMatchObject( { total: 0, breakdown: null } );
		} );

		it( 'setTotal replaces the total and clears the breakdown', async () => {
			const { stub } = setup();
			await stub.charge( TOKEN, MONTH, 2, CHAT );

			await stub.setTotal( MONTH, 100 );

			const [ stored ] = await stub.months( TOKEN, [ MONTH ] );
			expect( stored ).toMatchObject( { total: 100, breakdown: null } );
		} );

		it( 'drops months older than the breakdown window when it charges', async () => {
			const { stub } = setup();
			await stub.setTotal( '2020-01', 5 );

			await stub.charge( TOKEN, MONTH, 1, CHAT );

			// Gone: read again from (empty) KV rather than found at 5.
			expect( await stub.read( TOKEN, '2020-01' ) ).toBe( 0 );
		} );

		it( 'drops them on a new month even though the month already has an empty row', async () => {
			const { stub } = setup();
			await stub.setTotal( '2020-01', 5 );
			// The limit check reads the month first, which creates its row at 0.
			await stub.read( TOKEN, MONTH );

			await stub.charge( TOKEN, MONTH, 1, CHAT );

			expect( await stub.read( TOKEN, '2020-01' ) ).toBe( 0 );
		} );

		it( 'does not sweep again on later charges of the month', async () => {
			const { stub } = setup();
			await stub.charge( TOKEN, MONTH, 1, CHAT );
			await stub.setTotal( '2020-01', 5 );

			await stub.charge( TOKEN, MONTH, 1, CHAT );

			expect( await stub.read( TOKEN, '2020-01' ) ).toBe( 5 );
		} );

		it( 'keeps the three months of the history when a new month starts', async () => {
			const { stub } = setup();
			const [ current, previous, oldest ] = recentMonthKeys( new Date() );
			await stub.setTotal( oldest ?? MONTH, 7 );
			await stub.setTotal( previous ?? MONTH, 6 );

			await stub.charge( TOKEN, current ?? MONTH, 1, CHAT );

			expect( await stub.read( TOKEN, oldest ?? MONTH ) ).toBe( 7 );
			expect( await stub.read( TOKEN, previous ?? MONTH ) ).toBe( 6 );
		} );
	} );
} );

describe( 'UsageCounter background lane', () => {
	const limits = getBackgroundLimits( 'pro_managed' );

	it( 'charges the pool with the same maths as the interactive charge', async () => {
		const { stub } = setup();
		const first = await stub.backgroundCharge( MONTH, 'a', 'none', 0.6 );
		const second = await stub.backgroundCharge( MONTH, 'a', 'none', 0.6 );
		expect( first ).toEqual( { creditsCharged: 1, total: 0.6 } );
		expect( second.creditsCharged ).toBe( 1 );
		expect( second.total ).toBeCloseTo( 1.2 );
		const read = await stub.backgroundRead( MONTH, 'a' );
		expect( read.pool ).toBeCloseTo( 1.2 );
		expect( read.run ).toBeCloseTo( 1.2 );
		// The interactive total is a different row and stays untouched.
		expect( await stub.read( TOKEN, MONTH ) ).toBe( 0 );
	} );

	it( 'loses no increment over 50 concurrent charges', async () => {
		const { stub } = setup();
		const results = await Promise.all(
			Array.from( { length: 50 }, () =>
				stub.backgroundCharge( MONTH, 'a', 'none', 0.3 )
			)
		);
		const { pool, run } = await stub.backgroundRead( MONTH, 'a' );
		expect( pool ).toBeCloseTo( 15 );
		expect( run ).toBeCloseTo( 15 );
		expect( results.reduce( ( sum, r ) => sum + r.creditsCharged, 0 ) ).toBe(
			Math.ceil( pool )
		);
	} );

	it( 'lets one of 50 concurrent gates through', async () => {
		const { stub } = setup();
		const gates = await Promise.all(
			Array.from( { length: 50 }, () =>
				stub.backgroundOpen( MONTH, 'a', limits )
			)
		);
		expect( gates.filter( ( g ) => g.ok ) ).toHaveLength( 1 );
		expect( gates.filter( ( g ) => ! g.ok && g.code === 'background_busy' ) ).toHaveLength(
			49
		);
	} );

	it( 'release with a wrong token removes nothing, the right token clears the mark', async () => {
		const { stub } = setup();
		const gate = await stub.backgroundOpen( MONTH, 'a', limits );
		if ( ! gate.ok ) {
			throw new Error( 'expected a pass' );
		}
		await stub.backgroundRelease( 'not-the-token' );
		expect( ( await stub.backgroundRead( MONTH, 'a' ) ).inflight ).toBe( true );
		await stub.backgroundRelease( gate.token );
		expect( ( await stub.backgroundRead( MONTH, 'a' ) ).inflight ).toBe( false );
	} );

	it( 'charges a paid call even when its run row is missing, and without a mark', async () => {
		const { stub } = setup();
		const result = await stub.backgroundCharge( MONTH, 'never-opened', 'gone', 2 );
		expect( result.creditsCharged ).toBe( 2 );
		expect( await stub.backgroundRead( MONTH, 'never-opened' ) ).toMatchObject( {
			pool: 2,
			run: 2,
		} );
	} );

	it( 'opens and releases without leaving a run row behind', async () => {
		const { stub } = setup();
		const gate = await stub.backgroundOpen( MONTH, 'a', limits );
		if ( ! gate.ok ) {
			throw new Error( 'expected a pass' );
		}
		await stub.backgroundRelease( gate.token );
		expect( await stub.backgroundRead( MONTH, 'a' ) ).toEqual( {
			pool: 0,
			run: 0,
			runs: 0,
			inflight: false,
		} );
	} );

	it( 'refuses in the documented order', async () => {
		const { stub } = setup();
		await stub.backgroundCharge( MONTH, 'full', 'none', 240 );
		await stub.backgroundOpen( MONTH, 'x', { ...limits, monthlyCredits: 1000 } );
		const gate = await stub.backgroundOpen( MONTH, 'full', limits );
		expect( gate ).toMatchObject( { ok: false, code: 'background_budget_exhausted' } );
	} );

	it( 'prunes rows older than the last three months when it charges', async () => {
		const { stub } = setup();
		const [ , , oldest ] = recentMonthKeys( new Date() );
		await stub.backgroundCharge( '2000-01', 'a', 'none', 1 );
		await stub.backgroundCharge( oldest ?? MONTH, 'a', 'none', 1 );
		await stub.backgroundCharge( MONTH, 'a', 'none', 1 );
		expect( ( await stub.backgroundRead( '2000-01', 'a' ) ).pool ).toBe( 0 );
		expect( ( await stub.backgroundRead( oldest ?? MONTH, 'a' ) ).pool ).toBe( 1 );
	} );
} );

describe( 'UsageCounter replies with no text', () => {
	it( 'counts fees set aside towards the limit until they are settled or lapse', async () => {
		vi.useFakeTimers( { toFake: [ 'Date' ] } );
		const { stub } = setup();
		const first = await stub.unchargedHold( MONTH, 10, 10 );
		expect( first.ok ).toBe( true );
		expect( await stub.unchargedHold( MONTH, 1, 10 ) ).toEqual( {
			ok: false,
			reached: false,
		} );

		vi.advanceTimersByTime( UNCHARGED_HOLD_MS + 1 );
		expect( ( await stub.unchargedHold( MONTH, 10, 10 ) ).ok ).toBe( true );

		await stub.unchargedSettle( '', MONTH, 10 );
		expect( await stub.unchargedHold( MONTH, 1, 10 ) ).toEqual( {
			ok: false,
			reached: true,
		} );
		vi.useRealTimers();
	} );

	it( 'prunes months older than the last three when it counts', async () => {
		const { stub } = setup();
		const [ , , oldest ] = recentMonthKeys( new Date() );
		await stub.unchargedSettle( '', '2000-01', 1 );
		await stub.unchargedSettle( '', oldest ?? MONTH, 1 );
		await stub.unchargedSettle( '', MONTH, 1 );
		expect( await stub.unchargedRead( '2000-01' ) ).toBe( 0 );
		expect( await stub.unchargedRead( oldest ?? MONTH ) ).toBe(
			oldest ? 1 : 2
		);
	} );
} );
