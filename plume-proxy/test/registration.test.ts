/// <reference types="@cloudflare/workers-types" />

import { describe, it, expect, vi, afterEach } from 'vitest';
import {
	handleRegistration,
	handleActivationChallenge,
} from '../src/registration';
import { issueChallenge, verifyChallenge } from '../src/challenge';
import type { Env, SiteRecord } from '../src/types';
import { makeEnv, TEST_CHALLENGE_SECRET } from './helpers/kv-mock';
import {
	callbackResponse,
	stubVerifyFetch,
	testChallenge,
} from './helpers/verify-fetch';

function withMetrics( env: Env ) {
	const points: AnalyticsEngineDataPoint[] = [];
	env.PLUME_METRICS = {
		writeDataPoint: ( dp: AnalyticsEngineDataPoint ) => {
			points.push( dp );
		},
	} as unknown as AnalyticsEngineDataset;
	return points;
}

/**
 * Spy on every KV operation of an Env.
 *
 * @param {Env} env Test Env.
 * @return {Object} One spy per KV operation.
 */
function kvSpies( env: Env ) {
	return {
		get: vi.spyOn( env.USAGE_KV, 'get' ),
		put: vi.spyOn( env.USAGE_KV, 'put' ),
		delete: vi.spyOn( env.USAGE_KV, 'delete' ),
		list: vi.spyOn( env.USAGE_KV, 'list' ),
		getWithMetadata: vi.spyOn( env.USAGE_KV, 'getWithMetadata' ),
	};
}

function kvTotal( spies: ReturnType< typeof kvSpies > ): number {
	return Object.values( spies ).reduce(
		( sum, spy ) => sum + spy.mock.calls.length,
		0
	);
}

afterEach( () => {
	vi.restoreAllMocks();
	vi.unstubAllGlobals();
} );

function makeRequest(
	opts: {
		method?: string;
		body?: unknown;
		headers?: Record< string, string >;
	} = {}
): Request {
	const { method = 'POST', body, headers = {} } = opts;
	return new Request( 'https://worker.example.com/register', {
		method,
		body: body !== undefined ? JSON.stringify( body ) : undefined,
		headers: {
			'Content-Type': 'application/json',
			'CF-Connecting-IP': '198.51.100.20',
			...headers,
		},
	} );
}

/**
 * POST /register for a URL with a fresh valid challenge.
 *
 * @param {Env}                    env     Test Env.
 * @param {string}                 siteUrl Site URL.
 * @param {Record<string, string>} headers Extra request headers.
 * @return {Promise<Response>} The response.
 */
async function register(
	env: Env,
	siteUrl: string,
	headers: Record< string, string > = {}
): Promise< Response > {
	return handleRegistration(
		makeRequest( {
			body: { site_url: siteUrl, challenge_token: await testChallenge() },
			headers,
		} ),
		env
	);
}

function challengeRequest( method = 'GET' ): Request {
	return new Request( 'https://worker.example.com/activation-challenge', {
		method,
	} );
}

// ── handleActivationChallenge ──────────────────────────────────────────────

describe( 'handleActivationChallenge', () => {
	it( 'returns 405 for a POST request', async () => {
		const res = await handleActivationChallenge(
			challengeRequest( 'POST' ),
			makeEnv()
		);
		expect( res.status ).toBe( 405 );
	} );

	it( 'returns a signed 64-char hex challenge without any KV operation', async () => {
		const env = makeEnv();
		const spies = kvSpies( env );
		const seen = new Set< string >();
		for ( let i = 0; i < 25; i++ ) {
			const res = await handleActivationChallenge( challengeRequest(), env );
			expect( res.status ).toBe( 200 );
			const { challenge } = ( await res.json() ) as { challenge: string };
			expect( challenge ).toMatch( /^[0-9a-f]{64}$/ );
			expect( await verifyChallenge( challenge, TEST_CHALLENGE_SECRET ) ).toBe(
				'ok'
			);
			seen.add( challenge );
		}
		expect( seen.size ).toBe( 25 );
		expect( kvTotal( spies ) ).toBe( 0 );
	} );

	it( 'answers 503 when the secret is missing or short, and logs no value', async () => {
		for ( const secret of [ undefined, 'short' ] ) {
			const env = makeEnv( { REGISTRATION_CHALLENGE_SECRET: secret } );
			const spies = kvSpies( env );
			const log = vi.spyOn( console, 'log' ).mockImplementation( () => {} );
			const res = await handleActivationChallenge( challengeRequest(), env );
			expect( res.status ).toBe( 503 );
			expect( await res.json() ).toEqual( {
				error: 'Registration temporarily unavailable',
			} );
			expect( kvTotal( spies ) ).toBe( 0 );
			expect( log ).toHaveBeenCalledWith( 'registration_secret_missing' );
			expect( JSON.stringify( log.mock.calls ) ).not.toContain( 'short' );
			log.mockRestore();
		}
	} );
} );

