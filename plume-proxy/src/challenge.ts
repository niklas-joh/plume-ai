// src/challenge.ts

/**
 * Stateless, signed registration challenges.
 *
 * `GET /activation-challenge` used to store every challenge in KV, so anyone
 * could spend the account's daily KV write budget without registering a
 * thing. The Worker now signs the challenge instead and checks the signature
 * on `POST /register`, which needs no storage at all.
 *
 * Why the token is exactly 64 lower-case hex characters: the plugin's
 * `/wp-json/plume/v1/activation-verify` route only accepts `^[0-9a-f]{64}$`,
 * so the signed token must keep that exact shape (32 bytes as hex) for every
 * plugin released since 1.8.0.
 *
 * Layout (version 1), 32 bytes:
 * - byte 0: version `0x01`;
 * - bytes 1-4: issued-at, Unix seconds, uint32 big-endian;
 * - bytes 5-15: 11 random bytes, so two tokens issued in one second differ;
 * - bytes 16-31: the first 16 bytes of
 *   `HMAC-SHA256( secret, "plume-reg-challenge:v1" ‖ bytes 0-15 )`.
 *
 * A token is valid for `CHALLENGE_TTL` seconds, which the plugin's transient
 * mirrors. Replay within that window is accepted on purpose: a KV write still
 * needs a site that answers the callback, and the new-site caps bound those.
 *
 * @since NEXT_VERSION
 */

/** Seconds a challenge stays valid. The plugin's transient uses the same TTL. @since NEXT_VERSION */
export const CHALLENGE_TTL = 300;

/** First byte of every token this format issues. @since NEXT_VERSION */
export const CHALLENGE_VERSION = 0x01;

/** Shortest `REGISTRATION_CHALLENGE_SECRET` the Worker accepts. @since NEXT_VERSION */
export const MIN_SECRET_LENGTH = 32;

/** Allowance for a Worker isolate whose clock runs ahead of the one that signed. */
const CLOCK_SKEW = 30;

const TOKEN_BYTES = 32;
const SIGNED_BYTES = 16;
const NONCE_BYTES = 11;
const MAC_DOMAIN = new TextEncoder().encode( 'plume-reg-challenge:v1' );

/**
 * Outcome of verifyChallenge(). Every value except `ok` is answered with the
 * same 403; the kind is only recorded as the metric's error code.
 *
 * @since NEXT_VERSION
 */
export type ChallengeCheck =
	| 'ok'
	| 'malformed'
	| 'unsupported_version'
	| 'bad_signature'
	| 'expired'
	| 'not_yet_valid';

let cachedKey: { secret: string; key: Promise< CryptoKey > } | null = null;

/**
 * Lower-case hex encoding, shared by every hash and token in the registration code.
 *
 * @since NEXT_VERSION
 * @param {ArrayBuffer|Uint8Array} bytes Raw bytes.
 * @return {string} Two hex characters per byte.
 */
export function toHex( bytes: ArrayBuffer | Uint8Array ): string {
	return Array.from(
		bytes instanceof Uint8Array ? bytes : new Uint8Array( bytes )
	)
		.map( ( b ) => b.toString( 16 ).padStart( 2, '0' ) )
		.join( '' );
}

/**
 * Whether the challenge secret is set and long enough to sign with.
 *
 * @since NEXT_VERSION
 * @param {string|undefined} secret `REGISTRATION_CHALLENGE_SECRET`.
 * @return {boolean} True when the secret can be used.
 */
export function hasUsableSecret( secret: string | undefined ): secret is string {
	return typeof secret === 'string' && secret.length >= MIN_SECRET_LENGTH;
}

/**
 * HMAC-SHA256 with the challenge secret. The imported key is cached per
 * isolate, so a request costs one sign and no key import.
 *
 * @since NEXT_VERSION
 * @param {string}     secret Challenge secret.
 * @param {Uint8Array} data   Message.
 * @return {Promise<Uint8Array>} The 32-byte MAC.
 */
