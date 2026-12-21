/// <reference types="@cloudflare/workers-types" />

import { readFileSync } from 'node:fs';
import { describe, it, expect, vi, afterEach } from 'vitest';
import worker from '../src/index';
import { makeEnv } from './helpers/kv-mock';
import type { SiteRecord } from '../src/types';

const TEST_TOKEN =
	'1111aaaa2222bbbb3333cccc4444dddd5555eeee6666ffff1111aaaa2222bbbb';

function makeRotateRequest( authHeader?: string ): Request {
	const headers: Record< string, string > = {
		'Content-Type': 'application/json',
	};
	if ( authHeader !== undefined ) {
		headers.Authorization = authHeader;
	}
	return new Request( 'https://worker.example.com/rotate-secret', {
		method: 'POST',
		headers,
		body: '{}',
	} );
}

function makeCtx(): ExecutionContext {
	return {
		waitUntil: () => {},
		passThroughOnException: () => {},
		props: {},
	} as unknown as ExecutionContext;
}

async function seedSite(
	env: ReturnType< typeof makeEnv >,
	overrides: Partial< SiteRecord > = {}
): Promise< SiteRecord > {
	const record: SiteRecord = {
		site_url: 'https://wp.example.com',
		tier: 'pro_managed',
		created_at: Date.now(),
		tier_sync_secret: 'a'.repeat( 64 ),
		...overrides,
	};
	await env.USAGE_KV.put( `site:${ TEST_TOKEN }`, JSON.stringify( record ) );
	return record;
}