// ── handleRegistration: input and challenge ────────────────────────────────

describe( 'handleRegistration input', () => {
	it( 'returns 405 for a GET request', async () => {
		const res = await handleRegistration(
			makeRequest( { method: 'GET' } ),
			makeEnv()
		);
		expect( res.status ).toBe( 405 );
	} );

	it( 'returns 400 when site_url is missing or not a string', async () => {
		for ( const body of [ {}, { site_url: 42 }, null, [ 'x' ] ] ) {
			const res = await handleRegistration( makeRequest( { body } ), makeEnv() );
			expect( res.status ).toBe( 400 );
		}
	} );

	it( 'returns 400 for malformed site URLs, with no KV operation or fetch', async () => {
		const fetchMock = stubVerifyFetch();
		for ( const url of [
			'ftp://example.com',
			'not a url',
			'https://user:pass@example.com',
			'https://user@example.com',
			'https://example.com/?x=1',
			'https://example.com/?',
			'https://example.com/#top',
			'javascript:alert(1)',
		] ) {
			const env = makeEnv();
			const spies = kvSpies( env );
			const res = await register( env, url );
			expect( res.status, url ).toBe( 400 );
			expect( await res.json() ).toEqual( { error: 'Invalid site_url' } );
			expect( kvTotal( spies ) ).toBe( 0 );
		}
		expect( fetchMock ).not.toHaveBeenCalled();
	} );

	it( 'answers 403 network_error for private, IP and custom-port hosts, without fetching or KV', async () => {
		const fetchMock = stubVerifyFetch();
		for ( const url of [
			'http://localhost:8080',
			'http://localhost',
			'https://foo.localhost',
			'https://203.0.113.5',
			'http://192.168.1.10/blog',
			'https://[2001:db8::1]',
			'http://[::1]:8888',
			'https://my-site.local',
			'https://wp.corp.internal',
			'https://example.com:8443',
			'http://example.com:443',
		] ) {
			const env = makeEnv();
			const spies = kvSpies( env );
			const points = withMetrics( env );
			const res = await register( env, url );
			expect( res.status, url ).toBe( 403 );
			expect( await res.json() ).toEqual( {
				error: 'Site verification failed',
				reason: 'network_error',
			} );
			expect( kvTotal( spies ), url ).toBe( 0 );
			expect( points ).toHaveLength( 1 );
			expect( points[ 0 ].blobs?.[ 5 ] ).toBe( 'verify_failed' );
			expect( points[ 0 ].blobs?.[ 6 ] ).toBe( 'private_host' );
		}
		expect( fetchMock ).not.toHaveBeenCalled();
	} );

	it( 'accepts paths and explicit default ports', async () => {
		for ( const url of [
			'https://example.com/blog',
			'https://example.com:443',
			'http://example.com:80/wp',
		] ) {
			stubVerifyFetch();
			const res = await register( makeEnv(), url );
			expect( res.status, url ).toBe( 201 );
		}
	} );

	it( 'returns 403 when challenge_token is missing', async () => {
		const res = await handleRegistration(
			makeRequest( { body: { site_url: 'https://example.com' } } ),
			makeEnv()
		);
		expect( res.status ).toBe( 403 );
		const data = ( await res.json() ) as { error: string };
		expect( data.error ).toMatch( /challenge_token/i );
	} );

	it( 'refuses junk, tampered, expired and foreign tokens with 0 KV operations and no fetch', async () => {
		const fetchMock = stubVerifyFetch();
		const valid = await testChallenge();
		const tampered =
			valid.slice( 0, 40 ) +
			( valid[ 40 ] === '0' ? '1' : '0' ) +
			valid.slice( 41 );
		const expired = await testChallenge(
			Math.floor( Date.now() / 1000 ) - 301
		);
		const foreign = await issueChallenge( 'f'.repeat( 64 ) );
		for ( const token of [ 'a'.repeat( 64 ), 'x', tampered, expired, foreign ] ) {
			const env = makeEnv();
			const spies = kvSpies( env );
			const res = await handleRegistration(
				makeRequest( {
					body: { site_url: 'https://example.com', challenge_token: token },
				} ),
				env
			);
			expect( res.status ).toBe( 403 );
			expect( await res.json() ).toEqual( {
				error: 'Invalid or expired challenge',
			} );
			expect( kvTotal( spies ) ).toBe( 0 );
		}
		expect( fetchMock ).not.toHaveBeenCalled();
	} );

	it( 'answers 503 with 0 KV operations and no fetch when the secret is missing or short', async () => {
		const fetchMock = stubVerifyFetch();
		const token = await testChallenge();
		for ( const secret of [ undefined, 'x'.repeat( 31 ) ] ) {
			const env = makeEnv( { REGISTRATION_CHALLENGE_SECRET: secret } );
			const spies = kvSpies( env );
			vi.spyOn( console, 'log' ).mockImplementation( () => {} );
			const res = await handleRegistration(
				makeRequest( {
					body: { site_url: 'https://example.com', challenge_token: token },
				} ),
				env
			);
			expect( res.status ).toBe( 503 );
			expect( kvTotal( spies ) ).toBe( 0 );
		}
		expect( fetchMock ).not.toHaveBeenCalled();
	} );
} );

