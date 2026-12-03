// src/registration.ts

import { Env, SiteRecord, VerificationFailureReason } from './types';
import { generateToken } from './auth';
import {
	buildRegisterDataPoint,
	recordMetric,
	statsOptedOut,
	siteKeyFromUrl,
	type RegisterMetric,
} from './metrics';
import { jsonResponse } from './http';
import { allowed } from './rateLimit';
import { isSiteBlocked, SITE_BLOCKED_REASON } from './blocklist';
import {
	CHALLENGE_TTL,
	challengeSigningSecret,
	isValidSignedChallenge,
	issueSignedChallenge,
} from './challenge';

export const REGISTRATION_RATE_LIMIT = 5; // max new registrations per IP per hour
export const CHALLENGE_RATE_LIMIT = 20; // max KV-stored challenge requests per IP per hour (fallback mode only)
const REGISTRATION_WINDOW_TTL = 3600; // seconds
const TOO_MANY_CHALLENGE_REQUESTS = 'Too many challenge requests. Try again later.';
const TOO_MANY_REGISTRATION_ATTEMPTS = 'Too many registration attempts. Try again later.';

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
 * period is 10 or 60 seconds, so it is not an hourly quota and it does not
 * protect the KV write budget. A missing or failing binding, or a request with
 * no `cf` data (local runs, tests), lets the request through.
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
	if ( ! ( await allowed( env.REGISTRATION_IP_LIMITER, `${ scope }:${ ip }` ) ) ) {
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
 * Issue a registration challenge. The PHP plugin fetches this first, stores it
 * as a transient, then sends it back during /register so the worker can verify
 * the site is live.
 *
 * With CHALLENGE_SIGNING_SECRET set the token is signed and stateless: it costs
 * no KV reads or writes, and there is no hourly per-IP counter because nothing
 * is stored to protect. The burst limiters still apply. Without the secret the
 * single-use token and its hourly counter live in KV, as before.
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

	const ip = connectingIp( request );

	// Burst brake first, so a fast flood never reaches the KV writes below.
	if ( ! ( await registrationBurstAllowed( request, env, 'challenge', ip ) ) ) {
		return jsonResponse(
			{ error: TOO_MANY_CHALLENGE_REQUESTS },
			429
		);
	}

	const signingSecret = challengeSigningSecret( env );
	if ( signingSecret ) {
		return jsonResponse( {
			challenge: await issueSignedChallenge( signingSecret ),
		} );
	}

	// Fallback mode (no signing secret): rate-limit challenge issuance by IP to
	// prevent KV exhaustion.
	const challengeRateLimitKey = `challenge_ip:${ ip }:${ getCurrentHour() }`;
	const challengeAttempts = parseInt(
		( await env.USAGE_KV.get( challengeRateLimitKey ) ) ?? '0',
		10
	);
	if ( challengeAttempts >= CHALLENGE_RATE_LIMIT ) {
		return jsonResponse(
			{ error: TOO_MANY_CHALLENGE_REQUESTS },
			429
		);
	}
	await env.USAGE_KV.put(
		challengeRateLimitKey,
		String( challengeAttempts + 1 ),
		{
			expirationTtl: REGISTRATION_WINDOW_TTL,
		}
	);

	const bytes = new Uint8Array( 32 );
	crypto.getRandomValues( bytes );
	const challenge = Array.from( bytes )
		.map( ( b ) => b.toString( 16 ).padStart( 2, '0' ) )
		.join( '' );

	await env.USAGE_KV.put( `challenge:${ challenge }`, '1', {
		expirationTtl: CHALLENGE_TTL,
	} );

	return jsonResponse( { challenge } );
}

