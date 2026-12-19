// src/credits.ts

import type {
	NormalizedUsage,
	Provider,
	ProxyRequest,
	ProxyTier,
	SiteTier,
} from './types';

export const GENERATOR_CREDITS = 10;

/**
 * Raw credit units for a generator stream the user stopped (owner decision
 * Q1): billed by its tokens, never above the flat generator fee. The cap is on
 * the raw units; the delta-of-cumulative-ceiling charge then stays at or below
 * GENERATOR_CREDITS, because ceil(p + r) - ceil(p) <= ceil(r).
 *
 * @since NEXT_VERSION
 * @param {number} rawTokenUnits Token-weighted raw units of the partial call.
 * @return {number} Raw units to add to the running total.
 */
export function generatorCancelCreditUnits( rawTokenUnits: number ): number {
	return Math.min( rawTokenUnits, GENERATOR_CREDITS );
}
export const SEO_CREDITS = 1;
export const IMAGE_CREDITS = 15;

/**
 * Flat per-call credit cost for the features that are not token weighted. Chat
 * is the exception and is priced by its tokens (see rawCreditsFor()).
 *
 * @since NEXT_VERSION
 */
export const FLAT_FEATURE_CREDITS: Record<
	Exclude< ProxyRequest[ 'feature' ], 'chat' >,
	number
> = {
	generator: GENERATOR_CREDITS,
	seo: SEO_CREDITS,
	images: IMAGE_CREDITS,
};

/**
 * What a background batch job is charged, as a share of the same call on the
 * synchronous route. Anthropic's Message Batches API costs exactly half the
 * normal price for every Claude model, on input and output, so a batch job
 * passes the whole saving on to the site (owner decision, 19 Dec 2026): the
 * credits are the synchronous credits times this factor, for token-priced chat
 * and for the generator's flat fee alike. If Anthropic ever changes the batch
 * discount, this is the one number to change.
 *
 * @since NEXT_VERSION
 */
export const BATCH_CREDIT_FACTOR = 0.5;

/**
 * Monthly credit allowance per metered tier. The Worker is authoritative —
 * the plugin fetches this via GET /v1/config rather than re-declaring it in
 * PHP, so the two never drift (see issue #867).
 */
export const MONTHLY_CREDIT_LIMITS: Record< ProxyTier, number > = {
	free: 100,
	pro_managed: 500,
};

/**
 * Resolve the monthly credit limit for a site's tier.
 *
 * @since NEXT_VERSION
 * @param {SiteTier} tier Site's current tier, including the unmetered pro_byok tier.
 * @return {number | null} Monthly credit limit, or null for the unmetered pro_byok tier.
 */
export function getCreditLimit( tier: SiteTier ): number | null {
	return tier === 'pro_byok' ? null : MONTHLY_CREDIT_LIMITS[ tier ];
}

/**
 * Limits for the background lane (`POST /v1/chat/background`), which pays for
 * unattended work out of its own monthly pool, never the interactive allowance.
 * Flat: the same on every plan. These are defaults awaiting the owner's
 * confirmation; changing one is a deploy.
 *
 * @since NEXT_VERSION
 */
export interface BackgroundLimits {
	/** Credits in each site's monthly background pool. */
	monthlyCredits: number;
	/** Credits one run may spend before further calls in it are refused. */
	runCredits: number;
	/** Distinct run ids a site may open in a month. */
	runsPerMonth: number;
	/** Output tokens one call may ask for. */
	maxTokens: number;
	/** Largest request body in bytes. */
	maxBodyBytes: number;
	/** Seconds after which an in-flight call no longer blocks the next one. */
	inflightSeconds: number;
}

export const BACKGROUND_MONTHLY_CREDITS = 80;
export const BACKGROUND_RUN_CREDITS = 20;
export const BACKGROUND_RUNS_PER_MONTH = 30;
export const BACKGROUND_MAX_TOKENS = 4096;
export const BACKGROUND_MAX_BODY_BYTES = 32_768;
export const BACKGROUND_INFLIGHT_SECONDS = 180;

