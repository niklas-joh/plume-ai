/// <reference types="@cloudflare/workers-types" />

import { describe, it, expect, vi } from 'vitest';
import { makeCounterNamespace } from './helpers/counter-mock';
import { makeEnv } from './helpers/kv-mock';
import { currentMonthKey } from './helpers/month';
import { recentMonthKeys, usageKey } from '../src/usageBreakdown';
import type { Env } from '../src/types';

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
	} );
} );

describe( 'usesCounter()', () => {
	it( 'needs the binding, and `USAGE_BACKEND=kv` switches it off', async () => {
		const { usesCounter } = await import( '../src/usageStore' );
		const env = makeEnv();
		const bound: Env = {
			...env,
			USAGE_COUNTER: makeCounterNamespace( env ),
		};

		expect( usesCounter( env ) ).toBe( false );
		expect( usesCounter( bound ) ).toBe( true );
		expect( usesCounter( { ...bound, USAGE_BACKEND: 'kv' } ) ).toBe( false );
		expect(
			usesCounter( { ...bound, USAGE_BACKEND: 'durable_object' } )
		).toBe( true );
	} );
} );
