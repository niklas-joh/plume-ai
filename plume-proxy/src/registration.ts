// src/registration.ts

import { Env, SiteRecord, VerificationFailureReason } from './types';
import { generateToken } from './auth';
import {
	buildRegisterDataPoint,
	recordMetric,
	requestCountry,
	statsOptedOut,
	siteKeyFromUrl,
	type RegisterMetric,
} from './metrics';
import { jsonResponse } from './http';
import { allowed } from './rateLimit';
import { IPV4, isSiteBlocked, SITE_BLOCKED_REASON } from './blocklist';
import {
	hasUsableSecret,
	issueChallenge,
	toHex,
	verifyChallenge,
} from './challenge';
import { comparableSite } from './freemius/link';
import {
	NEW_SITES_PER_IP_HOUR,
	dailyNewSiteLimit,
	ipBucket,
	quotaIpKey,
	type QuotaResult,
} from './registrationQuota';

const TOO_MANY_CHALLENGE_REQUESTS = 'Too many challenge requests. Try again later.';
const TOO_MANY_REGISTRATION_ATTEMPTS = 'Too many registration attempts. Try again later.';
const REGISTRATION_UNAVAILABLE = 'Registration temporarily unavailable';

/** Bytes of the verification callback's body that are read; the rest is never downloaded. */
const MAX_CALLBACK_BODY_BYTES = 8192;

/** Content types a real callback can arrive with (PHP notices force `text/html`). */
const CALLBACK_CONTENT_TYPES = new Set( [
	'application/json',
	'text/html',
	'text/plain',
] );

const REDIRECT_STATUSES = new Set( [ 301, 302, 307, 308 ] );

/** Request hosts that mean a local `wrangler dev`, the only place private hosts may register. */
const LOCAL_WORKER_HOSTS = new Set( [ 'localhost', '127.0.0.1', '[::1]' ] );

let privateHostsFlagIgnoredLogged = false;

/** Percent-encoded characters that mean the same written plainly (RFC 3986). */
const UNRESERVED = /^[A-Za-z0-9._~-]$/;

/**
 * The canonical address of a site: `comparableSite()` (no scheme, lower-case
 * host, no `www.`, no trailing dot or slash), then in the path plain spellings
 * for unreserved percent-encoding, single slashes and no `/index.php` ending.
 * Path letter case is kept: a server may treat two spellings as two sites, and
 * merging them would hand one site's token to the other.
 *
 * @since NEXT_VERSION
 * @param {string} url A parseable http(s) site URL.
 * @return {string} The address as an https URL.
 */
export function canonicalSiteUrl( url: string ): string {
	let address = comparableSite( url ) ?? url;
	// `comparableSite()` drops one `www.`. Put it back for `www.www.`, which is
	// not the same site as `www.`.
	if ( address.startsWith( 'www.' ) ) {
		address = `www.${ address }`;
	}
	const slash = address.indexOf( '/' );
	if ( slash === -1 ) {
		return `https://${ address }`;
	}
	const path = address
		.slice( slash )
		.replace( /%([0-9a-f]{2})/gi, ( match, hex: string ) => {
			const char = String.fromCharCode( parseInt( hex, 16 ) );
			return UNRESERVED.test( char ) ? char : match.toUpperCase();
		} )
		.replace( /\/{2,}/g, '/' )
		.replace( /\/+$/, '' )
		.replace( /(\/index\.php)+$/, '' );
	return `https://${ address.slice( 0, slash ) }${ path }`;
}

/**
 * The addresses an existing registration may be stored under, in the order to
 * try them: as sent (so a site that matches today gets the same record), then
 * canonical, then the other forms older registrations used.
 *
 * @since NEXT_VERSION
 * @param {string} url A parseable http(s) site URL.
 * @return {string[]} Distinct addresses.
 */
export function siteUrlCandidates( url: string ): string[] {
	const canonical = canonicalSiteUrl( url );
	const address = canonical.slice( 'https://'.length );
	return [
		...new Set( [
			url,
			canonical,
			`https://www.${ address }`,
			`http://${ address }`,
			`http://www.${ address }`,
		] ),
	];
}

