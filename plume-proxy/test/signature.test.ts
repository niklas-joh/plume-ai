import { describe, it, expect, vi, afterEach } from 'vitest';
import { createHmac } from 'node:crypto';
import {
	fromHex,
	hmacSha256,
	sha256Hex,
	toHex,
	verifyHmac,
} from '../src/signature';

const SECRET = 'sk_test_signing_secret';
const hmac = ( secret: string, data: string | Uint8Array ) =>
	createHmac( 'sha256', secret ).update( data ).digest( 'hex' );

afterEach( () => {
	vi.restoreAllMocks();
} );

describe( 'hex and SHA-256', () => {
	it( 'hashes a string to the hex the stored site_url keys use', async () => {
		expect( await sha256Hex( 'https://example.com' ) ).toBe(
			'100680ad546ce6a577f42f52df33b4cfdca756859e664b8d7de329b150d09ce9'
		);
	} );

	it( 'encodes each byte as two lower-case characters', () => {
		expect( toHex( new Uint8Array( [ 0, 15, 255 ] ) ) ).toBe( '000fff' );
	} );

	it( 'decodes hex in either case', () => {
		expect( fromHex( '000fFF' ) ).toEqual( new Uint8Array( [ 0, 15, 255 ] ) );
	} );

	it.each( [ '', 'a', 'abc', 'zz', '0x10', 'ab cd' ] )( 'refuses %j', ( value ) => {
		expect( fromHex( value ) ).toBeNull();
	} );
} );

describe( 'hmacSha256', () => {
	it( 'signs a string as its UTF-8 bytes', async () => {
		expect( toHex( await hmacSha256( SECRET, 'héllo' ) ) ).toBe(
			hmac( SECRET, 'héllo' )
		);
	} );

	it( 'stays correct with more secrets than it keeps keys for', async () => {
		const secrets = Array.from( { length: 25 }, ( _, i ) => `secret-${ i }` );
		for ( const secret of [ ...secrets, ...secrets ] ) {
			expect( toHex( await hmacSha256( secret, 'body' ) ) ).toBe(
				hmac( secret, 'body' )
			);
		}
	} );

	it( 'imports a key once for a repeat caller, for signing and verifying', async () => {
		const importKey = vi.spyOn( crypto.subtle, 'importKey' );
		const secret = 'imported-once';
		await hmacSha256( secret, 'a' );
		await hmacSha256( secret, 'b' );
		expect( await verifyHmac( 'c', hmac( secret, 'c' ), secret ) ).toBe( true );
		expect( importKey ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'tries again after an import that failed', async () => {
		const secret = 'fails-once';
		vi.spyOn( crypto.subtle, 'importKey' ).mockRejectedValueOnce(
			new Error( 'boom' )
		);
		await expect( hmacSha256( secret, 'a' ) ).rejects.toThrow( 'boom' );
		expect( toHex( await hmacSha256( secret, 'a' ) ) ).toBe( hmac( secret, 'a' ) );
	} );
} );

describe( 'verifyHmac', () => {
	const bytes = new TextEncoder().encode( '{"type":"license.created"}' );
	const good = hmac( SECRET, bytes );

	it( 'accepts the hex HMAC-SHA256 of the raw bytes', async () => {
		expect( await verifyHmac( bytes, good, SECRET ) ).toBe( true );
	} );

	it( 'accepts an upper-case hex signature', async () => {
		expect( await verifyHmac( bytes, good.toUpperCase(), SECRET ) ).toBe( true );
	} );

	it( 'rejects a signature made with another secret', async () => {
		expect( await verifyHmac( bytes, hmac( 'other', bytes ), SECRET ) ).toBe( false );
	} );

	it( 'rejects an empty signature or an empty secret', async () => {
		expect( await verifyHmac( bytes, '', SECRET ) ).toBe( false );
		expect( await verifyHmac( bytes, good, '' ) ).toBe( false );
	} );

	it( 'rejects when one byte changed', async () => {
		const altered = new Uint8Array( bytes );
		altered[ 3 ] ^= 0x01;
		expect( await verifyHmac( altered, good, SECRET ) ).toBe( false );
	} );

	it( 'verifies bytes that are not valid UTF-8 without decoding them', async () => {
		const raw = new Uint8Array( [ 0x7b, 0xff, 0xfe, 0x7d ] );
		const sig = hmac( SECRET, raw );
		expect( await verifyHmac( raw, sig, SECRET ) ).toBe( true );
		// Decoding would turn both bytes into U+FFFD, which signs differently.
		const decoded = new TextEncoder().encode( new TextDecoder().decode( raw ) );
		expect( await verifyHmac( decoded, sig, SECRET ) ).toBe( false );
	} );
} );
