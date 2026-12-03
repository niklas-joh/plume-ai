// src/usageBreakdown.ts

/**
 * Per-feature monthly usage breakdown (#860).
 *
 * The breakdown is stored as KV metadata on the existing
 * `usage:{siteToken}:{YYYY-MM}` key and written by the single `put` that
 * updateUsage() already makes for every billed call. The value itself stays the
 * bare float running total, so checkRateLimit() (plain `get()`, which never
 * returns metadata) and older Worker versions still running during a deploy or
 * after a rollback read it exactly as before. This keeps KV writes at one per
 * billed call, which matters on the Workers Free plan (1,000 writes a day).
 *
 * The breakdown is display-only: nothing enforces or bills against it. A write
 * by older Worker code simply drops it, and the shared non-atomic
 * read-modify-write (#665) can lose an increment, so it can only under-count.
 *
 * @since NEXT_VERSION
 */

import type { Env, ProxyRequest } from './types';
import { authenticateRequest } from './auth';
import { jsonResponse } from './http';
import { counterFor, usesCounter } from './usageStore';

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
 * The KV metadata stored on `usage:{siteToken}:{YYYY-MM}`. Sparse: only features
 * that were used have an entry. At most about 280 bytes as JSON, well under KV's
 * 1,024-byte metadata limit.
 *
 * @since NEXT_VERSION
 */
export interface UsageMetadata {
	v: 1;
	features: Partial< Record< Feature, FeatureTally > >;
}

/**
 * What one billed call adds to the breakdown.
 *
 * @since NEXT_VERSION
 */
export interface UsageCharge {
	feature: Feature;
	/** Whole credits charged for the call (`credits_charged`). */
	creditsCharged: number;
	/** Whether the call counts as a user-visible action. */
	isAction: boolean;
}

/**
 * One month of the `/v1/usage-breakdown` response. Dense: all features, zero-filled.
 *
 * @since NEXT_VERSION
 */
export interface BreakdownMonth {
	month: string;
	recorded: boolean;
	/**
	 * Site-wide credits used, rounded up from the stored running total (#1107).
	 * Current month only, and left out when its read failed.
	 */
	used?: number;
	features: Record< Feature, FeatureTally >;
}

/**
 * Build the usage KV key for a site and month. Its value is the running credit
 * total; its metadata is the breakdown.
 *
 * @since NEXT_VERSION
 * @param {string} siteToken Authenticated site token.
 * @param {string} month     Month key in `YYYY-MM` form.
 * @return {string} KV key.
 */
export function usageKey( siteToken: string, month: string ): string {
	return `usage:${ siteToken }:${ month }`;
}

/**
 * Format a date as the `YYYY-MM` month key used by the usage key.
 *
 * Uses UTC getters, so the key never depends on the host's time zone (#1108).
 *
 * @since NEXT_VERSION
 * @param {Date} date Date to format.
 * @return {string} Month key in `YYYY-MM` form.
 */
