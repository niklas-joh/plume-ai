import { describe, it, expect } from 'vitest';
import {
	DEFAULT_DAILY_NEW_SITE_LIMIT,
	RegistrationQuota,
	dailyNewSiteLimit,
	ipBucket,
	quotaIpKey,
} from '../src/registrationQuota';
import type { Env } from '../src/types';
import { makeSqlStorage } from './helpers/sql-storage';

const SECRET = 'ab'.repeat( 32 );
const T = Date.UTC( 2026, 11, 3, 10, 15 ) / 1000;

function makeQuota(): {
	quota: RegistrationQuota;
	sql: ReturnType< typeof makeSqlStorage >;
} {
	const sql = makeSqlStorage();
	const quota = new RegistrationQuota(
		{ storage: { sql } } as unknown as DurableObjectState,
		{} as Env
	);
	return { quota, sql };
}

describe( 'RegistrationQuota.reserve', () => {
	it( 'allows 5 new sites per IP key an hour, then refuses with ip_hourly', async () => {
		const { quota } = makeQuota();
		for ( let i = 0; i < 5; i++ ) {
			expect( await quota.reserve( 'ip-a', T, 5, 200 ) ).toEqual( { ok: true } );
		}
		expect( await quota.reserve( 'ip-a', T, 5, 200 ) ).toEqual( {
			ok: false,
			reason: 'ip_hourly',
		} );
		// Another IP key is counted separately.
		expect( await quota.reserve( 'ip-b', T, 5, 200 ) ).toEqual( { ok: true } );
		// The next UTC hour starts a new count.
		expect( await quota.reserve( 'ip-a', T + 3600, 5, 200 ) ).toEqual( {
			ok: true,
		} );
	} );

	it( 'refuses with daily_cap once the day is full, across IP keys', async () => {
		const { quota } = makeQuota();
		expect( await quota.reserve( 'a', T, 5, 2 ) ).toEqual( { ok: true } );
		expect( await quota.reserve( 'b', T, 5, 2 ) ).toEqual( { ok: true } );
		expect( await quota.reserve( 'c', T, 5, 2 ) ).toEqual( {
			ok: false,
			reason: 'daily_cap',
		} );
		expect( await quota.reserve( 'c', T + 86400, 5, 2 ) ).toEqual( { ok: true } );
	} );

	it( 'increments neither counter when one cap refuses', async () => {
		const { quota, sql } = makeQuota();
		await quota.reserve( 'a', T, 1, 10 );
		await quota.reserve( 'a', T, 1, 10 ); // ip_hourly: the day must not grow.
		const day = sql
			.exec( "SELECT count FROM quota WHERE kind = 'day'" )
			.toArray() as { count: number }[];
		expect( day[ 0 ].count ).toBe( 1 );

		const { quota: full, sql: fullSql } = makeQuota();
		await full.reserve( 'a', T, 5, 1 );
		await full.reserve( 'b', T, 5, 1 ); // daily_cap: b's hour must not grow.
		expect(
			fullSql
				.exec( "SELECT count FROM quota WHERE kind = 'ip_hour' AND key = 'b'" )
				.toArray()
		).toEqual( [] );
	} );

	it( 'prunes earlier hours and days on write', async () => {
		const { quota, sql } = makeQuota();
		await quota.reserve( 'a', T, 5, 200 );
		await quota.reserve( 'a', T + 86400 + 3600, 5, 200 );
		const rows = sql.exec( 'SELECT kind, bucket FROM quota' ).toArray() as {
			kind: string;
			bucket: string;
		}[];
		expect( rows ).toHaveLength( 2 );
		expect( rows.map( ( r ) => r.bucket ).sort() ).toEqual( [
			'2026-12-04',
			'2026-12-04T11',
		] );
	} );

	it( 'never lets concurrent callers overshoot the cap', async () => {
		const { quota } = makeQuota();
		const results = await Promise.all(
			Array.from( { length: 10 }, () => quota.reserve( 'a', T, 5, 200 ) )
		);
		expect( results.filter( ( r ) => r.ok ) ).toHaveLength( 5 );
	} );
} );

describe( 'dailyNewSiteLimit', () => {
	it( 'reads a positive integer and falls back to 200 otherwise', () => {
		expect( dailyNewSiteLimit( '50' ) ).toBe( 50 );
		expect( dailyNewSiteLimit( ' 75 ' ) ).toBe( 75 );
		for ( const bad of [ undefined, '', '0', '-5', '1.5', 'abc', '10x' ] ) {
			expect( dailyNewSiteLimit( bad ) ).toBe( DEFAULT_DAILY_NEW_SITE_LIMIT );
		}
		expect( DEFAULT_DAILY_NEW_SITE_LIMIT ).toBe( 200 );
	} );
} );

describe( 'ipBucket and quotaIpKey', () => {
	it( 'keeps a full IPv4 address', () => {
		expect( ipBucket( '203.0.113.7' ) ).toBe( '203.0.113.7' );
	} );

	it( 'reduces IPv6 to its /64 prefix in every spelling', () => {
		const expected = '2001:db8:1:2::/64';
		for ( const ip of [
			'2001:db8:1:2::1',
			'2001:0DB8:0001:0002:ffff:ffff:ffff:ffff',
			'2001:db8:1:2:3:4:5:6',
			'2001:db8:1:2::a%eth0',
		] ) {
			expect( ipBucket( ip ) ).toBe( expected );
		}
		expect( ipBucket( '2001:db8:1:3::1' ) ).not.toBe( expected );
		expect( ipBucket( '::1' ) ).toBe( '0:0:0:0::/64' );
	} );

	it( 'counts an IPv4-mapped IPv6 address as its IPv4 address', () => {
		expect( ipBucket( '::ffff:203.0.113.7' ) ).toBe( '203.0.113.7' );
		expect( ipBucket( '::ffff:cb00:7107' ) ).toBe( '203.0.113.7' );
	} );

	it( 'gives one key per IPv6 /64 and per IPv4 address, never the raw IP', async () => {
		const a = await quotaIpKey( '2001:db8:1:2::1', SECRET );
		const b = await quotaIpKey( '2001:db8:1:2:dead:beef:0:1', SECRET );
		const c = await quotaIpKey( '2001:db8:1:3::1', SECRET );
		expect( a ).toMatch( /^[0-9a-f]{16}$/ );
		expect( a ).toBe( b );
		expect( a ).not.toBe( c );

		const v4a = await quotaIpKey( '203.0.113.7', SECRET );
		const v4b = await quotaIpKey( '203.0.113.8', SECRET );
		expect( v4a ).not.toBe( v4b );
		expect( v4a ).not.toContain( '203' );
		// Keyed by the secret: another secret gives another key.
		expect( await quotaIpKey( '203.0.113.7', 'cd'.repeat( 32 ) ) ).not.toBe( v4a );
	} );
} );
