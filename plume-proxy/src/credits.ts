// src/credits.ts

import { CLAUDE_SONNET_5_5 } from './providers';
import type {
	NormalizedUsage,
	Provider,
	ProxyRequest,
	ProxyTier,
	SiteTier,
} from './types';

export const GENERATOR_CREDITS = 8;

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
/**
 * The `images` feature makes no picture: it writes the short image prompt and
 * alt text behind "Write from post", so it is priced like an SEO text.
 */
export const IMAGE_CREDITS = 1;

/**
 * One picture drawn by `POST /v1/images`, in any shape. Charged once it is made.
 *
 * @since NEXT_VERSION
 */
export const PICTURE_CREDITS = 2;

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
 * Only `pro_managed` has a pool (see `getBackgroundLimits`): the free plan's is
 * 0, because no free feature runs in the background. These are defaults in code; changing one is
 * a deploy.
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

/** The free plan has no background pool: no free feature uses the lane (owner decision, 19 Dec 2026). */
export const BACKGROUND_MONTHLY_CREDITS = 0;
export const BACKGROUND_RUN_CREDITS = 0;
export const BACKGROUND_RUNS_PER_MONTH = 30;
export const BACKGROUND_MAX_TOKENS = 4096;
export const BACKGROUND_MAX_BODY_BYTES = 32_768;
export const BACKGROUND_INFLIGHT_SECONDS = 180;

/**
 * Pro's larger background pool. 240 credits carries Plume Pro's "Plan my week"
 * at its cap of 4 posts a week (8 credits a post plus about 3 for the ideas,
 * so 35 a week) across a month with five Sundays (175), with 65 to spare. The
 * default of 3 posts a week needs 118 a month, so most sites use well under the
 * pool. Change the pool and that cap together.
 * The run cap of 60 fits one week of 4 posts with room for the ideas.
 *
 * @since NEXT_VERSION
 */
export const BACKGROUND_PRO_MONTHLY_CREDITS = 240;
export const BACKGROUND_PRO_RUN_CREDITS = 60;

/**
 * The background lane's limits for a plan. Only `pro_managed` has a pool and a
 * per-run cap; every other plan has none, so the lane refuses it and
 * `GET /v1/config` reports the lane as off. A site that is lowered to free
 * (refund, expiry) is read as free on its next call, so it is refused at once
 * and its month's total waits for it to be Pro again.
 *
 * @since NEXT_VERSION
 * @param {SiteTier} [tier] Site tier from the Worker's own record. Anything but `pro_managed` gets the free limits.
 * @return {BackgroundLimits} The limits for that tier.
 */
export function getBackgroundLimits( tier?: SiteTier ): BackgroundLimits {
	const pro = tier === 'pro_managed';
	return {
		monthlyCredits: pro
			? BACKGROUND_PRO_MONTHLY_CREDITS
			: BACKGROUND_MONTHLY_CREDITS,
		runCredits: pro ? BACKGROUND_PRO_RUN_CREDITS : BACKGROUND_RUN_CREDITS,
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
 * - claude: cache write 1.25× (the rate for the 5-minute `ephemeral` TTL; see the note on the
 *   value below), cache read 0.1× unless the model is listed in CACHE_READ_MULTIPLIERS.
 *   Source: Anthropic prompt-caching pricing docs.
 *
 * @since NEXT_VERSION
 */
export const CACHE_PRICE_MULTIPLIERS: Record<
	Provider,
	{ write: number; read: number }
> = {
	// A chat call that keeps the tool list ready stores it for an hour (toolListKeeper.ts),
	// which Anthropic bills at 2×. It is charged at `write` here all the same.
	claude: { write: 1.25, read: 0.1 },
};

/**
 * Models whose prompt cache reads count for less than the provider's usual rate.
 *
 * @since NEXT_VERSION
 */
export const CACHE_READ_MULTIPLIERS: Readonly< Record< string, number > > = {
	[ CLAUDE_SONNET_5_5 ]: 0.05,
};

/**
 * Prompt-cache token counts for one call, plus the provider and model whose multipliers apply.
 *
 * @since NEXT_VERSION
 */
export interface CacheTokenUsage {
	provider: Provider;
	model?: string;
	cacheWriteTokens?: number;
	cacheReadTokens?: number;
}

/**
 * Raw (unrounded) chat cost in credit units — the building block chatCredits()
 * rounds. Used directly by handleChatProxy()'s per-call billing so that N calls
 * within one agentic-loop turn are billed on their real combined token volume
 * (via a delta-of-cumulative-ceiling against the running counter total) rather than
 * each call independently rounding up to its own whole credit, which would
 * overcharge multi-step turns relative to a single equivalent-sized call.
 *
 * Formula:
 * ((input + output + writeMult × cacheWrite + readMult × cacheRead) × weight) / TOKENS_PER_CREDIT,
 * with the multipliers taken from CACHE_PRICE_MULTIPLIERS for the given provider
 * and, for the read, CACHE_READ_MULTIPLIERS for the given model.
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
		const read =
			CACHE_READ_MULTIPLIERS[ cache.model ?? '' ] ?? multipliers.read;
		weightedTokens +=
			multipliers.write * ( cache.cacheWriteTokens ?? 0 ) +
			read * ( cache.cacheReadTokens ?? 0 );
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
 * Request bytes counted as one input token when a chat call is estimated before
 * it runs. Deliberately below the usual four for English, so that other
 * languages and tool definitions are not estimated too low.
 *
 * @since NEXT_VERSION
 */
export const ESTIMATE_BYTES_PER_TOKEN = 3;

/**
 * Credit units to set aside while a call is running. A flat feature costs its
 * fee. Chat is priced from the request's size and the most output it may
 * produce. It only decides what else may run meanwhile: the site is charged
 * what the finished call used (rawCreditsFor()).
 *
 * @since NEXT_VERSION
 * @param {ProxyRequest['feature']} feature   Feature of the call.
 * @param {number}                  bodyBytes Size of the request body.
 * @param {number}                  maxTokens Most output tokens the call may produce.
 * @param {number}                  weight    Token weight of the served model.
 * @return {number} Raw credit units.
 */
export function estimatedCreditUnits(
	feature: ProxyRequest[ 'feature' ],
	bodyBytes: number,
	maxTokens: number,
	weight: number
): number {
	return feature === 'chat'
		? rawChatCreditUnits(
				Math.ceil( bodyBytes / ESTIMATE_BYTES_PER_TOKEN ),
				maxTokens,
				weight
		  )
		: FLAT_FEATURE_CREDITS[ feature ];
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
				model,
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
