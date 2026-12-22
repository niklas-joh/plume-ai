// src/index.ts

import {
	ChatRoute,
	Env,
	ModelConfig,
	NormalizedResponse,
	NormalizedUsage,
	Provider,
	ProxyRequest,
	ProxyTier,
	ResolvedModelConfig,
	SiteRecord,
	SiteTier,
} from './types';
import {
	CLAUDE_HAIKU_4_5,
	CLAUDE_HAIKU_5_5,
	CLAUDE_SONNET_4_6,
	CLAUDE_SONNET_5_5,
	callClaude,
	callGemini,
	callOpenAI,
	isRegionRefusal,
	upstreamErrorType,
} from './providers';
import {
	EMPTY_ANSWER_TEXT,
	INTERNAL_ERROR_TEXT,
	PROVIDER_UNAVAILABLE_TEXT,
	REGION_UNSUPPORTED_TEXT,
	callClaudeStream,
	callGeminiStream,
	callOpenAIStream,
	encodeSse,
	type StreamOutcome,
	type UpstreamStream,
	type WireEvent,
} from './streaming';
import { authenticateRequest, generateToken } from './auth';
import { handleActivationChallenge, handleRegistration } from './registration';
import { handleFreemiusWebhook } from './freemius/webhook';
import { handleLicenceLink } from './freemius/link';
import { handleEvents } from './events';
import {
	buildChatDataPoint,
	EMPTY_ANSWER_CODE,
	errorCodeFromThrown,
	newChatMetric,
	normaliseSurface,
	recordMetric,
	REGION_UNSUPPORTED_CODE,
	requestCountry,
	statsOptedOut,
	siteKeyFromUrl,
	type ChatMetric,
} from './metrics';
import { verifyHmac } from './signature';
import { jsonResponse } from './http';
import { allowed } from './rateLimit';
import { readTierSyncSecret, tierSecretKey } from './tierSync';
import {
	rawCreditsFor,
	getCreditLimit,
	MONTHLY_CREDIT_LIMITS,
	chargedCredits,
	getBackgroundLimits,
	FLAT_FEATURE_CREDITS,
} from './credits';
import {
	FLAT_LIMITS,
	limitFlatRequest,
	UNCHARGED_BUSY_CODE,
	UNCHARGED_BUSY_TEXT,
	UNCHARGED_LIMIT,
	UNCHARGED_LIMIT_CODE,
	UNCHARGED_LIMIT_TEXT,
} from './flatFeatures';
import {
	isJobId,
	pollJob,
	submitJob,
	sweepStaleJobs,
	BATCH_LANE,
	type JobContext,
} from './backgroundJobs';
import {
	backgroundChecks,
	backgroundConfigBlock,
	BATCH_PENDING_LIMIT,
	BATCH_UNCHARGED_LIMIT,
	BATCH_POLL_SECONDS,
	jobReservation,
	readBodyLimited,
	unavailable,
	type BackgroundCode,
} from './background';
// TEMPORARY(#1020): Claude substitution of disabled providers.
// On removal: delete this import together with src/substitution.ts.
import { substituteRoute, toClaudeRequest } from './substitution';
import {
	VALID_FEATURES,
	countsAsAction,
	handleUsageBreakdown,
	monthKeyFor,
} from './usageBreakdown';
import { counterFor } from './usageStore';

// The Durable Object class must be exported from the entry module (#1121).
import type { UnchargedHold } from './usageCounter';
export { UsageCounter } from './usageCounter';
export { RegistrationQuota } from './registrationQuota';
export { LicenceReconcileQueue } from './freemius/reconcileQueue';

const MAX_BODY_BYTES = 1_048_576; // 1 MB

/** Every provider the Worker knows about. Iterate this instead of re-listing the triple. */
const ALL_PROVIDERS: Provider[] = [ 'claude', 'openai', 'gemini' ];

/**
 * Managed providers served for chat when KV `config:models` sets no
 * `enabled_providers`. Mirrored by ManagedCatalogue::FALLBACK_ENABLED in the
 * plugin; both sides pin the same literal in their tests.
 *
 * TEMPORARY(#1020): Claude-only while OpenAI's managed models are retired and
 * Gemini has no credit; re-enable a provider through KV, no deploy needed.
 * On removal: set this back to all of ALL_PROVIDERS (and the PHP mirror).
 *
 * @since NEXT_VERSION
 */
export const DEFAULT_ENABLED_PROVIDERS: readonly Provider[] = [ 'claude' ];

/**
 * Provider that is always enabled, whatever KV says, so a managed site always
 * has at least one provider to chat with.
 *
 * @since NEXT_VERSION
 */
export const FALLBACK_PROVIDER: Provider = 'claude';

// Haiku 4.5 and Sonnet 4.6 stay on the Pro chat list so a saved choice keeps
// working. The one-shot SEO feature runs on Claude Haiku 5.5 and the Generator on
// Claude Sonnet 5.5 (providers.ts) through FEATURE_DEFAULT_MODELS; chat has its
// own list. Chat answers on Claude Sonnet 5.5 by default. That model expects its
// thinking blocks back between tool calls, which this Worker returns to the
// plugin (`assistant_content`), and chat asks it for brief thinking at a fixed
// effort (CHAT_EFFORT in providers.ts). To put chat back on Sonnet 4.6 without a
// deploy, list it first and leave 5.5 off the claude lists in the KV
// `config:models` entry (`tier_models`): the default then falls back to the first
// entry of each list.
const CLAUDE_SONNET = CLAUDE_SONNET_5_5;
const CLAUDE_OPUS = 'claude-opus-4-6';

// Fallback model lists used when no config:models entry exists in USAGE_KV.
// Free chat offers Sonnet 5.5 (the default) and Haiku 5.5, the newest and cheapest
// Haiku; a saved Sonnet 4.6 choice falls back to Sonnet 5.5. Pro adds Sonnet 4.6
// and Opus, and keeps Haiku 4.5 last only so a saved choice keeps working. When
// Anthropic retires Haiku 4.5, remove that entry: a saved choice then falls back to
// the tier default. Haiku
// 5.5 is also the SEO default for both managed plans through
// FEATURE_DEFAULT_MODELS below.
export const DEFAULT_TIER_MODELS: Record<
	Provider,
	Record< ProxyTier, string[] >
> = {
	claude: {
		free: [ CLAUDE_SONNET, CLAUDE_HAIKU_5_5 ],
		pro_managed: [
			CLAUDE_HAIKU_5_5,
			CLAUDE_SONNET,
			CLAUDE_SONNET_4_6,
			CLAUDE_OPUS,
			CLAUDE_HAIKU_4_5,
		],
	},
	openai: {
		free: [ 'gpt-6-luna' ],
		pro_managed: [ 'gpt-6-sol' ],
	},
	gemini: {
		free: [ 'gemini-3.1-flash-lite' ],
		pro_managed: [ 'gemini-3.6-flash' ],
	},
};

// Model used when a request names no model (the plugin's "Plugin default" choice).
// An explicit map rather than allowed[0], so reordering a tier's allow-list can
// never silently change the default (and the price) of a request. Mirrored in
// includes/Providers/ManagedDefaults.php, which holds an offline fallback copy
// (pinned by tests carrying the same literals). Online, the plugin reads the live
// value from GET /v1/config `default_models`, so a KV override is reflected in the
// chat UI label; the PHP constants only serve unregistered or unreachable sites.
// If a KV `config:models` override drops the default from the
// tier's allow-list, getModelForTier falls back to the list's first entry.
// This table describes chat. A feature can have its own default on top of it
// (FEATURE_DEFAULT_MODELS), which GET /v1/config deliberately does not report.
export const DEFAULT_MODEL_BY_TIER: Record<
	Provider,
	Record< ProxyTier, string >
> = {
	claude: {
		free: CLAUDE_SONNET,
		pro_managed: CLAUDE_SONNET,
	},
	openai: {
		free: 'gpt-6-luna',
		pro_managed: 'gpt-6-sol',
	},
	gemini: {
		free: 'gemini-3.1-flash-lite',
		pro_managed: 'gemini-3.6-flash',
	},
};

// Model used when a request names no model, for features that should not follow
// the chat default. SEO and the Generator are billed a flat credit whatever
// model answers, so the cheaper model costs the same to the customer and less
// to run. Images is not listed, so it follows the tier default. Compiled only
// (not overridable through KV). It is looked up by the provider that serves the
// request and deliberately bypasses the chat allow-list, so these models stay
// out of the chat dropdown. If a model here is retired, the feature needs a
// deploy.
export const FEATURE_DEFAULT_MODELS: Partial<
	Record< ProxyRequest[ 'feature' ], Partial< Record< Provider, string > > >
> = {
	seo: { claude: CLAUDE_HAIKU_5_5 },
	generator: { claude: CLAUDE_SONNET_5_5 },
};

// Features whose model the Worker chooses, whatever the client asked for. They
// have a fixed price and no model picker in the plugin. Every plugin release so
// far sends claude-sonnet-4-6 for the Generator, so honouring the request would
// also keep the old model until each site updates. Chat is not listed: its model
// is the site owner's choice.
const WORKER_CHOOSES_MODEL: readonly ProxyRequest[ 'feature' ][] = [
	'generator',
	'seo',
	'images',
];

