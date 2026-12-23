/// <reference types="@cloudflare/workers-types" />

import { describe, it, expect, vi, afterEach } from 'vitest';
import {
	BLOCKLIST_KEY,
	SITE_BLOCKED_REASON,
	isSiteBlocked,
	normaliseEntry,
	normaliseHost,
} from '../src/blocklist';
import { makeEnv } from './helpers/kv-mock';
import type { Env } from '../src/types';

afterEach( () => {
	vi.restoreAllMocks();
} );

async function envWithList( value: unknown, raw = false ) {
	const env = makeEnv();
	await env.USAGE_KV.put(
		BLOCKLIST_KEY,
		raw ? ( value as string ) : JSON.stringify( value )
	);
	return env;
}

describe( 'constants', () => {
	it( 'pins the key and the reason the plugin relies on', () => {
		expect( BLOCKLIST_KEY ).toBe( 'config:blocklist' );
		expect( SITE_BLOCKED_REASON ).toBe( 'site_blocked' );
	} );
} );

describe( 'normaliseHost', () => {
	it( 'ignores scheme, port, path and query, and lowercases', () => {
		expect( normaliseHost( 'HTTPS://Bad.RU:8443/a/b?c=d' ) ).toBe( 'bad.ru' );
	} );

	it( 'strips every trailing dot', () => {
		expect( normaliseHost( 'https://bad.ru...' ) ).toBe( 'bad.ru' );
	} );

	it( 'keeps www.', () => {
		expect( normaliseHost( 'https://www.bad.ru/' ) ).toBe( 'www.bad.ru' );
	} );

	it( 'turns an IDN host into punycode', () => {
		expect( normaliseHost( 'https://bücher.example/' ) ).toBe(
			'xn--bcher-kva.example'
		);
	} );

	it( 'uses the host the Worker would fetch, not userinfo', () => {
		expect( normaliseHost( 'https://bad.ru@good.com/' ) ).toBe( 'good.com' );
	} );

	it( 'returns null for unparseable input', () => {
		expect( normaliseHost( 'not a url' ) ).toBeNull();
		expect( normaliseHost( '' ) ).toBeNull();
	} );
} );

describe( 'normaliseEntry', () => {
	it( 'accepts a bare domain', () => {
		expect( normaliseEntry( 'bad.ru' ) ).toBe( 'bad.ru' );
	} );

	it( 'strips a leading wildcard or dot', () => {
		expect( normaliseEntry( '*.bad.ru' ) ).toBe( 'bad.ru' );
		expect( normaliseEntry( '.bad.ru' ) ).toBe( 'bad.ru' );
	} );

	it( 'normalises case, scheme, path and port', () => {
		expect( normaliseEntry( 'BAD.RU' ) ).toBe( 'bad.ru' );
		expect( normaliseEntry( 'https://bad.ru/x' ) ).toBe( 'bad.ru' );
		expect( normaliseEntry( 'bad.ru:8080' ) ).toBe( 'bad.ru' );
		expect( normaliseEntry( '  bad.ru  ' ) ).toBe( 'bad.ru' );
	} );

	it( 'strips a wildcard written after a scheme, and rejects any other asterisk', () => {
		expect( normaliseEntry( 'https://*.bad.ru' ) ).toBe( 'bad.ru' );
		expect( normaliseEntry( 'bad*.ru' ) ).toBeNull();
	} );

	it( 'turns a Unicode entry into punycode', () => {
		expect( normaliseEntry( 'bücher.example' ) ).toBe(
			'xn--bcher-kva.example'
		);
	} );

	it( 'strips every trailing dot', () => {
		expect( normaliseEntry( 'bad.ru...' ) ).toBe( 'bad.ru' );
	} );

	it( 'rejects single-label, empty and non-string entries', () => {
		expect( normaliseEntry( 'ru' ) ).toBeNull();
		expect( normaliseEntry( 'com' ) ).toBeNull();
		expect( normaliseEntry( 'localhost' ) ).toBeNull();
		expect( normaliseEntry( '' ) ).toBeNull();
		expect( normaliseEntry( '   ' ) ).toBeNull();
		expect( normaliseEntry( 42 as unknown as string ) ).toBeNull();
		expect( normaliseEntry( null as unknown as string ) ).toBeNull();
	} );

	it( 'rejects unparseable entries', () => {
		expect( normaliseEntry( 'http://' ) ).toBeNull();
		expect( normaliseEntry( 'a b.ru' ) ).toBeNull();
	} );
} );