export function monthKeyFor( date: Date ): string {
	return `${ date.getUTCFullYear() }-${ String( date.getUTCMonth() + 1 ).padStart(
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
			monthKeyFor(
				new Date(
					Date.UTC( now.getUTCFullYear(), now.getUTCMonth() - i, 1 )
				)
			)
		);
	}
	return keys;
}

/**
 * Absolute KV expiration for a month's usage key: 00:00 UTC on the 1st of
 * month+3. A month stays readable while it is one of the two months before the
 * current one, and is gone once it drops out of that window. Rate limiting is
 * unaffected: it only reads the current month's key.
 *
 * @since NEXT_VERSION
 * @param {string} month Month key in `YYYY-MM` form.
 * @return {number} Expiration in epoch seconds.
 */
export function usageExpiration( month: string ): number {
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
 * Parse the usage key's metadata without trusting it.
 *
 * Unknown feature keys are dropped; negative, non-finite or non-numeric counts
 * become 0, and fractional counts are floored.
 *
 * @since NEXT_VERSION
 * @param {unknown} meta Metadata returned by `getWithMetadata()`.
 * @return {UsageMetadata|null} Parsed breakdown, or null when missing, malformed or of an unknown version.
 */
export function parseUsageMetadata( meta: unknown ): UsageMetadata | null {
	if ( ! isRecord( meta ) || meta.v !== 1 || ! isRecord( meta.features ) ) {
		return null;
	}

	const features: UsageMetadata[ 'features' ] = {};
	for ( const feature of VALID_FEATURES ) {
		const tally = meta.features[ feature ];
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
 * Add one billed call to a breakdown. Pure: returns a new object.
 *
 * @since NEXT_VERSION
 * @param {UsageMetadata|null} breakdown Current breakdown, or null to start a new one.
 * @param {UsageCharge}        charge    The billed call.
 * @return {UsageMetadata} The updated breakdown.
 */
export function addToBreakdown(
	breakdown: UsageMetadata | null,
	charge: UsageCharge
): UsageMetadata {
	const previous = breakdown?.features[ charge.feature ] ?? {
		credits: 0,
		actions: 0,
	};
	return {
		v: 1,
		features: {
			...breakdown?.features,
			[ charge.feature ]: {
				credits: previous.credits + toCount( charge.creditsCharged ),
				actions: previous.actions + ( charge.isAction ? 1 : 0 ),
			},
		},
	};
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
 * Handle GET /v1/usage-breakdown.
 *
 * Every key is built only from the token authenticateRequest() verified against
 * `site:{token}`. The query string and body are ignored, so a caller can never
 * select another site's (or another month's) data.
 *
 * One `getWithMetadata()` read per month and no writes. A failed read for one
 * month reports that month as unrecorded rather than failing the request; the
 * log carries the month only, never the token or key.
 *
 * The current month also carries `used`, the running total from the value that
 * same read already returns, so it costs no extra KV operation (#1107).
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
		return jsonResponse( { error: 'Unauthorised' }, 401 );
	}
	const siteToken = auth.site_token;

	const monthKeys = recentMonthKeys( new Date() );
	const stored = await readStoredMonths( siteToken, monthKeys, env );

	const months: BreakdownMonth[] = monthKeys.map( ( month, i ) => {
		const entry = toMonthEntry( month, stored[ i ].breakdown );
		// Index 0 is the current month: the only one the plugin compares against.
		const used = stored[ i ].used;
		return i === 0 && used !== null ? { ...entry, used } : entry;
	} );
	return jsonResponse( { months }, 200 );
}

/**
 * Read each month's total and breakdown from the active backend. A failed read
 * reports the month as unrecorded; on the Durable Object backend one call
 * serves every month, so a failure there covers all of them.
 *
 * @param {string}   siteToken Authenticated site token.
 * @param {string[]} monthKeys Month keys, newest first.
 * @param {Env}      env       Worker environment.
 * @return {Promise<Array<{breakdown: UsageMetadata|null, used: number|null}>>} One entry per month.
 */
async function readStoredMonths(
	siteToken: string,
	monthKeys: string[],
	env: Env
): Promise< Array< { breakdown: UsageMetadata | null; used: number | null } > > {
	if ( usesCounter( env ) ) {
		try {
			const rows = await counterFor( env, siteToken ).months(
				siteToken,
				monthKeys
			);
			return rows.map( ( row ) => ( {
				breakdown: row.breakdown,
				used: toUsed( String( row.total ) ),
			} ) );
		} catch {
			// eslint-disable-next-line no-console
			console.warn( 'usage_breakdown: counter read failed' );
			return monthKeys.map( () => ( { breakdown: null, used: null } ) );
		}
	}
	return Promise.all(
		monthKeys.map( async ( month ) => {
			try {
				const { value, metadata } = await env.USAGE_KV.getWithMetadata(
					usageKey( siteToken, month )
				);
				return {
					breakdown: parseUsageMetadata( metadata ),
					used: toUsed( value ),
				};
			} catch {
				// eslint-disable-next-line no-console
				console.warn( 'usage_breakdown: read failed', { month } );
				return { breakdown: null, used: null };
			}
		} )
	);
}

/**
 * Round a stored running total up to whole credits, as every displayed figure is.
 *
 * @param {string|null} value Raw KV value (a float string), or null when unset.
 * @return {number|null} Whole credits; 0 when unset; null when not a finite number.
 */
function toUsed( value: string | null ): number | null {
	const total = parseFloat( value ?? '0' );
	return Number.isFinite( total ) ? Math.max( 0, Math.ceil( total ) ) : null;
}

function toMonthEntry(
	month: string,
	stored: UsageMetadata | null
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
