// src/blocklist.ts

import type { Env } from './types';

/** KV key holding the owner-edited list: `{ "domains": [ "bad.example" ] }`. */
export const BLOCKLIST_KEY = 'config:blocklist';

/** The one reason string sent to the plugin when a site is refused. */
export const SITE_BLOCKED_REASON = 'site_blocked';

/** A dotted-quad IPv4 address. Shared with the registration URL and quota checks. */
export const IPV4 = /^(?:(?:25[0-5]|2[0-4]\d|1\d{2}|[1-9]?\d)\.){3}(?:25[0-5]|2[0-4]\d|1\d{2}|[1-9]?\d)$/;

/**
 * Reduce a URL to the host the Worker would actually fetch.
 *
 * The URL parser lowercases the host, converts IDN to punycode and drops
 * userinfo, so `https://bad.example@good.example` resolves to `good.example`.
 * Every trailing dot is stripped. `www.` is kept: suffix matching already
 * makes an entry for `bad.example` cover `www.bad.example`.
 *
 * @param {string} input A site URL.
 * @return {string|null} The host, or null when the input cannot be parsed.
 */
export function normaliseHost( input: string ): string | null {
	try {
		const host = new URL( input ).hostname.replace( /\.+$/, '' );
		return host === '' ? null : host;
	} catch {
		return null;
	}
}

/**
 * Normalise one list entry to a bare host.
 *
 * Accepts a bare domain, a URL, a `*.` or `.` prefix and Unicode (which becomes
 * punycode). An entry with no dot is rejected so that a typo such as `ru` or
 * `com` can never turn into the country or TLD blocking the owner ruled out.
 *
 * @param {string} input Raw list entry.
 * @return {string|null} The host, or null when the entry should be ignored.
 */
export function normaliseEntry( input: string ): string | null {
	if ( typeof input !== 'string' ) {
		return null;
	}
	let value = input.trim();
	if ( value === '' ) {
		return null;
	}
	value = value.replace( /^\*?\./, '' );
	if ( ! /^[a-z][a-z0-9+.-]*:\/\//i.test( value ) ) {
		value = `https://${ value }`;
	}
	// `https://*.bad.example` parses (the `*` survives), so strip it here too.
	const host = normaliseHost( value )?.replace( /^\*\./, '' ) ?? null;
	if ( host === null || ! host.includes( '.' ) || host.includes( '*' ) ) {
		return null;
	}
	return host;
}

/**
 * Whether a site URL is on the owner's blocklist.
 *
 * Returns a boolean only, so no caller can log the matched entry. An entry
 * blocks the host and every subdomain; an IPv4 entry matches exactly.
 *
 * Fails open on purpose: a missing key is the normal state, and a KV hiccup or a
 * malformed value must not take the free tier offline. Each failure logs one
 * distinct warning that carries no content, so the owner can see it in
 * `wrangler tail`.
 *
 * @param {Env}    env     Worker environment.
 * @param {string} siteUrl The site URL to check.
 * @return {Promise<boolean>} True when the site is blocked.
 */
export async function isSiteBlocked(
	env: Env,
	siteUrl: string
): Promise< boolean > {
	let stored: unknown;
	try {
		stored = await env.USAGE_KV.get( BLOCKLIST_KEY, 'json' );
	} catch ( err ) {
		console.warn(
			err instanceof SyntaxError
				? 'blocklist: parse failed'
				: 'blocklist: read failed'
		);
		return false;
	}
	if ( stored === null || stored === undefined ) {
		return false;
	}
	const domains = ( stored as { domains?: unknown } ).domains;
	if (
		typeof stored !== 'object' ||
		Array.isArray( stored ) ||
		! Array.isArray( domains )
	) {
		console.warn( 'blocklist: unexpected shape' );
		return false;
	}

	const entries: string[] = [];
	for ( const raw of domains ) {
		const entry = normaliseEntry( raw as string );
		if ( entry !== null ) {
			entries.push( entry );
		}
	}
	const ignored = domains.length - entries.length;
	if ( ignored > 0 ) {
		console.warn( `blocklist: ${ ignored } entries ignored` );
	}

	const host = normaliseHost( siteUrl );
	if ( host === null ) {
		return false;
	}
	const hostIsIp = IPV4.test( host );
	return entries.some( ( entry ) =>
		hostIsIp || IPV4.test( entry )
			? host === entry
			: host === entry || host.endsWith( `.${ entry }` )
	);
}