/**
 * The background lane's limits. Takes no argument on purpose: the pool is flat
 * on every plan. A per-plan pool is the later Pro lever and would change here.
 *
 * @since NEXT_VERSION
 * @return {BackgroundLimits} The one flat set of limits.
 */
export function getBackgroundLimits(): BackgroundLimits {
	return {
		monthlyCredits: BACKGROUND_MONTHLY_CREDITS,
		runCredits: BACKGROUND_RUN_CREDITS,
		runsPerMonth: BACKGROUND_RUNS_PER_MONTH,
		maxTokens: BACKGROUND_MAX_TOKENS,
		maxBodyBytes: BACKGROUND_MAX_BODY_BYTES,
		inflightSeconds: BACKGROUND_INFLIGHT_SECONDS,
	};
}

/**
 * Weighted tokens that map to a single chat credit. Deliberately mirrors the
 * free-tier MAX_TOKENS (2_000) in index.ts so the relationship between the
 * per-call token cap and one credit is explicit and tunable in one place.
 */
export const TOKENS_PER_CREDIT = 2000;

/**
 * Prompt-cache price multipliers, relative to each model's base input price.
 *
 * - claude: cache write 1.25× (5-minute `ephemeral` TTL — Plume never sets a
 *   1-hour `ttl`, which would be 2×), cache read 0.1×. Source: Anthropic
 *   prompt-caching pricing docs; matches ClaudeProvider::PRICING on the BYOK path.
 * - openai: no write premium, cached input 0.1×. Source: OpenAI model pages —
 *   gpt-6-sol $2.00 input / $0.20 cached, gpt-6-luna $0.10 / $0.01 per MTok.
 * - gemini: no write premium (Plume requests no explicit caching), cache hits
 *   0.1× input. Source: Gemini API pricing page — gemini-3.1-flash-lite $0.25
 *   input / $0.025 context caching per MTok (same 0.1× ratio for the Flash models).
 *   Storage fees only apply to explicit caches, which Plume does not create.
 *
 * @since NEXT_VERSION
 */
export const CACHE_PRICE_MULTIPLIERS: Record<
	Provider,
	{ write: number; read: number }
> = {
	claude: { write: 1.25, read: 0.1 },
	openai: { write: 0, read: 0.1 },
	gemini: { write: 0, read: 0.1 },
};

/**
 * Prompt-cache token counts for one call, plus the provider whose multipliers apply.
 *
 * @since NEXT_VERSION
 */
export interface CacheTokenUsage {
	provider: Provider;
	cacheWriteTokens?: number;
	cacheReadTokens?: number;
}

/**
 * Raw (unrounded) chat cost in credit units — the building block chatCredits()
 * rounds. Used directly by handleChatProxy()'s per-call billing so that N calls
 * within one agentic-loop turn are billed on their real combined token volume
 * (via a delta-of-cumulative-ceiling against the running KV total) rather than
 * each call independently rounding up to its own whole credit, which would
 * overcharge multi-step turns relative to a single equivalent-sized call.
 *
 * Formula:
 * ((input + output + writeMult × cacheWrite + readMult × cacheRead) × weight) / TOKENS_PER_CREDIT,
 * with the multipliers taken from CACHE_PRICE_MULTIPLIERS for the given provider.
 * Without `cache` the result is identical to the pre-cache formula.
 *
 * @since NEXT_VERSION
 * @param {number}          inputTokens  Uncached input tokens for this call.
 * @param {number}          outputTokens Output token count returned by the provider for this call.
 * @param {number}          weight       Resolved per-model weight (DEFAULT_MODEL_TOKEN_WEIGHT, possibly KV-overridden).
 * @param {CacheTokenUsage} [cache]      Optional prompt-cache token counts and provider.
 * @return {number} Unrounded credit units for this call.
 */
export function rawChatCreditUnits(
	inputTokens: number,
	outputTokens: number,
	weight: number,
	cache?: CacheTokenUsage
): number {
	let weightedTokens = inputTokens + outputTokens;
	if ( cache ) {
		const multipliers = CACHE_PRICE_MULTIPLIERS[ cache.provider ];
		weightedTokens +=
			multipliers.write * ( cache.cacheWriteTokens ?? 0 ) +
			multipliers.read * ( cache.cacheReadTokens ?? 0 );
	}
	return ( weightedTokens * weight ) / TOKENS_PER_CREDIT;
}

