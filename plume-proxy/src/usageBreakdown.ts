// src/usageBreakdown.ts

/**
 * Per-feature monthly usage breakdown (#860).
 *
 * The primary `usage:{siteToken}:{YYYY-MM}` key stays a bare float running total,
 * read by checkRateLimit() on every request. The breakdown lives under its own key
 * so that hot path never carries a larger payload for a reader that only checks
 * `used < limit`.
 *
 * The breakdown is display-only: nothing enforces or bills against it. That is why
 * a lost increment (KV has no atomic increment) is acceptable here, and why every
 * failure is swallowed rather than surfaced to the caller.
 *
 * @since NEXT_VERSION
 */

import type { Env, ProxyRequest } from './types';
import { authenticateRequest } from './auth';

/**
 * A billable feature, as sent in the `/v1/chat` body.
 *
 * @since NEXT_VERSION
 */
export type Feature = ProxyRequest[ 'feature' ];

// `satisfies` fails `npm run typecheck` if a feature is added to the
// ProxyRequest['feature'] union without being added here (or an unknown one is
// added). CI does not typecheck, so the literal is also pinned by a vitest case.
const FEATURE_SET = {
	chat: true,
	generator: true,
	seo: true,
	images: true,
} as const satisfies Record< Feature, true >;

/**
 * The one feature list on the Worker: accepted by `/v1/chat` and reported by
 * `/v1/usage-breakdown`. Mirrored by `Plume\Tiers\UsageBreakdown::FEATURES`.
 *
 * @since NEXT_VERSION
 */
export const VALID_FEATURES = Object.keys( FEATURE_SET ) as readonly Feature[];

/**
 * Months returned by `/v1/usage-breakdown`: the current month plus the two before it.
 *
 * @since NEXT_VERSION
 */
export const BREAKDOWN_HISTORY_MONTHS = 3;

/**
 * Credits and user-visible actions recorded for one feature in one month.
 *
 * @since NEXT_VERSION
 */
export interface FeatureTally {
	credits: number;
	actions: number;
}

/**
 * The KV value stored under `usage-breakdown:{siteToken}:{YYYY-MM}`. Sparse: only
 * features that were used have an entry.
 *
 * @since NEXT_VERSION
 */
export interface StoredBreakdown {
	v: 1;
	features: Partial< Record< Feature, FeatureTally > >;
}

/**
 * One month of the `/v1/usage-breakdown` response. Dense: all features, zero-filled.
 *
 * @since NEXT_VERSION
 */
export interface BreakdownMonth {
	month: string;
	recorded: boolean;
	features: Record< Feature, FeatureTally >;
}

/**
 * Build the breakdown KV key for a site and month.
 *
 * @since NEXT_VERSION
 * @param {string} siteToken Authenticated site token.
 * @param {string} month     Month key in `YYYY-MM` form.
 * @return {string} KV key.
 */
export function breakdownKey( siteToken: string, month: string ): string {
	return `usage-breakdown:${ siteToken }:${ month }`;
}

/**
 * Format a date as the `YYYY-MM` month key shared by the usage and breakdown keys.
 *
 * Uses local getters, as getCurrentMonth() always has; Workers run in UTC.
 *
 * @since NEXT_VERSION
 * @param {Date} date Date to format.
 * @return {string} Month key in `YYYY-MM` form.
 */
export function monthKeyFor( date: Date ): string {
	return `${ date.getFullYear() }-${ String( date.getMonth() + 1 ).padStart(
		2,
		'0'
	) }`;
}

/**
 * The month keys reported by `/v1/usage-breakdown`, newest first.
 *
 * @since NEXT_VERSION
 * @param {Date}   now   Reference date.
 * @param {number} count Number of months, the current one included.
 * @return {string[]} Month keys, e.g. `[ '2026-01', '2025-12', '2025-11' ]`.
 */
export function recentMonthKeys(
	now: Date,
	count = BREAKDOWN_HISTORY_MONTHS
): string[] {
	const keys: string[] = [];
	for ( let i = 0; i < count; i++ ) {
		keys.push(
			monthKeyFor( new Date( now.getFullYear(), now.getMonth() - i, 1 ) )
		);
	}
	return keys;
}

