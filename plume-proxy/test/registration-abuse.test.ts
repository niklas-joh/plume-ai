/// <reference types="@cloudflare/workers-types" />

import { describe, it, expect, vi, afterEach } from 'vitest';
import {
	handleActivationChallenge,
	handleRegistration,
} from '../src/registration';
import { BLOCKLIST_KEY } from '../src/blocklist';
import { makeEnv } from './helpers/kv-mock';
import type { Env, SiteRecord } from '../src/types';

afterEach( () => {
	vi.restoreAllMocks();
	vi.unstubAllGlobals();
} );

const CHALLENGE = 'a'.repeat( 64 );

function registerRequest(
	siteUrl: string,
	headers: Record< string, string > = {},
	cf?: Record< string, unknown >
): Request {
	const req = new Request( 'https://worker.example.com/register', {
		method: 'POST',
		body: JSON.stringify( { site_url: siteUrl, challenge_token: CHALLENGE } ),
		headers: {
			'Content-Type': 'application/json',
			'CF-Connecting-IP': '203.0.113.7',
			...headers,
		},
	} );
	if ( cf ) {
		Object.defineProperty( req, 'cf', { value: cf } );
	}
	return req;
}

function challengeRequest( cf?: Record< string, unknown > ): Request {
	const req = new Request( 'https://worker.example.com/activation-challenge', {
		method: 'GET',
		headers: { 'CF-Connecting-IP': '203.0.113.7' },
	} );
	if ( cf ) {
		Object.defineProperty( req, 'cf', { value: cf } );
	}
	return req;
}

async function envWithBlocklist( domains: string[] ): Promise< Env > {
	const env = makeEnv();
	await env.USAGE_KV.put( BLOCKLIST_KEY, JSON.stringify( { domains } ) );
	await env.USAGE_KV.put( `challenge:${ CHALLENGE }`, '1' );
	return env;
}

function stubFetchOk() {
	const fetchMock = vi
		.fn()
		.mockResolvedValue( new Response( '{}', { status: 200 } ) );
	vi.stubGlobal( 'fetch', fetchMock );
	return fetchMock;
}

function withMetrics( env: Env ) {
	const points: AnalyticsEngineDataPoint[] = [];
	env.PLUME_METRICS = {
		writeDataPoint: ( dp: AnalyticsEngineDataPoint ) => {
			points.push( dp );
		},
	} as unknown as AnalyticsEngineDataset;
	return points;
}

function limiter( success: boolean, keys: string[] = [] ): RateLimit {
	return {
		limit: async ( { key }: { key: string } ) => {
			keys.push( key );
			return { success };
		},
	} as unknown as RateLimit;
}

async function sha256Hex( input: string ): Promise< string > {
	const bytes = await crypto.subtle.digest(
		'SHA-256',
		new TextEncoder().encode( input )
	);
	return Array.from( new Uint8Array( bytes ) )
		.map( ( b ) => b.toString( 16 ).padStart( 2, '0' ) )
		.join( '' );
}