/**
 * Register a new site or return its existing token if already registered.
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
		return jsonResponse(
			{ error: TOO_MANY_REGISTRATION_ATTEMPTS },
			429
		);
	}

	const startedAt = Date.now();
	const optedOut = statsOptedOut( request );
	// Never records a URL here: callers pass siteKey only for verified sites.
	const track = ( m: Omit< RegisterMetric, 'startedAt' > ): void => {
		if ( optedOut ) {
			return;
		}
		recordMetric( env, () =>
			buildRegisterDataPoint( { ...m, startedAt } )
		);
	};

	// Deliberately NOT recorded: the three pre-attempt validation exits below
	// (invalid JSON, invalid site_url, missing challenge_token). They are
	// unauthenticated, carry no verified site and no useful signal, and
	// recording them would let anyone grow the dataset with junk. Metrics start
	// at the challenge check, where an attempt becomes meaningful. (#1013)
	let body: { site_url?: string; challenge_token?: string };
	try {
		body = ( await request.json() ) as {
			site_url?: string;
			challenge_token?: string;
		};
	} catch {
		return jsonResponse( { error: 'Invalid JSON' }, 400 );
	}

	const siteUrl = ( body.site_url ?? '' ).trim();
	if ( ! siteUrl || ! isValidUrl( siteUrl ) ) {
		return jsonResponse( { error: 'Invalid site_url' }, 400 );
	}

	// Blocklist: checked before the challenge, the verification fetch, the
	// idempotent return and every KV write, so a listed site costs nothing and an
	// existing record cannot bypass the list. The response and logs carry no
	// host, entry or list content; the metric carries only a short hashed reference.
	if ( await isSiteBlocked( env, siteUrl ) ) {
		track( {
			outcome: 'site_blocked',
			status: 403,
			siteKey: '',
			siteRef: ( await sha256( siteUrl ) ).slice( 0, 12 ),
		} );
		console.log( 'site_blocked', { via: 'register' } );
		return jsonResponse(
			{ error: 'Registration refused', reason: SITE_BLOCKED_REASON },
			403
		);
	}

	// Challenge is mandatory — no token means an unverified registration attempt.
	const challengeToken = ( body.challenge_token ?? '' ).trim();
	if ( ! challengeToken ) {
		return jsonResponse( { error: 'challenge_token required' }, 403 );
	}

	// Validate the challenge. Signed mode checks the signature and expiry with no
	// KV access. Fallback mode needs the token in KV (single-use, deleted after a
	// successful callback).
	const signingSecret = challengeSigningSecret( env );
	const challengeValid = signingSecret
		? await isValidSignedChallenge( signingSecret, challengeToken )
		: Boolean(
				await env.USAGE_KV.get( `challenge:${ challengeToken }` )
		  );
	if ( ! challengeValid ) {
		track( { outcome: 'bad_challenge', status: 403, siteKey: '' } );
		return jsonResponse( { error: 'Invalid or expired challenge' }, 403 );
	}

	// Verify the site is live by calling back to its WP REST endpoint.
	const verifyUrl =
		siteUrl.replace( /\/$/, '' ) +
		'/wp-json/plume/v1/activation-verify' +
		'?challenge=' +
		encodeURIComponent( challengeToken );
	// Hoisted above verification so a failed attempt can be correlated by hash
	// without recording the attacker-controllable URL.
	const urlHash = await sha256( siteUrl );
	const failure = await verifySite( verifyUrl );
	if ( failure ) {
		track( {
			outcome: 'verify_failed',
			status: 403,
			siteKey: '',
			errorCode: failure.reason,
			siteRef: urlHash.slice( 0, 12 ),
		} );
		return jsonResponse(
			{
				error: 'Site verification failed',
				reason: failure.reason,
				...( failure.status !== undefined && {
					status: failure.status,
				} ),
			},
			403
		);
	}
	// Fallback mode: consume the challenge only after a successful callback so a
	// transient network failure does not permanently invalidate the token. A
	// signed challenge stores nothing, so there is nothing to delete.
	if ( ! signingSecret ) {
		await env.USAGE_KV.delete( `challenge:${ challengeToken }` );
	}

	// Idempotent — return the existing token if already registered.
	const existingToken = await env.USAGE_KV.get( `site_url:${ urlHash }` );
	if ( existingToken ) {
		const record = await env.USAGE_KV.get< SiteRecord >(
			`site:${ existingToken }`,
			'json'
		);
		if ( record ) {
			track( {
				outcome: 'existing',
				status: 200,
				// The stored, previously verified URL rather than the request value.
				siteKey: siteKeyFromUrl( record.site_url ),
				isNew: false,
			} );
			return jsonResponse( { token: existingToken, tier: record.tier } );
		}
	}

	// Rate-limit new registrations by IP to prevent KV exhaustion.
	// Non-atomic read-modify-write: under burst load the counter can under-count,
	// allowing up to REGISTRATION_RATE_LIMIT concurrent bursts instead of exactly
	// REGISTRATION_RATE_LIMIT. Acceptable for registration (low-frequency); tracked
	// in issue #309 alongside the usage-tracking race in index.ts.
	const rateLimitKey = `reg_ip:${ ip }:${ getCurrentHour() }`;
	const attempts = parseInt(
		( await env.USAGE_KV.get( rateLimitKey ) ) ?? '0',
		10
	);
	if ( attempts >= REGISTRATION_RATE_LIMIT ) {
		track( { outcome: 'reg_rate_limited', status: 429, siteKey: '' } );
		return jsonResponse(
			{ error: TOO_MANY_REGISTRATION_ATTEMPTS },
			429
		);
	}
	await env.USAGE_KV.put( rateLimitKey, String( attempts + 1 ), {
		expirationTtl: REGISTRATION_WINDOW_TTL,
	} );

	const token = generateToken();
	const tierSyncSecret = generateToken();
	const now = Date.now();
	const record: SiteRecord = {
		site_url: siteUrl,
		tier: 'free',
		created_at: now,
		tier_sync_secret: tierSyncSecret,
	};

	await env.USAGE_KV.put( `site:${ token }`, JSON.stringify( record ) );
	await env.USAGE_KV.put( `site_url:${ urlHash }`, token );

	track( {
		outcome: 'registered',
		status: 201,
		// Site answered the verification callback with 2xx.
		siteKey: siteKeyFromUrl( siteUrl ),
		isNew: true,
	} );

	return jsonResponse(
		{ token, tier: 'free', tier_sync_secret: tierSyncSecret },
		201
	);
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
 * @param {string} verifyUrl Fully-formed callback URL, including the challenge query arg.
 * @return {Promise<VerificationFailure|null>} `null` on a 2xx response; a classified
 *         failure otherwise.
 */