export async function hmacSha256(
	secret: string,
	data: Uint8Array
): Promise< Uint8Array > {
	if ( cachedKey === null || cachedKey.secret !== secret ) {
		cachedKey = {
			secret,
			key: crypto.subtle.importKey(
				'raw',
				new TextEncoder().encode( secret ),
				{ name: 'HMAC', hash: 'SHA-256' },
				false,
				[ 'sign' ]
			),
		};
	}
	const key = await cachedKey.key;
	return new Uint8Array( await crypto.subtle.sign( 'HMAC', key, data ) );
}

/**
 * The 16-byte tag over the signed part of a token.
 *
 * @param {string}     secret Challenge secret.
 * @param {Uint8Array} signed Bytes 0-15 of the token.
 * @return {Promise<Uint8Array>} Truncated MAC.
 */
async function tagFor( secret: string, signed: Uint8Array ): Promise< Uint8Array > {
	const message = new Uint8Array( MAC_DOMAIN.length + signed.length );
	message.set( MAC_DOMAIN );
	message.set( signed, MAC_DOMAIN.length );
	return ( await hmacSha256( secret, message ) ).slice( 0, TOKEN_BYTES - SIGNED_BYTES );
}

/**
 * Issue a signed challenge.
 *
 * @since NEXT_VERSION
 * @param {string} secret     Challenge secret (checked with hasUsableSecret() first).
 * @param {number} nowSeconds Current Unix time in seconds; injectable for tests.
 * @return {Promise<string>} 64 lower-case hex characters.
 */
export async function issueChallenge(
	secret: string,
	nowSeconds: number = Math.floor( Date.now() / 1000 )
): Promise< string > {
	const token = new Uint8Array( TOKEN_BYTES );
	token[ 0 ] = CHALLENGE_VERSION;
	new DataView( token.buffer ).setUint32( 1, nowSeconds >>> 0, false );
	crypto.getRandomValues( token.subarray( 5, 5 + NONCE_BYTES ) );
	token.set( await tagFor( secret, token.subarray( 0, SIGNED_BYTES ) ), SIGNED_BYTES );
	return toHex( token );
}

/**
 * Check a challenge without any storage. The signature is checked before the
 * time, so an unsigned token never learns whether its timestamp would pass.
 *
 * @since NEXT_VERSION
 * @param {string} token      Token from the request body.
 * @param {string} secret     Challenge secret.
 * @param {number} nowSeconds Current Unix time in seconds; injectable for tests.
 * @return {Promise<ChallengeCheck>} `ok`, or why the token is refused.
 */
export async function verifyChallenge(
	token: string,
	secret: string,
	nowSeconds: number = Math.floor( Date.now() / 1000 )
): Promise< ChallengeCheck > {
	if ( ! /^[0-9a-f]{64}$/.test( token ) ) {
		return 'malformed';
	}
	const bytes = new Uint8Array( TOKEN_BYTES );
	for ( let i = 0; i < TOKEN_BYTES; i++ ) {
		bytes[ i ] = parseInt( token.slice( i * 2, i * 2 + 2 ), 16 );
	}
	if ( bytes[ 0 ] !== CHALLENGE_VERSION ) {
		return 'unsupported_version';
	}
	const expected = await tagFor( secret, bytes.subarray( 0, SIGNED_BYTES ) );
	// Constant-time: crypto.subtle.verify() needs the full 32-byte MAC, and
	// timingSafeEqual() does not exist in the Node test runtime.
	let diff = 0;
	for ( let i = 0; i < expected.length; i++ ) {
		diff |= expected[ i ] ^ bytes[ SIGNED_BYTES + i ];
	}
	if ( diff !== 0 ) {
		return 'bad_signature';
	}
	const issuedAt = new DataView( bytes.buffer ).getUint32( 1, false );
	if ( issuedAt > nowSeconds + CLOCK_SKEW ) {
		return 'not_yet_valid';
	}
	if ( nowSeconds > issuedAt + CHALLENGE_TTL ) {
		return 'expired';
	}
	return 'ok';
}