/**
 * The client IP Cloudflare reports, or 'unknown' for header-less local callers.
 *
 * @param {Request} request Incoming Worker request.
 * @return {string} The IP address, or 'unknown'.
 */
function connectingIp( request: Request ): string {
	return request.headers.get( 'CF-Connecting-IP' ) ?? 'unknown';
}

/**
 * Cloudflare rate limiting binding check for the registration endpoints, by IP
 * and then by network (ASN). A burst brake only: counts are per location and the
 * period is 10 or 60 seconds, so it is not an hourly quota. IPv6 callers count
 * by their /48. A missing or failing
 * binding, or a request with no `cf` data (local runs, tests), lets the request
 * through.
 *
 * The keys hold only the scope and the IP or ASN. They are never stored or logged.
 *
 * @param {Request} request Incoming Worker request.
 * @param {Env}     env     Worker environment bindings.
 * @param {string}  scope   Which endpoint is being limited.
 * @param {string}  ip      Client IP from connectingIp().
 * @return {Promise<boolean>} False when the caller is over a limit.
 */
async function registrationBurstAllowed(
	request: Request,
	env: Env,
	scope: 'register' | 'challenge',
	ip: string
): Promise< boolean > {
	if ( ! ( await allowed(
			env.REGISTRATION_IP_LIMITER,
			`${ scope }:${ ipBucket( ip ) }`
		) ) ) {
		console.log( 'registration_rate_limited', { scope, by: 'ip' } );
		return false;
	}
	const asn = ( request as { cf?: { asn?: unknown } } ).cf?.asn;
	if (
		typeof asn === 'number' &&
		! ( await allowed( env.REGISTRATION_ASN_LIMITER, `${ scope }:${ asn }` ) )
	) {
		console.log( 'registration_rate_limited', { scope, by: 'asn' } );
		return false;
	}
	return true;
}

/**
 * The challenge secret, or null (with one content-free log line) when it is
 * missing or too short. Registration fails closed without it.
 *
 * @param {Env} env Worker environment bindings.
 * @return {string|null} The secret.
 */
function challengeSecret( env: Env ): string | null {
	const secret = env.REGISTRATION_CHALLENGE_SECRET;
	if ( hasUsableSecret( secret ) ) {
		return secret;
	}
	console.log( 'registration_secret_missing' );
	return null;
}

/**
 * Whether private, IP-literal and custom-port site URLs may register. The
 * `REGISTRATION_ALLOW_PRIVATE_HOSTS` var is only honoured when the request is
 * addressed to the Worker on localhost (a local `wrangler dev`), so a flag set
 * by mistake on a deployed Worker changes nothing.
 *
 * @param {Request} request Incoming Worker request.
 * @param {Env}     env     Worker environment bindings.
 * @return {boolean} True when the private-host rules are relaxed.
 */
function privateHostsAllowed( request: Request, env: Env ): boolean {
	if ( env.REGISTRATION_ALLOW_PRIVATE_HOSTS !== '1' ) {
		return false;
	}
	let host = '';
	try {
		host = new URL( request.url ).hostname;
	} catch {
		// Fall through: an unparseable request URL is never local.
	}
	if ( LOCAL_WORKER_HOSTS.has( host ) ) {
		return true;
	}
	if ( ! privateHostsFlagIgnoredLogged ) {
		privateHostsFlagIgnoredLogged = true;
		console.log( 'private_hosts_flag_ignored' );
	}
	return false;
}

/**
 * Issue a signed registration challenge. The PHP plugin fetches this first,
 * stores it as a transient, then sends it back during /register so the Worker
 * can verify the site is live. Nothing is stored: see challenge.ts.
 *
 * @param {Request} request Incoming Worker request.
 * @param {Env}     env     Worker environment bindings.
 * @return {Promise<Response>} JSON response with challenge token or error.
 */
