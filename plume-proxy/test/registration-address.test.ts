/// <reference types="@cloudflare/workers-types" />

import { describe, it, expect, vi, afterEach } from 'vitest';
import {
	handleRegistration,
	canonicalSiteUrl,
	siteUrlCandidates,
} from '../src/registration';
import type { Env, SiteRecord } from '../src/types';
import { makeEnv } from './helpers/kv-mock';
import {
	callbackResponse,
	stubVerifyFetch,
	testChallenge,
} from './helpers/verify-fetch';

afterEach( () => {
	vi.restoreAllMocks();
	vi.unstubAllGlobals();
} );

async function register( env: Env, siteUrl: string ): Promise< Response > {
	return handleRegistration(
		new Request( 'https://worker.example.com/register', {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'CF-Connecting-IP': '198.51.100.20',
			},
			body: JSON.stringify( {
				site_url: siteUrl,
				challenge_token: await testChallenge(),
			} ),
		} ),
		env
	);
}

async function sha256Hex( input: string ): Promise< string > {
	const digest = await crypto.subtle.digest( 'SHA-256', new TextEncoder().encode( input ) );
	return [ ...new Uint8Array( digest ) ]
		.map( ( b ) => b.toString( 16 ).padStart( 2, '0' ) )
		.join( '' );
}

/**
 * A registration as the Worker stored it before: keyed by the address as sent.
 *
 * @param {Env}    env     Test Env.
 * @param {string} siteUrl Address as sent then.
 * @param {string} token   Site token.
 */
async function seed( env: Env, siteUrl: string, token: string ): Promise< void > {
	const record: SiteRecord = { site_url: siteUrl, tier: 'pro_managed', created_at: 1 };
	await env.USAGE_KV.put( `site:${ token }`, JSON.stringify( record ) );
	await env.USAGE_KV.put( `site_url:${ await sha256Hex( siteUrl ) }`, token );
}

async function body( res: Response ): Promise< { token?: string; tier?: string; reason?: string } > {
	return res.json();
}

describe( 'canonicalSiteUrl', () => {
	it.each( [
		'https://example.com',
		'HTTPS://EXAMPLE.com/',
		'http://www.example.com',
		'https://example.com.',
		'https://example.com:443',
		'https://example.com//',
		'https://example.com/index.php',
		'https://example.com//index.php/index.php/',
		'https://example.com/%69ndex.php',
		'https://example.com/a/..',
		'https:example.com',
		'https:\\\\example.com',
	] )( 'reads %s as the same site', ( url ) => {
		expect( canonicalSiteUrl( url ) ).toBe( 'https://example.com' );
	} );

	it( 'keeps subdirectories, their letter case and encoded slashes apart', () => {
		expect( canonicalSiteUrl( 'https://example.com//blog/' ) ).toBe( 'https://example.com/blog' );
		expect( canonicalSiteUrl( 'https://example.com/%62log' ) ).toBe( 'https://example.com/blog' );
		expect( canonicalSiteUrl( 'https://example.com/Blog' ) ).toBe( 'https://example.com/Blog' );
		expect( canonicalSiteUrl( 'https://example.com/a%2fb' ) ).toBe( 'https://example.com/a%2Fb' );
		expect( canonicalSiteUrl( 'https://blog.example.com' ) ).toBe( 'https://blog.example.com' );
	} );

	it( 'drops only one www.', () => {
		expect( canonicalSiteUrl( 'https://www.www.example.com' ) ).toBe(
			'https://www.www.example.com'
		);
	} );

	it( 'tries the address as sent first, without repeats', () => {
		expect( siteUrlCandidates( 'http://www.Example.com/' ) ).toEqual( [
			'http://www.Example.com/',
			'https://example.com',
			'https://www.example.com',
			'http://example.com',
			'http://www.example.com',
		] );
		expect( siteUrlCandidates( 'https://example.com' ) ).toHaveLength( 4 );
	} );
} );