// Fallback token weights — relative cost multipliers applied to raw token counts
// before computing credits, so quota enforcement is provider/model-agnostic.
// Weights were set from list input price relative to Claude Haiku 4.5 ($1/MTok),
// so a sub-Haiku model got a fractional weight (gpt-6-luna: $0.10/MTok → 0.1).
// They are what a site owner is charged in credits, not what the call costs us,
// so a price drop does not move them by itself: lowering a weight gives
// customers more for their credits and is never a side effect of a model move.
// The two Claude 5.5 chat models are lowered on purpose, so a chat turn uses
// fewer credits (see their entries below). The Claude 5.x models also count the same text as
// about 30% more tokens, and chat credits are charged per token, so a weight
// left at the 4.x value would charge about 30% more credits for the same turn.
// Flat-fee features (SEO, a finished Generator post) never read the weight.
export const DEFAULT_MODEL_TOKEN_WEIGHT: Record< string, number > = {
	[ CLAUDE_HAIKU_4_5 ]: 1,
	// Answers chat (billed by token) and flat-fee SEO (weight unused). Its price
	// per token is a tenth of Sonnet 5.5's, so this weight is far lower than a
	// Sonnet turn's.
	[ CLAUDE_HAIKU_5_5 ]: 0.1,
	[ CLAUDE_SONNET_4_6 ]: 3,
	// Answers chat and the flat-fee Generator (only a stopped draft is billed by
	// tokens there, capped at the flat fee). 3 / 1.3 would keep what a turn cost on
	// Sonnet 4.6 for the same text; 2.1 is lower, so a chat turn uses fewer credits
	// than it did on Sonnet 4.6.
	[ CLAUDE_SONNET_5_5 ]: 2.1,
	[ CLAUDE_OPUS ]: 5,
	'gpt-6-luna': 0.1,
	'gpt-6-sol': 2,
	'gemini-3.1-flash-lite': 1,
	// $0.75/MTok until 31 Dec 2026, $1.50 from 1 Jan 2027 — weighted at the 2027
	// price so no change is needed at the switch-over.
	'gemini-3.6-flash': 1.5,
};

/**
 * Normalise a KV `strict_tools` value.
 *
 * Strict tool definitions are on by default, so the owner has nothing to switch
 * on. An absent key or exactly `true` leaves them on. Anything else (`false`,
 * but also a string, a number or `null`) turns them off, so a mistyped kill
 * switch fails closed and the managed route reverts to plain tool definitions.
 *
 * @since NEXT_VERSION
 * @param {unknown} value Raw `strict_tools` value from KV.
 * @return {boolean} True if tools may be sent with `strict: true`.
 */
export function sanitiseStrictTools( value: unknown ): boolean {
	return value === undefined || value === true;
}

/**
 * Load model config from USAGE_KV (`config:models`).
 * Falls back to compiled defaults if the key is absent or unparseable, except
 * that strict tool definitions are then switched off: an entry that cannot be
 * read may be a kill switch someone mistyped, so it fails closed. An absent key
 * leaves them on.
 * `tier_models`, `model_token_weight`, `enabled_providers` and `strict_tools`
 * can each be overridden independently.
 *
 * @param {Env} env Worker environment bindings.
 * @return {Promise<ResolvedModelConfig>} Resolved model config.
 */
async function getModelConfig( env: Env ): Promise< ResolvedModelConfig > {
	let strictTools = true;
	try {
		const raw = await env.USAGE_KV.get( 'config:models' );
		if ( raw ) {
			const parsed = JSON.parse( raw ) as ModelConfig;
			if (
				typeof parsed !== 'object' ||
				parsed === null ||
				Array.isArray( parsed )
			) {
				throw new TypeError( 'config:models is not an object' );
			}
			return {
				// Deep-merge so a partial KV config (e.g. only claude block) does not
				// discard the defaults for unmentioned providers or model weights.
				tierModels: { ...DEFAULT_TIER_MODELS, ...parsed.tier_models },
				tokenWeights: {
					...DEFAULT_MODEL_TOKEN_WEIGHT,
					...parsed.model_token_weight,
				},
				enabledProviders: sanitiseEnabledProviders(
					parsed.enabled_providers
				),
				strictTools: sanitiseStrictTools( parsed.strict_tools ),
			};
		}
	} catch {
		// Corrupt or unreadable KV entry: fall through to defaults, but never leave
		// strict tool definitions on, since the entry may be a kill switch with a typo.
		strictTools = false;
	}
	return {
		tierModels: DEFAULT_TIER_MODELS,
		tokenWeights: DEFAULT_MODEL_TOKEN_WEIGHT,
		enabledProviders: sanitiseEnabledProviders( undefined ),
		strictTools,
	};
}

/**
 * Normalise a KV `enabled_providers` value.
 *
 * Anything but an array gives the compiled default. An array keeps only known
 * providers, drops duplicates and always gains FALLBACK_PROVIDER, so a KV typo
 * can never leave a site with no provider at all.
 *
 * @since NEXT_VERSION
 * @param {unknown} value Raw `enabled_providers` value from KV.
 * @return {Provider[]} Enabled providers in ALL_PROVIDERS order (a new array).
 */
export function sanitiseEnabledProviders( value: unknown ): Provider[] {
	const requested: readonly unknown[] = Array.isArray( value )
		? value
		: DEFAULT_ENABLED_PROVIDERS;
	return ALL_PROVIDERS.filter(
		( provider ) =>
			provider === FALLBACK_PROVIDER || requested.includes( provider )
	);
}

/**
 * Whether a provider answers chats natively for a tier: it is enabled and its
 * allow-list for the tier is a non-empty array.
 *
 * @since NEXT_VERSION
 * @param {Provider}            provider Provider slug.
 * @param {ProxyTier}           tier     Resolved proxy tier.
 * @param {ResolvedModelConfig} cfg      Resolved model config.
 * @return {boolean} True if the provider is served natively.
 */
export function isProviderServed(
	provider: Provider,
	tier: ProxyTier,
	cfg: ResolvedModelConfig
): boolean {
	return hasServableModels(
		provider,
		getAllowedModels( provider, tier, cfg.tierModels ),
		cfg
	);
}

/**
 * The served condition given a pre-resolved allow-list, so callers that already
 * hold the list (resolveChatRoute) do not recompute it (#1022).
 *
 * @param {Provider}            provider Provider slug.
 * @param {string[]}            allowed  Pre-resolved tier allow-list.
 * @param {ResolvedModelConfig} cfg      Resolved model config.
 * @return {boolean} True if the provider is enabled with a non-empty allow-list.
 */
function hasServableModels(
	provider: Provider,
	allowed: string[],
	cfg: ResolvedModelConfig
): boolean {
	return (
		cfg.enabledProviders.includes( provider ) &&
		Array.isArray( allowed ) &&
		allowed.length > 0
	);
}

/**
 * Copy of the request with every tool's `strict` flag decided by config alone.
 *
 * When the `strict_tools` switch is on (the default) any `strict` a client sent
 * is removed and the Claude builder decides per tool. When it is off, every tool
 * is marked `strict: false`, which the builder reads as "send plain definitions".
 * The input is not changed.
 *
 * @since NEXT_VERSION
 * @param {ProxyRequest}        body Request about to go upstream.
 * @param {ResolvedModelConfig} cfg  Resolved model config.
 * @return {ProxyRequest} Request with `strict` decided.
 */
export function withStrictTools(
	body: ProxyRequest,
	cfg: ResolvedModelConfig
): ProxyRequest {
	if ( ! Array.isArray( body.tools ) || body.tools.length === 0 ) {
		return body;
	}
	return {
		...body,
		tools: body.tools.map( ( tool ) => {
			const { strict: _client, ...rest } = tool;
			return cfg.strictTools ? rest : { ...rest, strict: false };
		} ),
	};
}

/**
 * Decide which provider and model serve a chat request.
 *
 * The single rule shared by /v1/chat and /v1/config, so the model a chat is
 * billed for and the default the plugin labels can never disagree (#1003).
 * Claude is always answered natively, and its empty allow-list still throws
 * getModelForTier's tagged 400.
 *
 * @since NEXT_VERSION
 * @param {Provider}            requestedProvider Provider the client asked for.
 * @param {ProxyTier}           tier              Resolved proxy tier.
 * @param {ResolvedModelConfig} cfg               Resolved model config.
 * @param {string}              [requestedModel]  Model the client asked for, if any.
 * @param {string}              [feature]         Request feature, for its default model.
 * @return {ChatRoute} Provider and model that serve the request.
 */
export function resolveChatRoute(
	requestedProvider: Provider,
	tier: ProxyTier,
	cfg: ResolvedModelConfig,
	requestedModel?: string,
	feature?: ProxyRequest[ 'feature' ]
): ChatRoute {
	// Resolve the tier allow-list once and thread it through both the served
	// check and the native model pick, rather than recomputing it in each (#1022).
	const allowed = getAllowedModels( requestedProvider, tier, cfg.tierModels );
	if (
		requestedProvider === FALLBACK_PROVIDER ||
		hasServableModels( requestedProvider, allowed, cfg )
	) {
		return {
			requestedProvider,
			provider: requestedProvider,
			model: pickModel(
				requestedProvider,
				tier,
				allowed,
				requestedModel,
				feature
			),
			// TEMPORARY(#1020): on removal, delete this line with ChatRoute.substituted.
			substituted: false,
		};
	}

	// TEMPORARY(#1020): serve a disabled provider with the tier's Claude model
	// (a non-Claude requestedModel falls back to the tier default).
	// On removal: throw a tagged 400 `provider_unavailable` here instead.
	return substituteRoute(
		requestedProvider,
		FALLBACK_PROVIDER,
		getModelForTier(
			FALLBACK_PROVIDER,
			tier,
			cfg.tierModels,
			requestedModel,
			feature
		)
	);
}

