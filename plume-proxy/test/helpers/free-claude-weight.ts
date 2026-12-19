import { DEFAULT_MODEL_BY_TIER, DEFAULT_MODEL_TOKEN_WEIGHT } from '../../src/index';

/**
 * Token weight of the model a free-tier Claude chat request is answered by.
 *
 * Tests that are about billing mechanics (rounding, cache tokens, boundaries)
 * derive their expected credits from this instead of a literal, so a future
 * change to the free default does not mean editing dozens of numbers. The
 * parity tests (default-model.test.ts, config.test.ts) keep literal model ids
 * on purpose, so a default change still trips a wall there.
 */
export const FREE_CLAUDE_WEIGHT: number =
	DEFAULT_MODEL_TOKEN_WEIGHT[ DEFAULT_MODEL_BY_TIER.claude.free ];

/**
 * Raw (unrounded) credit units for a free Claude chat reply of the given
 * token count, before any cache adjustment (2,000 weighted tokens per credit).
 *
 * @param {number} tokens Input plus output tokens, unweighted.
 * @return {number} Unrounded credit units at the free Claude weight.
 */
export function rawFreeClaudeUnits( tokens: number ): number {
	return ( tokens * FREE_CLAUDE_WEIGHT ) / 2000;
}

/**
 * Token count that costs the given raw credit units at the free Claude weight.
 * Lets a boundary test keep its credit arithmetic (for example "0.3 of a credit")
 * whatever model the free tier defaults to. Rounded to a whole token, so pick
 * units that divide evenly at the current weight when the test needs exactness.
 *
 * @param {number} units Raw credit units wanted.
 * @return {number} Input tokens that produce those units.
 */
export function freeClaudeTokensFor( units: number ): number {
	// Exact only when units * 2000 is divisible by FREE_CLAUDE_WEIGHT (true of 1, 2, 3 and 5; a weight such as 2.3 rounds to a whole token).
	return Math.round( ( units * 2000 ) / FREE_CLAUDE_WEIGHT );
}