export async function handleActivationChallenge(
	request: Request,
	env: Env
): Promise< Response > {
	if ( request.method !== 'GET' ) {
		return jsonResponse( { error: 'Method not allowed' }, 405 );
	}

	if (
		! ( await registrationBurstAllowed(
			request,
			env,
			'challenge',
			connectingIp( request )
		) )
	) {
		return jsonResponse( { error: TOO_MANY_CHALLENGE_REQUESTS }, 429 );
	}

	const secret = challengeSecret( env );
	if ( secret === null ) {
		return jsonResponse( { error: REGISTRATION_UNAVAILABLE }, 503 );
	}

	return jsonResponse( { challenge: await issueChallenge( secret ) } );
}

/**
 * Register a new site or return its existing token if already registered.
 *
 * Order, cheapest refusal first: burst limits, input checks, the signed
 * challenge and the private-host check (all without KV), then the blocklist
 * (1 read), the verification callback, the existing-site lookup under every
 * form of the address (reads only) and, for a new site only, the new-site caps and exactly 2 KV writes.
 *
 * @param {Request} request Incoming Worker request.
 * @param {Env}     env     Worker environment bindings.
 * @return {Promise<Response>} JSON response with token and tier or error.
 */
export async function handleRegistration(
	request: Request,
	env: Env
): Promise< Response > {
	if ( request.method !== 'POST' ) {
		return jsonResponse( { error: 'Method not allowed' }, 405 );
	}

	const ip = connectingIp( request );

	// Burst brake before the body is read, so a flood never reaches JSON parsing,
	// KV or the outbound verification fetch. Not recorded as a metric (#1013).
	if ( ! ( await registrationBurstAllowed( request, env, 'register', ip ) ) ) {
		return jsonResponse( { error: TOO_MANY_REGISTRATION_ATTEMPTS }, 429 );
	}

	const startedAt = Date.now();
	const optedOut = statsOptedOut( request );
	// Never records a URL here: callers pass siteKey only for verified sites.
	const track = ( m: Omit< RegisterMetric, 'startedAt' > ): void => {
		if ( optedOut ) {
			return;
		}
		recordMetric( env, () =>
			buildRegisterDataPoint( {
				...m,
				startedAt,
				country: requestCountry( request ),
			} )
		);
	};

	// Deliberately NOT recorded: the pre-attempt validation exits below
	// (invalid JSON, invalid site_url, missing challenge_token, missing secret).
	// They are unauthenticated, carry no verified site and no useful signal, and
	// recording them would let anyone grow the dataset with junk. Metrics start
	// at the challenge check, where an attempt becomes meaningful. (#1013)
	let body: unknown;
	try {
		body = await request.json();
	} catch {
		return jsonResponse( { error: 'Invalid JSON' }, 400 );
	}
	if ( typeof body !== 'object' || body === null ) {
		return jsonResponse( { error: 'Invalid JSON' }, 400 );
	}
	const fields = body as { site_url?: unknown; challenge_token?: unknown };

	const siteUrl =
		typeof fields.site_url === 'string' ? fields.site_url.trim() : '';
	const allowPrivate = privateHostsAllowed( request, env );
	const urlCheck = checkSiteUrl( siteUrl, allowPrivate );
	if ( urlCheck === 'invalid' ) {
		return jsonResponse( { error: 'Invalid site_url' }, 400 );
	}

	// Challenge is mandatory — no token means an unverified registration attempt.
	const challengeToken =
		typeof fields.challenge_token === 'string'
			? fields.challenge_token.trim()
			: '';
	if ( ! challengeToken ) {
		return jsonResponse( { error: 'challenge_token required' }, 403 );
	}

	const secret = challengeSecret( env );
	if ( secret === null ) {
		return jsonResponse( { error: REGISTRATION_UNAVAILABLE }, 503 );
	}

	// Signature and expiry only, no KV: a junk token costs nothing.
	const challengeCheck = await verifyChallenge( challengeToken, secret );
	if ( challengeCheck !== 'ok' ) {
		track( {
			outcome: 'bad_challenge',
			status: 403,
			siteKey: '',
			errorCode: challengeCheck,
		} );
		return jsonResponse( { error: 'Invalid or expired challenge' }, 403 );
	}

	// Hoisted so a failed attempt can be correlated by hash without recording
	// the attacker-controllable URL.
	const urlHash = await sha256( siteUrl );

	// A local, IP-literal or custom-port install can never answer a callback from
	// the edge. Answer what that callback would have produced (`network_error`,
	// which plugins from 1.13.3 treat as permanent and back off 6 hours from)
	// without fetching it and without touching KV.
	if ( urlCheck === 'private_host' ) {
		track( {
			outcome: 'verify_failed',
			status: 403,
			siteKey: '',
			errorCode: 'private_host',
			siteRef: urlHash.slice( 0, 12 ),
		} );
		return jsonResponse(
			{ error: 'Site verification failed', reason: 'network_error' },
			403
		);
	}

	// Blocklist: checked before the verification fetch, the idempotent return
	// and every KV write, so a listed site costs one read and an existing record
	// cannot bypass the list. The response and logs carry no host, entry or list
	// content; the metric carries only a short hashed reference.
	if ( await isSiteBlocked( env, siteUrl ) ) {
		track( {
			outcome: 'site_blocked',
			status: 403,
			siteKey: '',
			siteRef: urlHash.slice( 0, 12 ),
		} );
		console.log( 'site_blocked', { via: 'register' } );
		return jsonResponse(
			{ error: 'Registration refused', reason: SITE_BLOCKED_REASON },
			403
		);
	}

	// Verify the site is live by calling back to its WP REST endpoint. Built from
	// the parsed address, so the callback and the lookup key come from one parse.
	const verifyUrl =
		new URL( siteUrl ).href.replace( /\/$/, '' ) +
		'/wp-json/plume/v1/activation-verify' +
		'?challenge=' +
		encodeURIComponent( challengeToken );
	const verification = await verifySite( verifyUrl, allowPrivate );
	if ( 'reason' in verification ) {
		track( {
			outcome: 'verify_failed',
			status: 403,
			siteKey: '',
			errorCode: verification.reason,
			siteRef: urlHash.slice( 0, 12 ),
		} );
		return jsonResponse(
			{
				error: 'Site verification failed',
				reason: verification.reason,
				...( verification.status !== undefined && {
					status: verification.status,
				} ),
			},
			403
		);
	}

	// Idempotent — return the existing token if already registered. Reads only.
	// This must stay after verifySite(): otherwise anyone could collect a
	// site's token by posting its URL.
	const existing = await findRegistration( env, siteUrl, urlHash );
	if ( existing ) {
		const { token, record } = existing;
		// A token registered over https is never handed to a plain http proof,
		// and a stored address that cannot be read counts as https. No `reason`,
		// so the plugin treats the refusal as transient and retries.
		const storedOverHttps =
			! URL.canParse( record.site_url ) ||
			new URL( record.site_url ).protocol === 'https:';
		if ( storedOverHttps && ! verification.overHttps ) {
			track( {
				outcome: 'verify_failed',
				status: 403,
				siteKey: '',
				errorCode: 'https_required',
				siteRef: urlHash.slice( 0, 12 ),
			} );
			return jsonResponse( { error: 'Site verification failed' }, 403 );
		}
		track( {
			outcome: 'existing',
			status: 200,
			// The stored, previously verified URL rather than the request value.
			siteKey: siteKeyFromUrl( record.site_url ),
			isNew: false,
		} );
		return jsonResponse( { token, tier: record.tier } );
	}

	const refusal = await newSiteRefusal( env, ip, secret );
	if ( refusal !== null ) {
		track( {
			outcome: 'reg_rate_limited',
			status: refusal.status,
			siteKey: '',
			errorCode: refusal.reason,
		} );
		console.log( 'registration_new_site_refused', { reason: refusal.reason } );
		return jsonResponse(
			{
				error:
					refusal.status === 503
						? REGISTRATION_UNAVAILABLE
						: TOO_MANY_REGISTRATION_ATTEMPTS,
			},
			refusal.status
		);
	}

	const token = generateToken();
	const tierSyncSecret = generateToken();
	const record: SiteRecord = {
		site_url: siteUrl,
		tier: 'free',
		created_at: Date.now(),
		tier_sync_secret: tierSyncSecret,
	};

	// The only KV writes on this path: exactly two, for a verified new site.
	await env.USAGE_KV.put( `site:${ token }`, JSON.stringify( record ) );
	await env.USAGE_KV.put(
		`site_url:${ await sha256( canonicalSiteUrl( siteUrl ) ) }`,
		token
	);

	track( {
		outcome: 'registered',
		status: 201,
		// Site answered the verification callback with {"verified":true}.
		siteKey: siteKeyFromUrl( siteUrl ),
		isNew: true,
	} );

	return jsonResponse(
		{ token, tier: 'free', tier_sync_secret: tierSyncSecret },
		201
	);
}