export default {
	async fetch(
		request: Request,
		env: Env,
		ctx: ExecutionContext
	): Promise< Response > {
		const { pathname } = new URL( request.url );

		if ( pathname === '/activation-challenge' ) {
			return handleActivationChallenge( request, env );
		}
		if ( pathname === '/register' ) {
			if ( request.method !== 'POST' ) {
				return jsonResponse( { error: 'Method not allowed' }, 405 );
			}
			return handleRegistration( request, env );
		}
		if ( pathname === '/webhooks/freemius' ) {
			return handleFreemiusWebhook( request, env, ctx );
		}
		if ( pathname === '/v1/licence/link' ) {
			if ( request.method !== 'POST' ) {
				return jsonResponse( { error: 'Method not allowed' }, 405 );
			}
			return handleLicenceLink( request, env );
		}
		if ( pathname === '/rotate-secret' ) {
			if ( request.method !== 'POST' ) {
				return jsonResponse( { error: 'Method not allowed' }, 405 );
			}
			return handleRotateSecret( request, env );
		}

		// Dev endpoints for the devtools plugin.
		// Require Bearer token + HMAC-signed timestamp using the per-site tier_sync_secret.
		if (
			pathname === '/dev/set-tier' ||
			pathname === '/dev/reset-usage' ||
			pathname === '/dev/set-usage'
		) {
			// Return 404 in any environment where DEV_ENDPOINTS_ENABLED is absent (e.g. production).
			if ( ! env.DEV_ENDPOINTS_ENABLED ) {
				return jsonResponse( { error: 'Not found' }, 404 );
			}
			if ( request.method !== 'POST' ) {
				return jsonResponse( { error: 'Method not allowed' }, 405 );
			}
			if ( pathname === '/dev/set-tier' ) {
				return handleDevSetTier( request, env );
			}
			if ( pathname === '/dev/reset-usage' ) {
				return handleDevResetUsage( request, env );
			}
			return handleDevSetUsage( request, env );
		}

		if ( pathname === '/v1/chat' ) {
			if ( request.method !== 'POST' ) {
				return jsonResponse( { error: 'Method not allowed' }, 405 );
			}
			return handleChatProxy( request, env, ctx );
		}

		// The background lane: the address is the flag (see background.ts). An
		// older Worker has no such route and answers 404, which spends nothing.
		if ( pathname === '/v1/chat/background' ) {
			if ( request.method !== 'POST' ) {
				return jsonResponse( { error: 'Method not allowed' }, 405 );
			}
			return handleChatProxy( request, env, ctx, 'background' );
		}

		// Background batch jobs (see backgroundJobs.ts): submit with POST, collect
		// with GET. An older Worker answers 404 here, which spends nothing.
		if ( pathname === '/v1/chat/background/jobs' ) {
			if ( request.method !== 'POST' ) {
				return jsonResponse( { error: 'Method not allowed' }, 405 );
			}
			return handleChatProxy( request, env, ctx, 'background_job' );
		}
		const jobPath = /^\/v1\/chat\/background\/jobs\/([^/]{1,64})$/.exec( pathname );
		if ( jobPath ) {
			if ( request.method !== 'GET' ) {
				return jsonResponse( { error: 'Method not allowed' }, 405 );
			}
			return handleJobPoll( request, env, jobPath[ 1 ] );
		}

		if ( pathname === '/v1/events' ) {
			if ( request.method !== 'POST' ) {
				return jsonResponse( { error: 'Method not allowed' }, 405 );
			}
			return handleEvents( request, env );
		}

		if ( pathname === '/v1/config' ) {
			if ( request.method !== 'GET' ) {
				return jsonResponse( { error: 'Method not allowed' }, 405 );
			}
			return handleConfig( request, env );
		}

		if ( pathname === '/v1/usage-breakdown' ) {
			if ( request.method !== 'GET' ) {
				return jsonResponse( { error: 'Method not allowed' }, 405 );
			}
			return handleUsageBreakdown( request, env );
		}

		return jsonResponse( { error: 'Not found' }, 404 );
	},
};

/**
 * Return the tier sync secret of a Bearer-authenticated site, creating one if it
 * has none.
 *
 * A site keeps the same secret from then on, so calls after the first write nothing.
 * A new secret goes under its own key and the site record is left untouched. Used by
 * sites registered before the tier sync handshake existed (backfill) and to bring a
 * site's stored copy back in line. Limited per site (ROTATE_SECRET_LIMITER). The path
 * keeps its name because released plugins call it.
 *
 * @param {Request} request Incoming Worker request.
 * @param {Env}     env     Worker environment bindings.
 * @return {Promise<Response>} JSON response with the secret and tier, or an error.
 */
async function handleRotateSecret(
	request: Request,
	env: Env
): Promise< Response > {
	const auth = await authenticateRequest( request, env );
	if ( ! auth.authenticated || ! auth.site_token || ! auth.record ) {
		return jsonResponse( { error: 'Unauthorised' }, 401 );
	}

	if ( ! ( await allowed( env.ROTATE_SECRET_LIMITER, auth.site_token ) ) ) {
		return jsonResponse( { error: 'too_soon' }, 429, { 'Retry-After': '60' } );
	}

	let secret = await readTierSyncSecret( env, auth.site_token, auth.record );
	if ( ! secret ) {
		secret = generateToken();
		await env.USAGE_KV.put( tierSecretKey( auth.site_token ), secret );
	}

	return jsonResponse( {
		tier_sync_secret: secret,
		tier: auth.record.tier,
	} );
}

/**
 * Return the requesting site's monthly credit limit, current tier, and the
 * managed provider catalogue for that tier:
 *
 * - `default_models`: model used per provider when a chat names none. For a
 *   provider that is not served, this is the Claude model that answers it
 *   instead, so older plugins label "Plugin default" with the real model.
 * - `enabled_providers`: providers served natively, in canonical order.
 * - `models`: allow-list per served provider.
 *
 * All three are null for the unmetered pro_byok tier, which never uses the proxy.
 *
 * `streaming: true` tells the plugin this Worker understands `stream: true` on
 * /v1/chat, so it never sends the flag to an older Worker (spec §5.2). It is on
 * both shapes to keep one stable response; BYOK is still refused by /v1/chat.
 *
 * Read-only: this never mutates the SiteRecord, so it is safe for the plugin to call on every credit-limit cache miss
 * (see UsageTracker::get_cached_credit_limit() on the PHP side).
 *
 * @param {Request} request Incoming Worker request.
 * @param {Env}     env     Worker environment bindings.
 * @return {Promise<Response>} JSON response with credit_limit, tier, default_models, enabled_providers and models, or an auth error.
 */
async function handleConfig(
	request: Request,
	env: Env
): Promise< Response > {
	const auth = await authenticateRequest( request, env );
	if ( ! auth.authenticated || ! auth.tier ) {
		return jsonResponse( { error: 'Unauthorised' }, 401 );
	}

	if ( auth.tier === 'pro_byok' ) {
		return jsonResponse( {
			credit_limit: getCreditLimit( auth.tier ),
			tier: auth.tier,
			default_models: null,
			enabled_providers: null,
			models: null,
			streaming: true,
			background: await backgroundConfigBlock( env, auth.tier ),
		} );
	}

	const cfg = await getModelConfig( env );
	return jsonResponse( {
		credit_limit: getCreditLimit( auth.tier ),
		tier: auth.tier,
		default_models: getDefaultModels( auth.tier, cfg ),
		enabled_providers: getServedProviders( auth.tier, cfg ),
		models: getServedModels( auth.tier, cfg ),
		streaming: true,
		background: await backgroundConfigBlock( env, auth.tier ),
	} );
}

/**
 * Resolve the model a chat for each provider would use when it names none.
 *
 * Never throws: a provider whose route cannot be resolved (only possible when
 * Claude's own allow-list is empty, which the chat path answers with a 400) is
 * omitted rather than failing the whole config response.
 *
 * @param {ProxyTier}           tier Resolved proxy tier.
 * @param {ResolvedModelConfig} cfg  Resolved model config.
 * @return {Partial<Record<Provider, string>>} Default model id per provider.
 */
function getDefaultModels(
	tier: ProxyTier,
	cfg: ResolvedModelConfig
): Partial< Record< Provider, string > > {
	const result: Partial< Record< Provider, string > > = {};
	for ( const provider of ALL_PROVIDERS ) {
		try {
			// TEMPORARY(#1020): for a disabled provider this reports its Claude
			// substitute. On removal: nothing to change here; resolveChatRoute then
			// throws for a disabled provider and it is omitted.
			result[ provider ] = resolveChatRoute( provider, tier, cfg ).model;
		} catch {
			// Omitted, see the never-throws contract above.
		}
	}
	return result;
}

/**
 * List the providers served natively for a tier.
 *
 * @since NEXT_VERSION
 * @param {ProxyTier}           tier Resolved proxy tier.
 * @param {ResolvedModelConfig} cfg  Resolved model config.
 * @return {Provider[]} Served providers in ALL_PROVIDERS order.
 */
function getServedProviders(
	tier: ProxyTier,
	cfg: ResolvedModelConfig
): Provider[] {
	return ALL_PROVIDERS.filter( ( provider ) =>
		isProviderServed( provider, tier, cfg )
	);
}

/**
 * Map each natively served provider to its allow-list for a tier.
 *
 * @since NEXT_VERSION
 * @param {ProxyTier}           tier Resolved proxy tier.
 * @param {ResolvedModelConfig} cfg  Resolved model config.
 * @return {Partial<Record<Provider, string[]>>} Allowed model ids per served provider.
 */
function getServedModels(
	tier: ProxyTier,
	cfg: ResolvedModelConfig
): Partial< Record< Provider, string[] > > {
	const result: Partial< Record< Provider, string[] > > = {};
	for ( const provider of getServedProviders( tier, cfg ) ) {
		result[ provider ] = getAllowedModels( provider, tier, cfg.tierModels );
	}
	return result;
}

// ── Dev override endpoints ────────────────────────────────────────────────────

/** Replay window applied symmetrically to both past and future timestamps. */
const DEV_TIMESTAMP_WINDOW_S = 60;

/** Valid tier values accepted by /dev/set-tier. */
const VALID_TIERS: SiteTier[] = [ 'free', 'pro_managed', 'pro_byok' ];

type DevAuthResult =
	| { authenticated: true; site_token: string; record: SiteRecord }
	| { authenticated: false; error: string; status: number };

/**
 * Verify a dev endpoint request: Bearer token + HMAC-signed timestamp.
 *
 * Two-factor check:
 *   1. Bearer token lookup (site identity, same as /v1/chat).
 *   2. HMAC-SHA-256 over `${timestamp}.${rawBodyText}` using the site's
 *      tier_sync_secret. Mirrors the TierUpdateWebhookController.php pattern
 *      (Worker→WP) in the reverse direction (WP→Worker).
 *
 * Required headers: X-Dev-Signature (hex HMAC) and X-Dev-Timestamp (unix sec).
 * Timestamp must be within ±60 s of the Worker clock to prevent replay.
 *
 * @param {Request} request  Incoming Worker request.
 * @param {string}  bodyText Raw request body (already read by caller).
 * @param {Env}     env      Worker environment bindings.
 * @return {Promise<DevAuthResult>} Auth result or error detail.
 */