/**
 * Absolute KV expiration for a month's breakdown key: 00:00 UTC on the 1st of
 * month+3. A month stays readable while it is one of the two months before the
 * current one, and is gone once it drops out of that window.
 *
 * @since NEXT_VERSION
 * @param {string} month Month key in `YYYY-MM` form.
 * @return {number} Expiration in epoch seconds.
 */
export function breakdownExpiration( month: string ): number {
	const [ year, monthNumber ] = month.split( '-' ).map( Number );
	return Date.UTC( year, monthNumber - 1 + 3, 1 ) / 1000;
}

function isRecord( value: unknown ): value is Record< string, unknown > {
	return (
		typeof value === 'object' && value !== null && ! Array.isArray( value )
	);
}

function toCount( value: unknown ): number {
	return typeof value === 'number' && Number.isFinite( value ) && value > 0
		? Math.floor( value )
		: 0;
}

/**
 * Parse a stored breakdown value without trusting it.
 *
 * Unknown feature keys are dropped; negative, non-finite or non-numeric counts
 * become 0.
 *
 * @since NEXT_VERSION
 * @param {string|null} raw Raw KV value.
 * @return {StoredBreakdown|null} Parsed value, or null when missing, corrupt or of an unknown version.
 */
export function parseStoredBreakdown(
	raw: string | null
): StoredBreakdown | null {
	if ( raw === null ) {
		return null;
	}
	let parsed: unknown;
	try {
		parsed = JSON.parse( raw );
	} catch {
		return null;
	}
	if (
		! isRecord( parsed ) ||
		parsed.v !== 1 ||
		! isRecord( parsed.features )
	) {
		return null;
	}

	const features: StoredBreakdown[ 'features' ] = {};
	for ( const feature of VALID_FEATURES ) {
		const tally = parsed.features[ feature ];
		if ( isRecord( tally ) ) {
			features[ feature ] = {
				credits: toCount( tally.credits ),
				actions: toCount( tally.actions ),
			};
		}
	}
	return { v: 1, features };
}

/**
 * Whether a billed call counts as one user-visible action.
 *
 * Generator, SEO and images make one billed call per action. Chat can make
 * several per user message (the agentic loop bills every iteration, #927), so
 * only a fresh user turn counts; a tool-result continuation does not. Detected
 * for all three wire formats ChatRestController::append_tool_exchange() sends.
 * Only the last message's role, block types and part keys are inspected; the
 * content is never logged or stored.
 *
 * @since NEXT_VERSION
 * @param {Feature} feature  Billed feature.
 * @param {unknown} messages The request's original (unsubstituted) `messages`.
 * @return {boolean} True when the call is a new action.
 */
export function countsAsAction( feature: Feature, messages: unknown ): boolean {
	if ( feature !== 'chat' ) {
		return true;
	}
	if ( ! Array.isArray( messages ) || messages.length === 0 ) {
		return true;
	}
	const last: unknown = messages[ messages.length - 1 ];
	if ( ! isRecord( last ) ) {
		return true;
	}
	// OpenAI.
	if ( last.role === 'tool' ) {
		return false;
	}
	// Claude.
	if (
		Array.isArray( last.content ) &&
		last.content.some(
			( block ) => isRecord( block ) && block.type === 'tool_result'
		)
	) {
		return false;
	}
	// Gemini.
	if (
		Array.isArray( last.parts ) &&
		last.parts.some(
			( part ) => isRecord( part ) && 'functionResponse' in part
		)
	) {
		return false;
	}
	return true;
}

/**
 * Add one billed call to the site's breakdown for a month.
 *
 * The single write point for the breakdown: any path that charges managed
 * credits must call it. Never rejects; a failure is logged with a static message
 * (no token, key or payload) and the call is simply not recorded.
 *
 * Non-atomic read-modify-write, like the primary `usage:` key (#665; Durable
 * Object fix tracked in #312): two concurrent calls for one site can lose an
 * increment, so the breakdown can only under-count. The likeliest case is the
 * chat agentic loop, whose back-to-back calls let this deferred write of
 * iteration N race the read of iteration N+1. Acceptable because the breakdown
 * is display-only.
 *
 * @since NEXT_VERSION
 * @param {Env}     env       Worker environment.
 * @param {string}  siteToken Authenticated site token.
 * @param {string}  month     Month key in `YYYY-MM` form, captured when the call was charged.
 * @param {Feature} feature   Billed feature.
 * @param {number}  credits   Whole credits charged for the call (`credits_charged`).
 * @param {boolean} isAction  Whether the call counts as a user-visible action.
 * @return {Promise<void>} Resolves once the write is done or has failed.
 */