async function verifySite(
	verifyUrl: string
): Promise< VerificationFailure | null > {
	try {
		const cbRes = await fetch( verifyUrl, {
			signal: AbortSignal.timeout( 10_000 ),
		} );
		if ( cbRes.ok ) {
			return null;
		}
		if ( cbRes.status === 401 ) {
			return { reason: 'http_unauthorized', status: cbRes.status };
		}
		if ( cbRes.status === 403 ) {
			return { reason: 'http_forbidden', status: cbRes.status };
		}
		return { reason: 'http_error', status: cbRes.status };
	} catch ( err ) {
		return classifyFetchError( err );
	}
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

function getCurrentHour(): string {
	const now = new Date();
	return `${ now.getUTCFullYear() }-${ String(
		now.getUTCMonth() + 1
	).padStart( 2, '0' ) }-${ String( now.getUTCDate() ).padStart(
		2,
		'0'
	) }-${ String( now.getUTCHours() ).padStart( 2, '0' ) }`;
}

async function sha256( input: string ): Promise< string > {
	const bytes = await crypto.subtle.digest(
		'SHA-256',
		new TextEncoder().encode( input )
	);
	return Array.from( new Uint8Array( bytes ) )
		.map( ( b ) => b.toString( 16 ).padStart( 2, '0' ) )
		.join( '' );
}

function isValidUrl( url: string ): boolean {
	try {
		const { protocol } = new URL( url );
		return protocol === 'http:' || protocol === 'https:';
	} catch {
		return false;
	}
}
