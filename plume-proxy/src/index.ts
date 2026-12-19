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
import {
	rawCreditsFor,
	getCreditLimit,
	MONTHLY_CREDIT_LIMITS,
	chargedCredits,
	getBackgroundLimits,
} from './credits';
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
	requireCounterEnv,
	unavailable,
	type BackgroundCode,
} from './background';
// TEMPORARY(#1020): Claude substitution of disabled providers.
// On removal: delete this import together with src/substitution.ts.
import { substituteRoute, toClaudeRequest } from './substitution';
import {
	VALID_FEATURES,
	addToBreakdown,
	countsAsAction,
	handleUsageBreakdown,
	monthKeyFor,
	parseUsageMetadata,
	usageExpiration,
	usageKey,
	type UsageCharge,
} from './usageBreakdown';
import { counterFor, usesCounter } from './usageStore';

// The Durable Object class must be exported from the entry module (#1121).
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

// Haiku 4.5 stays on the chat list so a saved choice keeps working. The one-shot
// SEO feature runs on Claude Haiku 5.5 and the Generator on Claude Sonnet 5.5
// (providers.ts) through FEATURE_DEFAULT_MODELS; chat moves only once its forced
// tool call is checked on the new model, because Sonnet 5.5 refuses one.
const CLAUDE_SONNET = CLAUDE_SONNET_4_6;
const CLAUDE_OPUS = 'claude-opus-4-6';

// Fallback model lists used when no config:models entry exists in USAGE_KV.
// Free chat is Sonnet only. Haiku stays on the pro_managed chat list and is the
// SEO default for both managed plans through FEATURE_DEFAULT_MODELS below.
export const DEFAULT_TIER_MODELS: Record<
	Provider,
	Record< ProxyTier, string[] >