describe( 'isSiteBlocked', () => {
	it( 'is false, with no warning, when the key is absent', async () => {
		const warn = vi.spyOn( console, 'warn' ).mockImplementation( () => {} );
		expect( await isSiteBlocked( makeEnv(), 'https://bad.ru' ) ).toBe( false );
		expect( warn ).not.toHaveBeenCalled();
	} );

	it( 'blocks an exact match', async () => {
		const env = await envWithList( { domains: [ 'bad.ru' ] } );
		expect( await isSiteBlocked( env, 'https://bad.ru/' ) ).toBe( true );
	} );

	it( 'blocks every subdomain, including www.', async () => {
		const env = await envWithList( { domains: [ 'bad.ru' ] } );
		expect( await isSiteBlocked( env, 'https://shop.bad.ru' ) ).toBe( true );
		expect( await isSiteBlocked( env, 'https://www.bad.ru' ) ).toBe( true );
		expect( await isSiteBlocked( env, 'https://a.b.bad.ru/x' ) ).toBe( true );
	} );

	it( 'does not match a host that merely ends with the same letters', async () => {
		const env = await envWithList( { domains: [ 'bad.ru' ] } );
		expect( await isSiteBlocked( env, 'https://notbad.ru' ) ).toBe( false );
	} );

	it( 'does not match a parent of a listed subdomain', async () => {
		const env = await envWithList( { domains: [ 'shop.bad.ru' ] } );
		expect( await isSiteBlocked( env, 'https://bad.ru' ) ).toBe( false );
	} );

	it( 'matches a Unicode entry against the punycode request host', async () => {
		const env = await envWithList( { domains: [ 'bücher.example' ] } );
		expect( await isSiteBlocked( env, 'https://bücher.example' ) ).toBe(
			true
		);
		expect(
			await isSiteBlocked( env, 'https://xn--bcher-kva.example' )
		).toBe( true );
	} );

	it( 'ignores a trailing-dot variant of the host', async () => {
		const env = await envWithList( { domains: [ 'bad.ru' ] } );
		expect( await isSiteBlocked( env, 'https://bad.ru../' ) ).toBe( true );
	} );

	it( 'never turns a TLD entry into country blocking', async () => {
		const warn = vi.spyOn( console, 'warn' ).mockImplementation( () => {} );
		const env = await envWithList( { domains: [ 'ru', 'com' ] } );
		expect( await isSiteBlocked( env, 'https://bad.ru' ) ).toBe( false );
		expect( await isSiteBlocked( env, 'https://example.com' ) ).toBe(
			false
		);
		expect( warn ).toHaveBeenCalledWith( 'blocklist: 2 entries ignored' );
	} );

	it( 'matches an IPv4 literal exactly and never by suffix', async () => {
		const env = await envWithList( { domains: [ '203.0.113.9' ] } );
		expect( await isSiteBlocked( env, 'http://203.0.113.9/' ) ).toBe( true );
		expect( await isSiteBlocked( env, 'http://1203.0.113.9/' ) ).toBe(
			false
		);
		expect( await isSiteBlocked( env, 'http://x.203.0.113.9/' ) ).toBe(
			false
		);
	} );

	it( 'does not match an IPv4 host against an unrelated domain entry', async () => {
		const env = await envWithList( { domains: [ 'bad.ru' ] } );
		expect( await isSiteBlocked( env, 'http://203.0.113.9/' ) ).toBe( false );
	} );

	it( 'leaves localhost and staging hosts alone', async () => {
		const env = await envWithList( { domains: [ 'bad.ru' ] } );
		expect( await isSiteBlocked( env, 'http://localhost:8080' ) ).toBe(
			false
		);
		expect(
			await isSiteBlocked( env, 'https://staging4.example.eu' )
		).toBe( false );
	} );

	it( 'is false for an unparseable site URL', async () => {
		const env = await envWithList( { domains: [ 'bad.ru' ] } );
		expect( await isSiteBlocked( env, 'not a url' ) ).toBe( false );
	} );

} );

