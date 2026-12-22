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
 * How long an isolate keeps a shared setting it has read, and the `cacheTtl` it
 * asks KV for (30 is KV's minimum). Together they add up to 60 seconds, which is
 * how long KV's default edge cache already keeps a value, so keeping a copy here
 * does not make a block or a kill switch any slower to apply.
 */
const SHARED_CONFIG_TTL_SECONDS = 30;

/** Parsed settings per KV binding, so each environment has its own. */
const sharedConfig = new WeakMap<
	KVNamespace,
	Map< string, { value: unknown; expires: number } >
>();

/**
 * Read a KV setting that every site shares, keeping the parsed value in the
 * isolate for up to 30 seconds.
 *
 * Only finished values are kept, never a pending read: a KV read belongs to the
 * request that started it. A failed read or parse keeps nothing and throws, so
 * the next call tries again. The value is shared between requests, so the caller
 * must not change it.
 *
 * Not for anything kept per site: a site's plan must be read every time.
 *
 * @since NEXT_VERSION
 * @param {KVNamespace} kv    KV binding.
 * @param {string}      key   Key of the setting.
 * @param {Function}    parse Turns the stored text (null when the key is absent) into the value.
 * @return {Promise<T>} The parsed value.
 */
export async function readSharedConfig< T >(
	kv: KVNamespace,
	key: string,
	parse: ( raw: string | null ) => T
): Promise< T > {
	// Stamped before the read, so a slow read cannot stretch the 30 seconds.
	const startedAt = Date.now();
	const kept = sharedConfig.get( kv )?.get( key );
	if ( kept && startedAt < kept.expires ) {
		return kept.value as T;
	}
	const value = parse(
		await kv.get( key, { cacheTtl: SHARED_CONFIG_TTL_SECONDS } )
	);
	const entries = sharedConfig.get( kv ) ?? new Map();
	sharedConfig.set( kv, entries );
	entries.set( key, {
		value,
		expires: startedAt + SHARED_CONFIG_TTL_SECONDS * 1000,
	} );
	return value;
}

/** A stored blocklist that is JSON but not `{ "domains": [] }`. */
class BlocklistShapeError extends Error {}

function parseBlocklist( raw: string | null ): string[] {
	const stored: unknown = raw === null ? null : JSON.parse( raw );
	if ( stored === null ) {
		return [];
	}
	const domains = ( stored as { domains?: unknown } ).domains;
	if (
		typeof stored !== 'object' ||
		Array.isArray( stored ) ||
		! Array.isArray( domains )
	) {
		throw new BlocklistShapeError();
	}

	const entries: string[] = [];
	for ( const item of domains ) {
		const entry = normaliseEntry( item as string );
		if ( entry !== null ) {
			entries.push( entry );
		}
	}
	const ignored = domains.length - entries.length;
	if ( ignored > 0 ) {
		console.warn( `blocklist: ${ ignored } entries ignored` );
	}
	return entries;
}

/**
 * The hosts on the owner's blocklist, at most 60 seconds behind an edit.
 *
 * Fails open on purpose and never throws: a missing key is the normal state, and
 * a KV hiccup or a malformed value must not take the free tier offline. Each
 * failure logs one distinct warning that carries no content, so the owner can see
 * it in `wrangler tail`.
 *
 * @since NEXT_VERSION
 * @param {Env} env Worker environment.
 * @return {Promise<string[]>} Normalised hosts; empty when none can be read.
 */
export async function getBlockedHosts( env: Env ): Promise< string[] > {
	try {
		return await readSharedConfig(
			env.USAGE_KV,
			BLOCKLIST_KEY,
			parseBlocklist
		);
	} catch ( err ) {
		if ( err instanceof BlocklistShapeError ) {
			console.warn( 'blocklist: unexpected shape' );
		} else {
			console.warn(
				err instanceof SyntaxError
					? 'blocklist: parse failed'
					: 'blocklist: read failed'
			);
		}
		return [];
	}
}

/**
 * Whether a site URL is covered by a list of blocked hosts.
 *
 * Returns a boolean only, so no caller can log the matched entry. An entry
 * blocks the host and every subdomain; an IPv4 entry matches exactly.
 *
 * @since NEXT_VERSION
 * @param {string[]} entries Hosts from getBlockedHosts().
 * @param {string}   siteUrl The site URL to check.
 * @return {boolean} True when the site is blocked.
 */
export function isHostBlocked( entries: string[], siteUrl: string ): boolean {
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

/**
 * Whether a site URL is on the owner's blocklist.
 *
 * @param {Env}    env     Worker environment.
 * @param {string} siteUrl The site URL to check.
 * @return {Promise<boolean>} True when the site is blocked.
 */
export async function isSiteBlocked(
	env: Env,
	siteUrl: string
): Promise< boolean > {
	return isHostBlocked( await getBlockedHosts( env ), siteUrl );
}
