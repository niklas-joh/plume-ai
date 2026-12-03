/// <reference types="@cloudflare/workers-types" />

import { describe, it, expect } from 'vitest';
import {
	DEFAULT_MODEL_BY_TIER,
	DEFAULT_TIER_MODELS,
	FEATURE_DEFAULT_MODELS,
	getModelForTier,
	resolveChatRoute,
} from '../src/index';
import type { Provider, ResolvedModelConfig } from '../src/types';

// Parity pin for the "Plugin default" label in the chat UI. The plugin mirrors
// these ids in includes/Providers/ManagedDefaults.php (tests/Unit/Providers/
// ManagedDefaultsTest.php pins the same literals). Changing a default here must
// fail this test, forcing the PHP mirror and its label to change with it.
describe( 'managed default model per provider and tier', () => {
	const expected = [
		[ 'claude', 'free', 'claude-sonnet-4-6' ],
		[ 'claude', 'pro_managed', 'claude-sonnet-4-6' ],
		[ 'openai', 'free', 'gpt-6-luna' ],
		[ 'openai', 'pro_managed', 'gpt-6-sol' ],
		[ 'gemini', 'free', 'gemini-3.1-flash-lite' ],
		[ 'gemini', 'pro_managed', 'gemini-3.6-flash' ],
	] as const;

	it.each( expected )(
		'%s/%s defaults to %s when no model is requested',
		( provider, tier, model ) => {
			expect(
				getModelForTier( provider, tier, DEFAULT_TIER_MODELS )
			).toBe( model );
		}
	);

	it( 'every default is in its tier allow-list', () => {
		for ( const [ provider, tiers ] of Object.entries(
			DEFAULT_MODEL_BY_TIER
		) ) {
			for ( const [ tier, model ] of Object.entries( tiers ) ) {
				expect(
					DEFAULT_TIER_MODELS[ provider as 'claude' ][
						tier as 'free'
					]
				).toContain( model );
			}
		}
	} );

	it( 'does not depend on allow-list order', () => {
		const reordered = {
			claude: {
				free: [ 'claude-sonnet-4-6' ],
				pro_managed: [
					'claude-opus-4-6',
					'claude-haiku-4-5-20251001',
					'claude-sonnet-4-6',
				],
			},
		};
		expect(
			getModelForTier( 'claude', 'pro_managed', reordered )
		).toBe( 'claude-sonnet-4-6' );
	} );

	it( 'falls back to the first allowed model if a KV override drops the default', () => {
		const override = {
			claude: { pro_managed: [ 'claude-opus-4-6', 'claude-haiku-4-5-20251001' ] },
		};
		expect(
			getModelForTier( 'claude', 'pro_managed', override )
		).toBe( 'claude-opus-4-6' );
	} );

	it( 'still honours an explicitly requested allowed model', () => {
		expect(
			getModelForTier(
				'claude',
				'pro_managed',
				DEFAULT_TIER_MODELS,
				'claude-opus-4-6'
			)
		).toBe( 'claude-opus-4-6' );
	} );
} );

describe( 'free plan chat uses Sonnet', () => {
	it( 'the free allow-list excludes Haiku', () => {
		expect( DEFAULT_TIER_MODELS.claude.free ).toEqual( [
			'claude-sonnet-4-6',
		] );
		expect( DEFAULT_TIER_MODELS.claude.free ).not.toContain(
			'claude-haiku-4-5-20251001'
		);
	} );

	it( 'replaces a named Haiku on free with the Sonnet default', () => {
		expect(
			getModelForTier(
				'claude',
				'free',
				DEFAULT_TIER_MODELS,
				'claude-haiku-4-5-20251001'
			)
		).toBe( 'claude-sonnet-4-6' );
	} );

	it( 'still lets pro_managed name Haiku for chat', () => {
		expect( DEFAULT_TIER_MODELS.claude.pro_managed ).toContain(
			'claude-haiku-4-5-20251001'
		);
		expect(
			getModelForTier(
				'claude',
				'pro_managed',
				DEFAULT_TIER_MODELS,
				'claude-haiku-4-5-20251001'
			)
		).toBe( 'claude-haiku-4-5-20251001' );
	} );
} );

