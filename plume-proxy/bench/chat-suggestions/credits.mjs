// @ts-check
/**
 * Credit maths for the #1135 harness. Mirrors plume-proxy/src/credits.ts and the
 * fallback weights in src/index.ts; a contract test pins both, so a change to the
 * Worker's formula fails the harness tests instead of skewing the results.
 */

export const TOKENS_PER_CREDIT = 2000;

/** Claude prompt-cache multipliers (CACHE_PRICE_MULTIPLIERS.claude). */
export const CLAUDE_CACHE_MULTIPLIERS = Object.freeze( { write: 1.25, read: 0.1 } );

/** DEFAULT_MODEL_TOKEN_WEIGHT for the two models measured. A KV override may differ. */
export const MODEL_WEIGHTS = Object.freeze( {
	'claude-haiku-4-5-20251001': 1,
	'claude-sonnet-4-6': 3,
} );

/** MONTHLY_CREDIT_LIMITS. */
export const MONTHLY_LIMITS = Object.freeze( { free: 100, pro_managed: 500 } );

/**
 * The three configurations measured. `shape` picks the request body builder:
 * managed is what the Worker sends upstream, ownkey is ClaudeProvider::build_body().
 *
 * @type {Readonly<Record<string, { shape: 'managed'|'ownkey', model: string }>>}
 */
export const CONFIGS = Object.freeze( {
	'managed-haiku': { shape: 'managed', model: 'claude-haiku-4-5-20251001' },
	'managed-sonnet': { shape: 'managed', model: 'claude-sonnet-4-6' },
	'ownkey-sonnet': { shape: 'ownkey', model: 'claude-sonnet-4-6' },
} );

/**
 * Same formula and signature as rawChatCreditUnits() in src/credits.ts (Claude only).
 *
 * @param {number} inputTokens  Uncached input tokens.
 * @param {number} outputTokens Output tokens.
 * @param {number} weight       Model weight.
 * @param {{ provider: 'claude', cacheWriteTokens?: number, cacheReadTokens?: number }} [cache] Cache counts.
 * @return {number} Unrounded credit units.
 */
export function rawChatCreditUnits( inputTokens, outputTokens, weight, cache ) {
	let weighted = inputTokens + outputTokens;
	if ( cache ) {
		weighted +=
			CLAUDE_CACHE_MULTIPLIERS.write * ( cache.cacheWriteTokens ?? 0 ) +
			CLAUDE_CACHE_MULTIPLIERS.read * ( cache.cacheReadTokens ?? 0 );
	}
	return ( weighted * weight ) / TOKENS_PER_CREDIT;
}

/**
 * @typedef {{
 *   input_tokens: number,
 *   output_tokens: number,
 *   cache_creation_input_tokens?: number,
 *   cache_read_input_tokens?: number,
 * }} Usage
 */

/**
 * Raw credits for one call, as the Worker bills it.
 *
 * @param {Usage}  usage  Anthropic usage block.
 * @param {number} weight Model weight.
 * @return {number} Unrounded credit units.
 */
export function callCredits( usage, weight ) {
	return rawChatCreditUnits( usage.input_tokens, usage.output_tokens, weight, {
		provider: 'claude',
		cacheWriteTokens: usage.cache_creation_input_tokens ?? 0,
		cacheReadTokens: usage.cache_read_input_tokens ?? 0,
	} );
}

/**
 * @typedef {{ input: number, output: number }} ModelPrice USD per million tokens.
 * @typedef {{ models: Record<string, ModelPrice>, cache_write_multiplier: number, cache_read_multiplier: number }} Pricing
 */

/**
 * Price of a model, or a clear error when pricing.json lacks it.
 *
 * @param {Pricing} pricing Loaded pricing.json.
 * @param {string}  model   Model id.
 * @return {ModelPrice} Prices per MTok.
 */
export function priceFor( pricing, model ) {
	const price = pricing.models[ model ];
	if ( ! price ) {
		throw new Error( `pricing.json has no price for ${ model }` );
	}
	return price;
}

/**
 * List-price USD cost of one call.
 *
 * @param {Usage}   usage   Anthropic usage block.
 * @param {Pricing} pricing Loaded pricing.json.
 * @param {string}  model   Model id.
 * @return {number} USD.
 */
export function usd( usage, pricing, model ) {
	const price = priceFor( pricing, model );
	const input =
		usage.input_tokens +
		pricing.cache_write_multiplier * ( usage.cache_creation_input_tokens ?? 0 ) +
		pricing.cache_read_multiplier * ( usage.cache_read_input_tokens ?? 0 );
	return ( input * price.input + usage.output_tokens * price.output ) / 1e6;
}

/**
 * Multiplier the extra schema tokens of one call are billed at. The tools are the
 * cached prefix, so on a cache read they cost 0.1x and on a cache write 1.25x.
 *
 * @param {Usage} usage Usage of the variant-B call.
 * @return {number} Multiplier.
 */
export function schemaTokenMultiplier( usage ) {
	if ( ( usage.cache_read_input_tokens ?? 0 ) > 0 ) {
		return CLAUDE_CACHE_MULTIPLIERS.read;
	}
	if ( ( usage.cache_creation_input_tokens ?? 0 ) > 0 ) {
		return CLAUDE_CACHE_MULTIPLIERS.write;
	}
	return 1;
}