/**
 * The existing registration of a site, however its address was written then or
 * is written now. Reads only.
 *
 * @param {Env}    env     Worker environment bindings.
 * @param {string} siteUrl Trimmed `site_url` from the request body.
 * @return {Promise<{token: string, record: SiteRecord}|null>} The registration, or null.
 */
async function findRegistration(
	env: Env,
	siteUrl: string,
	knownUrlHash?: string
): Promise< { token: string; record: SiteRecord } | null > {
	let isFirst = true;
	for ( const candidate of siteUrlCandidates( siteUrl ) ) {
		const candidateHash =
			isFirst && knownUrlHash !== undefined
				? knownUrlHash
				: await sha256( candidate );
		isFirst = false;
		const token = await env.USAGE_KV.get(
			`site_url:${ candidateHash }`
		);
		if ( ! token ) {
			continue;
		}
		const record = await env.USAGE_KV.get< SiteRecord >(
			`site:${ token }`,
			'json'
		);
		if ( record ) {
			return { token, record };
		}
	}
	return null;
}

/**
 * Why a verified new site may not be created now, or null when it may.
 *
 * The burst binding fails open like the others; the quota Durable Object fails
 * closed, because it is the only exact guard on the KV write budget. A slot is
 * used even if the KV writes that follow fail, which errs on the safe side.
 *
 * @param {Env}    env    Worker environment bindings.
 * @param {string} ip     Client IP.
 * @param {string} secret Challenge secret, which also keys the IP hash.
 * @return {Promise<{status: 429|503, reason: string}|null>} The refusal, or null.
 */