describe( 'how long a blocklist is kept', () => {
	afterEach( () => {
		vi.useRealTimers();
	} );

	const put = ( env: Env, domains: string[] ) =>
		env.USAGE_KV.put( BLOCKLIST_KEY, JSON.stringify( { domains } ) );
	const blocked = ( env: Env ) => isSiteBlocked( env, 'https://bad.ru' );

	it( 'asks KV for its shortest edge cache', async () => {
		const env = await envWithList( { domains: [ 'bad.ru' ] } );
		const get = vi.spyOn( env.USAGE_KV, 'get' );
		await blocked( env );
		expect( get ).toHaveBeenCalledWith( BLOCKLIST_KEY, { cacheTtl: 30 } );
	} );

	it( 'applies an edit after 30 seconds, without a read before then', async () => {
		vi.useFakeTimers( { toFake: [ 'Date' ] } );
		const env = await envWithList( { domains: [] } );
		expect( await blocked( env ) ).toBe( false );
		await put( env, [ 'bad.ru' ] );
		const get = vi.spyOn( env.USAGE_KV, 'get' );

		vi.advanceTimersByTime( 29_999 );
		expect( await blocked( env ) ).toBe( false );
		expect( get ).not.toHaveBeenCalled();

		vi.advanceTimersByTime( 1 );
		expect( await blocked( env ) ).toBe( true );
		expect( get ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'counts the 30 seconds from before a slow read', async () => {
		vi.useFakeTimers( { toFake: [ 'Date' ] } );
		const env = await envWithList( { domains: [] } );
		const get = vi.spyOn( env.USAGE_KV, 'get' );
		get.mockImplementationOnce( ( async () => {
			vi.advanceTimersByTime( 10_000 );
			return null;
		} ) as never );
		await blocked( env );
		await put( env, [ 'bad.ru' ] );

		vi.advanceTimersByTime( 20_000 );
		expect( await blocked( env ) ).toBe( true );
	} );

	it( 'remembers that there is no list', async () => {
		const env = makeEnv();
		const get = vi.spyOn( env.USAGE_KV, 'get' );
		await blocked( env );
		await blocked( env );
		expect( get ).toHaveBeenCalledTimes( 1 );
	} );

	it.each( [
		[ 'a failed read', null ],
		[ 'bad JSON', '{' ],
		[ 'the wrong shape', '[]' ],
	] )( 'does not keep %s: the next call reads again', async ( _label, stored ) => {
		vi.spyOn( console, 'warn' ).mockImplementation( () => {} );
		const env = makeEnv();
		if ( stored === null ) {
			vi.spyOn( env.USAGE_KV, 'get' ).mockRejectedValueOnce(
				new Error( 'KV down' ) as never
			);
		} else {
			await env.USAGE_KV.put( BLOCKLIST_KEY, stored );
		}
		expect( await blocked( env ) ).toBe( false );
		await put( env, [ 'bad.ru' ] );
		expect( await blocked( env ) ).toBe( true );
	} );

	it( 'never shares a list between two environments', async () => {
		expect( await blocked( await envWithList( { domains: [ 'bad.ru' ] } ) ) ).toBe( true );
		expect( await blocked( await envWithList( { domains: [] } ) ) ).toBe( false );
	} );
} );

describe( 'isSiteBlocked fails open, visibly and without content', () => {
	function lastWarning( warn: ReturnType< typeof vi.spyOn > ): string {
		return warn.mock.calls.map( ( c ) => c.join( ' ' ) ).join( '|' );
	}

	it( 'corrupt JSON: parse failed', async () => {
		const warn = vi.spyOn( console, 'warn' ).mockImplementation( () => {} );
		const env = await envWithList( '{"domains":["secret-bad.ru"', true );
		expect( await isSiteBlocked( env, 'https://secret-bad.ru' ) ).toBe(
			false
		);
		expect( warn ).toHaveBeenCalledWith( 'blocklist: parse failed' );
		expect( lastWarning( warn ) ).not.toContain( 'secret-bad' );
	} );

	it( 'a top-level array: unexpected shape', async () => {
		const warn = vi.spyOn( console, 'warn' ).mockImplementation( () => {} );
		const env = await envWithList( [ 'secret-bad.ru' ] );
		expect( await isSiteBlocked( env, 'https://secret-bad.ru' ) ).toBe(
			false
		);
		expect( warn ).toHaveBeenCalledWith( 'blocklist: unexpected shape' );
		expect( lastWarning( warn ) ).not.toContain( 'secret-bad' );
	} );

	it( 'a missing domains field: unexpected shape', async () => {
		const warn = vi.spyOn( console, 'warn' ).mockImplementation( () => {} );
		const env = await envWithList( { sites: [ 'secret-bad.ru' ] } );
		expect( await isSiteBlocked( env, 'https://secret-bad.ru' ) ).toBe(
			false
		);
		expect( warn ).toHaveBeenCalledWith( 'blocklist: unexpected shape' );
	} );

	it( 'a mixed list: valid entries still block and the count is logged', async () => {
		const warn = vi.spyOn( console, 'warn' ).mockImplementation( () => {} );
		const env = await envWithList( {
			domains: [ 'secret-bad.ru', 42, '', 'ru' ],
		} );
		expect( await isSiteBlocked( env, 'https://secret-bad.ru' ) ).toBe(
			true
		);
		expect( warn ).toHaveBeenCalledWith( 'blocklist: 3 entries ignored' );
		expect( lastWarning( warn ) ).not.toContain( 'secret-bad' );
	} );

	it( 'a KV error: read failed', async () => {
		const warn = vi.spyOn( console, 'warn' ).mockImplementation( () => {} );
		const env = makeEnv();
		vi.spyOn( env.USAGE_KV, 'get' ).mockRejectedValue(
			new Error( 'KV down for https://secret-bad.ru' )
		);
		expect( await isSiteBlocked( env, 'https://secret-bad.ru' ) ).toBe(
			false
		);
		expect( warn ).toHaveBeenCalledWith( 'blocklist: read failed' );
		expect( lastWarning( warn ) ).not.toContain( 'secret-bad' );
	} );
} );
