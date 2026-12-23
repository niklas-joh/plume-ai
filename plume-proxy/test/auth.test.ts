/// <reference types="@cloudflare/workers-types" />

import { describe, it, expect, vi, afterEach } from 'vitest';
import { authenticateRequest } from '../src/auth';
import { makeEnv } from './helpers/kv-mock';
import { BLOCKLIST_KEY } from '../src/blocklist';
import type { SiteRecord } from '../src/types';

function makeRequest( headers: Record< string, string > = {} ): Request {
	return new Request( 'https://worker.example.com/v1/chat', {
		method: 'POST',
		headers,
	} );
}

const TEST_TOKEN =
	'deadbeef1234567890abcdef1234567890abcdef1234567890abcdef12345678';

async function makeEnvWithSiteToken( tier: SiteRecord[ 'tier' ] = 'free' ) {
	const env = makeEnv();
	const record: SiteRecord = {
		site_url: 'https://example.com',
		tier,
		created_at: Date.now(),
	};
	await env.USAGE_KV.put( `site:${ TEST_TOKEN }`, JSON.stringify( record ) );
	return env;
}

describe( 'authenticateRequest', () => {
	it( 'returns authenticated: false when Authorization header is missing', async () => {
		const env = makeEnv();
		const result = await authenticateRequest( makeRequest(), env );
		expect( result.authenticated ).toBe( false );
	} );

	it( 'returns authenticated: false for malformed header (no "Bearer " prefix)', async () => {
		const env = makeEnv();
		const result = await authenticateRequest(
			makeRequest( { Authorization: `Token ${ TEST_TOKEN }` } ),
			env
		);
		expect( result.authenticated ).toBe( false );
	} );

	it( 'returns authenticated: false when token is not in KV', async () => {
		const env = makeEnv(); // empty KV
		const result = await authenticateRequest(
			makeRequest( { Authorization: `Bearer ${ TEST_TOKEN }` } ),
			env
		);
		expect( result.authenticated ).toBe( false );
	} );

	it( 'returns authenticated: true with site_token and tier for a valid token', async () => {
		const env = await makeEnvWithSiteToken( 'pro_managed' );
		const result = await authenticateRequest(
			makeRequest( { Authorization: `Bearer ${ TEST_TOKEN }` } ),
			env
		);
		expect( result.authenticated ).toBe( true );
		expect( result.site_token ).toBe( TEST_TOKEN );
		expect( result.tier ).toBe( 'pro_managed' );
	} );

	it( 'returns tier: free for a free-tier site', async () => {
		const env = await makeEnvWithSiteToken( 'free' );
		const result = await authenticateRequest(
			makeRequest( { Authorization: `Bearer ${ TEST_TOKEN }` } ),
			env
		);
		expect( result.authenticated ).toBe( true );
		expect( result.tier ).toBe( 'free' );
	} );

	it( 'returns authenticated: false when Bearer token is empty string', async () => {
		const env = makeEnv();
		const result = await authenticateRequest(
			makeRequest( { Authorization: 'Bearer ' } ),
			env
		);
		expect( result.authenticated ).toBe( false );
	} );
} );

describe( 'authenticateRequest and the blocklist', () => {
	afterEach( () => {
		vi.restoreAllMocks();
	} );

	const bearer = { Authorization: `Bearer ${ TEST_TOKEN }` };

	it( 'refuses a valid token whose site is on the list', async () => {
		const env = await makeEnvWithSiteToken();
		await env.USAGE_KV.put(
			BLOCKLIST_KEY,
			JSON.stringify( { domains: [ 'example.com' ] } )
		);
		vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		const result = await authenticateRequest( makeRequest( bearer ), env );
		expect( result ).toEqual( { authenticated: false } );
	} );

	it( 'authenticates the same token when the list does not match', async () => {
		const env = await makeEnvWithSiteToken();
		await env.USAGE_KV.put(
			BLOCKLIST_KEY,
			JSON.stringify( { domains: [ 'other.example' ] } )
		);
		const result = await authenticateRequest( makeRequest( bearer ), env );
		expect( result.authenticated ).toBe( true );
	} );

	it( 'costs a run of garbage tokens one read each, plus one for the list', async () => {
		const env = makeEnv();
		const get = vi.spyOn( env.USAGE_KV, 'get' );
		for ( let i = 0; i < 20; i++ ) {
			await authenticateRequest( makeRequest( bearer ), env );
		}
		expect( get ).toHaveBeenCalledTimes( 21 );
	} );

	it( 'sees a changed plan on the next request, while the list is still kept', async () => {
		const env = await makeEnvWithSiteToken();
		const key = `site:${ TEST_TOKEN }`;
		const before = await authenticateRequest( makeRequest( bearer ), env );
		await env.USAGE_KV.put(
			key,
			JSON.stringify( { ...before.record, tier: 'pro_managed' } )
		);
		expect( ( await authenticateRequest( makeRequest( bearer ), env ) ).tier ).toBe(
			'pro_managed'
		);
		await env.USAGE_KV.put( key, JSON.stringify( { ...before.record, tier: 'free' } ) );
		expect( ( await authenticateRequest( makeRequest( bearer ), env ) ).tier ).toBe(
			'free'
		);
	} );

	it( 'fails the request when the site record cannot be read', async () => {
		const env = await makeEnvWithSiteToken();
		vi.spyOn( env.USAGE_KV, 'get' ).mockImplementation( ( async ( key: string ) => {
			if ( key.startsWith( 'site:' ) ) {
				throw new Error( 'KV down' );
			}
			return null;
		} ) as never );
		await expect(
			authenticateRequest( makeRequest( bearer ), env )
		).rejects.toThrow( 'KV down' );
	} );

	it( 'still authenticates when reading the list fails', async () => {
		const env = await makeEnvWithSiteToken();
		const real = env.USAGE_KV.get.bind( env.USAGE_KV );
		vi.spyOn( env.USAGE_KV, 'get' ).mockImplementation( ( async (
			key: string,
			opts?: unknown
		) => {
			if ( key === BLOCKLIST_KEY ) {
				throw new Error( 'KV down' );
			}
			return real( key, opts as 'json' );
		} ) as never );
		vi.spyOn( console, 'warn' ).mockImplementation( () => {} );
		const result = await authenticateRequest( makeRequest( bearer ), env );
		expect( result.authenticated ).toBe( true );
	} );

	it( 'authenticates a record with no site_url or a non-string one, without throwing', async () => {
		for ( const record of [
			{ tier: 'free', created_at: 1 },
			{ site_url: 42, tier: 'free', created_at: 1 },
		] ) {
			const env = makeEnv();
			await env.USAGE_KV.put(
				`site:${ TEST_TOKEN }`,
				JSON.stringify( record )
			);
			await env.USAGE_KV.put(
				BLOCKLIST_KEY,
				JSON.stringify( { domains: [ 'example.com' ] } )
			);
			const result = await authenticateRequest( makeRequest( bearer ), env );
			expect( result.authenticated ).toBe( true );
		}
	} );

	it( 'logs only { via: auth } when it refuses, with no token, URL or entry', async () => {
		const env = await makeEnvWithSiteToken();
		await env.USAGE_KV.put(
			BLOCKLIST_KEY,
			JSON.stringify( { domains: [ 'example.com' ] } )
		);
		const log = vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		await authenticateRequest( makeRequest( bearer ), env );
		expect( log ).toHaveBeenCalledWith( 'site_blocked', { via: 'auth' } );
		const text = JSON.stringify( log.mock.calls );
		expect( text ).not.toContain( TEST_TOKEN );
		expect( text ).not.toContain( 'example.com' );
	} );
} );