describe( '/register blocklist', () => {
	it( 'refuses a listed host with 403 site_blocked and nothing else', async () => {
		const env = await envWithBlocklist( [ 'secret-archive.ru' ] );
		const fetchMock = stubFetchOk();
		const put = vi.spyOn( env.USAGE_KV, 'put' );
		const del = vi.spyOn( env.USAGE_KV, 'delete' );

		const res = await handleRegistration(
			registerRequest( 'https://secret-archive.ru' ),
			env
		);

		expect( res.status ).toBe( 403 );
		const text = await res.text();
		expect( JSON.parse( text ) ).toEqual( {
			error: 'Registration refused',
			reason: 'site_blocked',
		} );
		expect( text ).not.toContain( 'secret-archive' );
		expect( fetchMock ).not.toHaveBeenCalled();
		expect( put ).not.toHaveBeenCalled();
		expect( del ).not.toHaveBeenCalled();
		// The challenge is not consumed.
		expect( await env.USAGE_KV.get( `challenge:${ CHALLENGE }` ) ).toBe(
			'1'
		);
	} );

	it( 'refuses a subdomain of a listed host', async () => {
		const env = await envWithBlocklist( [ 'secret-archive.ru' ] );
		stubFetchOk();
		const res = await handleRegistration(
			registerRequest( 'https://blog.secret-archive.ru/wp' ),
			env
		);
		expect( res.status ).toBe( 403 );
		expect( ( await res.json() ) as { reason: string } ).toMatchObject( {
			reason: 'site_blocked',
		} );
	} );

	it( 'checks the list before the challenge, so a probe needs no valid challenge', async () => {
		const env = await envWithBlocklist( [ 'secret-archive.ru' ] );
		stubFetchOk();
		const req = new Request( 'https://worker.example.com/register', {
			method: 'POST',
			body: JSON.stringify( {
				site_url: 'https://secret-archive.ru',
				challenge_token: 'does-not-exist',
			} ),
			headers: { 'CF-Connecting-IP': '203.0.113.7' },
		} );
		const res = await handleRegistration( req, env );
		expect( ( await res.json() ) as { reason: string } ).toMatchObject( {
			reason: 'site_blocked',
		} );
	} );

	it( 'does not return an existing token for a listed host (no idempotent bypass)', async () => {
		const env = await envWithBlocklist( [ 'secret-archive.ru' ] );
		stubFetchOk();
		const url = 'https://secret-archive.ru';
		const record: SiteRecord = {
			site_url: url,
			tier: 'free',
			created_at: Date.now(),
		};
		await env.USAGE_KV.put( 'site:oldtoken', JSON.stringify( record ) );
		await env.USAGE_KV.put( `site_url:${ await sha256Hex( url ) }`, 'oldtoken' );

		const res = await handleRegistration( registerRequest( url ), env );
		expect( res.status ).toBe( 403 );
		expect( await res.text() ).not.toContain( 'oldtoken' );
	} );

	it( 'still registers localhost and a public staging URL against an unrelated list', async () => {
		for ( const url of [
			'http://localhost:8080',
			'https://staging4.blog.example.eu',
		] ) {
			const env = await envWithBlocklist( [ 'secret-archive.ru' ] );
			stubFetchOk();
			const res = await handleRegistration( registerRequest( url ), env );
			expect( res.status ).toBe( 201 );
		}
	} );

	it( 'works as before when no list exists', async () => {
		const env = makeEnv();
		await env.USAGE_KV.put( `challenge:${ CHALLENGE }`, '1' );
		stubFetchOk();
		const res = await handleRegistration(
			registerRequest( 'https://good.example.com' ),
			env
		);
		expect( res.status ).toBe( 201 );
	} );

	it( 'records one site_blocked metric with only a short hashed reference', async () => {
		const env = await envWithBlocklist( [ 'secret-archive.ru' ] );
		const points = withMetrics( env );
		stubFetchOk();
		const url = 'https://secret-archive.ru';
		await handleRegistration( registerRequest( url ), env );

		expect( points ).toHaveLength( 1 );
		const dp = points[ 0 ];
		expect( dp.indexes ).toEqual( [ '' ] );
		const blobs = ( dp.blobs ?? [] ) as string[];
		expect( blobs ).toContain( 'site_blocked' );
		const ref = ( await sha256Hex( url ) ).slice( 0, 12 );
		expect( blobs ).toContain( ref );
		expect( JSON.stringify( dp ) ).not.toContain( 'secret-archive' );
		expect( dp.doubles ).toContain( 403 );
	} );

	it( 'records no metric when the site opted out of statistics', async () => {
		const env = await envWithBlocklist( [ 'secret-archive.ru' ] );
		const points = withMetrics( env );
		stubFetchOk();
		await handleRegistration(
			registerRequest( 'https://secret-archive.ru', {
				'X-Plume-No-Stats': '1',
			} ),
			env
		);
		expect( points ).toHaveLength( 0 );
	} );

	it( 'logs only { via: register }, with no host, URL, IP or entry', async () => {
		const env = await envWithBlocklist( [ 'secret-archive.ru' ] );
		stubFetchOk();
		const log = vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		const warn = vi.spyOn( console, 'warn' ).mockImplementation( () => {} );
		await handleRegistration( registerRequest( 'https://secret-archive.ru' ), env );

		expect( log ).toHaveBeenCalledWith( 'site_blocked', { via: 'register' } );
		const everything = JSON.stringify( [ ...log.mock.calls, ...warn.mock.calls ] );
		expect( everything ).not.toContain( 'secret-archive' );
		expect( everything ).not.toContain( '203.0.113.7' );
		expect( everything ).not.toContain( CHALLENGE );
	} );
} );

