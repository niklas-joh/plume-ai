// src/challenge.ts

import type { Env } from './types';

/** How long a registration challenge stays valid, in seconds. */
export const CHALLENGE_TTL = 300;

/** Shortest signing secret accepted. A shorter one is treated as not set. */
export const CHALLENGE_MIN_SECRET_LENGTH = 32;

const MAC_CONTEXT = 'plume-challenge-v1|';
const TOKEN_PATTERN = /^[0-9a-f]{64}$/;
const EXPIRY_HEX_LENGTH = 8;
const NONCE_HEX_LENGTH = 24;
// Allowed clock difference when checking how far ahead an expiry is.
const EXPIRY_SLACK = 5;

let warnedMissingSecret = false;

/**
 * The signing secret, or null when stateless challenges are not switched on.
 *
 * The warning is logged once per isolate, because logs are sampled at 100%.
 *
 * @since NEXT_VERSION
 * @param {Env} env Worker environment bindings.
 * @return {string|null} The secret, or null when absent or shorter than the minimum.
 */
export function challengeSigningSecret( env: Env ): string | null {
	const secret = env.REGISTRATION_CHALLENGE_SECRET;
	if ( typeof secret === 'string' && secret.length >= CHALLENGE_MIN_SECRET_LENGTH ) {
		return secret;
	}
	if ( ! warnedMissingSecret ) {
		warnedMissingSecret = true;
		console.log( 'challenge_signing_secret_missing', {
			note: 'secret missing or shorter than 32 characters; challenges are stored in KV',
		} );
	}
	return null;
}

export function toHex( bytes: Uint8Array ): string {
	return Array.from( bytes )
		.map( ( b ) => b.toString( 16 ).padStart( 2, '0' ) )
		.join( '' );
}

async function sign( secret: string, expiryHex: string, nonceHex: string ): Promise< string > {
	const encoder = new TextEncoder();
	const key = await crypto.subtle.importKey(
		'raw',
		encoder.encode( secret ),
		{ name: 'HMAC', hash: 'SHA-256' },
		false,
		[ 'sign' ]
	);
	const mac = await crypto.subtle.sign(
		'HMAC',
		key,
		encoder.encode( `${ MAC_CONTEXT }${ expiryHex }${ nonceHex }` )
	);
	// The first 16 bytes (128 bits) fill the last 32 hex characters.
	return toHex( new Uint8Array( mac ).slice( 0, 16 ) );
}

/**
 * Compare two equal-length strings without leaking where they differ.
 *
 * Uses the Workers runtime's `crypto.subtle.timingSafeEqual` when it exists
 * (it does not under Node, where the tests run) and a full-length loop otherwise.
 *
 * @param {string} a First value.
 * @param {string} b Second value.
 * @return {boolean} True when equal.
 */
function constantTimeEqual( a: string, b: string ): boolean {
	const encoder = new TextEncoder();
	const left = encoder.encode( a );
	const right = encoder.encode( b );
	if ( left.length !== right.length ) {
		return false;
	}
	const native = (
		crypto.subtle as unknown as {
			timingSafeEqual?: ( x: Uint8Array, y: Uint8Array ) => boolean;
		}
	 ).timingSafeEqual;
	if ( typeof native === 'function' ) {
		return native.call( crypto.subtle, left, right );
	}
	let diff = 0;
	for ( let i = 0; i < left.length; i++ ) {
		diff |= left[ i ] ^ right[ i ];
	}
	return diff === 0;
}

/**
 * Issue a signed challenge. Nothing is stored.
 *
 * The token is 64 lowercase hex characters, because the plugin's
 * `activation-verify` route only accepts that shape: 8 for the expiry in seconds,
 * 24 for a random nonce and 32 for a truncated HMAC-SHA256 over both.
 *
 * @since NEXT_VERSION
 * @param {string} secret Signing secret from challengeSigningSecret().
 * @param {number} nowMs  Current time in milliseconds (a parameter for tests).
 * @return {Promise<string>} The challenge token.
 */
export async function issueSignedChallenge(
	secret: string,
	nowMs: number = Date.now()
): Promise< string > {
	const expiryHex = ( Math.floor( nowMs / 1000 ) + CHALLENGE_TTL )
		.toString( 16 )
		.padStart( EXPIRY_HEX_LENGTH, '0' );
	const nonce = new Uint8Array( NONCE_HEX_LENGTH / 2 );
	crypto.getRandomValues( nonce );
	const nonceHex = toHex( nonce );
	return expiryHex + nonceHex + ( await sign( secret, expiryHex, nonceHex ) );
}

/**
 * Check a signed challenge: shape, expiry, then the MAC. No KV access.
 *
 * Not single-use: the same token verifies until it expires. The site callback
 * and the per-IP cap on new registrations still apply to every registration.
 *
 * @since NEXT_VERSION
 * @param {string} secret Signing secret from challengeSigningSecret().
 * @param {string} token  Token the caller sent.
 * @param {number} nowMs  Current time in milliseconds (a parameter for tests).
 * @return {Promise<boolean>} True when the token is genuine and unexpired.
 */
export async function isValidSignedChallenge(
	secret: string,
	token: string,
	nowMs: number = Date.now()
): Promise< boolean > {
	if ( ! TOKEN_PATTERN.test( token ) ) {
		return false;
	}
	const expiryHex = token.slice( 0, EXPIRY_HEX_LENGTH );
	const nonceHex = token.slice(
		EXPIRY_HEX_LENGTH,
		EXPIRY_HEX_LENGTH + NONCE_HEX_LENGTH
	);
	const macHex = token.slice( EXPIRY_HEX_LENGTH + NONCE_HEX_LENGTH );
	const expiry = parseInt( expiryHex, 16 );
	const now = Math.floor( nowMs / 1000 );
	if ( expiry < now || expiry > now + CHALLENGE_TTL + EXPIRY_SLACK ) {
		return false;
	}
	return constantTimeEqual( await sign( secret, expiryHex, nonceHex ), macHex );
}