async function newSiteRefusal(
	env: Env,
	ip: string,
	secret: string
): Promise< { status: 429 | 503; reason: string } | null > {
	if (
		! ( await allowed(
			env.REGISTRATION_NEW_SITE_LIMITER,
			`new_site:${ ipBucket( ip ) }`
		) )
	) {
		return { status: 429, reason: 'new_site_burst' };
	}
	const namespace = env.REGISTRATION_QUOTA;
	if ( ! namespace ) {
		return { status: 503, reason: 'quota_unavailable' };
	}
	let result: QuotaResult;
	try {
		result = await namespace
			.get( namespace.idFromName( 'global' ) )
			.reserve(
				await quotaIpKey( ip, secret ),
				Math.floor( Date.now() / 1000 ),
				NEW_SITES_PER_IP_HOUR,
				dailyNewSiteLimit( env.REGISTRATION_DAILY_NEW_SITE_LIMIT )
			);
	} catch {
		return { status: 503, reason: 'quota_unavailable' };
	}
	return result.ok ? null : { status: 429, reason: result.reason };
}

/**
 * Result of a failed verifySite() call.
 */
interface VerificationFailure {
	reason: VerificationFailureReason;
	status?: number;
}

/**
 * Call back to the site's `/wp-json/plume/v1/activation-verify` endpoint and
 * classify the outcome.
 *
 * Redirects are not followed automatically: only one same-host http-to-https
 * upgrade of the exact URL is followed, so a redirect cannot point the fetch
 * at another host. Success needs a body that says `"verified": true`, so a
 * catch-all host that answers 200 to everything does not verify.
 *
 * @param {string}  verifyUrl    Fully-formed callback URL, including the challenge query arg.
 * @param {boolean} allowPrivate Whether private hosts are allowed (local development only).
 * @return {Promise<{overHttps: boolean}|VerificationFailure>} When the site verified,
 *         whether the request that proved it was https; a classified failure otherwise.
 */