describe( '/register burst limits', () => {
	it( 'answers 429 when the IP limiter refuses, before reading the body or touching KV or fetch', async () => {
		const env = await envWithBlocklist( [] );
		env.REGISTRATION_IP_LIMITER = limiter( false );
		const fetchMock = stubFetchOk();
		const get = vi.spyOn( env.USAGE_KV, 'get' );
		const put = vi.spyOn( env.USAGE_KV, 'put' );
		const req = registerRequest( 'https://good.example.com' );
		const json = vi.spyOn( req, 'json' );
		const points = withMetrics( env );

		const res = await handleRegistration( req, env );

		expect( res.status ).toBe( 429 );
		expect( await res.json() ).toEqual( {
			error: 'Too many registration attempts. Try again later.',
		} );
		expect( json ).not.toHaveBeenCalled();
		expect( get ).not.toHaveBeenCalled();
		expect( put ).not.toHaveBeenCalled();
		expect( fetchMock ).not.toHaveBeenCalled();
		expect( points ).toHaveLength( 0 );
	} );

	it( 'answers 429 when the ASN limiter refuses, and keys both limiters by scope', async () => {
		const env = await envWithBlocklist( [] );
		const ipKeys: string[] = [];
		const asnKeys: string[] = [];
		env.REGISTRATION_IP_LIMITER = limiter( true, ipKeys );
		env.REGISTRATION_ASN_LIMITER = limiter( false, asnKeys );
		stubFetchOk();

		const res = await handleRegistration(
			registerRequest( 'https://good.example.com', {}, { asn: 64500 } ),
			env
		);

		expect( res.status ).toBe( 429 );
		expect( ipKeys ).toEqual( [ 'register:203.0.113.7' ] );
		expect( asnKeys ).toEqual( [ 'register:64500' ] );
	} );

	it( 'skips the ASN limiter when the request carries no cf data', async () => {
		const env = await envWithBlocklist( [] );
		const asnKeys: string[] = [];
		env.REGISTRATION_ASN_LIMITER = limiter( false, asnKeys );
		stubFetchOk();

		const res = await handleRegistration(
			registerRequest( 'https://good.example.com' ),
			env
		);

		expect( res.status ).toBe( 201 );
		expect( asnKeys ).toEqual( [] );
	} );

	it( 'lets the request through when a limiter throws', async () => {
		const env = await envWithBlocklist( [] );
		env.REGISTRATION_IP_LIMITER = {
			limit: async () => {
				throw new Error( 'down' );
			},
		} as unknown as RateLimit;
		stubFetchOk();
		const res = await handleRegistration(
			registerRequest( 'https://good.example.com' ),
			env
		);
		expect( res.status ).toBe( 201 );
	} );

	it( 'logs only the scope and the dimension when it refuses', async () => {
		const env = await envWithBlocklist( [] );
		env.REGISTRATION_IP_LIMITER = limiter( false );
		const log = vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		await handleRegistration( registerRequest( 'https://good.example.com' ), env );
		expect( log ).toHaveBeenCalledWith( 'registration_rate_limited', {
			scope: 'register',
			by: 'ip',
		} );
		expect( JSON.stringify( log.mock.calls ) ).not.toContain( '203.0.113.7' );
	} );
} );

describe( '/activation-challenge burst limits', () => {
	it( 'answers 429 when the IP limiter refuses, with no KV access at all', async () => {
		const env = makeEnv();
		const keys: string[] = [];
		env.REGISTRATION_IP_LIMITER = limiter( false, keys );
		const get = vi.spyOn( env.USAGE_KV, 'get' );
		const put = vi.spyOn( env.USAGE_KV, 'put' );

		const res = await handleActivationChallenge( challengeRequest(), env );

		expect( res.status ).toBe( 429 );
		expect( await res.json() ).toEqual( {
			error: 'Too many challenge requests. Try again later.',
		} );
		expect( get ).not.toHaveBeenCalled();
		expect( put ).not.toHaveBeenCalled();
		expect( keys ).toEqual( [ 'challenge:203.0.113.7' ] );
	} );

	it( 'answers 429 when the ASN limiter refuses', async () => {
		const env = makeEnv();
		const keys: string[] = [];
		env.REGISTRATION_ASN_LIMITER = limiter( false, keys );
		const res = await handleActivationChallenge(
			challengeRequest( { asn: 64500 } ),
			env
		);
		expect( res.status ).toBe( 429 );
		expect( keys ).toEqual( [ 'challenge:64500' ] );
	} );

	it( 'issues a challenge as before when the limiters allow', async () => {
		const env = makeEnv();
		env.REGISTRATION_IP_LIMITER = limiter( true );
		env.REGISTRATION_ASN_LIMITER = limiter( true );
		const res = await handleActivationChallenge(
			challengeRequest( { asn: 64500 } ),
			env
		);
		expect( res.status ).toBe( 200 );
	} );
} );