describe( '/rotate-secret', () => {
	afterEach( () => {
		vi.restoreAllMocks();
	} );

	it( 'returns 405 for non-POST requests', async () => {
		const env = makeEnv();
		const req = new Request( 'https://worker.example.com/rotate-secret', {
			method: 'GET',
		} );
		const res = await worker.fetch( req, env, makeCtx() );
		expect( res.status ).toBe( 405 );
	} );

	it( 'returns 401 when Authorization header is missing', async () => {
		const env = makeEnv();
		await seedSite( env );

		const res = await worker.fetch( makeRotateRequest(), env, makeCtx() );
		expect( res.status ).toBe( 401 );
	} );

	it( 'returns 401 for an unknown bearer token', async () => {
		const env = makeEnv();
		await seedSite( env );

		const res = await worker.fetch(
			makeRotateRequest( 'Bearer unknown-token' ),
			env,
			makeCtx()
		);
		expect( res.status ).toBe( 401 );
	} );

	/** Authenticated call for the seeded site. */
	const call = ( env: ReturnType< typeof makeEnv > ) =>
		worker.fetch( makeRotateRequest( `Bearer ${ TEST_TOKEN }` ), env, makeCtx() );

	const readRecord = ( env: ReturnType< typeof makeEnv > ) =>
		env.USAGE_KV.get< SiteRecord >( `site:${ TEST_TOKEN }`, 'json' );

	it( 'returns the secret held in the site record, writing nothing', async () => {
		const env = makeEnv();
		const original = await seedSite( env );
		const put = vi.spyOn( env.USAGE_KV, 'put' );

		const res = await call( env );

		expect( res.status ).toBe( 200 );
		expect( await res.json() ).toEqual( {
			tier_sync_secret: original.tier_sync_secret,
			tier: original.tier,
		} );
		expect( put ).not.toHaveBeenCalled();
		expect( await readRecord( env ) ).toEqual( original );
	} );

	it( 'returns the same secret on repeated calls', async () => {
		const env = makeEnv();
		await seedSite( env );

		const first = await ( await call( env ) ).json();
		const second = await ( await call( env ) ).json();

		expect( second ).toEqual( first );
	} );

	it( 'creates a secret once, under its own key, for a record without one', async () => {
		const env = makeEnv();
		const original = await seedSite( env, { tier_sync_secret: undefined } );
		const put = vi.spyOn( env.USAGE_KV, 'put' );

		const data = ( await ( await call( env ) ).json() ) as { tier_sync_secret: string };

		expect( data.tier_sync_secret ).toMatch( /^[0-9a-f]{64}$/ );
		expect( put.mock.calls ).toEqual( [ [ `tier_secret:${ TEST_TOKEN }`, data.tier_sync_secret ] ] );
		expect( await readRecord( env ) ).toEqual( original );

		put.mockClear();
		const again = ( await ( await call( env ) ).json() ) as { tier_sync_secret: string };
		expect( again.tier_sync_secret ).toBe( data.tier_sync_secret );
		expect( put ).not.toHaveBeenCalled();
	} );

	it( 'prefers the secret in the site record when both exist', async () => {
		const env = makeEnv();
		const original = await seedSite( env );
		await env.USAGE_KV.put( `tier_secret:${ TEST_TOKEN }`, 'b'.repeat( 64 ) );

		const data = ( await ( await call( env ) ).json() ) as { tier_sync_secret: string };

		expect( data.tier_sync_secret ).toBe( original.tier_sync_secret );
	} );

	it( 'keeps a site record that changed after sign in', async () => {
		const env = makeEnv();
		const original = await seedSite( env, { tier_sync_secret: undefined } );
		const kv = env.USAGE_KV;
		const realGet = kv.get.bind( kv ) as ( ...args: unknown[] ) => Promise< unknown >;
		// The record changes between sign in and the read of the secret.
		vi.spyOn( kv, 'get' ).mockImplementation( ( async ( key: string, ...rest: unknown[] ) => {
			if ( key === `tier_secret:${ TEST_TOKEN }` ) {
				await kv.put( `site:${ TEST_TOKEN }`, JSON.stringify( { ...original, created_at: 42 } ) );
			}
			return realGet( key, ...rest );
		} ) as never );

		const res = await call( env );

		expect( res.status ).toBe( 200 );
		expect( ( await readRecord( env ) )?.created_at ).toBe( 42 );
	} );

	it( 'answers 429 and writes nothing when the site is over its limit', async () => {
		const limit = vi.fn().mockResolvedValue( { success: false } );
		const env = makeEnv( { ROTATE_SECRET_LIMITER: { limit } as unknown as RateLimit } );
		await seedSite( env, { tier_sync_secret: undefined } );
		const put = vi.spyOn( env.USAGE_KV, 'put' );

		const res = await call( env );

		expect( res.status ).toBe( 429 );
		expect( res.headers.get( 'Retry-After' ) ).toBe( '60' );
		expect( await res.json() ).toEqual( { error: 'too_soon' } );
		expect( limit ).toHaveBeenCalledWith( { key: TEST_TOKEN } );
		expect( put ).not.toHaveBeenCalled();
	} );

	it( 'lets the request through when the limiter fails', async () => {
		const limit = vi.fn().mockRejectedValue( new Error( 'unavailable' ) );
		const env = makeEnv( { ROTATE_SECRET_LIMITER: { limit } as unknown as RateLimit } );
		await seedSite( env );

		expect( ( await call( env ) ).status ).toBe( 200 );
	} );

	it( 'throws when the new secret cannot be stored', async () => {
		const env = makeEnv();
		await seedSite( env, { tier_sync_secret: undefined } );
		vi.spyOn( env.USAGE_KV, 'put' ).mockRejectedValue( new Error( 'write refused' ) );

		await expect( call( env ) ).rejects.toThrow( 'write refused' );
	} );

	it( 'declares its limiter for both environments, with separate namespaces', () => {
		const toml = readFileSync( new URL( '../wrangler.toml', import.meta.url ), 'utf8' );
		const declared = ( header: string ) =>
			new RegExp(
				`\\[\\[${ header }\\]\\]\\nname = "ROTATE_SECRET_LIMITER"\\nnamespace_id = "(\\d+)"`
			).exec( toml )?.[ 1 ];

		expect( declared( 'ratelimits' ) ).toBe( '1107' );
		expect( declared( 'env\\.dev\\.ratelimits' ) ).toBe( '1207' );
	} );
} );
