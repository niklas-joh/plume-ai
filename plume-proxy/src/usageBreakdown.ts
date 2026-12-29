// src/usageBreakdown.ts

/**
 * Per-feature monthly usage breakdown (#860).
 *
 * Each billed call's feature, credits and action flag are added to its month's
 * row in the site's `UsageCounter` Durable Object, in the same atomic step as the
 * running total.
 *
 * The breakdown is display-only: nothing enforces or bills against it.
 *
 * Also holds the month keys, and the format of the `usage:{siteToken}:{YYYY-MM}`
 * KV keys that older Workers wrote, which the counter copies in once per month.
 *
 * @since NEXT_VERSION
 */

import type { Env, ProxyRequest } from './types';
import { authenticateRequest } from './auth';
import { jsonResponse } from './http';
import { counterFor } from './usageStore';

/**
 * A billable feature: one sent in the `/v1/chat` body, or a picture from `/v1/images`
 * (`images` is the text helper for one).
 *
 * @since NEXT_VERSION
 */
export type Feature = ProxyRequest[ 'feature' ] | 'picture';

// `satisfies` fails `npm run typecheck` if a feature is added to the
// ProxyRequest['feature'] union without being added here (or an unknown one is
// added). CI does not typecheck, so the literal is also pinned by a vitest case.
const CHAT_FEATURE_SET = {
	chat: true,
	generator: true,
	seo: true,
	images: true,
} as const satisfies Record< ProxyRequest[ 'feature' ], true >;

const FEATURE_SET = {
	...CHAT_FEATURE_SET,
	picture: true,
} as const satisfies Record< Feature, true >;

/**
 * The features `/v1/chat` accepts. A picture is not one: chat would answer it with
 * text from Claude.
 *
 * @since NEXT_VERSION
 */
export const CHAT_FEATURES = Object.keys(
	CHAT_FEATURE_SET
) as readonly ProxyRequest[ 'feature' ][];

/**
 * The features `/v1/usage-breakdown` reports. `Plume\Tiers\UsageBreakdown::FEATURES` mirrors
 * them, except `picture`: the plugin cannot ask for one yet and skips names it does not know.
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
 * One month's breakdown, as stored in the counter's row and in the metadata of an
 * older `usage:` KV key. Sparse: only features that were used have an entry.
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
 * Build the KV key older Workers stored a site's month under. Its value is the
 * running credit total; its metadata is the breakdown. Only read, to copy the
 * month into the counter.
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
 * Format a date as the `YYYY-MM` month key usage is counted under.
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
 * Parse a stored breakdown (a counter row or an old KV key's metadata) without
 * trusting it.
 *
 * Unknown feature keys are dropped; negative, non-finite or non-numeric counts
 * become 0, and fractional counts are floored.
 *
 * @since NEXT_VERSION
 * @param {unknown} meta Stored breakdown, already decoded from JSON.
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
 * Generator, SEO, images and pictures make one billed call per action. Chat can make
 * several per user message (the agentic loop bills every iteration, #927), so
 * only a fresh user turn counts; a tool-result continuation does not. Only the
 * last message's block types are inspected; the content is never logged or
 * stored.
 *
 * @since NEXT_VERSION
 * @param {Feature} feature  Billed feature.
 * @param {unknown} messages The request's `messages`.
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
	if (
		Array.isArray( last.content ) &&
		last.content.some(
			( block ) => isRecord( block ) && block.type === 'tool_result'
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
 * One counter call serves all the months. If it fails, every month is reported
 * as unrecorded rather than failing the request; the log carries no token or key.
 *
 * The current month also carries `used`, the running total from the same row
 * (#1107).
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
 * Read each month's total and breakdown from the counter. One call serves every
 * month, so a failure reports them all as unrecorded.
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
	try {
		const rows = await counterFor( env, siteToken ).months(
			siteToken,
			monthKeys
		);
		return rows.map( ( row ) => ( {
			breakdown: row.breakdown,
			used: toUsed( row.total ),
		} ) );
	} catch {
		// eslint-disable-next-line no-console
		console.warn( 'usage_breakdown: counter read failed' );
		return monthKeys.map( () => ( { breakdown: null, used: null } ) );
	}
}

/**
 * Round a stored running total up to whole credits, as every displayed figure is.
 *
 * @param {number} total Raw running total.
 * @return {number|null} Whole credits; null when not a finite number.
 */
function toUsed( total: number ): number | null {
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