async function verifySite(
	verifyUrl: string,
	allowPrivate: boolean
): Promise< { overHttps: boolean } | VerificationFailure > {
	// One budget for both hops.
	const signal = AbortSignal.timeout( 10_000 );
	let overHttps = new URL( verifyUrl ).protocol === 'https:';
	try {
		let res = await fetch( verifyUrl, { redirect: 'manual', signal } );
		if ( REDIRECT_STATUSES.has( res.status ) ) {
			const next = httpsUpgradeTarget(
				verifyUrl,
				res.headers.get( 'Location' ),
				allowPrivate
			);
			await discardBody( res );
			if ( next === null ) {
				return { reason: 'redirect_refused', status: res.status };
			}
			res = await fetch( next, { redirect: 'manual', signal } );
			overHttps = true;
			if ( REDIRECT_STATUSES.has( res.status ) ) {
				await discardBody( res );
				return { reason: 'redirect_refused', status: res.status };
			}
		}
		if ( ! res.ok ) {
			await discardBody( res );
			if ( res.status === 401 ) {
				return { reason: 'http_unauthorized', status: res.status };
			}
			if ( res.status === 403 ) {
				return { reason: 'http_forbidden', status: res.status };
			}
			return { reason: 'http_error', status: res.status };
		}
		return ( await callbackSaysVerified( res ) )
			? { overHttps }
			: { reason: 'bad_response' };
	} catch ( err ) {
		return classifyFetchError( err );
	}
}

/**
 * The URL to follow for a redirect, or null when it must be refused. Only an
 * upgrade from `http:` to `https:` on the same host, the default port and the
 * same path and query is followed.
 *
 * @param {string}      from         The URL that answered with a redirect.
 * @param {string|null} location     Its `Location` header.
 * @param {boolean}     allowPrivate Whether private hosts are allowed.
 * @return {string|null} The target, or null.
 */
function httpsUpgradeTarget(
	from: string,
	location: string | null,
	allowPrivate: boolean
): string | null {
	if ( location === null ) {
		return null;
	}
	let source: URL;
	let target: URL;
	try {
		source = new URL( from );
		target = new URL( location, from );
	} catch {
		return null;
	}
	if (
		source.protocol !== 'http:' ||
		target.protocol !== 'https:' ||
		target.username !== '' ||
		target.password !== '' ||
		target.hostname !== source.hostname ||
		target.port !== '' ||
		target.pathname !== source.pathname ||
		target.search !== source.search ||
		hostRefusal( target, allowPrivate )
	) {
		return null;
	}
	return target.href;
}

/**
 * Whether a successful callback response says the site verified. Reads at
 * most MAX_CALLBACK_BODY_BYTES and cancels the rest. The body is only parsed
 * as data, never evaluated, logged or echoed.
 *
 * Tolerant on purpose: on hosts that print PHP notices, the notices come
 * before the JSON and force `text/html`, and those sites verify today.
 *
 * @param {Response} res A 2xx callback response.
 * @return {Promise<boolean>} True when the body says `"verified": true`.
 */
async function callbackSaysVerified( res: Response ): Promise< boolean > {
	const contentType = res.headers.get( 'Content-Type' );
	if (
		contentType !== null &&
		! CALLBACK_CONTENT_TYPES.has(
			contentType.split( ';' )[ 0 ].trim().toLowerCase()
		)
	) {
		await discardBody( res );
		return false;
	}
	if ( res.body === null ) {
		return false;
	}

	const reader = res.body.getReader();
	const bytes = new Uint8Array( MAX_CALLBACK_BODY_BYTES );
	let received = 0;
	while ( received < MAX_CALLBACK_BODY_BYTES ) {
		const { done, value } = await reader.read();
		if ( done ) {
			break;
		}
		const part = value.subarray( 0, MAX_CALLBACK_BODY_BYTES - received );
		bytes.set( part, received );
		received += part.byteLength;
	}
	if ( received >= MAX_CALLBACK_BODY_BYTES ) {
		await reader.cancel().catch( () => {} );
	}

	const text = new TextDecoder()
		.decode( bytes.subarray( 0, received ) )
		.replace( /^﻿/, '' )
		.trim();
	try {
		const parsed: unknown = JSON.parse( text );
		return (
			typeof parsed === 'object' &&
			parsed !== null &&
			( parsed as { verified?: unknown } ).verified === true
		);
	} catch {
		return /"verified"\s*:\s*true\b/.test( text );
	}
}