describe( 'one registration per site', () => {
	it( 'returns the same token for every spelling, with no write', async () => {
		stubVerifyFetch();
		const env = makeEnv();
		const first = await body( await register( env, 'https://example.com' ) );
		const put = vi.spyOn( env.USAGE_KV, 'put' );
		for ( const url of [
			'https://EXAMPLE.com/',
			'https://www.example.com',
			'https://example.com//index.php',
		] ) {
			const res = await register( env, url );
			expect( res.status ).toBe( 200 );
			expect( ( await body( res ) ).token ).toBe( first.token );
		}
		expect( put ).not.toHaveBeenCalled();
	} );

	it( 'keeps the address as sent in the record and keys it by the canonical form', async () => {
		stubVerifyFetch();
		const env = makeEnv();
		const first = await body( await register( env, 'http://www.example.com/' ) );
		const record = await env.USAGE_KV.get< SiteRecord >( `site:${ first.token }`, 'json' );
		expect( record?.site_url ).toBe( 'http://www.example.com/' );
		expect(
			await env.USAGE_KV.get( `site_url:${ await sha256Hex( 'https://example.com' ) }` )
		).toBe( first.token );
		expect( ( await body( await register( env, 'http://example.com' ) ) ).token ).toBe( first.token );
	} );

	it( 'keeps a subdirectory site separate', async () => {
		stubVerifyFetch();
		const env = makeEnv();
		const root = await body( await register( env, 'https://example.com' ) );
		const res = await register( env, 'https://example.com/blog' );
		expect( res.status ).toBe( 201 );
		expect( ( await body( res ) ).token ).not.toBe( root.token );
	} );

	it.each( [
		'https://example.com',
		'https://www.example.com',
		'http://example.com',
		'http://www.example.com',
	] )( 'finds an older record stored as %s, keeping its plan', async ( stored ) => {
		stubVerifyFetch();
		const env = makeEnv();
		await seed( env, stored, 'old-token' );
		const from = stored.startsWith( 'https:' ) ? 'https://Example.com/' : 'http://Example.com/';
		const res = await register( env, from );
		expect( res.status ).toBe( 200 );
		expect( await body( res ) ).toEqual( { token: 'old-token', tier: 'pro_managed' } );
	} );

	it( 'gives a site that matches as sent its own record, not another form of it', async () => {
		stubVerifyFetch();
		const env = makeEnv();
		await seed( env, 'https://example.com', 'canonical-token' );
		await seed( env, 'http://www.example.com/', 'own-token' );
		const res = await register( env, 'http://www.example.com/' );
		expect( ( await body( res ) ).token ).toBe( 'own-token' );
	} );
} );

describe( 'a registration made over https', () => {
	it( 'is not returned to a plain http callback, and nothing is created', async () => {
		stubVerifyFetch();
		const env = makeEnv();
		await seed( env, 'https://example.com', 'old-token' );
		const put = vi.spyOn( env.USAGE_KV, 'put' );
		const res = await register( env, 'http://example.com' );
		expect( res.status ).toBe( 403 );
		expect( await body( res ) ).toEqual( { error: 'Site verification failed' } );
		expect( put ).not.toHaveBeenCalled();
	} );

	it( 'counts a stored address that cannot be read as https', async () => {
		stubVerifyFetch();
		const env = makeEnv();
		await env.USAGE_KV.put( 'site:old-token', JSON.stringify( { site_url: '', tier: 'free' } ) );
		await env.USAGE_KV.put(
			`site_url:${ await sha256Hex( 'https://example.com' ) }`,
			'old-token'
		);
		expect( ( await register( env, 'http://example.com' ) ).status ).toBe( 403 );
		expect( ( await register( env, 'https://example.com' ) ).status ).toBe( 200 );
	} );

	it( 'is returned when the http callback redirects to https, using the challenge once', async () => {
		// The plugin answers `verified` only once per challenge.
		let used = false;
		const fetchMock = stubVerifyFetch( ( url ) => {
			if ( url.startsWith( 'http://' ) ) {
				return callbackResponse( '', 301, { Location: url.replace( 'http://', 'https://' ) } );
			}
			if ( used ) {
				return callbackResponse( '{"error":"Challenge not found"}', 403 );
			}
			used = true;
			return callbackResponse();
		} );
		const env = makeEnv();
		await seed( env, 'https://example.com', 'old-token' );
		const res = await register( env, 'http://example.com' );
		expect( res.status ).toBe( 200 );
		expect( ( await body( res ) ).token ).toBe( 'old-token' );
		expect( fetchMock ).toHaveBeenCalledTimes( 2 );
	} );
} );

describe( 'the callback and the lookup key read the address alike', () => {
	it.each( [ 'https://example.com/a\u0001', 'https://example.com/\u0000', 'https://exam\tple.com' ] )(
		'refuses control characters in %j with no callback and no write',
		async ( url ) => {
			const fetchMock = stubVerifyFetch();
			const env = makeEnv();
			const put = vi.spyOn( env.USAGE_KV, 'put' );
			const res = await register( env, url );
			expect( res.status ).toBe( 400 );
			expect( fetchMock ).not.toHaveBeenCalled();
			expect( put ).not.toHaveBeenCalled();
		}
	);

	it( 'calls back at the parsed address', async () => {
		const fetchMock = stubVerifyFetch();
		await register( makeEnv(), 'https://EXAMPLE.com/blog/../shop/' );
		expect( String( fetchMock.mock.calls[ 0 ][ 0 ] ) ).toMatch(
			/^https:\/\/example\.com\/shop\/wp-json\/plume\/v1\/activation-verify\?/
		);
	} );
} );
