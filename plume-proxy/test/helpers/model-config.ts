import {
	DEFAULT_MODEL_TOKEN_WEIGHT,
	DEFAULT_TOOL_CHOICE_MODELS,
	DEFAULT_TIER_MODELS,
} from '../../src/index';
import type { Provider, ResolvedModelConfig } from '../../src/types';

/**
 * Build a minimal ResolvedModelConfig for tests.
 *
 * @param {Provider[]} enabledProviders Providers to enable (default: Claude only).
 * @param {ResolvedModelConfig['tierModels']} tierModels Tier model lists (default: compiled defaults).
 * @return {ResolvedModelConfig} A config object ready to pass to routing functions.
 */
export function makeCfg(
	enabledProviders: Provider[] = [ 'claude' ],
	tierModels: ResolvedModelConfig[ 'tierModels' ] = DEFAULT_TIER_MODELS
): ResolvedModelConfig {
	return {
		tierModels,
		tokenWeights: DEFAULT_MODEL_TOKEN_WEIGHT,
		enabledProviders,
		forceToolChoice: true,
		strictTools: true,
		toolChoiceModels: [ ...DEFAULT_TOOL_CHOICE_MODELS ],
	};
}
