/// <reference types="@cloudflare/workers-types" />

import { describe, it, expect, vi, afterEach } from 'vitest';
import {
	CHALLENGE_TTL,
	isValidSignedChallenge,
	issueSignedChallenge,
} from '../src/challenge';
import {
	handleActivationChallenge,
	handleRegistration,
} from '../src/registration';
import { makeEnv } from './helpers/kv-mock';
import type { Env } from '../src/types';

afterEach( () => {
	vi.restoreAllMocks();
	vi.unstubAllGlobals();
} );

const SECRET = 's'.repeat( 40 );
const OTHER_SECRET = 'o'.repeat( 40 );

function challengeRequest(): Request {
	return new Request( 'https://worker.example.com/activation-challenge', {
		method: 'GET',
		headers: { 'CF-Connecting-IP': '203.0.113.7' },
	} );
}

function registerRequest( siteUrl: string, token: string ): Request {
	return new Request( 'https://worker.example.com/register', {
		method: 'POST',
		body: JSON.stringify( { site_url: siteUrl, challenge_token: token } ),
		headers: {
			'Content-Type': 'application/json',
			'CF-Connecting-IP': '203.0.113.7',
		},
	} );
}

function signedEnv(): Env {
	const env = makeEnv();
	env.REGISTRATION_CHALLENGE_SECRET = SECRET;
	return env;
}

function stubFetchOk() {
	const fetchMock = vi
		.fn()
		.mockImplementation( async () => new Response( '{}', { status: 200 } ) );
	vi.stubGlobal( 'fetch', fetchMock );
	return fetchMock;
}

function flip( token: string, index: number ): string {
	const replacement = token[ index ] === 'a' ? 'b' : 'a';
	return token.slice( 0, index ) + replacement + token.slice( index + 1 );
}

describe( 'signed challenge token', () => {
	it( 'is 64 lowercase hex characters, the shape the plugin route accepts', async () => {
		const token = await issueSignedChallenge( SECRET );
		expect( token ).toMatch( /^[0-9a-f]{64}$/ );
	} );

	it( 'differs every time', async () => {
		const a = await issueSignedChallenge( SECRET );
		const b = await issueSignedChallenge( SECRET );
		expect( a ).not.toBe( b );
	} );

	it( 'verifies until it expires and not after', async () => {
		const now = 1_800_000_000_000;
		const token = await issueSignedChallenge( SECRET, now );
		expect( await isValidSignedChallenge( SECRET, token, now ) ).toBe( true );
		expect(
			await isValidSignedChallenge(
				SECRET,
				token,
				now + ( CHALLENGE_TTL - 1 ) * 1000
			)
		).toBe( true );
		expect(
			await isValidSignedChallenge(
				SECRET,
				token,
				now + ( CHALLENGE_TTL + 2 ) * 1000
			)
		).toBe( false );
	} );

	it( 'rejects a token signed with another secret', async () => {
		const token = await issueSignedChallenge( OTHER_SECRET );
		expect( await isValidSignedChallenge( SECRET, token ) ).toBe( false );
	} );

	it( 'rejects a token changed in its expiry, nonce or signature', async () => {
		const token = await issueSignedChallenge( SECRET );
		for ( const index of [ 0, 7, 8, 31, 32, 63 ] ) {
			expect(
				await isValidSignedChallenge( SECRET, flip( token, index ) )
			).toBe( false );
		}
	} );

	it( 'rejects an expiry pushed into the future even if the rest is intact', async () => {
		const now = 1_800_000_000_000;
		const token = await issueSignedChallenge( SECRET, now );
		const farFuture = ( Math.floor( now / 1000 ) + 86_400 )
			.toString( 16 )
			.padStart( 8, '0' );
		expect(
			await isValidSignedChallenge(
				SECRET,
				farFuture + token.slice( 8 ),
				now
			)
		).toBe( false );
	} );

	it( 'rejects the wrong length, upper case and non-hex', async () => {
		const token = await issueSignedChallenge( SECRET );
		for ( const bad of [
			'',
			'a'.repeat( 64 ),
			token.slice( 1 ),
			token + 'a',
			token.toUpperCase(),
			'z'.repeat( 64 ),
		] ) {
			expect( await isValidSignedChallenge( SECRET, bad ) ).toBe( false );
		}
	} );
} );

