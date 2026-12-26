// src/auth.ts

import { Env, SiteRecord, SiteTier } from './types';
import { getBlockedHosts, isHostBlocked } from './blocklist';
import { toHex } from './signature';

export interface AuthResult {
	authenticated: boolean;
	site_token?: string;
	tier?: SiteTier;
	site_url?: string;
	record?: SiteRecord;
}

/** KV key of a site's record. The token is what signs the site in. */
function siteRecordKey( token: string ): string {
	return `site:${ token }`;
}

/**
 * Read a site's record. Always read from KV and never kept in the isolate, so a
 * site that is lowered or changes plan is seen as soon as KV shows it.
 *
 * @since NEXT_VERSION
 * @param {Env}    env   Worker environment bindings.
 * @param {string} token Site token.
 * @return {Promise<SiteRecord|null>} The record, or null when there is none.
 */
export function getSiteRecord(
	env: Env,
	token: string
): Promise< SiteRecord | null > {
	return env.USAGE_KV.get< SiteRecord >( siteRecordKey( token ), 'json' );
}

/**
 * Write a site's record.
 *
 * @since NEXT_VERSION
 * @param {Env}        env    Worker environment bindings.
 * @param {string}     token  Site token.
 * @param {SiteRecord} record The whole record.
 * @return {Promise<void>}
 */
export function putSiteRecord(
	env: Env,
	token: string,
	record: SiteRecord
): Promise< void > {
	return env.USAGE_KV.put( siteRecordKey( token ), JSON.stringify( record ) );
}

/**
 * Verify the Bearer token in the request against the USAGE_KV store.
 * A site on the blocklist is reported as unauthenticated, so every endpoint
 * answers its existing 401. The record is kept: nothing is deleted.
 *
 * The record and the blocklist are read at the same time. The blocklist is
 * shared by all sites and usually comes from the isolate's copy (see
 * readSharedConfig()), so it costs a KV read only now and then.
 *
 * @param {Request} request Incoming Worker request.
 * @param {Env}     env     Worker environment bindings.
 * @return {Promise<AuthResult>} Authentication result with site record if valid.
 */
export async function authenticateRequest(
	request: Request,
	env: Env
): Promise< AuthResult > {
	const authHeader = request.headers.get( 'Authorization' ) ?? '';
	if ( ! authHeader.startsWith( 'Bearer ' ) ) {
		return { authenticated: false };
	}

	const token = authHeader.slice( 7 ).trim();
	if ( ! token ) {
		return { authenticated: false };
	}

	const [ record, blockedHosts ] = await Promise.all( [
		getSiteRecord( env, token ),
		getBlockedHosts( env ),
	] );
	if ( ! record ) {
		return { authenticated: false };
	}

	// Never fail a valid token because of the blocklist: a missing site_url or
	// any error means "not blocked".
	try {
		if (
			typeof record.site_url === 'string' &&
			isHostBlocked( blockedHosts, record.site_url )
		) {
			console.log( 'site_blocked', { via: 'auth' } );
			return { authenticated: false };
		}
	} catch {
		// Deliberately ignored.
	}

	return {
		authenticated: true,
		site_token: token,
		tier: record.tier,
		site_url: record.site_url,
		record,
	};
}

/**
 * Generate a cryptographically random 32-byte hex token.
 *
 * @return {string} 64-character hex string.
 */
export function generateToken(): string {
	const bytes = new Uint8Array( 32 );
	crypto.getRandomValues( bytes );
	return toHex( bytes );
}
