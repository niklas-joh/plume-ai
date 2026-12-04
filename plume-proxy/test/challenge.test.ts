import { describe, it, expect } from 'vitest';
import {
	CHALLENGE_TTL,
	hasUsableSecret,
	issueChallenge,
	toHex,
	verifyChallenge,
} from '../src/challenge';

const SECRET = '0123456789abcdef'.repeat( 4 );
const NOW = 1_800_000_000;

/**
 * Replace two hex characters (one byte) of a token.
 *
 * @param {string} token Token.
 * @param {number} byte  Byte index.
 * @param {string} hex   Replacement byte as two hex characters.
 * @return {string} The changed token.
 */
function withByte( token: string, byte: number, hex: string ): string {
	return token.slice( 0, byte * 2 ) + hex + token.slice( byte * 2 + 2 );
}

function flipByte( token: string, byte: number ): string {
	const value = parseInt( token.slice( byte * 2, byte * 2 + 2 ), 16 ) ^ 0xff;
	return withByte( token, byte, value.toString( 16 ).padStart( 2, '0' ) );
}

describe( 'issueChallenge', () => {
	it( 'issues 64 lower-case hex characters with version byte 01', async () => {
		const token = await issueChallenge( SECRET, NOW );
		expect( token ).toMatch( /^[0-9a-f]{64}$/ );
		expect( token.slice( 0, 2 ) ).toBe( '01' );
	} );

	it( 'issues different tokens within the same second', async () => {
		const a = await issueChallenge( SECRET, NOW );
		const b = await issueChallenge( SECRET, NOW );
		expect( a ).not.toBe( b );
	} );

	it( 'encodes the issued-at time big-endian in bytes 1-4', async () => {
		const token = await issueChallenge( SECRET, NOW );
		expect( parseInt( token.slice( 2, 10 ), 16 ) ).toBe( NOW );
	} );
} );

describe( 'verifyChallenge', () => {
	it( 'accepts its own token', async () => {
		const token = await issueChallenge( SECRET, NOW );
		expect( await verifyChallenge( token, SECRET, NOW ) ).toBe( 'ok' );
	} );

	it( 'refuses malformed tokens', async () => {
		const token = await issueChallenge( SECRET, NOW );
		for ( const bad of [
			token.toUpperCase(),
			token.slice( 0, 63 ),
			token + '0',
			'z'.repeat( 64 ),
			'',
		] ) {
			expect( await verifyChallenge( bad, SECRET, NOW ) ).toBe( 'malformed' );
		}
	} );

	it( 'refuses an unknown version', async () => {
		const token = await issueChallenge( SECRET, NOW );
		expect(
			await verifyChallenge( withByte( token, 0, '02' ), SECRET, NOW )
		).toBe( 'unsupported_version' );
	} );

	it( 'refuses any change to the issued-at time, the nonce or the tag', async () => {
		const token = await issueChallenge( SECRET, NOW );
		for ( const byte of [ 1, 4, 5, 15, 16, 31 ] ) {
			expect(
				await verifyChallenge( flipByte( token, byte ), SECRET, NOW )
			).toBe( 'bad_signature' );
		}
	} );

	it( 'refuses a forged issued-at time even when it would be fresh', async () => {
		const old = await issueChallenge( SECRET, NOW - 3600 );
		const forged =
			old.slice( 0, 2 ) +
			NOW.toString( 16 ).padStart( 8, '0' ) +
			old.slice( 10 );
		expect( await verifyChallenge( forged, SECRET, NOW ) ).toBe( 'bad_signature' );
	} );

	it( 'refuses a token signed with another secret', async () => {
		const token = await issueChallenge( 'f'.repeat( 64 ), NOW );
		expect( await verifyChallenge( token, SECRET, NOW ) ).toBe( 'bad_signature' );
	} );

	it( 'never accepts an old random-format token', async () => {
		for ( let i = 0; i < 20; i++ ) {
			const random = toHex( crypto.getRandomValues( new Uint8Array( 32 ) ) );
			const forcedV1 = withByte( random, 0, '01' );
			expect( await verifyChallenge( forcedV1, SECRET, NOW ) ).not.toBe( 'ok' );
		}
	} );

	it( 'is valid for exactly CHALLENGE_TTL seconds', async () => {
		const token = await issueChallenge( SECRET, NOW );
		expect( await verifyChallenge( token, SECRET, NOW + CHALLENGE_TTL ) ).toBe( 'ok' );
		expect(
			await verifyChallenge( token, SECRET, NOW + CHALLENGE_TTL + 1 )
		).toBe( 'expired' );
	} );

	it( 'allows 30 seconds of clock skew and no more', async () => {
		const token = await issueChallenge( SECRET, NOW + 30 );
		expect( await verifyChallenge( token, SECRET, NOW ) ).toBe( 'ok' );
		const ahead = await issueChallenge( SECRET, NOW + 31 );
		expect( await verifyChallenge( ahead, SECRET, NOW ) ).toBe( 'not_yet_valid' );
	} );
} );

describe( 'hasUsableSecret', () => {
	it( 'needs at least 32 characters', () => {
		expect( hasUsableSecret( undefined ) ).toBe( false );
		expect( hasUsableSecret( '' ) ).toBe( false );
		expect( hasUsableSecret( 'x'.repeat( 31 ) ) ).toBe( false );
		expect( hasUsableSecret( 'x'.repeat( 32 ) ) ).toBe( true );
	} );
} );

describe( 'toHex', () => {
	it( 'matches the previous sha256() hex encoding', async () => {
		const digest = await crypto.subtle.digest(
			'SHA-256',
			new TextEncoder().encode( 'https://example.com' )
		);
		expect( toHex( digest ) ).toBe(
			'100680ad546ce6a577f42f52df33b4cfdca756859e664b8d7de329b150d09ce9'
		);
		expect( toHex( new Uint8Array( [ 0, 15, 255 ] ) ) ).toBe( '000fff' );
	} );
} );
