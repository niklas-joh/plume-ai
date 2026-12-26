import {
	DEFAULT_MODEL_TOKEN_WEIGHT,
	DEFAULT_TIER_MODELS,
} from '../../src/index';
import type { ResolvedModelConfig } from '../../src/types';

/**
 * Build a minimal ResolvedModelConfig for tests, from the compiled defaults.
 *
 * @return {ResolvedModelConfig} A config object ready to pass to the helpers that take one.
 */
export function makeCfg(): ResolvedModelConfig {
	return {
		tierModels: DEFAULT_TIER_MODELS,
		tokenWeights: DEFAULT_MODEL_TOKEN_WEIGHT,
		strictTools: true,
	};
}
