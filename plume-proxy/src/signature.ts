// src/signature.ts
// The Worker's one place for hashing, hex and HMAC-SHA-256: webhook and dev
// endpoint signatures, registration challenges and tier pushes all go through it.

/**
 * Most imported HMAC keys kept at once. The Worker's own secrets are two; the
 * rest of the room is for per-site secrets (tier pushes, dev endpoints).
 */
const MAX_CACHED_KEYS = 10;

/**
 * Imported keys, by secret. The key itself is kept, never the import promise, so
 * no request waits on work another request started and a failed import leaves
 * nothing behind.
 */
const keys = new Map< string, CryptoKey >();

async function hmacKey( secret: string ): Promise< CryptoKey > {
	const cached = keys.get( secret );
	if ( cached ) {
		return cached;
	}
	const key = await crypto.subtle.importKey(
		'raw',
		new TextEncoder().encode( secret ),
		{ name: 'HMAC', hash: 'SHA-256' },
		false,
		[ 'sign', 'verify' ]
	);
	if ( keys.size >= MAX_CACHED_KEYS ) {
		keys.delete( keys.keys().next().value as string );
	}
	keys.set( secret, key );
	return key;
}

/**
 * Lower-case hex encoding, shared by every hash and token in the Worker.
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
 * Decode a hex string, in either case.
 *
 * @since NEXT_VERSION
 * @param {string} hex Hex characters.
 * @return {Uint8Array|null} The bytes, or null when the input is empty, of odd
 *                           length or not hex.
 */
export function fromHex( hex: string ): Uint8Array | null {
	if ( ! hex || hex.length % 2 !== 0 || ! /^[0-9a-f]+$/i.test( hex ) ) {
		return null;
	}
	const bytes = new Uint8Array( hex.length / 2 );
	for ( let i = 0; i < hex.length; i += 2 ) {
		bytes[ i / 2 ] = parseInt( hex.slice( i, i + 2 ), 16 );
	}
	return bytes;
}

/**
 * SHA-256 of a string, as hex.
 *
 * @since NEXT_VERSION
 * @param {string} input Text, hashed as its UTF-8 bytes.
 * @return {Promise<string>} 64 hex characters.
 */
export async function sha256Hex( input: string ): Promise< string > {
	return toHex(
		await crypto.subtle.digest( 'SHA-256', new TextEncoder().encode( input ) )
	);
}

/**
 * HMAC-SHA-256. The imported key is cached per isolate, so a repeat caller pays
 * for one sign and no key import.
 *
 * @since NEXT_VERSION
 * @param {string}            secret Raw HMAC secret key.
 * @param {string|Uint8Array} data   Message; a string is signed as its UTF-8 bytes.
 * @return {Promise<Uint8Array>} The 32-byte MAC.
 */
export async function hmacSha256(
	secret: string,
	data: string | Uint8Array
): Promise< Uint8Array > {
	return new Uint8Array(
		await crypto.subtle.sign(
			'HMAC',
			await hmacKey( secret ),
			typeof data === 'string' ? new TextEncoder().encode( data ) : data
		)
	);
}

/**
 * Verify a hex-encoded HMAC-SHA-256 signature over a body using secret, in
 * constant time.
 *
 * Returns false for any invalid input (malformed hex, wrong HMAC, empty secret)
 * and never throws. A string body is signed as its UTF-8 bytes; raw bytes are
 * signed as given, so a caller holding the request bytes never round-trips them
 * through a decoder.
 *
 * @since NEXT_VERSION
 * @param {string|Uint8Array} body         The exact string or bytes that were signed.
 * @param {string}            signatureHex Hex-encoded HMAC sent by the caller.
 * @param {string}            secret       Raw HMAC secret key.
 * @return {Promise<boolean>} True if the signature is valid.
 */
export async function verifyHmac(
	body: string | Uint8Array,
	signatureHex: string,
	secret: string
): Promise< boolean > {
	try {
		const signature = secret ? fromHex( signatureHex ) : null;
		if ( ! signature ) {
			return false;
		}
		return await crypto.subtle.verify(
			'HMAC',
			await hmacKey( secret ),
			signature,
			typeof body === 'string' ? new TextEncoder().encode( body ) : body
		);
	} catch {
		return false;
	}
}