> = {
	claude: {
		free: [ CLAUDE_SONNET ],
		pro_managed: [ CLAUDE_HAIKU_4_5, CLAUDE_SONNET, CLAUDE_OPUS ],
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
// to run. Compiled only (not overridable through KV). It is looked up by the
// provider that serves the request and deliberately bypasses the chat
// allow-list, so these models stay out of the chat dropdown. If a model here
// is retired, the feature needs a deploy.
export const FEATURE_DEFAULT_MODELS: Partial<
	Record< ProxyRequest[ 'feature' ], Partial< Record< Provider, string > > >
> = {
	seo: { claude: CLAUDE_HAIKU_5_5 },
	generator: { claude: CLAUDE_SONNET_5_5 },
};

// Features whose model the Worker chooses, whatever the client asked for. The
// Generator has no model picker, and every plugin release so far sends
// claude-sonnet-4-6, so honouring the request would keep the old model until
// each site updates. Chat is not listed: its model is the site owner's choice.
const WORKER_CHOOSES_MODEL: readonly ProxyRequest[ 'feature' ][] = [ 'generator' ];

// Fallback token weights — relative cost multipliers applied to raw token counts
// before computing credits, so quota enforcement is provider/model-agnostic.
// Weights were set from list input price relative to Claude Haiku 4.5 ($1/MTok),
// so a sub-Haiku model got a fractional weight (gpt-6-luna: $0.10/MTok → 0.1).
// They are what a site owner is charged in credits, not what the call costs us,
// so a price drop does not move them: Claude Haiku 5.5 ($0.10/MTok) stays at 1
// and the saving is margin. Lowering a weight gives customers more for their
// credits and is the owner's decision, never a side effect of a model move.
// The Claude 5.x models also count the same text as about 30% more tokens, and
// chat credits are charged per token, so a chat model moved to one of them at
// an unchanged weight would charge about 30% more credits for the same turn.
// Haiku 5.5 only answers flat-fee SEO, so it is not affected today.
export const DEFAULT_MODEL_TOKEN_WEIGHT: Record< string, number > = {
	[ CLAUDE_HAIKU_4_5 ]: 1,
	[ CLAUDE_HAIKU_5_5 ]: 1,
	[ CLAUDE_SONNET ]: 3,
	// Answers the flat-fee Generator only, so only a stopped draft is billed by
	// tokens (capped at the flat fee). Claude 5.x counts about 30% more tokens
	// for the same text, so 3 / 1.3 keeps what a stopped draft cost on Sonnet 4.6.
	[ CLAUDE_SONNET_5_5 ]: 2.3,
	[ CLAUDE_OPUS ]: 5,
	'gpt-6-luna': 0.1,
	'gpt-6-sol': 2,
	'gemini-3.1-flash-lite': 1,
	// $0.75/MTok until 31 Dec 2026, $1.50 from 1 Jan 2027 — weighted at the 2027
	// price so no change is needed at the switch-over.
	'gemini-3.6-flash': 1.5,
};

// Models that may receive a forced tool choice once the KV switch is on. These
// are the two Claude models own-key sites already force today, so the managed
// route can only match behaviour that is known to work. Any other model stays
// off until it is checked on the dev Worker and added through KV.
//
// Never add a Claude 5.5 Sonnet or Opus id here or through KV: they answer a
// forced tool choice with a 400, and sanitiseToolChoiceModels() below accepts
// any id, so every chat call would fail instead of degrading. The plugin's own
// ClaudeProvider sets tool_choice with no model check either, so those ids must
// stay out of Pro's selectable chat models too.
export const DEFAULT_TOOL_CHOICE_MODELS: readonly string[] = [
	CLAUDE_HAIKU_4_5,
	CLAUDE_SONNET,
];

/**
 * Normalise a KV `force_tool_choice` value.
 *
 * Forced tool choice is on by default, so the owner has nothing to switch on.
 * An absent key or exactly `true` leaves it on. Anything else (`false`, but
 * also a string, a number or `null`) turns it off, so a mistyped kill switch
 * fails closed and the managed route reverts to today's behaviour.
 *
 * @since NEXT_VERSION
 * @param {unknown} value Raw `force_tool_choice` value from KV.
 * @return {boolean} True if forced tool choice may be sent.
 */
export function sanitiseForceToolChoice( value: unknown ): boolean {
	return value === undefined || value === true;
}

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
 * Normalise a KV `tool_choice_models` value: only an array of non-empty strings
 * is accepted, anything else gives the compiled default.
 *
 * @since NEXT_VERSION
 * @param {unknown} value Raw `tool_choice_models` value from KV.
 * @return {string[]} Allowed model ids (a new array).
 */
export function sanitiseToolChoiceModels( value: unknown ): string[] {
	if ( ! Array.isArray( value ) ) {
		return [ ...DEFAULT_TOOL_CHOICE_MODELS ];
	}
	return value.filter(
		( m ): m is string => typeof m === 'string' && m !== ''
	);
}

/**
 * Load model config from USAGE_KV (`config:models`).
 * Falls back to compiled defaults if the key is absent or unparseable, except
 * that forced tool choice is then switched off: an entry that cannot be read
 * may be a kill switch someone mistyped, so it fails closed. An absent key
 * leaves forced tool choice on.
 * `tier_models`, `model_token_weight`, `enabled_providers`,
 * `force_tool_choice` and `tool_choice_models` can each be overridden
 * independently.
 *
 * @param {Env} env Worker environment bindings.
 * @return {Promise<ResolvedModelConfig>} Resolved model config.
 */
async function getModelConfig( env: Env ): Promise< ResolvedModelConfig > {
	let forceToolChoice = true;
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
				forceToolChoice: sanitiseForceToolChoice(
					parsed.force_tool_choice
				),
				strictTools: sanitiseStrictTools( parsed.strict_tools ),
				toolChoiceModels: sanitiseToolChoiceModels(
					parsed.tool_choice_models
				),
			};
		}
	} catch {
		// Corrupt or unreadable KV entry: fall through to defaults, but never leave
		// forced tool choice on, since the entry may be a kill switch with a typo.
		forceToolChoice = false;
		strictTools = false;
	}
	return {
		tierModels: DEFAULT_TIER_MODELS,
		tokenWeights: DEFAULT_MODEL_TOKEN_WEIGHT,
		enabledProviders: sanitiseEnabledProviders( undefined ),
		forceToolChoice,
		strictTools,
		toolChoiceModels: [ ...DEFAULT_TOOL_CHOICE_MODELS ],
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
 * Copy of the request with `tool_choice` set only when it is allowed.
 *
 * Allowed means: the request asked for exactly `'any'`, it carries tools, the
 * `force_tool_choice` switch is on (the default) and the served model is on the
 * allow-list. In every other case the field is removed, so a client cannot
 * force a tool on a model that was never checked for it. The input is not
 * changed.
 *
 * @since NEXT_VERSION
 * @param {ProxyRequest}        body  Request about to go upstream.
 * @param {ResolvedModelConfig} cfg   Resolved model config.
 * @param {string}              model Model that serves the request.
 * @return {ProxyRequest} Request with `tool_choice` decided.
 */
export function withToolChoice(
	body: ProxyRequest,
	cfg: ResolvedModelConfig,
	model: string
): ProxyRequest {
	const { tool_choice: requested, ...rest } = body;
	const allowed =
		requested === 'any' &&
		cfg.forceToolChoice &&
		Array.isArray( body.tools ) &&
		body.tools.length > 0 &&
		cfg.toolChoiceModels.includes( model );
	return allowed ? { ...rest, tool_choice: 'any' } : rest;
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
 * Issue a fresh tier-sync secret for a Bearer-authenticated site.
 *
 * Idempotent on the WP side — each call hands back a new secret and the WP
 * plugin simply overwrites its stored value. Used by sites registered before
 * the tier-sync handshake existed (backfill) and as a manual rotation path.
 *
 * @param {Request} request Incoming Worker request.
 * @param {Env}     env     Worker environment bindings.
 * @return {Promise<Response>} JSON response with new secret or error.
 */
async function handleRotateSecret(
	request: Request,
	env: Env
): Promise< Response > {
	const auth = await authenticateRequest( request, env );
	if ( ! auth.authenticated || ! auth.site_token || ! auth.record ) {
		return jsonResponse( { error: 'Unauthorised' }, 401 );
	}

	const newSecret = generateToken();
	const updated: SiteRecord = {
		...auth.record,
		tier_sync_secret: newSecret,
	};
	await env.USAGE_KV.put(
		`site:${ auth.site_token }`,
		JSON.stringify( updated )
	);

	return jsonResponse( {
		tier_sync_secret: newSecret,
		tier: updated.tier,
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
 * Read-only — unlike /rotate-secret this never mutates the SiteRecord, so
 * it is safe for the plugin to call on every credit-limit cache miss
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

	const secret = auth.record.tier_sync_secret;
	if ( ! secret ) {
		return {
			authenticated: false,
			error: 'No dev secret — rotate the site secret first via /rotate-secret',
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
 * Zero out this month's credit counter for the authenticated site. The put
 * carries no metadata, so the same single write also clears this month's
 * per-feature breakdown.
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

	await setUsageTotal( env, auth.site_token, 0 );

	return jsonResponse( { ok: true, usage: 0 } );
}

/**
 * Set this month's credit counter to an explicit value for the authenticated site.
 * Pass the tier's monthly limit (free=100, pro_managed=500) to simulate a
 * fully-exhausted quota.
 *
 * Clears this month's per-feature breakdown in the same write (the put carries
 * no metadata), because a breakdown cannot match an arbitrary total.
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

	await setUsageTotal( env, auth.site_token, body.usage );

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
			markEmptyAnswer( prep, normalized, metric );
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

	const limits = getBackgroundLimits();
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

	const body = JSON.parse( bodyText ) as ProxyRequest;
	metric.surface = normaliseSurface( body.surface );
	if ( ! body.feature || ! VALID_FEATURES.includes( body.feature ) ) {
		return jsonResponse(
			{ error: 'Missing or invalid feature — must be one of: chat, generator, seo, images' },
			400
		);
	}
	const { feature } = body;
	metric.feature = feature;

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
	// A request that carries tools never takes a feature's own model: the models
	// chosen that way (Claude Sonnet 5.5) refuse a forced tool choice and expect
	// their thinking blocks back, which this Worker does not keep.
	const modelFeature = body.tools && body.tools.length > 0 ? undefined : feature;
	// The lane names no model, so the plan's default answers: never a dearer one.
	const route = resolveChatRoute(
		provider,
		effectiveTier,
		cfg,
		background ? undefined : model,
		modelFeature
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
		background ? limits.maxTokens : Infinity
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

	// Decide the forced tool choice once, here, where the config and the served
	// model are both known. The request builders only map this field, so they can
	// never forward one the plugin sent while the switch is off.
	upstreamBody = withToolChoice( upstreamBody, cfg, route.model );
	upstreamBody = withStrictTools( upstreamBody, cfg );

	// The gate is last: nothing after it can fail, and nothing before it marks
	// anything in flight. The month is read here, once, and travels with the call.
	let mark: BackgroundMark | undefined;
	if ( background ) {
		const month = getCurrentMonth();
		const runId = body.run_id as string;
		const counter = counterFor( requireCounterEnv( env ), siteToken );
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
			gate = await counter.backgroundOpen( month, runId, limits );
		}
		// Pool figures, never the interactive allowance, on every lane row.
		metric.creditsUsedAfter = Math.ceil( gate.poolUsed );
		metric.creditLimit = limits.monthlyCredits;
		if ( ! gate.ok ) {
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
		const counter = counterFor( requireCounterEnv( env ), prep.siteToken );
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
		( prep.feature === 'generator' || prep.feature === 'seo' ) &&
		normalized.content.trim() === '' &&
		( normalized.tool_calls?.length ?? 0 ) === 0
	);
}

/**
 * Record why a call answered with no text, so the next occurrence names its
 * cause (`max_tokens`, `refusal`, ...). Credits stay at 0. Logs identifiers and
 * counts only, never the prompt or the reply.
 *
 * @since NEXT_VERSION
 * @param {PreparedChat}       prep       Prepared call.
 * @param {NormalizedResponse} normalized Normalised upstream reply.
 * @param {ChatMetric}         metric     Metric to fill.
 * @return {void}
 */
function markEmptyAnswer(
	prep: PreparedChat,
	normalized: NormalizedResponse,
	metric: ChatMetric
): void {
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
}

/**
 * Bill a finished (or cancelled) upstream call and build the response body.
 * The single billing path for both JSON and streamed replies, so a completed
 * stream is charged exactly what the same JSON request would be.
 *
 * The rate-limit read happened before the call and the write happens here. On
 * the Durable Object counter the write is atomic and the charge is worked out
 * from the stored total, so concurrent calls neither lose an increment nor
 * share a stale starting total. Calls already in flight when the limit is
 * reached still finish and are charged (#665).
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

	// Starting point from the rate-limit check. Final on the KV path; the
	// Durable Object path replaces both figures with its own atomic ones.
	const previousRawTotal = rateLimitCheck.used;
	let creditsCharged = chargedCredits( previousRawTotal, rawContribution );
	let totalAfter = previousRawTotal + rawContribution;

	metric.inputTokens = normalized.usage.input_tokens;
	metric.outputTokens = normalized.usage.output_tokens;
	metric.cacheReadTokens = normalized.usage.cache_read_input_tokens ?? 0;
	metric.cacheWriteTokens = normalized.usage.cache_creation_input_tokens ?? 0;
	metric.toolCalls = normalized.tool_calls?.length ?? 0;

	// The provider has already answered (and been paid), so a failed usage
	// write must not turn the reply into a 500. On the KV path the expected
	// cause is hitting the Workers Free plan's daily KV write limit. On the
	// Durable Object path a failed charge (DO unavailable, reset, etc.) also
	// lands here: the call is left unrecorded and logged as usage_write_failed,
	// though it does not stem from a KV write-limit (#1121). Not retried, so
	// the KV op budget is unchanged. Logs the error name only: a message can
	// carry key or payload detail.
	let usageSaved = true;
	try {
		if ( prep.background ) {
			// The lane charges its own pool in the month the gate read and never
			// touches the interactive allowance.
			const { month, run, token } = prep.background;
			( { creditsCharged, total: totalAfter } = await counterFor(
				requireCounterEnv( env ),
				siteToken
			).backgroundCharge( month, run, token, rawContribution ) );
		} else {
			( { creditsCharged, total: totalAfter } = await recordUsage(
				siteToken,
				rawContribution,
				previousRawTotal,
				env,
				{ feature, isAction: countsAsAction( feature, body.messages ) }
			) );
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
	// read: at a UTC month boundary updateUsage() may charge the new month,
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
	if ( env.USAGE_COUNTER === undefined ) {
		return jsonResponse(
			{
				error: 'Background requests are not available right now',
				code: 'background_unavailable',
			},
			503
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
				recordOnce( o.code === 'upstream_stream' ? 503 : 500 );
				return { kind: 'error' };
			}
			// A cancelled stream is not checked: a Stop before any text is billed by
			// tokens by design.
			if ( o.kind === 'complete' && isEmptyTextAnswer( prep, o.final ) ) {
				markEmptyAnswer( prep, o.final, metric );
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
		.catch( ( error: unknown ): Settlement => {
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
	// Stored (and read here) as a float, not a rounded integer — see updateUsage()'s
	// comment. `used` is the precise raw running total, reused by handleChatProxy()'s
	// delta-of-cumulative-ceiling billing so it doesn't need a second KV read.
	const used = usesCounter( env )
		? await counterFor( env, siteToken ).read( siteToken, month )
		: parseFloat(
				( await env.USAGE_KV.get( usageKey( siteToken, month ) ) ) ?? '0'
		  );
	return { allowed: used < limit, used, limit, month };
}

/**
 * Set this month's total for a site on the active backend, clearing the breakdown.
 *
 * @since NEXT_VERSION
 * @param {Env}    env       Worker environment.
 * @param {string} siteToken Authenticated site token.
 * @param {number} total     Raw running total.
 * @return {Promise<void>}
 */
async function setUsageTotal(
	env: Env,
	siteToken: string,
	total: number
): Promise< void > {
	const month = getCurrentMonth();
	if ( usesCounter( env ) ) {
		await counterFor( env, siteToken ).setTotal( month, total );
		return;
	}
	await env.USAGE_KV.put( usageKey( siteToken, month ), String( total ), {
		expiration: usageExpiration( month ),
	} );
}

/**
 * Record one billed call on whichever backend is active and say what it cost.
 *
 * @since NEXT_VERSION
 * @param {string} siteToken        Authenticated site token.
 * @param {number} raw              Raw credit units to add.
 * @param {number} previousRawTotal Running total read by the rate-limit check (KV path only).
 * @param {Env}    env              Worker environment.
 * @param {Omit<UsageCharge, 'creditsCharged'>} charge Feature and action flag.
 * @return {Promise<{creditsCharged: number, total: number}>} Whole credits charged and the raw total after.
 */
async function recordUsage(
	siteToken: string,
	raw: number,
	previousRawTotal: number,
	env: Env,
	charge: Omit< UsageCharge, 'creditsCharged' >
): Promise< { creditsCharged: number; total: number } > {
	if ( usesCounter( env ) ) {
		// previousTotal from charge() is not used — only the post-charge figures flow back.
		const { creditsCharged, total } = await counterFor(
			env,
			siteToken
		).charge( siteToken, getCurrentMonth(), raw, charge );
		return { creditsCharged, total };
	}
	const creditsCharged = chargedCredits( previousRawTotal, raw );
	await updateUsage( siteToken, raw, env, { ...charge, creditsCharged } );
	return { creditsCharged, total: previousRawTotal + raw };
}

async function updateUsage(
	siteToken: string,
	credits: number,
	env: Env,
	charge: UsageCharge
): Promise< void > {
	// One month for both the key and its expiry, so a call straddling midnight UTC
	// on the 1st cannot write a key with another month's expiry.
	const month = getCurrentMonth();
	const key = usageKey( siteToken, month );
	// Stored as a float (raw weighted-token-credit units), not a rounded integer.
	// handleChatProxy() bills each call only the delta between consecutive whole-credit
	// roundings of this running total (see #927), so the total itself must stay
	// unrounded, or fractional remainders would be wastefully rounded away on every
	// call instead of carrying forward to the next one.
	//
	// KV does not support atomic increments, so concurrent requests perform a
	// non-atomic read-modify-write and can lose an increment under burst load.
	// This is the fallback path: with the USAGE_COUNTER binding on, recordUsage()
	// uses the Durable Object counter instead (#665, #1121).
	// The #860 breakdown rides in this key's metadata and shares the same race;
	// it is display-only.
	//
	// The value stays a bare float string, so checkRateLimit() and older Worker
	// versions (deploy overlap, rollback) read it unchanged; the breakdown costs
	// no extra KV read or write. getWithMetadata() is one read, like get().
	const { value, metadata } = await env.USAGE_KV.getWithMetadata( key );
	const current = parseFloat( value ?? '0' );
	await env.USAGE_KV.put( key, String( current + credits ), {
		expiration: usageExpiration( month ),
		metadata: addToBreakdown( parseUsageMetadata( metadata ), charge ),
	} );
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
 * Order: the feature default when the Worker chooses that feature's model
 * (WORKER_CHOOSES_MODEL), then a requested model on the tier allow-list, then
 * the feature default for the provider that serves the request, then the tier
 * default.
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
	if (
		featureDefault &&
		feature &&
		WORKER_CHOOSES_MODEL.includes( feature )
	) {
		return featureDefault;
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