async function authenticateDevRequest(
	request: Request,
	bodyText: string,
	env: Env
): Promise< DevAuthResult > {
	const auth = await authenticateRequest( request, env );
	if ( ! auth.authenticated || ! auth.site_token || ! auth.record ) {
		return { authenticated: false, error: 'Unauthorised', status: 401 };
	}

	const secret = await readTierSyncSecret( env, auth.site_token, auth.record );
	if ( ! secret ) {
		return {
			authenticated: false,
			error: 'No dev secret — request the site secret first via /rotate-secret',
			status: 401,
		};
	}

	const signatureHex = request.headers.get( 'X-Dev-Signature' ) ?? '';
	const timestampStr = request.headers.get( 'X-Dev-Timestamp' ) ?? '';
	if ( ! signatureHex || ! timestampStr ) {
		return {
			authenticated: false,
			error: 'Missing X-Dev-Signature or X-Dev-Timestamp header',
			status: 401,
		};
	}

	const timestamp = parseInt( timestampStr, 10 );
	if ( isNaN( timestamp ) ) {
		return {
			authenticated: false,
			error: 'Invalid timestamp',
			status: 401,
		};
	}

	const skew = Math.floor( Date.now() / 1000 ) - timestamp;
	if ( skew > DEV_TIMESTAMP_WINDOW_S || skew < -DEV_TIMESTAMP_WINDOW_S ) {
		return {
			authenticated: false,
			error: 'Timestamp out of window',
			status: 401,
		};
	}

	// Payload mirrors TierUpdateWebhookController.php: `${timestamp}.${body}`.
	const valid = await verifyHmac(
		`${ timestamp }.${ bodyText }`,
		signatureHex,
		secret
	);
	if ( ! valid ) {
		return {
			authenticated: false,
			error: 'Invalid dev signature',
			status: 401,
		};
	}

	return {
		authenticated: true,
		site_token: auth.site_token,
		record: auth.record,
	};
}

/**
 * Override the tier stored in the site's KV record.
 * Mirrors what a real purchase would do, but without payment.
 *
 * @param {Request} request Incoming Worker request.
 * @param {Env}     env     Worker environment bindings.
 * @return {Promise<Response>} JSON response confirming the tier change or error.
 */
async function handleDevSetTier(
	request: Request,
	env: Env
): Promise< Response > {
	const bodyText = await request.text();
	const auth = await authenticateDevRequest( request, bodyText, env );
	if ( ! auth.authenticated ) {
		return jsonResponse( { error: auth.error }, auth.status );
	}

	let body: { tier?: string };
	try {
		body = JSON.parse( bodyText ) as { tier?: string };
	} catch {
		return jsonResponse( { error: 'Invalid JSON body' }, 400 );
	}

	if ( ! body.tier || ! VALID_TIERS.includes( body.tier as SiteTier ) ) {
		return jsonResponse( { error: 'Invalid tier' }, 400 );
	}

	const updated: SiteRecord = { ...auth.record, tier: body.tier as SiteTier };
	await env.USAGE_KV.put(
		`site:${ auth.site_token }`,
		JSON.stringify( updated )
	);

	return jsonResponse( { ok: true, tier: body.tier } );
}

/**
 * Zero out this month's credit counter for the authenticated site. The same
 * write clears this month's per-feature breakdown.
 *
 * @param {Request} request Incoming Worker request.
 * @param {Env}     env     Worker environment bindings.
 * @return {Promise<Response>} JSON response confirming the reset or error.
 */
async function handleDevResetUsage(
	request: Request,
	env: Env
): Promise< Response > {
	const bodyText = await request.text();
	const auth = await authenticateDevRequest( request, bodyText, env );
	if ( ! auth.authenticated ) {
		return jsonResponse( { error: auth.error }, auth.status );
	}

	await counterFor( env, auth.site_token ).setTotal( getCurrentMonth(), 0 );

	return jsonResponse( { ok: true, usage: 0 } );
}

/**
 * Set this month's credit counter to an explicit value for the authenticated site.
 * Pass the tier's monthly limit (free=100, pro_managed=500) to simulate a
 * fully-exhausted quota.
 *
 * Clears this month's per-feature breakdown in the same write, because a
 * breakdown cannot match an arbitrary total.
 *
 * @param {Request} request Incoming Worker request.
 * @param {Env}     env     Worker environment bindings.
 * @return {Promise<Response>} JSON response confirming the new usage value or error.
 */
async function handleDevSetUsage(
	request: Request,
	env: Env
): Promise< Response > {
	const bodyText = await request.text();
	const auth = await authenticateDevRequest( request, bodyText, env );
	if ( ! auth.authenticated ) {
		return jsonResponse( { error: auth.error }, auth.status );
	}

	let body: { usage?: number };
	try {
		body = JSON.parse( bodyText ) as { usage?: number };
	} catch {
		return jsonResponse( { error: 'Invalid JSON body' }, 400 );
	}

	if ( typeof body.usage !== 'number' || body.usage < 0 ) {
		return jsonResponse(
			{ error: 'Invalid usage value — must be a non-negative number' },
			400
		);
	}

	await counterFor( env, auth.site_token ).setTotal(
		getCurrentMonth(),
		body.usage
	);

	return jsonResponse( { ok: true, usage: body.usage } );
}

// ─────────────────────────────────────────────────────────────────────────────

/**
 * Chat proxy entry point: runs the handler and records exactly one usage
 * datapoint for every exit path. Metrics never alter the response. A streamed
 * reply records its datapoint later, from the stream's settlement.
 *
 * @since NEXT_VERSION
 * @param {Request}          request Incoming request.
 * @param {Env}              env     Worker environment.
 * @param {ExecutionContext} [ctx]   Execution context; required to stream.
 * @return {Promise<Response>} Handler response.
 */
async function handleChatProxy(
	request: Request,
	env: Env,
	ctx?: ExecutionContext,
	lane: ChatLane = 'interactive'
): Promise< Response > {
	const metric = newChatMetric();
	// Set before anything can refuse, so every exit of the lane is a marked row.
	if ( lane === 'background' ) {
		metric.lane = 'background';
	} else if ( lane === 'background_job' ) {
		metric.lane = BATCH_LANE;
	}
	let recorded = false;
	const recordOnce = ( status: number ): void => {
		if ( recorded ) {
			return;
		}
		recorded = true;
		if ( statsOptedOut( request ) ) {
			return;
		}
		recordMetric( env, () =>
			buildChatDataPoint( {
				...metric,
				status,
				latencyMs: Date.now() - metric.startedAt,
			} )
		);
	};
	const { response, deferredMetric } = await handleChatProxyInner(
		request,
		env,
		metric,
		recordOnce,
		ctx,
		lane
	);
	if ( ! deferredMetric ) {
		recordOnce( response.status );
	}
	return response;
}

/**
 * Everything the JSON and stream exits share once the request has passed every
 * pre-upstream check.
 *
 * @since NEXT_VERSION
 */
type ChatLane = 'interactive' | 'background' | 'background_job';

/**
 * Mark of a background call that has passed the gate: the month the gate read,
 * the run, and the token that clears the in-flight row. Never logged, put in a
 * metric or returned to the caller.
 *
 * @since NEXT_VERSION
 */
interface BackgroundMark {
	month: string;
	run: string;
	/** The in-flight token, or the job id for a batch job. */
	token: string;
	/** True for a batch job: its token is a job id, not an in-flight mark. */
	job?: boolean;
}

interface PreparedChat {
	/** Set only for a background call that passed the gate. */
	background?: BackgroundMark;
	/** Token of the fee set aside for a seo or generator call (`unchargedHold()`). */
	hold?: string;
	body: ProxyRequest;
	feature: ProxyRequest[ 'feature' ];
	siteToken: string;
	rateLimitCheck: RateLimitCheck;
	cfg: ResolvedModelConfig;
	route: ChatRoute;
	clampedMaxTokens: number;
	upstreamBody: ProxyRequest;
}

/** Features whose replies may be streamed; seo and images always answer JSON. */
const STREAMABLE_FEATURES: readonly ProxyRequest[ 'feature' ][] = [
	'chat',
	'generator',
];

async function handleChatProxyInner(
	request: Request,
	env: Env,
	metric: ChatMetric,
	recordOnce: ( status: number ) => void,
	ctx?: ExecutionContext,
	lane: ChatLane = 'interactive'
): Promise< { response: Response; deferredMetric: boolean } > {
	// Outside the try so the catch can release a background call's in-flight
	// mark whatever step threw after the gate.
	let marked: PreparedChat | null = null;
	try {
		const prep = await prepareChat( request, env, metric, lane );
		if ( prep instanceof Response ) {
			return { response: prep, deferredMetric: false };
		}
		marked = prep;

		// A batch job is sent to Anthropic as a batch of one and answered 202; its
		// reply is collected later through `handleJobPoll()`.
		if ( prep.background?.job ) {
			const response = await submitJob(
				env,
				{
					siteToken: prep.siteToken,
					jobId: prep.background.token,
					model: prep.route.model,
					upstreamBody: prep.upstreamBody,
					clampedMaxTokens: prep.clampedMaxTokens,
				},
				metric
			);
			return { response, deferredMetric: false };
		}

		// `ctx` is always present in production; only a test or a misconfigured
		// caller lacks it, and then the reply falls back to JSON.
		// A background call ignores `stream`: it always takes the JSON exit.
		if (
			prep.body.stream === true &&
			ctx &&
			! prep.background &&
			STREAMABLE_FEATURES.includes( prep.feature )
		) {
			const upstreamStart = Date.now();
			let upstream: UpstreamStream;
			try {
				upstream = await openUpstreamStream( prep, env );
			} finally {
				metric.upstreamMs = Date.now() - upstreamStart;
			}
			return {
				response: buildSseResponse(
					upstream,
					prep,
					metric,
					env,
					ctx,
					recordOnce,
					upstreamStart
				),
				deferredMetric: true,
			};
		}

		let normalized: NormalizedResponse;
		const upstreamStart = Date.now();
		try {
			const { route, upstreamBody, clampedMaxTokens } = prep;
			if ( route.provider === 'claude' ) {
				normalized = await callClaude(
					upstreamBody,
					route.model,
					clampedMaxTokens,
					env
				);
			} else if ( route.provider === 'openai' ) {
				normalized = await callOpenAI(
					upstreamBody,
					route.model,
					clampedMaxTokens,
					env
				);
			} else {
				normalized = await callGemini(
					upstreamBody,
					route.model,
					clampedMaxTokens,
					env
				);
			}
		} finally {
			// In a finally so upstream latency is captured on the error path too,
			// not just on a successful provider call.
			metric.upstreamMs = Date.now() - upstreamStart;
		}

		// Before settleCharge(), the only path that adds to the running total, so a
		// reply with no text costs nothing. Returned directly, so handleChatProxy()
		// still records the row with status 502.
		if ( isEmptyTextAnswer( prep, normalized ) ) {
			await markEmptyAnswer( prep, normalized, metric, env );
			await releaseBackground( env, prep );
			return {
				response: jsonResponse(
					{ error: EMPTY_ANSWER_TEXT, code: EMPTY_ANSWER_CODE },
					502
				),
				deferredMetric: false,
			};
		}

		const responseData = await settleCharge( prep, normalized, metric, env );
		return { response: jsonResponse( responseData ), deferredMetric: false };
	} catch ( error ) {
		if ( marked ) {
			await releaseBackground( env, marked );
			await releaseHold( env, marked.siteToken, marked.hold );
		}
		return {
			response: chatErrorResponse( error, metric ),
			deferredMetric: false,
		};
	}
}