/**
 * TEST-ONLY helper. Computes the credit cost of a single chat completion,
 * scaled by total token volume and the model's relative weight (the existing
 * per-model weight table resolved by index.ts's getModelConfig(), not redefined
 * here).
 *
 * Formula: ceil(rawChatCreditUnits(inputTokens, outputTokens, weight, cache)).
 *
 * Not used by handleChatProxy()'s per-call billing path — that bills on the raw
 * (unrounded) running total via rawChatCreditUnits() above. This thin ceil()
 * wrapper has no production caller and exists solely so tests can assert a
 * single call's rounded, in-isolation cost.
 *
 * @internal
 * @since NEXT_VERSION
 * @param {number} inputTokens  Actual input token count returned by the provider for this call.
 * @param {number} outputTokens Actual output token count returned by the provider for this call.
 * @param {number} weight       Resolved per-model weight (DEFAULT_MODEL_TOKEN_WEIGHT, possibly KV-overridden).
 * @param {CacheTokenUsage} [cache] Optional prompt-cache token counts and provider.
 * @return {number} Credits to charge, rounded up to the nearest whole credit.
 */
export function chatCredits(
	inputTokens: number,
	outputTokens: number,
	weight: number,
	cache?: CacheTokenUsage
): number {
	return Math.ceil(
		rawChatCreditUnits( inputTokens, outputTokens, weight, cache )
	);
}

/**
 * Delta-of-cumulative-ceiling: bills this call only what pushes the site's
 * real running total over the next whole-credit boundary, so N calls within
 * one agentic-loop turn summing to X tokens cost the same as one call for X
 * tokens, never more, regardless of how many pieces the loop split the work
 * into. (Deltas telescope: sum(ceil(Tn) - ceil(Tn-1)) === ceil(final) - ceil(start).)
 *
 * @since NEXT_VERSION
 * @param {number} previousRawTotal Running total before this call.
 * @param {number} rawContribution  Raw units added by this call.
 * @return {number} Whole credits charged.
 */
export function chargedCredits(
	previousRawTotal: number,
	rawContribution: number
): number {
	return (
		Math.ceil( previousRawTotal + rawContribution ) -
		Math.ceil( previousRawTotal )
	);
}

/**
 * Raw (unrounded) credit units one finished call adds to a running total.
 *
 * The one place a call's price is worked out, for the synchronous route, the
 * streamed route and the background batch jobs alike, so a batch call can never
 * be charged differently from the same call made directly. Chat is token
 * weighted; other features are flat. A cancelled generator stream is billed by
 * its tokens, never above the flat fee (owner decision Q1).
 *
 * @since NEXT_VERSION
 * @param {ProxyRequest['feature']} feature      Feature the call was made for.
 * @param {NormalizedUsage}         usage        Usage to bill.
 * @param {string}                  model        Served model id.
 * @param {Provider}                provider     Served provider.
 * @param {Record<string, number>}  tokenWeights Resolved per-model token weights.
 * @param {boolean}                 cancelled    Whether the stream was cancelled.
 * @return {number} Raw credit units.
 */
export function rawCreditsFor(
	feature: ProxyRequest[ 'feature' ],
	usage: NormalizedUsage,
	model: string,
	provider: Provider,
	tokenWeights: Record< string, number >,
	cancelled: boolean
): number {
	const tokenUnits = (): number =>
		rawChatCreditUnits(
			usage.input_tokens,
			usage.output_tokens,
			tokenWeights[ model ] ?? 1,
			{
				provider,
				cacheWriteTokens: usage.cache_creation_input_tokens,
				cacheReadTokens: usage.cache_read_input_tokens,
			}
		);
	if ( feature === 'chat' ) {
		return tokenUnits();
	}
	if ( cancelled && feature === 'generator' ) {
		return generatorCancelCreditUnits( tokenUnits() );
	}
	return FLAT_FEATURE_CREDITS[ feature ];
}