// ── verifySite ─────────────────────────────────────────────────────────────

describe( 'handleRegistration verification callback', () => {
	it( 'calls the activation-verify endpoint without following redirects automatically', async () => {
		const fetchMock = stubVerifyFetch();
		const token = await testChallenge();
		await handleRegistration(
			makeRequest( {
				body: { site_url: 'https://site.example.com/', challenge_token: token },
			} ),
			makeEnv()
		);
		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
		const [ url, init ] = fetchMock.mock.calls[ 0 ] as unknown as [
			string,
			RequestInit,
		];
		expect( url ).toBe(
			`https://site.example.com/wp-json/plume/v1/activation-verify?challenge=${ token }`
		);
		expect( init.redirect ).toBe( 'manual' );
	} );

	it.each( [
		[ 'JSON', () => callbackResponse() ],
		[
			'JSON with a charset',
			() =>
				callbackResponse( '{"verified":true}', 200, {
					'Content-Type': 'application/json; charset=UTF-8',
				} ),
		],
		[ 'a BOM', () => callbackResponse( '﻿{"verified":true}' ) ],
		[ 'whitespace', () => callbackResponse( '\n  {"verified": true}\n' ) ],
		[
			'a PHP notice in front, as text/html',
			() =>
				callbackResponse(
					'<br />\n<b>Deprecated</b>: Creation of dynamic property in <b>/var/www/wp-content/plugins/x.php</b> on line <b>12</b><br />\n{"verified":true}',
					200,
					{ 'Content-Type': 'text/html; charset=UTF-8' }
				),
		],
		[
			'no content type',
			() =>
				new Response( new TextEncoder().encode( '{"verified":true}' ), {
					status: 200,
				} ),
		],
	] )( 'accepts a callback body with %s', async ( _label, make ) => {
		stubVerifyFetch( make );
		const res = await register( makeEnv(), 'https://example.com' );
		expect( res.status ).toBe( 201 );
	} );

	it.each( [
		[ 'an empty object', '{}' ],
		[ 'verified false', '{"verified":false}' ],
		[ 'verified as a string', '{"verified":"true"}' ],
		[ 'a catch-all HTML page', '<!doctype html><html><body>Welcome</body></html>' ],
		[ 'an empty body', '' ],
	] )( 'refuses %s with bad_response', async ( _label, body ) => {
		stubVerifyFetch( () =>
			callbackResponse( body, 200, { 'Content-Type': 'text/html' } )
		);
		const env = makeEnv();
		const spies = kvSpies( env );
		const res = await register( env, 'https://example.com' );
		expect( res.status ).toBe( 403 );
		expect( await res.json() ).toEqual( {
			error: 'Site verification failed',
			reason: 'bad_response',
		} );
		expect( spies.put ).not.toHaveBeenCalled();
		expect( spies.delete ).not.toHaveBeenCalled();
	} );

	it.each( [ 'image/png', 'application/octet-stream' ] )(
		'refuses a %s callback without reading its body',
		async ( type ) => {
			const cancel = vi.fn();
			const read = vi.fn();
			stubVerifyFetch( () => {
				const res = new Response(
					new ReadableStream( {
						start( controller ) {
							controller.enqueue(
								new TextEncoder().encode( '{"verified":true}' )
							);
						},
						cancel,
					} ),
					{ status: 200, headers: { 'Content-Type': type } }
				);
				const body = res.body as ReadableStream;
				const getReader = body.getReader.bind( body );
				vi.spyOn( body, 'getReader' ).mockImplementation( ( () => {
					read();
					return getReader();
				} ) as typeof body.getReader );
				return res;
			} );
			const res = await register( makeEnv(), 'https://example.com' );
			expect( ( await res.json() ) as { reason: string } ).toMatchObject( {
				reason: 'bad_response',
			} );
			expect( read ).not.toHaveBeenCalled();
			expect( cancel ).toHaveBeenCalled();
		}
	);

	it( 'reads at most 8 KB and cancels the rest', async () => {
		const cancel = vi.fn();
		let served = 0;
		stubVerifyFetch(
			() =>
				new Response(
					new ReadableStream( {
						pull( controller ) {
							if ( served >= 64 * 1024 ) {
								controller.enqueue(
									new TextEncoder().encode( '{"verified":true}' )
								);
								controller.close();
								return;
							}
							served += 1024;
							controller.enqueue( new Uint8Array( 1024 ).fill( 32 ) );
						},
						cancel,
					} ),
					{ status: 200, headers: { 'Content-Type': 'text/html' } }
				)
		);
		const res = await register( makeEnv(), 'https://example.com' );
		expect( ( await res.json() ) as { reason: string } ).toMatchObject( {
			reason: 'bad_response',
		} );
		expect( cancel ).toHaveBeenCalled();
		expect( served ).toBeLessThan( 64 * 1024 );
	} );

	it( 'accepts the marker inside the first 8 KB of a longer body', async () => {
		stubVerifyFetch( () =>
			callbackResponse(
				'notice '.repeat( 100 ) + '{"verified":true}' + ' x'.repeat( 10000 ),
				200,
				{ 'Content-Type': 'text/html' }
			)
		);
		expect(
			( await register( makeEnv(), 'https://example.com' ) ).status
		).toBe( 201 );
	} );

	it( 'follows one same-host http-to-https upgrade', async () => {
		const fetchMock = stubVerifyFetch( ( url ) =>
			url.startsWith( 'http:' )
				? new Response( null, {
						status: 301,
						headers: { Location: url.replace( 'http:', 'https:' ) },
				  } )
				: callbackResponse()
		);
		const res = await register( makeEnv(), 'http://example.com/blog' );
		expect( res.status ).toBe( 201 );
		expect( fetchMock ).toHaveBeenCalledTimes( 2 );
		expect( String( fetchMock.mock.calls[ 1 ][ 0 ] ) ).toMatch(
			/^https:\/\/example\.com\/blog\/wp-json\/plume\/v1\/activation-verify\?challenge=[0-9a-f]{64}$/
		);
	} );

	it.each( [
		[
			'another host',
			'http://example.com',
			( u: string ) => u.replace( 'http://example.com', 'https://evil.example' ),
		],
		[
			'the apex from www',
			'http://www.example.com',
			( u: string ) => u.replace( 'http://www.', 'https://' ),
		],
		[ 'http from https', 'https://example.com', ( u: string ) => u.replace( 'https:', 'http:' ) ],
		[
			'another path',
			'http://example.com',
			( u: string ) =>
				u.replace( 'http://example.com/', 'https://example.com/other/' ),
		],
		[
			'another query',
			'http://example.com',
			( u: string ) => u.replace( 'http:', 'https:' ) + '&x=1',
		],
		[
			'a custom port',
			'http://example.com',
			( u: string ) => u.replace( 'http://example.com', 'https://example.com:8443' ),
		],
		[
			'an IP address',
			'http://example.com',
			( u: string ) => u.replace( 'http://example.com', 'https://127.0.0.1' ),
		],
		[
			'localhost',
			'http://example.com',
			( u: string ) => u.replace( 'http://example.com', 'https://localhost' ),
		],
		[ 'nowhere (no Location header)', 'http://example.com', (): null => null ],
	] )( 'refuses a redirect to %s with redirect_refused', async ( _label, site, target ) => {
		const fetchMock = stubVerifyFetch( ( url ) => {
			const location = target( url );
			return new Response( null, {
				status: 302,
				headers: location === null ? {} : { Location: location },
			} );
		} );
		const env = makeEnv();
		const spies = kvSpies( env );
		const res = await register( env, site );
		expect( res.status ).toBe( 403 );
		expect( await res.json() ).toEqual( {
			error: 'Site verification failed',
			reason: 'redirect_refused',
			status: 302,
		} );
		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
		expect( spies.put ).not.toHaveBeenCalled();
	} );

	it( 'refuses a second redirect hop', async () => {
		const fetchMock = stubVerifyFetch(
			( url ) =>
				new Response( null, {
					status: 308,
					headers: { Location: url.replace( 'http:', 'https:' ) },
				} )
		);
		const res = await register( makeEnv(), 'http://example.com' );
		expect( ( await res.json() ) as { reason: string } ).toMatchObject( {
			reason: 'redirect_refused',
			status: 308,
		} );
		expect( fetchMock ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'never treats another 3xx as success', async () => {
		for ( const status of [ 300, 303, 304 ] ) {
			stubVerifyFetch( () => new Response( null, { status } ) );
			const res = await register( makeEnv(), 'https://example.com' );
			expect( res.status ).toBe( 403 );
			expect( ( await res.json() ) as { reason: string } ).toMatchObject( {
				reason: 'http_error',
				status,
			} );
		}
	} );

	it.each( [
		[ 401, 'http_unauthorized' ],
		[ 403, 'http_forbidden' ],
		[ 500, 'http_error' ],
	] )( 'classifies a %i callback as %s with its status', async ( status, reason ) => {
		stubVerifyFetch( () => callbackResponse( '{}', status ) );
		const res = await register( makeEnv(), 'https://example.com' );
		expect( res.status ).toBe( 403 );
		expect( await res.json() ).toEqual( {
			error: 'Site verification failed',
			reason,
			status,
		} );
	} );

	it.each( [
		[ 'timeout', new DOMException( 'The operation timed out.', 'TimeoutError' ) ],
		[ 'network_error', new TypeError( 'fetch failed' ) ],
		[ 'tls_error', new Error( 'unable to verify the first certificate' ) ],
	] )( 'classifies a thrown error as %s', async ( reason, error ) => {
		vi.stubGlobal( 'fetch', vi.fn().mockRejectedValue( error ) );
		const env = makeEnv();
		const spies = kvSpies( env );
		const res = await register( env, 'https://example.com' );
		expect( res.status ).toBe( 403 );
		const data = ( await res.json() ) as { reason: string; status?: number };
		expect( data.reason ).toBe( reason );
		expect( data.status ).toBeUndefined();
		expect( spies.put ).not.toHaveBeenCalled();
		expect( spies.delete ).not.toHaveBeenCalled();
	} );
} );

// ── New and existing sites: KV contract ────────────────────────────────────

describe( 'handleRegistration KV contract', () => {
	it( 'creates a new site with exactly 2 puts, 2 reads and no delete', async () => {
		stubVerifyFetch();
		const env = makeEnv();
		const spies = kvSpies( env );
		const res = await register( env, 'https://example.com' );
		expect( res.status ).toBe( 201 );
		const data = ( await res.json() ) as {
			token: string;
			tier: string;
			tier_sync_secret: string;
		};
		expect( data.token ).toMatch( /^[0-9a-f]{64}$/ );
		expect( data.tier ).toBe( 'free' );
		expect( data.tier_sync_secret ).toMatch( /^[0-9a-f]{64}$/ );

		// The blocklist and four forms of the address.
		expect( spies.get ).toHaveBeenCalledTimes( 5 );
		expect( spies.put ).toHaveBeenCalledTimes( 2 );
		expect(
			spies.put.mock.calls.map( ( c ) => String( c[ 0 ] ).split( ':' )[ 0 ] )
		).toEqual( [ 'site', 'site_url' ] );
		expect( spies.delete ).not.toHaveBeenCalled();

		const stored = await env.USAGE_KV.get< SiteRecord >(
			`site:${ data.token }`,
			'json'
		);
		expect( stored?.tier_sync_secret ).toBe( data.tier_sync_secret );
	} );

	it( 'returns the existing token with 3 reads, no write and no secret', async () => {
		stubVerifyFetch();
		const env = makeEnv();
		const first = ( await (
			await register( env, 'https://idempotent.example.com' )
		).json() ) as { token: string };

		const spies = kvSpies( env );
		const res = await register( env, 'https://idempotent.example.com' );
		expect( res.status ).toBe( 200 );
		const data = ( await res.json() ) as Record< string, unknown >;
		expect( data.token ).toBe( first.token );
		expect( data ).not.toHaveProperty( 'tier_sync_secret' );
		expect( spies.get ).toHaveBeenCalledTimes( 3 );
		expect( spies.put ).not.toHaveBeenCalled();
		expect( spies.delete ).not.toHaveBeenCalled();
	} );

	it( 'repairs a dangling site_url record with 6 reads and 2 puts', async () => {
		stubVerifyFetch();
		const env = makeEnv();
		const first = ( await (
			await register( env, 'https://dangling.example.com' )
		).json() ) as { token: string };
		await env.USAGE_KV.delete( `site:${ first.token }` );

		const spies = kvSpies( env );
		const res = await register( env, 'https://dangling.example.com' );
		expect( res.status ).toBe( 201 );
		expect( spies.get ).toHaveBeenCalledTimes( 6 );
		expect( spies.put ).toHaveBeenCalledTimes( 2 );
		expect( spies.delete ).not.toHaveBeenCalled();
	} );

	it( 'accepts one token for two verifying new hosts (replay within the TTL is accepted)', async () => {
		stubVerifyFetch();
		const env = makeEnv();
		const token = await testChallenge();
		for ( const site of [ 'https://one.example.com', 'https://two.example.com' ] ) {
			const res = await handleRegistration(
				makeRequest( { body: { site_url: site, challenge_token: token } } ),
				env
			);
			expect( res.status ).toBe( 201 );
		}
	} );

	it( 'refuses the sixth new site from one IP in an hour with 429 and no write', async () => {
		stubVerifyFetch();
		const env = makeEnv();
		const points = withMetrics( env );
		for ( let i = 1; i <= 5; i++ ) {
			expect(
				( await register( env, `https://site${ i }.example.com` ) ).status
			).toBe( 201 );
		}
		const spies = kvSpies( env );
		const log = vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		const res = await register( env, 'https://site6.example.com' );
		expect( res.status ).toBe( 429 );
		expect( await res.json() ).toEqual( {
			error: 'Too many registration attempts. Try again later.',
		} );
		expect( spies.put ).not.toHaveBeenCalled();
		expect( spies.get ).toHaveBeenCalledTimes( 5 );
		expect( points.at( -1 )?.blobs?.[ 5 ] ).toBe( 'reg_rate_limited' );
		expect( points.at( -1 )?.blobs?.[ 6 ] ).toBe( 'ip_hourly' );
		expect( log ).toHaveBeenCalledWith( 'registration_new_site_refused', {
			reason: 'ip_hourly',
		} );
		expect( JSON.stringify( log.mock.calls ) ).not.toContain( '198.51.100.20' );

		// Another IP is unaffected, and an existing site still gets its token.
		expect(
			(
				await register( env, 'https://site7.example.com', {
					'CF-Connecting-IP': '198.51.100.21',
				} )
			).status
		).toBe( 201 );
		expect(
			( await register( env, 'https://site1.example.com' ) ).status
		).toBe( 200 );
	} );

	it( 'counts IPv6 callers by their /48', async () => {
		stubVerifyFetch();
		const env = makeEnv();
		for ( let i = 1; i <= 5; i++ ) {
			const res = await register( env, `https://v6-${ i }.example.com`, {
				'CF-Connecting-IP': `2001:db8:aa:${ i }::1`,
			} );
			expect( res.status ).toBe( 201 );
		}
		vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		const same48 = await register( env, 'https://v6-6.example.com', {
			'CF-Connecting-IP': '2001:db8:aa:ffff::1',
		} );
		expect( same48.status ).toBe( 429 );
		const other48 = await register( env, 'https://v6-7.example.com', {
			'CF-Connecting-IP': '2001:db8:ab:1::1',
		} );
		expect( other48.status ).toBe( 201 );
	} );

	it( 'refuses new sites over the daily cap with 429, a daily_cap metric and log, and no write', async () => {
		stubVerifyFetch();
		const env = makeEnv( { REGISTRATION_DAILY_NEW_SITE_LIMIT: '2' } );
		const points = withMetrics( env );
		for ( const n of [ 1, 2 ] ) {
			const res = await register( env, `https://day${ n }.example.com`, {
				'CF-Connecting-IP': `198.51.100.${ n }`,
			} );
			expect( res.status ).toBe( 201 );
		}
		const spies = kvSpies( env );
		const log = vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		const res = await register( env, 'https://third.example.com', {
			'CF-Connecting-IP': '198.51.100.3',
		} );
		expect( res.status ).toBe( 429 );
		expect( spies.put ).not.toHaveBeenCalled();
		expect( points.at( -1 )?.blobs?.[ 6 ] ).toBe( 'daily_cap' );
		expect( log ).toHaveBeenCalledWith( 'registration_new_site_refused', {
			reason: 'daily_cap',
		} );
		expect( JSON.stringify( log.mock.calls ) ).not.toContain( 'third' );
	} );

	it( 'refuses a new site when the new-site burst limiter says no, keyed by the IPv6 /48', async () => {
		stubVerifyFetch();
		const keys: string[] = [];
		const env = makeEnv( {
			REGISTRATION_NEW_SITE_LIMITER: {
				limit: async ( { key }: { key: string } ) => {
					keys.push( key );
					return { success: false };
				},
			} as unknown as RateLimit,
		} );
		const points = withMetrics( env );
		const spies = kvSpies( env );
		vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		const res = await register( env, 'https://burst.example.com', {
			'CF-Connecting-IP': '2001:db8:1:2::99',
		} );
		expect( res.status ).toBe( 429 );
		expect( keys ).toEqual( [ 'new_site:2001:db8:1::/48' ] );
		expect( spies.put ).not.toHaveBeenCalled();
		expect( points.at( -1 )?.blobs?.[ 6 ] ).toBe( 'new_site_burst' );
	} );

	it( 'fails closed with 503 when the quota binding is missing or throws, without writing', async () => {
		const throwing = {
			idFromName: () => ( {} ),
			get: () => ( {
				reserve: async () => {
					throw new Error( 'do down' );
				},
			} ),
		} as unknown as Env[ 'REGISTRATION_QUOTA' ];
		for ( const quota of [ undefined, throwing ] ) {
			stubVerifyFetch();
			const env = makeEnv( { REGISTRATION_QUOTA: quota } );
			const points = withMetrics( env );
			const spies = kvSpies( env );
			vi.spyOn( console, 'log' ).mockImplementation( () => {} );
			const res = await register( env, 'https://new.example.com' );
			expect( res.status ).toBe( 503 );
			expect( await res.json() ).toEqual( {
				error: 'Registration temporarily unavailable',
			} );
			expect( spies.put ).not.toHaveBeenCalled();
			expect( points.at( -1 )?.blobs?.[ 6 ] ).toBe( 'quota_unavailable' );
		}
	} );

	it( 'still returns an existing site token when the quota is unavailable', async () => {
		stubVerifyFetch();
		const env = makeEnv();
		const first = ( await (
			await register( env, 'https://kept.example.com' )
		).json() ) as { token: string };
		env.REGISTRATION_QUOTA = undefined;
		const res = await register( env, 'https://kept.example.com' );
		expect( res.status ).toBe( 200 );
		expect( ( ( await res.json() ) as { token: string } ).token ).toBe(
			first.token
		);
	} );
} );

// ── Metrics ────────────────────────────────────────────────────────────────

describe( 'handleRegistration usage metrics', () => {
	it( 'records no datapoint for pre-attempt validation failures (invalid JSON, invalid site_url, missing challenge)', async () => {
		const env = makeEnv();
		const points = withMetrics( env );

		const badJson = new Request( 'https://worker.example.com/register', {
			method: 'POST',
			body: '{not json',
			headers: {
				'Content-Type': 'application/json',
				'CF-Connecting-IP': '127.0.0.1',
			},
		} );
		expect( ( await handleRegistration( badJson, env ) ).status ).toBe( 400 );

		const badUrl = await handleRegistration(
			makeRequest( { body: { site_url: 'not a url', challenge_token: 'x' } } ),
			env
		);
		expect( badUrl.status ).toBe( 400 );

		const noChallenge = await handleRegistration(
			makeRequest( { body: { site_url: 'https://good.example.com' } } ),
			env
		);
		expect( noChallenge.status ).toBe( 403 );

		expect( points ).toHaveLength( 0 );
	} );

	it( 'records the challenge failure kind on bad_challenge', async () => {
		const env = makeEnv();
		const points = withMetrics( env );
		await handleRegistration(
			makeRequest( {
				body: { site_url: 'https://good.example.com', challenge_token: 'zz' },
			} ),
			env
		);
		expect( points ).toHaveLength( 1 );
		expect( points[ 0 ].blobs?.[ 5 ] ).toBe( 'bad_challenge' );
		expect( points[ 0 ].blobs?.[ 6 ] ).toBe( 'malformed' );
	} );

	it( 'records registered, existing and verify_failed without leaking secrets or attacker URLs', async () => {
		const env = makeEnv();
		const points = withMetrics( env );

		stubVerifyFetch();
		const r1 = await register( env, 'https://www.good.example.com/' );
		const created = ( await r1.json() ) as {
			token: string;
			tier_sync_secret: string;
		};
		await register( env, 'https://www.good.example.com/' );

		const evil = 'https://evil-victim.example.org/secret-path';
		stubVerifyFetch( () => callbackResponse( '{}', 403 ) );
		const evilToken = await testChallenge();
		await handleRegistration(
			makeRequest( { body: { site_url: evil, challenge_token: evilToken } } ),
			env
		);

		expect( points ).toHaveLength( 3 );
		expect( points[ 0 ].blobs?.[ 5 ] ).toBe( 'registered' );
		expect( points[ 0 ].indexes ).toEqual( [ 'good.example.com' ] );
		expect( points[ 0 ].doubles?.[ 11 ] ).toBe( 1 );
		expect( points[ 1 ].blobs?.[ 5 ] ).toBe( 'existing' );
		expect( points[ 1 ].doubles?.[ 11 ] ).toBe( 0 );
		expect( points[ 2 ].blobs?.[ 5 ] ).toBe( 'verify_failed' );
		expect( points[ 2 ].blobs?.[ 6 ] ).toBe( 'http_forbidden' );
		expect( points[ 2 ].indexes ).toEqual( [ '' ] );
		expect( points[ 2 ].blobs?.[ 7 ] ).toMatch( /^[0-9a-f]{12}$/ );

		const dump = JSON.stringify( points );
		expect( dump ).not.toContain( 'evil-victim' );
		expect( dump ).not.toContain( 'secret-path' );
		expect( dump ).not.toContain( created.token );
		expect( dump ).not.toContain( created.tier_sync_secret );
		expect( dump ).not.toContain( evilToken );
	} );

	it( 'records no datapoint but still registers when the site sends X-Plume-No-Stats (#1015)', async () => {
		stubVerifyFetch();
		const env = makeEnv();
		const points = withMetrics( env );
		const res = await register( env, 'https://opted-out.example.com', {
			'X-Plume-No-Stats': '1',
		} );
		const { token } = ( await res.json() ) as { token: string };
		expect( res.status ).toBe( 201 );
		expect( points ).toHaveLength( 0 );
		expect( await env.USAGE_KV.get( `site:${ token }` ) ).not.toBeNull();
	} );
} );