/**
 * Run every check that happens before the upstream call: auth, size, feature,
 * provider, BYOK, rate limit and routing. Shared by the JSON and stream exits,
 * so a streamed request is rejected with exactly the same JSON as today.
 *
 * @since NEXT_VERSION
 * @param {Request}    request Incoming request.
 * @param {Env}        env     Worker environment.
 * @param {ChatMetric} metric  Metric filled in as the checks pass.
 * @return {Promise<Response|PreparedChat>} An early JSON response, or the prepared call.
 */
async function prepareChat(
	request: Request,
	env: Env,
	metric: ChatMetric,
	lane: ChatLane = 'interactive'
): Promise< Response | PreparedChat > {
	const background = lane !== 'interactive';
	const job = lane === 'background_job';
	const auth = await authenticateRequest( request, env );
	if ( ! auth.authenticated || ! auth.site_token || ! auth.tier ) {
		return jsonResponse( { error: 'Unauthorised' }, 401 );
	}

	// Set straight after auth so 413 and invalid-feature rows carry site/tier.
	// Copy only these two fields; never the whole record (holds secrets).
	metric.siteKey = siteKeyFromUrl( auth.site_url );
	metric.tier = auth.tier;
	// For reading in analytics only; nothing is decided by the country.
	metric.country = requestCountry( request );

	const limits = getBackgroundLimits( auth.tier );
	const maxBodyBytes = background ? limits.maxBodyBytes : MAX_BODY_BYTES;
	const rawLength = request.headers.get( 'Content-Length' );
	// A header that is not a plain count cannot be trusted to bound the read, so
	// the lane refuses it instead of treating it as 0.
	if ( background && rawLength !== null && ! /^\d{1,12}$/.test( rawLength.trim() ) ) {
		return jsonResponse( { error: 'Invalid Content-Length' }, 400 );
	}
	const contentLength = Number( rawLength ?? 0 );
	if ( contentLength > maxBodyBytes ) {
		return jsonResponse( { error: 'Request too large' }, 413 );
	}

	// The lane reads through a counter that stops at the limit, because a
	// chunked body has no Content-Length and `text()` would buffer all of it.
	const bodyText = background
		? await readBodyLimited( request, maxBodyBytes )
		: await request.text();
	// TextDecoder may replace invalid bytes with U+FFFD, expanding the byte count beyond the
	// limit that readBodyLimited() already enforced; the re-encode catches that edge case.
	if (
		bodyText === null ||
		new TextEncoder().encode( bodyText ).length > maxBodyBytes
	) {
		return jsonResponse( { error: 'Request too large' }, 413 );
	}

	const parsed = JSON.parse( bodyText ) as ProxyRequest;
	metric.surface = normaliseSurface( parsed.surface );
	if ( ! parsed.feature || ! VALID_FEATURES.includes( parsed.feature ) ) {
		return jsonResponse(
			{ error: 'Missing or invalid feature — must be one of: chat, generator, seo, images' },
			400
		);
	}
	const { feature } = parsed;
	metric.feature = feature;
	// Everything below reads the limited request, on every lane.
	const body = limitFlatRequest( parsed );

	const { model, max_tokens: maxTokens } = body;
	const { site_token: siteToken, tier } = auth;

	const provider: Provider = body.provider ?? 'claude';
	if (
		provider !== 'claude' &&
		provider !== 'openai' &&
		provider !== 'gemini'
	) {
		return jsonResponse( { error: 'Unknown provider' }, 400 );
	}
	metric.provider = provider;
	metric.requestedProvider = provider;

	// BYOK sites call Anthropic directly via ClaudeProvider and must never reach here.
	if ( tier === 'pro_byok' ) {
		return jsonResponse(
			{ error: 'BYOK tier must call Anthropic directly' },
			403
		);
	}

	const effectiveTier = tier as ProxyTier;

	// The lane never reads the interactive allowance: its own gate runs last.
	let rateLimitCheck: RateLimitCheck;
	if ( background ) {
		// A plan with no background pool (free) never reaches the lane.
		if ( limits.monthlyCredits <= 0 ) {
			return backgroundRefusal( metric, unavailable() );
		}
		const refusal = await backgroundChecks( body, env, job );
		if ( refusal ) {
			return backgroundRefusal( metric, refusal );
		}
		rateLimitCheck = {
			allowed: true,
			used: 0,
			limit: limits.monthlyCredits,
			month: '',
		};
	} else {
		rateLimitCheck = await checkRateLimit( siteToken, effectiveTier, env );
		metric.creditsUsedAfter = Math.ceil( rateLimitCheck.used );
		metric.creditLimit = rateLimitCheck.limit;
		if ( ! rateLimitCheck.allowed ) {
			return jsonResponse(
				{
					error: 'Rate limit exceeded',
					// used is the raw (unrounded) running total internally; round up
					// for display so this doesn't surface a fractional credit count.
					used: Math.ceil( rateLimitCheck.used ),
					limit: rateLimitCheck.limit,
					// The month `used` belongs to, so the plugin can store it as the
					// site-wide figure without guessing (#1107).
					credits_month: rateLimitCheck.month,
				},
				429
			);
		}
	}

	const cfg = await getModelConfig( env );
	// The lane names no model, so the plan's default answers: never a dearer one.
	const route = resolveChatRoute(
		provider,
		effectiveTier,
		cfg,
		background ? undefined : model,
		feature
	);
	// Record what was actually served (the provider can be substituted, #1020).
	metric.provider = route.provider;
	metric.requestedProvider = route.requestedProvider;
	metric.model = route.model;
	// The lane's cost ceilings assume Claude, so it serves nothing else.
	if ( background && route.provider !== 'claude' ) {
		return backgroundRefusal( metric, unavailable() );
	}
	const clampedMaxTokens = Math.min(
		maxTokens ?? ( effectiveTier === 'free' ? 1000 : 4000 ),
		MAX_TOKENS[ effectiveTier ],
		background ? limits.maxTokens : Infinity,
		feature === 'chat' ? Infinity : FLAT_LIMITS[ feature ].maxTokens
	);

	let upstreamBody = body;
	if ( route.substituted ) {
		// TEMPORARY(#1020): translate provider-shaped history for Claude and log
		// the substitution (no content, no site data).
		// On removal: delete this block; resolveChatRoute then rejects the request.
		upstreamBody = toClaudeRequest( body );
		// eslint-disable-next-line no-console
		console.log( 'provider_substituted', {
			requested: route.requestedProvider,
			served: route.provider,
			model: route.model,
			feature,
		} );
	}

	upstreamBody = withStrictTools( upstreamBody, cfg );

	// Before the background gate, so a refusal leaves nothing marked in flight.
	// Batch jobs have their own limit (BATCH_UNCHARGED_LIMIT).
	let hold: string | undefined;
	if ( ! job && countsWhenEmpty( feature ) ) {
		const held = await holdUncharged(
			env,
			siteToken,
			FLAT_FEATURE_CREDITS[ feature ]
		);
		if ( held && ! held.ok ) {
			if ( background ) {
				return backgroundRefusal( metric, {
					status: 429,
					code: held.reached
						? 'background_unbilled_limit'
						: 'background_busy',
					error: 'Background allowance limit reached',
				} );
			}
			// 403 on purpose: every plugin release words a 429 as the monthly
			// credit limit, and treats a 401 as a lost registration.
			const code = held.reached
				? UNCHARGED_LIMIT_CODE
				: UNCHARGED_BUSY_CODE;
			metric.errorCode = code;
			return jsonResponse(
				{
					error: held.reached
						? UNCHARGED_LIMIT_TEXT
						: UNCHARGED_BUSY_TEXT,
					code,
				},
				403
			);
		}
		hold = held?.token;
	}

	// The gate is last: nothing after it can fail, and nothing before it marks
	// anything in flight. The month is read here, once, and travels with the call.
	let mark: BackgroundMark | undefined;
	if ( background ) {
		const month = getCurrentMonth();
		const runId = body.run_id as string;
		const counter = counterFor( env, siteToken );
		let gate;
		if ( job ) {
			// Jobs the site abandoned get their one last check first, so credits
			// held by a forgotten job are not held for ever.
			await sweepStaleJobs( env, {
				request,
				siteToken,
				siteUrl: auth.site_url,
				tier: auth.tier,
				weights: cfg.tokenWeights,
			} );
			const opened = await counter.jobOpen(
				{
					month,
					run: runId,
					feature,
					model: route.model,
					provider: route.provider,
					reserved: jobReservation(
						feature,
						cfg.tokenWeights[ route.model ] ?? 1
					),
				},
				limits,
				BATCH_PENDING_LIMIT,
				BATCH_UNCHARGED_LIMIT,
				Date.now()
			);
			gate = opened.ok
				? { ok: true as const, token: opened.jobId, poolUsed: opened.poolUsed }
				: opened;
		} else {
			gate = await counter
				.backgroundOpen( month, runId, limits )
				.catch( async ( error: unknown ) => {
					await releaseHold( env, siteToken, hold );
					throw error;
				} );
		}
		// Pool figures, never the interactive allowance, on every lane row.
		metric.creditsUsedAfter = Math.ceil( gate.poolUsed );
		metric.creditLimit = limits.monthlyCredits;
		if ( ! gate.ok ) {
			await releaseHold( env, siteToken, hold );
			return backgroundRefusal( metric, {
				status: 429,
				code: gate.code,
				error: 'Background allowance limit reached',
			} );
		}
		mark = { month, run: runId, token: gate.token, ...( job ? { job } : {} ) };
		rateLimitCheck = {
			allowed: true,
			used: gate.poolUsed,
			limit: limits.monthlyCredits,
			month,
		};
	}

	return {
		background: mark,
		hold,
		body,
		feature,
		siteToken,
		rateLimitCheck,
		cfg,
		route,
		clampedMaxTokens,
		upstreamBody,
	};
}