export async function recordUsageBreakdown(
	env: Env,
	siteToken: string,
	month: string,
	feature: Feature,
	credits: number,
	isAction: boolean
): Promise< void > {
	// A zero-credit tool-result continuation changes nothing, so skip the KV round trip.
	if ( credits <= 0 && ! isAction ) {
		return;
	}
	try {
		const key = breakdownKey( siteToken, month );
		const stored = parseStoredBreakdown( await env.USAGE_KV.get( key ) ) ?? {
			v: 1,
			features: {},
		};
		const tally = stored.features[ feature ] ?? { credits: 0, actions: 0 };
		tally.credits += credits;
		if ( isAction ) {
			tally.actions += 1;
		}
		stored.features[ feature ] = tally;
		await env.USAGE_KV.put( key, JSON.stringify( stored ), {
			expiration: breakdownExpiration( month ),
		} );
	} catch {
		// eslint-disable-next-line no-console
		console.warn( 'usage_breakdown: write failed', { feature } );
	}
}

/**
 * Run a task after the response, without delaying it.
 *
 * Uses `ctx.waitUntil()` when there is a context. Unit tests that call
 * `fetch( request, env )` without one leave the promise floating, which is safe
 * because the tasks passed here never reject.
 *
 * @since NEXT_VERSION
 * @param {ExecutionContext|undefined} ctx  Worker execution context.
 * @param {Promise<unknown>}           task Task that never rejects.
 * @return {void}
 */
export function deferTask(
	ctx: ExecutionContext | undefined,
	task: Promise< unknown >
): void {
	if ( typeof ctx?.waitUntil === 'function' ) {
		ctx.waitUntil( task );
	}
}

/**
 * Handle GET /v1/usage-breakdown.
 *
 * Every key is built only from the token authenticateRequest() verified against
 * `site:{token}`. The query string and body are ignored, so a caller can never
 * select another site's (or another month's) data.
 *
 * A failed read for one month reports that month as unrecorded rather than
 * failing the request.
 *
 * @since NEXT_VERSION
 * @param {Request} request Incoming request (Bearer site token).
 * @param {Env}     env     Worker environment.
 * @return {Promise<Response>} `{ months: BreakdownMonth[] }`, newest first, or 401.
 */
export async function handleUsageBreakdown(
	request: Request,
	env: Env
): Promise< Response > {
	const auth = await authenticateRequest( request, env );
	if ( ! auth.authenticated || ! auth.site_token ) {
		return reply( { error: 'Unauthorised' }, 401 );
	}
	const siteToken = auth.site_token;

	const monthKeys = recentMonthKeys( new Date() );
	const stored = await Promise.all(
		monthKeys.map( async ( month ) => {
			try {
				return parseStoredBreakdown(
					await env.USAGE_KV.get( breakdownKey( siteToken, month ) )
				);
			} catch {
				// eslint-disable-next-line no-console
				console.warn( 'usage_breakdown: read failed', { month } );
				return null;
			}
		} )
	);

	const months: BreakdownMonth[] = monthKeys.map( ( month, i ) =>
		toMonthEntry( month, stored[ i ] )
	);
	return reply( { months }, 200 );
}

function toMonthEntry(
	month: string,
	stored: StoredBreakdown | null
): BreakdownMonth {
	const features = {} as Record< Feature, FeatureTally >;
	for ( const feature of VALID_FEATURES ) {
		features[ feature ] = {
			credits: stored?.features[ feature ]?.credits ?? 0,
			actions: stored?.features[ feature ]?.actions ?? 0,
		};
	}
	return { month, recorded: stored !== null, features };
}

function reply( data: unknown, status: number ): Response {
	return new Response( JSON.stringify( data ), {
		status,
		headers: { 'Content-Type': 'application/json' },
	} );
}
