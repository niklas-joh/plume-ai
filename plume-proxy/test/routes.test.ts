import { describe, it, expect } from 'vitest';
import worker from '../src/index';
import { makeEnv } from './helpers/kv-mock';

const makeCtx = () =>
	( {
		waitUntil: () => {},
		passThroughOnException: () => {},
	} ) as unknown as ExecutionContext;

const call = ( method: string, path: string, env = makeEnv() ) =>
	worker.fetch(
		new Request( `https://proxy.example${ path }`, { method } ),
		env,
		makeCtx()
	);

describe( 'request routing', () => {
	it.each( [
		[ 'GET', '/register' ],
		[ 'GET', '/v1/licence/link' ],
		[ 'GET', '/rotate-secret' ],
		[ 'GET', '/v1/chat' ],
		[ 'GET', '/v1/chat/background' ],
		[ 'GET', '/v1/chat/background/jobs' ],
		[ 'POST', '/v1/chat/background/jobs/abc' ],
		[ 'GET', '/v1/images' ],
		[ 'GET', '/v1/events' ],
		[ 'POST', '/v1/config' ],
		[ 'POST', '/v1/usage-breakdown' ],
		[ 'POST', '/activation-challenge' ],
		[ 'GET', '/webhooks/freemius' ],
	] )( 'answers 405 to %s %s', async ( method, path ) => {
		const res = await call( method, path );
		expect( res.status ).toBe( 405 );
	} );

	it.each( [
		'/',
		'/nope',
		'/v1/chat/',
		'/v1/chat/background/jobs/',
		'/v1/chat/background/jobs/a/b',
		'/__proto__',
		'/constructor',
	] )( 'answers 404 to an unknown path: %s', async ( path ) => {
		const res = await call( 'POST', path );
		expect( res.status ).toBe( 404 );
		expect( await res.json() ).toEqual( { error: 'Not found' } );
	} );

	it.each( [ '/dev/set-tier', '/dev/reset-usage', '/dev/set-usage' ] )(
		'hides %s where dev endpoints are off, whatever the method',
		async ( path ) => {
			expect( ( await call( 'GET', path ) ).status ).toBe( 404 );
			expect( ( await call( 'POST', path ) ).status ).toBe( 404 );
		}
	);

	it( 'answers 405 for a dev endpoint that is on but called with GET', async () => {
		const env = makeEnv( { DEV_ENDPOINTS_ENABLED: 'true' } );
		expect( ( await call( 'GET', '/dev/set-tier', env ) ).status ).toBe( 405 );
	} );

	it.each( [
		[ 'POST', '/v1/chat' ],
		[ 'POST', '/v1/chat/background' ],
		[ 'POST', '/v1/chat/background/jobs' ],
		[ 'GET', '/v1/chat/background/jobs/abc' ],
		[ 'POST', '/v1/images' ],
		[ 'GET', '/v1/config' ],
		[ 'GET', '/v1/usage-breakdown' ],
		[ 'POST', '/rotate-secret' ],
	] )( 'reaches the handler for %s %s, which asks for a token', async ( method, path ) => {
		const res = await call( method, path );
		expect( res.status ).toBe( 401 );
	} );

	// Each of these gives an answer no other handler gives, so a route wired to
	// the wrong handler shows up.
	it.each( [
		[ 'POST', '/register', 400, { error: 'Invalid JSON' } ],
		[ 'GET', '/activation-challenge', 200, { challenge: expect.any( String ) } ],
		[ 'POST', '/webhooks/freemius', 503, { error: 'not_configured' } ],
		[ 'POST', '/v1/licence/link', 503, { error: 'not_enabled' } ],
		[ 'POST', '/v1/events', 415, { error: 'unsupported_media_type' } ],
	] )( 'sends %s %s to its own handler', async ( method, path, status, body ) => {
		const res = await call( method as string, path as string );
		expect( res.status ).toBe( status );
		expect( await res.json() ).toEqual( body );
	} );
} );
