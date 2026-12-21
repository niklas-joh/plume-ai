// src/tierSync.ts
// Pushes signed tier-update notifications from the Worker to a registered WP site.
// Mirrors the verification logic in includes/Payments/TierUpdateWebhookController.php.

import type { Env, SiteRecord, SiteTier } from './types';
import { toHex } from './challenge';

const TIER_UPDATE_PATH = '/wp-json/plume/v1/tier-update';
const BACKOFF_MS = [ 1000, 3000, 9000 ];
const REQUEST_TIMEOUT_MS = 5_000;

/**
 * KV key of a tier sync secret kept outside the site record.
 *
 * @since NEXT_VERSION
 * @param {string} token Site token.
 * @return {string} KV key.
 */
export function tierSecretKey( token: string ): string {
	return `tier_secret:${ token }`;
}

/**
 * Read a site's tier sync secret: from the site record when it holds one, otherwise
 * from its own key. A secret never changes once it is in a record, so a cached copy of
 * the record carries the current one, and most sites need no extra read.
 *
 * @since NEXT_VERSION
 * @param {Env}        env    Worker environment bindings.
 * @param {string}     token  Site token.
 * @param {SiteRecord} record The site's record.
 * @return {Promise<string|null>} The secret, or null when the site has none.
 */
export async function readTierSyncSecret(
	env: Env,
	token: string,
	record: SiteRecord
): Promise< string | null > {
	return record.tier_sync_secret || ( await env.USAGE_KV.get( tierSecretKey( token ) ) ) || null;
}

/**
 * Compute a hex HMAC-SHA256 digest over `${timestamp}.${body}` using the shared secret.
 *
 * Co-located here (rather than reused from signature.ts) because that helper is shaped
 * for raw-bytes verification of webhook signatures, not for our timestamp-prefixed
 * push format.
 *
 * @param {number} timestamp Unix timestamp in seconds.
 * @param {string} body      JSON-serialised payload string.
 * @param {string} secret    Shared HMAC secret.
 * @return {Promise<string>} Hex-encoded HMAC-SHA256 digest.
 */
async function signTierPayload(
	timestamp: number,
	body: string,
	secret: string
): Promise< string > {
	const key = await crypto.subtle.importKey(
		'raw',
		new TextEncoder().encode( secret ),
		{ name: 'HMAC', hash: 'SHA-256' },
		false,
		[ 'sign' ]
	);
	const sigBytes = await crypto.subtle.sign(
		'HMAC',
		key,
		new TextEncoder().encode( `${ timestamp }.${ body }` )
	);
	return toHex( new Uint8Array( sigBytes ) );
}

/**
 * Push a tier-update notification to a WordPress site. Caller is responsible for
 * running this inside `ctx.waitUntil()` so the Worker's response to the LS webhook
 * is not delayed by the WP round-trip.
 *
 * Retries up to three times with backoff [1s, 3s, 9s] on connection errors or
 * non-2xx responses. Silently gives up after the final attempt — the WP site is
 * never the source of truth for tier state, so a failed push degrades to "WP is
 * temporarily stale" rather than data loss.
 *
 * @param {string}   siteUrl WordPress site URL (trailing slash stripped internally).
 * @param {string}   secret  Per-site tier sync secret (see readTierSyncSecret()).
 * @param {SiteTier} tier    New tier to push to the site.
 * @return {Promise<void>}
 */
export async function pushTierUpdate(
	siteUrl: string,
	secret: string,
	tier: SiteTier
): Promise< void > {
	const url = siteUrl.replace( /\/$/, '' ) + TIER_UPDATE_PATH;
	const body = JSON.stringify( { tier } );

	for ( let attempt = 0; attempt < BACKOFF_MS.length; attempt++ ) {
		// Sign on each attempt — replay window on the receiver is short, so an
		// earlier signature could expire between retries.
		const timestamp = Math.floor( Date.now() / 1000 );
		let signature: string;
		try {
			signature = await signTierPayload( timestamp, body, secret );
		} catch {
			// crypto.subtle failure is non-recoverable; abort the whole push.
			return;
		}

		try {
			const res = await fetch( url, {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'X-Plume-Signature': signature,
					'X-Plume-Timestamp': String( timestamp ),
				},
				body,
				signal: AbortSignal.timeout( REQUEST_TIMEOUT_MS ),
			} );

			if ( res.ok ) {
				return;
			}

			if ( res.status >= 400 && res.status < 500 ) {
				console.error( '[tierSync] Terminal error, not retrying:', { status: res.status, siteUrl } );
				return;
			}
		} catch {
			// Connection error — fall through to backoff.
		}

		if ( attempt < BACKOFF_MS.length - 1 ) {
			await new Promise( ( resolve ) =>
				setTimeout( resolve, BACKOFF_MS[ attempt ] )
			);
		}
	}
}