describe( 'per-feature default model', () => {
	const HAIKU = 'claude-haiku-4-5-20251001';
	const SONNET = 'claude-sonnet-4-6';

	function makeCfg(
		tierModels: ResolvedModelConfig[ 'tierModels' ] = DEFAULT_TIER_MODELS,
		enabledProviders: Provider[] = [ 'claude' ]
	): ResolvedModelConfig {
		return { tierModels, tokenWeights: {}, enabledProviders };
	}

	it( 'compiles seo to Claude Haiku and nothing else', () => {
		expect( FEATURE_DEFAULT_MODELS ).toEqual( { seo: { claude: HAIKU } } );
	} );

	it.each( [ 'free', 'pro_managed' ] as const )(
		'seo with no model gets Haiku on %s',
		( tier ) => {
			expect(
				getModelForTier( 'claude', tier, DEFAULT_TIER_MODELS, undefined, 'seo' )
			).toBe( HAIKU );
		}
	);

	it.each( [ 'chat', 'generator', 'images' ] as const )(
		'%s with no model keeps the tier default',
		( feature ) => {
			expect(
				getModelForTier( 'claude', 'free', DEFAULT_TIER_MODELS, undefined, feature )
			).toBe( SONNET );
			expect(
				getModelForTier(
					'claude',
					'pro_managed',
					DEFAULT_TIER_MODELS,
					undefined,
					feature
				)
			).toBe( SONNET );
		}
	);

	it( 'a requested model on the tier allow-list wins over the feature default', () => {
		expect(
			getModelForTier(
				'claude',
				'pro_managed',
				DEFAULT_TIER_MODELS,
				'claude-opus-4-6',
				'seo'
			)
		).toBe( 'claude-opus-4-6' );
		expect(
			getModelForTier( 'claude', 'free', DEFAULT_TIER_MODELS, SONNET, 'seo' )
		).toBe( SONNET );
	} );

	it( 'a requested model off the allow-list falls to the feature default for seo', () => {
		expect(
			getModelForTier(
				'claude',
				'free',
				DEFAULT_TIER_MODELS,
				'claude-opus-4-6',
				'seo'
			)
		).toBe( HAIKU );
	} );

	it( 'resolves seo natively on both tiers through resolveChatRoute', () => {
		expect(
			resolveChatRoute( 'claude', 'free', makeCfg(), undefined, 'seo' )
				.model
		).toBe( HAIKU );
		expect(
			resolveChatRoute( 'claude', 'pro_managed', makeCfg(), undefined, 'seo' )
				.model
		).toBe( HAIKU );
	} );

	it( 'resolves a substituted OpenAI seo request to Claude Haiku', () => {
		expect(
			resolveChatRoute( 'openai', 'free', makeCfg(), 'gpt-6-sol', 'seo' )
		).toEqual( {
			requestedProvider: 'openai',
			provider: 'claude',
			model: HAIKU,
			substituted: true,
		} );
	} );

	it( 'falls to the tier default when the serving provider has no feature default', () => {
		const cfg = makeCfg( DEFAULT_TIER_MODELS, [ 'claude', 'openai' ] );
		expect(
			resolveChatRoute( 'openai', 'free', cfg, undefined, 'seo' ).model
		).toBe( 'gpt-6-luna' );
	} );

	it( 'does not change what /v1/config style resolution (no feature) reports', () => {
		expect( resolveChatRoute( 'claude', 'free', makeCfg() ).model ).toBe(
			SONNET
		);
	} );

	it( 'an empty Claude allow-list still throws the tagged 400 for seo', () => {
		const empty = {
			...DEFAULT_TIER_MODELS,
			claude: { free: [], pro_managed: [] },
		};
		let caught: unknown;
		try {
			getModelForTier( 'claude', 'free', empty, undefined, 'seo' );
		} catch ( error ) {
			caught = error;
		}
		expect( caught ).toMatchObject( {
			status: 400,
			isValidationError: true,
		} );
	} );
} );
