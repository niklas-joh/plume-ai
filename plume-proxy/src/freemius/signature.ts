// src/freemius/signature.ts

import { verifyHmac } from '../signature';

/**
 * Verify a Freemius webhook signature.
 *
 * Freemius sends `X-Signature` as the hex HMAC-SHA256 of the raw request body,
 * keyed with the product secret key. The check runs over the exact bytes that
 * arrived, never over a decoded string, so a body that is not valid UTF-8 cannot
 * be altered by decoding before it is verified.
 *
 * @since NEXT_VERSION
 * @param {Uint8Array} body      Raw request body bytes.
 * @param {string}     signature Hex HMAC from the `X-Signature` header.
 * @param {string}     secret    Freemius product secret key.
 * @return {Promise<boolean>} True if the signature is valid.
 */
export async function verifyFreemiusSignature(
	body: Uint8Array,
	signature: string,
	secret: string
): Promise< boolean > {
	return verifyHmac( body, signature.trim(), secret );
}
