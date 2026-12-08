/// <reference types="@cloudflare/workers-types" />

// Its own file: the "flag ignored" log is once per isolate (module state), and
// Vitest gives each test file a fresh module.
import { describe, it, expect, vi, afterEach } from 'vitest';
import { handleRegistration } from '../src/registration';
import { makeEnv } from './helpers/kv-mock';
import { stubVerifyFetch, testChallenge } from './helpers/verify-fetch';

afterEach( () => {
	vi.restoreAllMocks();
	vi.unstubAllGlobals();
} );

async function registerVia( workerOrigin: string, siteUrl: string ) {
	const env = makeEnv( { REGISTRATION_ALLOW_PRIVATE_HOSTS: '1' } );
	return handleRegistration(
		new Request( `${ workerOrigin }/register`, {
			method: 'POST',
			body: JSON.stringify( {
				site_url: siteUrl,
				challenge_token: await testChallenge(),
			} ),
			headers: { 'CF-Connecting-IP': '203.0.113.9' },
		} ),
		env
	);
}

describe( 'REGISTRATION_ALLOW_PRIVATE_HOSTS', () => {
	it( 'is ignored on a deployed Worker host, logged once per isolate', async () => {
		const fetchMock = stubVerifyFetch();
		const log = vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		for ( const site of [ 'http://localhost:8888', 'https://203.0.113.5' ] ) {
			const res = await registerVia(
				'https://plume-proxy.example.workers.dev',
				site
			);
			expect( res.status ).toBe( 403 );
			expect( ( await res.json() ) as { reason: string } ).toMatchObject( {
				reason: 'network_error',
			} );
		}
		expect( fetchMock ).not.toHaveBeenCalled();
		expect(
			log.mock.calls.filter( ( c ) => c[ 0 ] === 'private_hosts_flag_ignored' )
		).toHaveLength( 1 );
		expect( log ).toHaveBeenCalledWith( 'private_hosts_flag_ignored' );
	} );

	it.each( [
		'http://localhost:8787',
		'http://127.0.0.1:8787',
		'http://[::1]:8787',
	] )( 'lets a localhost site register through a local Worker at %s', async ( origin ) => {
		const fetchMock = stubVerifyFetch();
		const res = await registerVia( origin, 'http://localhost:8888' );
		expect( res.status ).toBe( 201 );
		expect( String( fetchMock.mock.calls[ 0 ][ 0 ] ) ).toMatch(
			/^http:\/\/localhost:8888\/wp-json\/plume\/v1\/activation-verify\?/
		);
	} );

	it( 'does nothing on a local Worker when the flag is not set', async () => {
		const fetchMock = stubVerifyFetch();
		const res = await handleRegistration(
			new Request( 'http://localhost:8787/register', {
				method: 'POST',
				body: JSON.stringify( {
					site_url: 'http://localhost:8888',
					challenge_token: await testChallenge(),
				} ),
			} ),
			makeEnv()
		);
		expect( res.status ).toBe( 403 );
		expect( fetchMock ).not.toHaveBeenCalled();
	} );
} );