/**
 * Answer a background lane refusal and note its code on the metric row.
 *
 * @since NEXT_VERSION
 * @param {ChatMetric}                                              metric  Metric receiving the code.
 * @param {{status: number, code: BackgroundCode, error: string}}  refusal The refusal.
 * @return {Response} JSON response with `error` and `code`.
 */
function backgroundRefusal(
	metric: ChatMetric,
	refusal: { status: number; code: BackgroundCode; error: string }
): Response {
	metric.errorCode = refusal.code;
	return jsonResponse(
		{ error: refusal.error, code: refusal.code },
		refusal.status
	);
}

/**
 * Clear a background call's in-flight mark by its token. Never throws and logs
 * the error name only, so a failing release cannot hide the original error.
 *
 * @since NEXT_VERSION
 * @param {Env}          env  Worker environment.
 * @param {PreparedChat} prep Prepared call.
 * @return {Promise<void>}
 */
async function releaseBackground(
	env: Env,
	prep: PreparedChat
): Promise< void > {
	if ( ! prep.background ) {
		return;
	}
	try {
		const counter = counterFor( env, prep.siteToken );
		if ( prep.background.job ) {
			// Only a job that never reached Anthropic is released here.
			await counter.jobAbort( prep.background.token );
		} else {
			await counter.backgroundRelease( prep.background.token );
		}
	} catch ( error ) {
		// eslint-disable-next-line no-console
		console.error( 'background: release failed', {
			name: ( error as { name?: unknown } )?.name,
		} );
	}
}

/**
 * Raw (unrounded) credit units one call adds to the site's running total.
 *
 * Chat is token-weighted; other features are flat. A cancelled generator
 * stream is billed by its tokens, never above the flat fee (owner decision Q1).
 *
 * @since NEXT_VERSION
 * @param {PreparedChat}    prep      Prepared call.
 * @param {NormalizedUsage} usage     Usage to bill.
 * @param {boolean}         cancelled Whether the stream was cancelled.
 * @return {number} Raw credit units.
 */
function rawContributionFor(
	prep: PreparedChat,
	usage: NormalizedUsage,
	cancelled: boolean
): number {
	return rawCreditsFor(
		prep.feature,
		usage,
		prep.route.model,
		prep.route.provider,
		prep.cfg.tokenWeights,
		cancelled
	);
}

/**
 * Whether a feature's empty replies go uncharged, and so are counted.
 *
 * @since NEXT_VERSION
 * @param {ProxyRequest['feature']} feature Feature of the call.
 * @return {boolean} True for generator and seo.
 */
function countsWhenEmpty(
	feature: ProxyRequest[ 'feature' ]
): feature is 'generator' | 'seo' {
	return feature === 'generator' || feature === 'seo';
}

/**
 * Set a seo or generator call's fee aside against `UNCHARGED_LIMIT` before it
 * starts. A counter that cannot be reached lets the call through: the limit
 * must not take the features down with it. Logs the error name only.
 *
 * @since NEXT_VERSION
 * @param {Env}    env       Worker environment.
 * @param {string} siteToken Authenticated site token.
 * @param {number} units     Credits the call would cost.
 * @return {Promise<UnchargedHold|null>} The counter's answer, or null if it failed.
 */
async function holdUncharged(
	env: Env,
	siteToken: string,
	units: number
): Promise< UnchargedHold | null > {
	try {
		return await counterFor( env, siteToken ).unchargedHold(
			getCurrentMonth(),
			units,
			UNCHARGED_LIMIT
		);
	} catch ( error ) {
		// eslint-disable-next-line no-console
		console.error( 'uncharged: hold failed', {
			name: ( error as { name?: unknown } )?.name,
		} );
		return null;
	}
}

/**
 * Settle a call's hold: drop it, and count `units` if the reply had no text.
 * Never throws. A hold that cannot be dropped lapses by itself.
 *
 * @since NEXT_VERSION
 * @param {Env}              env       Worker environment.
 * @param {string}           siteToken Authenticated site token.
 * @param {string|undefined} hold      Token from the hold, if one was taken.
 * @param {number}           [units]   Fee to count as not charged.
 * @return {Promise<void>}
 */
async function releaseHold(
	env: Env,
	siteToken: string,
	hold: string | undefined,
	units = 0
): Promise< void > {
	if ( ! hold && units === 0 ) {
		return;
	}
	try {
		await counterFor( env, siteToken ).unchargedSettle(
			hold ?? '',
			getCurrentMonth(),
			units
		);
	} catch ( error ) {
		// eslint-disable-next-line no-console
		console.error( 'uncharged: write failed', {
			name: ( error as { name?: unknown } )?.name,
		} );
	}
}

/**
 * Whether a finished generator or seo call answered with nothing to use: no
 * text and no tool call. Chat is left out on purpose: a tool-call turn with
 * empty text is normal there, and it is billed by tokens, which is real spend.
 *
 * @since NEXT_VERSION
 * @param {PreparedChat}       prep       Prepared call.
 * @param {NormalizedResponse} normalized Normalised upstream reply.
 * @return {boolean} True when the call must not be billed.
 */
function isEmptyTextAnswer(
	prep: PreparedChat,
	normalized: NormalizedResponse
): boolean {
	return (
		countsWhenEmpty( prep.feature ) &&
		normalized.content.trim() === '' &&
		( normalized.tool_calls?.length ?? 0 ) === 0
	);
}

/**
 * Record why a call answered with no text, so the next occurrence names its
 * cause (`max_tokens`, `refusal`, ...), and add the fee that was not charged to
 * the site's monthly count. Credits stay at 0. Logs identifiers and counts only,
 * never the prompt or the reply.
 *
 * @since NEXT_VERSION
 * @param {PreparedChat}       prep       Prepared call.
 * @param {NormalizedResponse} normalized Normalised upstream reply.
 * @param {ChatMetric}         metric     Metric to fill.
 * @param {Env}                env        Worker environment.
 * @return {Promise<void>}
 */
async function markEmptyAnswer(
	prep: PreparedChat,
	normalized: NormalizedResponse,
	metric: ChatMetric,
	env: Env
): Promise< void > {
	metric.errorCode = EMPTY_ANSWER_CODE;
	metric.upstreamErrorType = normalized.stop_reason ?? '';
	metric.inputTokens = normalized.usage.input_tokens;
	metric.outputTokens = normalized.usage.output_tokens;
	metric.cacheReadTokens = normalized.usage.cache_read_input_tokens ?? 0;
	metric.cacheWriteTokens = normalized.usage.cache_creation_input_tokens ?? 0;
	// eslint-disable-next-line no-console
	console.warn( EMPTY_ANSWER_CODE, {
		feature: prep.feature,
		model: prep.route.model,
		provider: prep.route.provider,
		stop_reason: normalized.stop_reason,
		output_tokens: normalized.usage.output_tokens,
		input_tokens: normalized.usage.input_tokens,
	} );
	if ( countsWhenEmpty( prep.feature ) ) {
		await releaseHold(
			env,
			prep.siteToken,
			prep.hold,
			FLAT_FEATURE_CREDITS[ prep.feature ]
		);
	}
}

/**
 * Bill a finished (or cancelled) upstream call and build the response body.
 * The single billing path for both JSON and streamed replies, so a completed
 * stream is charged exactly what the same JSON request would be.
 *
 * The rate-limit read happened before the call and the write happens here. The
 * write is atomic and the charge is worked out from the stored total, so
 * concurrent calls neither lose an increment nor share a stale starting total.
 * Calls already in flight when the limit is reached still finish and are charged (#665).
 *
 * @since NEXT_VERSION
 * @param {PreparedChat}          prep            Prepared call.
 * @param {NormalizedResponse}    normalized      Normalised upstream reply.
 * @param {ChatMetric}            metric          Metric to fill.
 * @param {Env}                   env             Worker environment.
 * @param {{cancelled?: boolean}} [opts]          Settlement options.
 * @return {Promise<Record<string, unknown>>} Response body (the JSON reply, or the stream's `done`).
 */