/**
 * Drop a response body without reading it.
 *
 * @param {Response} res Response.
 * @return {Promise<void>}
 */
async function discardBody( res: Response ): Promise< void > {
	await res.body?.cancel().catch( () => {} );
}

/**
 * Classify a thrown fetch() error into a VerificationFailure.
 *
 * Deliberately conservative default: an edge fetch that throws for an
 * unrecognized reason is far more likely to indicate a structurally
 * unreachable site (e.g. no public DNS, connection refused) than a
 * transient blip, so anything not matched below is treated as
 * `network_error` — one of the plugin's PERMANENT_VERIFICATION_REASONS.
 *
 * @param {unknown} err The error thrown by fetch().
 * @return {VerificationFailure} Classified failure (no `status` — the request never got a response).
 */
function classifyFetchError( err: unknown ): VerificationFailure {
	if (
		err instanceof DOMException &&
		( err.name === 'TimeoutError' || err.name === 'AbortError' )
	) {
		return { reason: 'timeout' };
	}
	const message = err instanceof Error ? err.message.toLowerCase() : '';
	if (
		message.includes( 'certificate' ) ||
		message.includes( 'tls' ) ||
		message.includes( 'ssl' )
	) {
		return { reason: 'tls_error' };
	}
	return { reason: 'network_error' };
}

async function sha256( input: string ): Promise< string > {
	return toHex(
		await crypto.subtle.digest( 'SHA-256', new TextEncoder().encode( input ) )
	);
}

/**
 * How a submitted site URL is treated.
 *
 * - `invalid`: malformed input (unparseable, not http(s), userinfo, a query, a
 *   fragment or a control character). Answered with 400.
 * - `private_host`: well formed, but the edge can never reach it (an IP
 *   literal, localhost, `.local`, `.internal` or a non-default port).
 *   Answered as a `network_error` verification failure.
 * - `ok`: a public host. Paths are allowed (subdirectory installs).
 */
type SiteUrlCheck = 'ok' | 'invalid' | 'private_host';

/**
 * Classify a submitted site URL. See SiteUrlCheck.
 *
 * @param {string}  url          Trimmed `site_url` from the request body.
 * @param {boolean} allowPrivate Whether private hosts are allowed (local development only).
 * @return {SiteUrlCheck} The classification.
 */
function checkSiteUrl( url: string, allowPrivate: boolean ): SiteUrlCheck {
	// The URL parser silently drops some control characters, so refuse them all.
	// eslint-disable-next-line no-control-regex
	if ( url === '' || /[?#\u0000-\u001f\u007f]/.test( url ) ) {
		return 'invalid';
	}
	let parsed: URL;
	try {
		parsed = new URL( url );
	} catch {
		return 'invalid';
	}
	if (
		( parsed.protocol !== 'http:' && parsed.protocol !== 'https:' ) ||
		parsed.username !== '' ||
		parsed.password !== '' ||
		parsed.hostname === ''
	) {
		return 'invalid';
	}
	return hostRefusal( parsed, allowPrivate ) ? 'private_host' : 'ok';
}

/**
 * Whether a parsed URL points at a host the edge cannot reach: an IP literal,
 * localhost, `.local`, `.internal` or a non-default port (the URL parser
 * already empties a default port).
 *
 * @param {URL}     parsed       Parsed http(s) URL.
 * @param {boolean} allowPrivate Whether private hosts are allowed (local development only).
 * @return {boolean} True when the host must be refused.
 */
function hostRefusal( parsed: URL, allowPrivate: boolean ): boolean {
	if ( allowPrivate ) {
		return false;
	}
	const host = parsed.hostname.toLowerCase().replace( /\.+$/, '' );
	return (
		parsed.port !== '' ||
		host.startsWith( '[' ) ||
		IPV4.test( host ) ||
		host === 'localhost' ||
		host.endsWith( '.localhost' ) ||
		host.endsWith( '.local' ) ||
		host.endsWith( '.internal' )
	);
}
