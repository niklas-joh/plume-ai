// src/freemius/api.ts

import type { Env } from '../types';

/** Freemius REST API base. Product-scoped endpoints live under `/products/{id}/`. */
export const FREEMIUS_API_BASE = 'https://api.freemius.com/v1';

const REQUEST_TIMEOUT_MS = 5_000;

/**
 * Outcome of one Freemius API read.
 *
 * Callers get the parsed object only on success. Failures carry the HTTP status
 * (0 for a network error or timeout) and never the response body, because error
 * bodies and objects can echo personal data.
 *
 * @since NEXT_VERSION
 */
export type FreemiusApiResult =
	| { ok: true; status: number; data: Record< string, unknown > }
	| { ok: false; status: number; error: 'not_configured' | 'invalid_id' | 'http_error' | 'network_error' | 'invalid_json' };

/**
 * Accept a Freemius id given as a number or a digit string, and return it as a
 * string. Anything else returns null, so no caller can put arbitrary text in an
 * API path.
 *
 * @since NEXT_VERSION
 * @param {unknown} value Raw id from a payload or env var.
 * @return {string|null} Normalised id, or null when it is not a positive integer.
 */
export function normaliseFreemiusId( value: unknown ): string | null {
	if ( typeof value === 'number' && Number.isSafeInteger( value ) && value > 0 ) {
		return String( value );
	}
	if ( typeof value === 'string' && /^[1-9]\d{0,19}$/.test( value.trim() ) ) {
		return value.trim();
	}
	return null;
}

async function fetchOnce(
	url: string,
	token: string
): Promise< FreemiusApiResult > {
	let res: Response;
	try {
		res = await fetch( url, {
			method: 'GET',
			headers: {
				Authorization: `Bearer ${ token }`,
				Accept: 'application/json',
			},
			signal: AbortSignal.timeout( REQUEST_TIMEOUT_MS ),
		} );
	} catch {
		return { ok: false, status: 0, error: 'network_error' };
	}
	if ( ! res.ok ) {
		return { ok: false, status: res.status, error: 'http_error' };
	}
	try {
		const data = ( await res.json() ) as unknown;
		if ( data === null || typeof data !== 'object' || Array.isArray( data ) ) {
			return { ok: false, status: res.status, error: 'invalid_json' };
		}
		return { ok: true, status: res.status, data: data as Record< string, unknown > };
	} catch {
		return { ok: false, status: res.status, error: 'invalid_json' };
	}
}

/**
 * GET a product-scoped Freemius resource with the API Bearer token.
 *
 * Retries once on a 5xx or network error; a 4xx is final because retrying a
 * bad token or a missing object cannot succeed.
 *
 * @since NEXT_VERSION
 * @param {string} resource Resource path segment, e.g. `licenses` or `installs`.
 * @param {unknown} id      Object id (number or digit string).
 * @param {Env}    env      Worker env (reads FREEMIUS_PRODUCT_ID, FREEMIUS_API_TOKEN).
 * @return {Promise<FreemiusApiResult>} Parsed object or a body-free failure.
 */
async function getProductResource(
	resource: 'licenses' | 'installs',
	id: unknown,
	env: Env,
	fields?: readonly string[]
): Promise< FreemiusApiResult > {
	const productId = normaliseFreemiusId( env.FREEMIUS_PRODUCT_ID );
	const token = env.FREEMIUS_API_TOKEN ?? '';
	if ( ! productId || ! token ) {
		return { ok: false, status: 0, error: 'not_configured' };
	}
	const objectId = normaliseFreemiusId( id );
	if ( ! objectId ) {
		return { ok: false, status: 0, error: 'invalid_id' };
	}
	const query = fields && fields.length > 0 ? `?fields=${ fields.join( ',' ) }` : '';
	const url = `${ FREEMIUS_API_BASE }/products/${ productId }/${ resource }/${ objectId }.json${ query }`;
	const first = await fetchOnce( url, token );
	if ( first.ok || ( first.status > 0 && first.status < 500 ) ) {
		return first;
	}
	return fetchOnce( url, token );
}

/**
 * Read a Plume Pro licence from the Freemius API.
 *
 * @since NEXT_VERSION
 * @param {unknown} licenseId Freemius licence id.
 * @param {Env}     env       Worker env bindings.
 * @return {Promise<FreemiusApiResult>} Licence object or a body-free failure.
 */
export function getLicense( licenseId: unknown, env: Env ): Promise< FreemiusApiResult > {
	return getProductResource( 'licenses', licenseId, env );
}

/**
 * Read a Plume Pro install (one site) from the Freemius API.
 *
 * @since NEXT_VERSION
 * @param {unknown}            installId Freemius install id.
 * @param {Env}                env       Worker env bindings.
 * @param {readonly string[]=} fields    Fields to return. Ask for only what is needed: an
 *                                       install carries its secret key unless limited.
 * @return {Promise<FreemiusApiResult>} Install object or a body-free failure.
 */
export function getInstall(
	installId: unknown,
	env: Env,
	fields?: readonly string[]
): Promise< FreemiusApiResult > {
	return getProductResource( 'installs', installId, env, fields );
}