async function settleCharge(
	prep: PreparedChat,
	normalized: NormalizedResponse,
	metric: ChatMetric,
	env: Env,
	opts: { cancelled?: boolean } = {}
): Promise< Record< string, unknown > > {
	const { feature, rateLimitCheck, route, siteToken, body } = prep;
	// Every successful call is billed on its own real usage — there is no more
	// "intermediate vs final" classification (previously hardcoded against
	// specific tool names, which needed a new exception every time a new
	// terminal tool was added — see #927). tool_calls surfacing below stays
	// fully decoupled from billing: a billed response can still carry tool_calls.
	const rawContribution = rawContributionFor(
		prep,
		normalized.usage,
		opts.cancelled === true
	);

	// Starting point from the rate-limit check. The counter replaces both figures
	// with its own atomic ones; these are what the reply carries if the charge fails.
	const previousRawTotal = rateLimitCheck.used;
	let creditsCharged = chargedCredits( previousRawTotal, rawContribution );
	let totalAfter = previousRawTotal + rawContribution;

	metric.inputTokens = normalized.usage.input_tokens;
	metric.outputTokens = normalized.usage.output_tokens;
	metric.cacheReadTokens = normalized.usage.cache_read_input_tokens ?? 0;
	metric.cacheWriteTokens = normalized.usage.cache_creation_input_tokens ?? 0;
	metric.toolCalls = normalized.tool_calls?.length ?? 0;

	// The provider has already answered (and been paid), so a failed charge
	// (object unavailable or reset, a daily plan limit) must not turn the reply
	// into a 500: the call is left unrecorded and logged as usage_write_failed
	// (#1121). Never retried, because charge() is not idempotent and a retry could
	// charge twice. Logs the error name only: a message can carry key or payload
	// detail.
	let usageSaved = true;
	try {
		if ( prep.background ) {
			// The lane charges its own pool in the month the gate read and never
			// touches the interactive allowance.
			const { month, run, token } = prep.background;
			( { creditsCharged, total: totalAfter } = await counterFor(
				env,
				siteToken
			).backgroundCharge( month, run, token, rawContribution ) );
		} else {
			( { creditsCharged, total: totalAfter } = await counterFor(
				env,
				siteToken
			).charge( siteToken, getCurrentMonth(), rawContribution, {
				feature,
				isAction: countsAsAction( feature, body.messages ),
			} ) );
		}
	} catch ( error ) {
		usageSaved = false;
		await releaseBackground( env, prep );
		metric.errorCode = 'usage_write_failed';
		// eslint-disable-next-line no-console
		console.error( 'usage: write failed', {
			name: ( error as { name?: unknown } )?.name,
		} );
	}

	// The reply had text, or was stopped and billed, so nothing is counted.
	await releaseHold( env, siteToken, prep.hold );

	metric.creditsCharged = creditsCharged;
	metric.creditsUsedAfter = Math.ceil( totalAfter );

	const responseData: Record< string, unknown > = {
		content: normalized.content,
		usage: normalized.usage,
		credits_charged: creditsCharged,
		model: route.model,
	};
	// Site-wide post-charge total (all users), so the plugin can show the
	// figure the Worker enforces (#1107). Labelled with the month that was
	// read: at a UTC month boundary the charge may go to the new month,
	// and the plugin then ignores this stale-month figure. Left out when the
	// write failed: the plugin keeps rising values only, so an unsaved total
	// would stick for the rest of the month.
	// Left out of a background reply: the plugin stores these as the site-wide
	// interactive figure, and a pool figure there would corrupt the meters.
	if ( usageSaved && ! prep.background ) {
		responseData.credits_used = metric.creditsUsedAfter;
		responseData.credits_month = rateLimitCheck.month;
	}
	if ( ( normalized.tool_calls?.length ?? 0 ) > 0 ) {
		responseData.tool_calls = normalized.tool_calls;
	}
	// A thinking model's assistant turn, to be given back with the tool results.
	// Built by hand like the rest of this body, so it must be named here.
	if ( normalized.assistant_content ) {
		responseData.assistant_content = normalized.assistant_content;
	}
	return responseData;
}

/**
 * Answer `GET /v1/chat/background/jobs/{id}`: authenticate, then hand the job to
 * `pollJob()`. A pending poll writes no analytics row. The kill switch does not
 * stop collecting, so a job already submitted is always settled.
 *
 * @since NEXT_VERSION
 * @param {Request} request Incoming request.
 * @param {Env}     env     Worker environment.
 * @param {string}  jobId   Job id from the address.
 * @return {Promise<Response>} The job's state as JSON.
 */
async function handleJobPoll(
	request: Request,
	env: Env,
	jobId: string
): Promise< Response > {
	const auth = await authenticateRequest( request, env );
	if ( ! auth.authenticated || ! auth.site_token || ! auth.tier ) {
		return jsonResponse( { error: 'Unauthorised' }, 401 );
	}
	if ( auth.tier === 'pro_byok' ) {
		return jsonResponse(
			{ error: 'BYOK tier must call Anthropic directly' },
			403
		);
	}
	if ( ! isJobId( jobId ) ) {
		return jsonResponse(
			{ error: 'No such background job', code: 'background_job_not_found' },
			404
		);
	}
	const cfg = await getModelConfig( env );
	const ctx: JobContext = {
		request,
		siteToken: auth.site_token,
		siteUrl: auth.site_url,
		tier: auth.tier,
		weights: cfg.tokenWeights,
	};
	try {
		return await pollJob( env, jobId, ctx );
	} catch ( error ) {
		// eslint-disable-next-line no-console
		console.error( 'background job: poll failed', {
			name: ( error as { name?: unknown } )?.name,
		} );
		return jsonResponse( {
			state: 'pending',
			retry_after: BATCH_POLL_SECONDS,
		} );
	}
}

/**
 * Map an error thrown before any reply was committed to today's JSON answer.
 *
 * @since NEXT_VERSION
 * @param {unknown}    error  Thrown value.
 * @param {ChatMetric} metric Metric receiving the error code.
 * @return {Response} JSON error response.
 */
function chatErrorResponse( error: unknown, metric: ChatMetric ): Response {
	// Log only the derived code, the upstream status and the error name. Never
	// log `body` or `message`: an upstream body can echo prompt content, and a
	// JSON.parse error message can contain a snippet of the payload.
	metric.errorCode = errorCodeFromThrown( error );
	const upstream = error as {
		status?: number;
		name?: string;
		isValidationError?: boolean;
		body?: unknown;
	};
	// The provider's own label for what went wrong (never its message), so a
	// refusal of an unfamiliar kind can be read in analytics.
	if ( typeof upstream?.status === 'number' && ! upstream.isValidationError ) {
		metric.upstreamErrorType = upstreamErrorType( upstream.body );
	}
	// eslint-disable-next-line no-console
	console.error( 'Proxy error:', {
		code: metric.errorCode,
		status: upstream?.status,
		name: upstream?.name,
	} );
	// Only honour our own tagged validation error (the typed 400 from
	// getModelForTier). Upstream provider errors also carry a `status`
	// (e.g. a 429/401 from our Anthropic/OpenAI account) but must never be
	// forwarded verbatim, as their status semantics collide with the
	// proxy's own.
	if (
		upstream?.isValidationError === true &&
		typeof upstream.status === 'number' &&
		error instanceof Error
	) {
		return jsonResponse( { error: error.message }, upstream.status );
	}
	// The provider refused because of where the call came from. Nothing was
	// billed. The plugin renders its own translatable message for this code and
	// points the site at an API key of its own, so the text here is only a
	// non-localised fallback.
	if (
		typeof upstream?.status === 'number' &&
		isRegionRefusal( upstream.status, upstream.body )
	) {
		metric.errorCode = REGION_UNSUPPORTED_CODE;
		return jsonResponse(
			{
				error: REGION_UNSUPPORTED_TEXT,
				code: REGION_UNSUPPORTED_CODE,
			},
			403
		);
	}
	// Any other upstream failure (retired model, depleted provider credit,
	// overload) gets a neutral code that never exposes billing or account
	// details; the plugin renders a translatable message for it.
	if ( typeof upstream?.status === 'number' ) {
		return jsonResponse(
			{
				// Non-localised fallback for direct/legacy consumers only: the
				// plugin maps on `code` and renders its own translatable string
				// (ProxyClient.php), so this text is never surfaced to end users
				// and the two strings need not be kept in sync.
				error: PROVIDER_UNAVAILABLE_TEXT,
				code: 'provider_unavailable',
			},
			503
		);
	}
	// `code` lets the plugin tell a genuine Worker fault apart from a legacy
	// Worker's code-less 500, which it still treats as a provider outage.
	return jsonResponse(
		{ error: INTERNAL_ERROR_TEXT, code: 'internal_error' },
		500
	);
}

/**
 * Open the upstream provider stream for a prepared call. Throws the same
 * tagged error as the JSON callers when the upstream answers non-2xx, so the
 * client still gets today's 503 JSON before anything is committed.
 *
 * @param {PreparedChat} prep Prepared call.
 * @param {Env}          env  Worker environment.
 * @return {Promise<UpstreamStream>} Upstream stream.
 */
function openUpstreamStream(
	prep: PreparedChat,
	env: Env
): Promise< UpstreamStream > {
	const { route, upstreamBody, clampedMaxTokens } = prep;
	if ( route.provider === 'claude' ) {
		return callClaudeStream( upstreamBody, route.model, clampedMaxTokens, env );
	}
	if ( route.provider === 'openai' ) {
		return callOpenAIStream( upstreamBody, route.model, clampedMaxTokens, env );
	}
	return callGeminiStream( upstreamBody, route.model, clampedMaxTokens, env );
}

/** Minimum gap between two `credits` events. */
const CREDITS_EVENT_INTERVAL_MS = 1000;

type Settlement = {
	kind: StreamOutcome[ 'kind' ] | 'settle_failed' | 'empty';
	body?: Record< string, unknown >;
};

/**
 * Commit the `200 text/event-stream` reply for an open upstream stream.
 *
 * Billing and the metric run once, from the upstream's settle-once outcome
 * (complete, cancelled or error), never from the downstream body handlers.
 *
 * @since NEXT_VERSION
 * @param {UpstreamStream}   up            Open upstream stream.
 * @param {PreparedChat}     prep          Prepared call.
 * @param {ChatMetric}       metric        Metric to fill.
 * @param {Env}              env           Worker environment.
 * @param {ExecutionContext} ctx           Execution context.
 * @param {Function}         recordOnce    Records the metric at most once.
 * @param {number}           upstreamStart Time the upstream call started.
 * @return {Response} Streaming response.
 */