describe( '/activation-challenge with a signing secret', () => {
	it( 'issues a token with no KV reads or writes at all', async () => {
		const env = signedEnv();
		const get = vi.spyOn( env.USAGE_KV, 'get' );
		const put = vi.spyOn( env.USAGE_KV, 'put' );
		const del = vi.spyOn( env.USAGE_KV, 'delete' );

		const res = await handleActivationChallenge( challengeRequest(), env );

		expect( res.status ).toBe( 200 );
		const { challenge } = ( await res.json() ) as { challenge: string };
		expect( challenge ).toMatch( /^[0-9a-f]{64}$/ );
		expect( get ).not.toHaveBeenCalled();
		expect( put ).not.toHaveBeenCalled();
		expect( del ).not.toHaveBeenCalled();
	} );

	it( 'keeps no hourly counter: many requests never hit the 20 an hour cap', async () => {
		const env = signedEnv();
		for ( let i = 0; i < 25; i++ ) {
			const res = await handleActivationChallenge( challengeRequest(), env );
			expect( res.status ).toBe( 200 );
		}
	} );

	it( 'still answers 429 when the IP limiter refuses', async () => {
		const env = signedEnv();
		env.REGISTRATION_IP_LIMITER = {
			limit: async () => ( { success: false } ),
		} as unknown as RateLimit;
		const res = await handleActivationChallenge( challengeRequest(), env );
		expect( res.status ).toBe( 429 );
	} );
} );

describe( '/register with a signing secret', () => {
	it( 'registers with a signed challenge and never touches a challenge key', async () => {
		const env = signedEnv();
		stubFetchOk();
		const { challenge } = ( await (
			await handleActivationChallenge( challengeRequest(), env )
		 ).json() ) as { challenge: string };
		const get = vi.spyOn( env.USAGE_KV, 'get' );
		const put = vi.spyOn( env.USAGE_KV, 'put' );
		const del = vi.spyOn( env.USAGE_KV, 'delete' );

		const res = await handleRegistration(
			registerRequest( 'https://good.example.com', challenge ),
			env
		);

		expect( res.status ).toBe( 201 );
		const keys = [
			...get.mock.calls,
			...put.mock.calls,
			...del.mock.calls,
		].map( ( call ) => String( call[ 0 ] ) );
		expect( keys.some( ( key ) => key.startsWith( 'challenge' ) ) ).toBe(
			false
		);
		expect( del ).not.toHaveBeenCalled();
	} );

	it( 'refuses a forged token with 403 before fetching the site', async () => {
		const env = signedEnv();
		const fetchMock = stubFetchOk();
		const forged = await issueSignedChallenge( OTHER_SECRET );

		const res = await handleRegistration(
			registerRequest( 'https://good.example.com', forged ),
			env
		);

		expect( res.status ).toBe( 403 );
		expect( await res.json() ).toEqual( {
			error: 'Invalid or expired challenge',
		} );
		expect( fetchMock ).not.toHaveBeenCalled();
	} );

	it( 'refuses an old KV challenge once signing is on', async () => {
		const env = signedEnv();
		const fetchMock = stubFetchOk();
		const legacy = 'c'.repeat( 64 );
		await env.USAGE_KV.put( `challenge:${ legacy }`, '1' );
		const res = await handleRegistration(
			registerRequest( 'https://good.example.com', legacy ),
			env
		);
		expect( res.status ).toBe( 403 );
		expect( fetchMock ).not.toHaveBeenCalled();
	} );

	it( 'still caps new registrations per IP, even when one token is replayed', async () => {
		const env = signedEnv();
		stubFetchOk();
		const { challenge } = ( await (
			await handleActivationChallenge( challengeRequest(), env )
		 ).json() ) as { challenge: string };

		const statuses: number[] = [];
		for ( let i = 0; i < 7; i++ ) {
			const res = await handleRegistration(
				registerRequest( `https://site-${ i }.example.com`, challenge ),
				env
			);
			statuses.push( res.status );
		}

		expect( statuses ).toEqual( [ 201, 201, 201, 201, 201, 429, 429 ] );
	} );
} );

describe( 'without a usable signing secret', () => {
	it.each( [ [ undefined ], [ '' ], [ 'too-short' ] ] )(
		'falls back to the KV challenge for %s',
		async ( secret ) => {
			const env = makeEnv();
			env.REGISTRATION_CHALLENGE_SECRET = secret;
			const put = vi.spyOn( env.USAGE_KV, 'put' );
			vi.spyOn( console, 'log' ).mockImplementation( () => {} );

			const res = await handleActivationChallenge( challengeRequest(), env );

			expect( res.status ).toBe( 200 );
			const { challenge } = ( await res.json() ) as { challenge: string };
			expect( await env.USAGE_KV.get( `challenge:${ challenge }` ) ).toBe(
				'1'
			);
			expect( put ).toHaveBeenCalledTimes( 2 );
		}
	);
} );