function buildSseResponse(
	up: UpstreamStream,
	prep: PreparedChat,
	metric: ChatMetric,
	env: Env,
	ctx: ExecutionContext,
	recordOnce: ( status: number ) => void,
	upstreamStart: number
): Response {
	const settlement: Promise< Settlement > = up.outcome
		.then( async ( o ): Promise< Settlement > => {
			metric.upstreamMs = Date.now() - upstreamStart;
			if ( o.kind === 'error' ) {
				// Not billed, like a thrown upstream error on the JSON path.
				metric.errorCode ||=
					o.code === 'upstream_stream'
						? 'upstream_stream'
						: errorCodeFromThrown( o.error );
				// eslint-disable-next-line no-console
				console.error( 'stream: upstream error', {
					code: metric.errorCode,
					name: ( o.error as { name?: unknown } )?.name,
				} );
				await releaseHold( env, prep.siteToken, prep.hold );
				recordOnce( o.code === 'upstream_stream' ? 503 : 500 );
				return { kind: 'error' };
			}
			// A cancelled stream is not checked: a Stop before any text is billed by
			// tokens by design.
			if ( o.kind === 'complete' && isEmptyTextAnswer( prep, o.final ) ) {
				await markEmptyAnswer( prep, o.final, metric, env );
				await releaseBackground( env, prep );
				recordOnce( 502 );
				return { kind: 'empty' };
			}
			const cancelled = o.kind === 'cancelled';
			const body = await settleCharge( prep, o.final, metric, env, {
				cancelled,
			} );
			// settleCharge() writes `usage_write_failed` first, and a lost charge
			// is the signal that matters more than the Stop.
			if ( cancelled ) {
				metric.errorCode ||= 'cancelled';
				// eslint-disable-next-line no-console
				console.log( 'stream: cancel settled', {
					provider: prep.route.provider,
					credits: metric.creditsCharged,
					estimated: o.final.estimated,
				} );
			}
			recordOnce( 200 );
			return { kind: o.kind, body };
		} )
		.catch( async ( error: unknown ): Promise< Settlement > => {
			await releaseHold( env, prep.siteToken, prep.hold );
			metric.errorCode ||= errorCodeFromThrown( error );
			// eslint-disable-next-line no-console
			console.error( 'stream: settle failed', {
				code: metric.errorCode,
				name: ( error as { name?: unknown } )?.name,
			} );
			recordOnce( 500 );
			return { kind: 'settle_failed' };
		} );
	// Registered now, before a byte is sent: when WordPress disconnects (Stop),
	// the runtime cancels the body and may end the request; only a promise
	// handed to waitUntil() before that is kept alive to bill the partial call.
	ctx.waitUntil( settlement );

	const encoder = new TextEncoder();
	const encode = ( event: string, data: unknown ): Uint8Array =>
		encoder.encode( encodeSse( event, data ) );
	let lastCreditsAt = Date.now();
	let terminalSent = false;

	// One hand-driven stream instead of `events.pipeThrough( new TransformStream )`.
	// Every extra stream between the upstream and the client costs a wake-up per
	// event, and on the Workers Free plan that CPU is what the 10 ms limit counts
	// (measured: about a fifth of a streamed reply's CPU). The behaviour is the
	// same: a cancel from the client cancels `events`, which settles the bill.
	const eventReader = up.events.getReader();
	let clientGone = false;
	const body = new ReadableStream< Uint8Array >(
		{
			async pull( controller ) {
				try {
					const { done, value: ev } = await eventReader.read();
					if ( clientGone ) {
						// The client left while this read was waiting; the bill is settled
						// by the cancel, and no further pull calls will be made.
						return;
					}
					if ( ! done ) {
						controller.enqueue( encode( ev.event, ev.data ) );
						if ( ev.event === 'error' ) {
							terminalSent = true;
							return;
						}
						const now = Date.now();
						if (
							! terminalSent &&
							now - lastCreditsAt >= CREDITS_EVENT_INTERVAL_MS
						) {
							lastCreditsAt = now;
							controller.enqueue(
								encode( 'credits', {
									so_far: chargedCredits(
										prep.rateLimitCheck.used,
										rawContributionFor(
											prep,
											up.estimateUsage(),
											true
										)
									),
								} )
							);
						}
						return;
					}
					// The upstream is finished: send the closing event the bill produced.
					const { kind, body: closing } = await settlement;
					if ( clientGone ) {
						return;
					}
					if ( kind === 'error' || terminalSent ) {
						// The streamer already sent the single `error` event.
					} else if ( kind === 'empty' ) {
						// Before the `done` check: this outcome has no body, and would
						// otherwise fall through to `internal_error`.
						controller.enqueue(
							encode( 'error', {
								code: EMPTY_ANSWER_CODE,
								error: EMPTY_ANSWER_TEXT,
							} )
						);
					} else if ( closing ) {
						controller.enqueue( encode( 'done', closing ) );
					} else {
						controller.enqueue(
							encode( 'error', {
								code: 'internal_error',
								error: INTERNAL_ERROR_TEXT,
							} )
						);
					}
					controller.close();
				} catch ( error ) {
					// A throw here used to error the pipe, which cancelled the upstream
					// and billed the partial call. Do the same by hand, or the upstream
					// call would be left open and unbilled.
					void eventReader.cancel().catch( () => undefined );
					throw error;
				}
			},
			cancel( reason ) {
				clientGone = true;
				return eventReader.cancel( reason );
			},
		},
		// highWaterMark: 0 — no internal queuing; pull is called only when the HTTP
		// layer requests bytes, keeping backpressure purely upstream-driven.
		{ highWaterMark: 0 }
	);

	return new Response( body, {
		status: 200,
		headers: {
			'Content-Type': 'text/event-stream; charset=utf-8',
			'Cache-Control': 'no-cache, no-transform',
		},
	} );
}

const MAX_TOKENS: Record< ProxyTier, number > = {
	free: 6_000,
	pro_managed: 8_000,
};

/** Result of the pre-call rate-limit read. @since NEXT_VERSION */
interface RateLimitCheck {
	allowed: boolean;
	used: number;
	limit: number;
	month: string;
}

async function checkRateLimit(
	siteToken: string,
	tier: ProxyTier,
	env: Env
): Promise< RateLimitCheck > {
	const limit = MONTHLY_CREDIT_LIMITS[ tier ];
	const month = getCurrentMonth();
	// Stored (and read here) as a float, not a rounded integer: each call is billed
	// the difference between the whole-credit roundings either side of it (#927).
	const used = await counterFor( env, siteToken ).read( siteToken, month );
	return { allowed: used < limit, used, limit, month };
}

export function getModelForTier(
	provider: Provider,
	tier: ProxyTier,
	tierModels: Record< string, Record< string, string[] > >,
	requestedModel?: string,
	feature?: ProxyRequest[ 'feature' ]
): string {
	return pickModel(
		provider,
		tier,
		getAllowedModels( provider, tier, tierModels ),
		requestedModel,
		feature
	);
}

/**
 * Pick the served model from a pre-resolved allow-list, so callers that already
 * hold the list (resolveChatRoute) do not recompute it (#1022).
 *
 * Order: when the Worker chooses the feature's model (WORKER_CHOOSES_MODEL),
 * the feature default, else the tier default. Otherwise a requested model on the
 * tier allow-list, then the feature default for the provider that serves the
 * request, then the tier default.
 *
 * @param {Provider}  provider         Provider slug that serves the request.
 * @param {ProxyTier} tier             Resolved proxy tier.
 * @param {string[]}  allowed          Pre-resolved tier allow-list.
 * @param {string}    [requestedModel] Model the client asked for, if any.
 * @param {string}    [feature]        Request feature, for its default model.
 * @return {string} The model id serving the request.
 */
function pickModel(
	provider: Provider,
	tier: ProxyTier,
	allowed: string[],
	requestedModel?: string,
	feature?: ProxyRequest[ 'feature' ]
): string {
	if ( allowed.length === 0 ) {
		// Tagged with isValidationError so the handleChatProxy catch block can
		// distinguish this intended 400 from arbitrary upstream provider errors
		// (which also carry a `status`) and avoid forwarding their status verbatim.
		throw Object.assign(
			new Error( `No ${ provider } models available for tier ${ tier }` ),
			{ status: 400, isValidationError: true }
		);
	}
	const featureDefault = feature
		? FEATURE_DEFAULT_MODELS[ feature ]?.[ provider ]
		: undefined;
	if ( feature && WORKER_CHOOSES_MODEL.includes( feature ) ) {
		return (
			featureDefault ?? resolveDefaultModel( provider, tier, allowed )
		);
	}
	if ( requestedModel && allowed.includes( requestedModel ) ) {
		return requestedModel;
	}
	if ( featureDefault ) {
		return featureDefault;
	}
	return resolveDefaultModel( provider, tier, allowed );
}

/**
 * Look up a tier's model allow-list, preferring the KV override over the compiled default.
 *
 * Shared by getModelForTier (chat) and handleConfig (/v1/config) so the two
 * can never disagree about which list applies.
 *
 * @param {Provider}                                provider   Provider slug.
 * @param {ProxyTier}                               tier       Resolved proxy tier.
 * @param {Record<string, Record<string, string[]>>} tierModels Resolved model config.
 * @return {string[]} The tier's allowed model ids (may be empty if a KV override empties it).
 */
function getAllowedModels(
	provider: Provider,
	tier: ProxyTier,
	tierModels: Record< string, Record< string, string[] > >
): string[] {
	return (
		tierModels[ provider ]?.[ tier ] ??
		DEFAULT_TIER_MODELS[ provider ][ tier ]
	);
}

/**
 * Pick the model used when a request names none: the explicit default if the
 * allow-list still contains it, otherwise the list's first entry.
 *
 * @param {Provider}  provider Provider slug.
 * @param {ProxyTier} tier     Resolved proxy tier.
 * @param {string[]}  allowed  Non-empty allow-list for the provider and tier.
 * @return {string} Default model id.
 */
export function resolveDefaultModel(
	provider: Provider,
	tier: ProxyTier,
	allowed: string[]
): string {
	const defaultModel = DEFAULT_MODEL_BY_TIER[ provider ][ tier ];
	return allowed.includes( defaultModel ) ? defaultModel : allowed[ 0 ];
}

function getCurrentMonth(): string {
	return monthKeyFor( new Date() );
}
