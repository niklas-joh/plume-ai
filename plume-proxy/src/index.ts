// src/index.ts

import {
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
	buildClaudeParams,
	callClaude,
	isRegionRefusal,
	upstreamErrorType,
} from './providers';
import { isKeepableToolList, keepSwitchOn, noteToolList } from './toolListKeeper';
import {
	EMPTY_ANSWER_TEXT,
	INTERNAL_ERROR_TEXT,
	PROVIDER_UNAVAILABLE_TEXT,
	REGION_UNSUPPORTED_TEXT,
	callClaudeStream,
	encodeSse,
	type StreamOutcome,
	type UpstreamStream,
	type WireEvent,
} from './streaming';
import { authenticateRequest, generateToken, putSiteRecord } from './auth';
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
import {
	makePicture,
	parsePicture,
	PICTURE_MAX_BODY_BYTES,
	PICTURE_MODEL,
	PICTURE_PROVIDER,
	type PictureRequest,
} from './pictures';
import {
	CUTOUT_MAX_BYTES,
	CUTOUT_MODEL,
	CUTOUT_PROVIDER,
	isPhoto,
	removeBackground,
} from './cutout';
import type { CutoutPlace, PicturePlace } from './registrationQuota';
import { sha256Hex, verifyHmac } from './signature';
import { isHostBlocked, readSharedConfig } from './blocklist';
import { jsonResponse } from './http';
import { refusal, type BackgroundCode } from './errors';
import { allowed } from './rateLimit';
import { readTierSyncSecret, tierSecretKey } from './tierSync';
import {
	rawCreditsFor,
	getCreditLimit,
	MONTHLY_CREDIT_LIMITS,
	chargedCredits,
	getBackgroundLimits,
	type BackgroundLimits,
	FLAT_FEATURE_CREDITS,
	BATCH_CREDIT_FACTOR,
	estimatedCreditUnits,
	PICTURE_CREDITS,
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
	readBytesLimited,
	unavailable,
} from './background';
import {
	CHAT_FEATURES,
	countsAsAction,
	handleUsageBreakdown,
	monthKeyFor,
} from './usageBreakdown';
import { counterFor } from './usageStore';
import { HOLD_LAPSE_MS, type UnchargedHold } from './usageCounter';

// The Durable Object class must be exported from the entry module (#1121).
export { UsageCounter } from './usageCounter';
export { RegistrationQuota } from './registrationQuota';
export { LicenceReconcileQueue } from './freemius/reconcileQueue';
export { ToolListKeeper } from './toolListKeeper';

const MAX_BODY_BYTES = 1_048_576; // 1 MB

/**
 * The provider behind managed credits. GET /v1/config reports it as the only
 * enabled provider. Released plugins read a missing `enabled_providers` as every
 * provider being served, so the field stays.
 *
 * @since NEXT_VERSION
 */
const MANAGED_PROVIDER: Provider = 'claude';

/**
 * Providers that released plugins before 2.1.0 can still ask for. Nothing serves
 * them, so the request is refused with a message that says what to do.
 */
const RETIRED_PROVIDERS: readonly string[] = [ 'openai', 'gemini' ];

/** Error code of the refusal a RETIRED_PROVIDERS request gets. */
const PLUGIN_UPDATE_CODE = 'plugin_update_required';

/**
 * What the person is told when a request has to wait for those already running.
 * The plugin shows this text as it is.
 */
const CREDITS_BUSY_TEXT =
	'Other requests from this site are still running, so this one has to wait. Please try again in a few minutes. This request was not charged.';

/**
 * Shown as it is by the plugin versions that reach it, so it has to read well on
 * its own.
 */
const PLUGIN_UPDATE_TEXT =
	'Plume credits run on Claude. Please update the Plume AI plugin to the latest version, or choose Claude as your AI provider in its settings, then try again.';

// Haiku 4.5 and Sonnet 4.6 stay on the Pro chat list so a saved choice keeps
// working. The one-shot SEO and Images features run on Claude Haiku 5.5 and the
// Generator on Claude Sonnet 5.5 (providers.ts) through FEATURE_DEFAULT_MODELS; chat has its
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
};

// Model used when a request names no model (the plugin's "Plugin default" choice).
// An explicit map rather than allowed[0], so reordering a tier's allow-list can
// never silently change the default (and the price) of a request. GET /v1/config
// reports it as `default_models`, which released plugins read.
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
};

// Model used when a request names no model, for features that should not follow
// the chat default. SEO, Images and the Generator are billed a flat credit
// whatever model answers, so the model does not change what is charged. Images
// is the short image description, not a picture. Compiled only
// (not overridable through KV). It deliberately bypasses the chat allow-list,
// so these models stay out of the chat dropdown. If a model here is retired, the feature needs a
// deploy.
export const FEATURE_DEFAULT_MODELS: Partial<
	Record< ProxyRequest[ 'feature' ], Partial< Record< Provider, string > > >
> = {
	seo: { claude: CLAUDE_HAIKU_5_5 },
	generator: { claude: CLAUDE_SONNET_5_5 },
	images: { claude: CLAUDE_HAIKU_5_5 },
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
	// Answers chat (billed by token) and flat-fee SEO and Images (weight unused). Its price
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
 * Turn the stored `config:models` text into the resolved config. Throws on a
 * value that is not a JSON object.
 *
 * @param {string|null} raw Stored text, or null when the key is absent.
 * @return {ResolvedModelConfig} Resolved model config.
 */
function parseModelConfig( raw: string | null ): ResolvedModelConfig {
	if ( ! raw ) {
		return {
			tierModels: DEFAULT_TIER_MODELS,
			tokenWeights: DEFAULT_MODEL_TOKEN_WEIGHT,
			strictTools: true,
			keepToolsReady: true,
			pictures: true,
			cutouts: true,
		};
	}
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
		strictTools: sanitiseStrictTools( parsed.strict_tools ),
		// On by default, and off for any value but `true`, like strict_tools.
		keepToolsReady: keepSwitchOn( parsed.keep_tools_ready ),
		pictures: keepSwitchOn( parsed.pictures ),
		cutouts: keepSwitchOn( parsed.cutouts ),
	};
}

/**
 * Load model config from USAGE_KV (`config:models`), about 60 seconds behind
 * an edit (see readSharedConfig()). Do not change the returned object: it is
 * shared between requests.
 *
 * Falls back to compiled defaults if the key is absent or unparseable, except
 * that the kill switches in it are then off: an entry that cannot be
 * read may be a kill switch someone mistyped, so it fails closed. An absent key
 * leaves them on.
 * `tier_models`, `model_token_weight`, `strict_tools`, `keep_tools_ready`,
 * `pictures` and `cutouts` can each be overridden independently. Any other key is ignored.
 *
 * @param {Env} env Worker environment bindings.
 * @return {Promise<ResolvedModelConfig>} Resolved model config.
 */
async function getModelConfig( env: Env ): Promise< ResolvedModelConfig > {
	try {
		return await readSharedConfig(
			env.USAGE_KV,
			'config:models',
			parseModelConfig
		);
	} catch {
		// Corrupt or unreadable KV entry: fall back to defaults, but never leave
		// strict tool definitions on, since the entry may be a kill switch with a typo.
		return {
			tierModels: DEFAULT_TIER_MODELS,
			tokenWeights: DEFAULT_MODEL_TOKEN_WEIGHT,
			strictTools: false,
			keepToolsReady: false,
			pictures: false,
			cutouts: false,
		};
	}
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

/** One address the Worker answers. */
interface Route {
	/** The only method served. Left out where the handler checks it itself. */
	method?: 'GET' | 'POST';
	/** Answers 404 unless DEV_ENDPOINTS_ENABLED is set (it is not in production). */
	devOnly?: true;
	handle: (
		request: Request,
		env: Env,
		ctx: ExecutionContext
	) => Promise< Response >;
}

const ROUTES: ReadonlyMap< string, Route > = new Map< string, Route >( [
	[ '/activation-challenge', { handle: handleActivationChallenge } ],
	[ '/register', { method: 'POST', handle: handleRegistration } ],
	[ '/webhooks/freemius', { handle: handleFreemiusWebhook } ],
	[ '/v1/licence/link', { method: 'POST', handle: handleLicenceLink } ],
	[ '/rotate-secret', { method: 'POST', handle: handleRotateSecret } ],
	// Dev endpoints for the devtools plugin. They require a Bearer token and an
	// HMAC-signed timestamp using the per-site tier_sync_secret.
	[ '/dev/set-tier', { method: 'POST', devOnly: true, handle: handleDevSetTier } ],
	[ '/dev/reset-usage', { method: 'POST', devOnly: true, handle: handleDevResetUsage } ],
	[ '/dev/set-usage', { method: 'POST', devOnly: true, handle: handleDevSetUsage } ],
	[ '/v1/chat', { method: 'POST', handle: handleChatProxy } ],
	// The background lane: the address is the flag (see background.ts). An
	// older Worker has no such route and answers 404, which spends nothing.
	[
		'/v1/chat/background',
		{
			method: 'POST',
			handle: ( request, env, ctx ) =>
				handleChatProxy( request, env, ctx, 'background' ),
		},
	],
	// Background batch jobs (see backgroundJobs.ts): submit with POST, collect
	// with GET on the job's own address. An older Worker answers 404 here, which
	// spends nothing.
	[
		'/v1/chat/background/jobs',
		{
			method: 'POST',
			handle: ( request, env, ctx ) =>
				handleChatProxy( request, env, ctx, 'background_job' ),
		},
	],
	[ '/v1/images', { method: 'POST', handle: handlePicture } ],
	[ '/v1/images/background', { method: 'POST', handle: handleCutout } ],
	[ '/v1/events', { method: 'POST', handle: handleEvents } ],
	[ '/v1/config', { method: 'GET', handle: handleConfig } ],
	[ '/v1/usage-breakdown', { method: 'GET', handle: handleUsageBreakdown } ],
] );

/** The one address with a variable part: a background batch job's id. */
const JOB_PATH = /^\/v1\/chat\/background\/jobs\/([^/]{1,64})$/;

/**
 * Find the route that serves a path.
 *
 * @param {string} pathname Request path.
 * @return {Route|undefined} The route, or undefined when there is none.
 */
function routeFor( pathname: string ): Route | undefined {
	const route = ROUTES.get( pathname );
	if ( route ) {
		return route;
	}
	const job = JOB_PATH.exec( pathname );
	return job
		? {
				method: 'GET',
				handle: ( request, env ) => handleJobPoll( request, env, job[ 1 ] ),
		  }
		: undefined;
}

export default {
	async fetch(
		request: Request,
		env: Env,
		ctx: ExecutionContext
	): Promise< Response > {
		const route = routeFor( new URL( request.url ).pathname );
		if ( ! route || ( route.devOnly && ! env.DEV_ENDPOINTS_ENABLED ) ) {
			return jsonResponse( { error: 'Not found' }, 404 );
		}
		if ( route.method && request.method !== route.method ) {
			return jsonResponse( { error: 'Method not allowed' }, 405 );
		}
		return route.handle( request, env, ctx );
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
 * managed model catalogue for that tier:
 *
 * - `default_models`: model used when a chat names none, keyed by provider.
 * - `enabled_providers`: the provider behind managed credits, Claude.
 * - `models`: allow-list, keyed by provider.
 * - `prices`: credits per fixed price call; `generator_batch` is a batch job.
 * - `limits`: the largest request each fixed price feature accepts.
 * - `pictures`: whether this site may ask `POST /v1/images` for a picture.
 *
 * All six are null for the unmetered pro_byok tier, which never uses the proxy.
 * The plugin ships a copy of these answers that a test writes (see README.md,
 * "GET /v1/config"): a field may be added, never removed, renamed or retyped.
 *
 * `streaming: true` tells the plugin this Worker understands `stream: true` on
 * /v1/chat, so it never sends the flag to an older Worker (spec §5.2). It is on
 * both shapes to keep one stable response; BYOK is still refused by /v1/chat.
 *
 * Read-only: this never mutates the SiteRecord, so it is safe for the plugin to call
 * whenever its remembered answer has expired.
 *
 * @param {Request} request Incoming Worker request.
 * @param {Env}     env     Worker environment bindings.
 * @return {Promise<Response>} JSON response with this plan's config, or an auth error.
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
			prices: null,
			limits: null,
			pictures: null,
			streaming: true,
			background: await backgroundConfigBlock( env, auth.tier ),
		} );
	}

	const cfg = await getModelConfig( env );
	const allowed = getAllowedModels(
		MANAGED_PROVIDER,
		auth.tier,
		cfg.tierModels
	);
	return jsonResponse( {
		credit_limit: getCreditLimit( auth.tier ),
		tier: auth.tier,
		default_models: getDefaultModels( auth.tier, cfg ),
		// Always sent: released plugins read a missing list as all three being on.
		enabled_providers: [ MANAGED_PROVIDER ],
		// A KV override that is not a list, or an empty list, is left out rather than passed on.
		models:
			Array.isArray( allowed ) && allowed.length > 0
				? { [ MANAGED_PROVIDER ]: allowed }
				: {},
		prices: {
			generator: FLAT_FEATURE_CREDITS.generator,
			generator_batch: Math.ceil(
				FLAT_FEATURE_CREDITS.generator * BATCH_CREDIT_FACTOR
			),
			seo: FLAT_FEATURE_CREDITS.seo,
			images: FLAT_FEATURE_CREDITS.images,
			picture: PICTURE_CREDITS,
		},
		limits: getFlatLimits(),
		pictures: picturesOn( env, cfg, auth.site_url ),
		streaming: true,
		background: await backgroundConfigBlock( env, auth.tier ),
	} );
}

/**
 * `FLAT_LIMITS` in the field names `GET /v1/config` uses.
 *
 * @since NEXT_VERSION
 * @return {Record<string, {user_bytes: number, system_bytes: number, max_tokens: number}>} Limits per fixed price feature.
 */
function getFlatLimits() {
	return Object.fromEntries(
		Object.entries( FLAT_LIMITS ).map(
			( [ feature, { userBytes, systemBytes, maxTokens } ] ) => [
				feature,
				{
					user_bytes: userBytes,
					system_bytes: systemBytes,
					max_tokens: maxTokens,
				},
			]
		)
	);
}

/**
 * Resolve the model a chat would use when it names none.
 *
 * Never throws: when the model cannot be resolved (only possible when a KV
 * override empties Claude's allow-list, which the chat path answers with a 400)
 * it is left out rather than failing the whole config response.
 *
 * @param {ProxyTier}           tier Resolved proxy tier.
 * @param {ResolvedModelConfig} cfg  Resolved model config.
 * @return {Partial<Record<Provider, string>>} Default model id, keyed by provider.
 */
function getDefaultModels(
	tier: ProxyTier,
	cfg: ResolvedModelConfig
): Partial< Record< Provider, string > > {
	try {
		return {
			[ MANAGED_PROVIDER ]: getModelForTier(
				MANAGED_PROVIDER,
				tier,
				cfg.tierModels
			),
		};
	} catch {
		// See the never-throws contract above.
		return {};
	}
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
 * Whether a registered site may use the dev routes: its host is one of
 * DEV_ENDPOINTS_SITES or a subdomain of one. No list means no site.
 *
 * @since NEXT_VERSION
 * @param {Env}    env     Worker environment bindings.
 * @param {string} siteUrl Address held in the site's record, checked at registration.
 * @return {boolean} True when the site is listed.
 */
function isDevSite( env: Env, siteUrl: string ): boolean {
	const listed = ( env.DEV_ENDPOINTS_SITES ?? '' )
		.split( ',' )
		.map( ( entry ) => entry.trim().toLowerCase() )
		.filter( Boolean );
	// The blocklist's matcher: exact host or a subdomain of an entry.
	return isHostBlocked( listed, siteUrl );
}

/**
 * Verify a dev endpoint request: Bearer token + HMAC-signed timestamp.
 *
 * Two-factor check, then the site must be one the environment lists:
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

	if ( ! isDevSite( env, auth.record.site_url ) ) {
		return {
			authenticated: false,
			error: 'This site may not change its plan or usage here',
			status: 403,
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
	await putSiteRecord( env, auth.site_token, updated );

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
	/** Token of the credits set aside for an interactive call (`reserve()`). */
	reservation?: string;
	body: ProxyRequest;
	feature: ProxyRequest[ 'feature' ];
	siteToken: string;
	rateLimitCheck: RateLimitCheck;
	cfg: ResolvedModelConfig;
	/** Model that serves the request; reported back to the client and used for billing. */
	model: string;
	clampedMaxTokens: number;
	upstreamBody: ProxyRequest;
	/** A streamed call stores its tool list for an hour and reports it to ToolListKeeper. */
	keepTools: boolean;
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
					model: prep.model,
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
			if ( prep.keepTools ) {
				// The open stream has stored the list, so the keeper can take over.
				ctx.waitUntil(
					noteToolList(
						env,
						`${ prep.model } ${ JSON.stringify( prep.upstreamBody.tools ) }`,
						() => buildClaudeParams( prep.upstreamBody, prep.model, 0, true, true )
					)
				);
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
			normalized = await callClaude(
				prep.upstreamBody,
				prep.model,
				prep.clampedMaxTokens,
				env
			);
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
				response: refusal( 502, EMPTY_ANSWER_CODE, EMPTY_ANSWER_TEXT ),
				deferredMetric: false,
			};
		}

		const responseData = await settleCharge( prep, normalized, metric, env );
		return { response: jsonResponse( responseData ), deferredMetric: false };
	} catch ( error ) {
		if ( marked ) {
			await releaseBackground( env, marked );
			await releaseReservation( env, marked );
			await releaseHold( env, marked.siteToken, marked.hold );
		}
		return {
			response: chatErrorResponse( error, metric ),
			deferredMetric: false,
		};
	}
}

/**
 * Read the body within the lane's size limit, or refuse it.
 *
 * @since NEXT_VERSION
 * @param {Request}          request  Incoming request.
 * @param {BackgroundLimits} [limits] The background lane's limits; unset on a direct call.
 * @return {Promise<{text: string, bytes: number}|Response>} The body and its size, or the refusal.
 */
async function readChatBody(
	request: Request,
	limits?: BackgroundLimits
): Promise< { text: string; bytes: number } | Response > {
	const maxBodyBytes = limits?.maxBodyBytes ?? MAX_BODY_BYTES;
	const rawLength = request.headers.get( 'Content-Length' );
	// A header that is not a plain count cannot be trusted to bound the read, so
	// the lane refuses it instead of treating it as 0.
	if ( limits && rawLength !== null && ! /^\d{1,12}$/.test( rawLength.trim() ) ) {
		return refusal( 400, 'invalid_content_length', 'Invalid Content-Length' );
	}
	const contentLength = Number( rawLength ?? 0 );
	if ( contentLength > maxBodyBytes ) {
		return refusal( 413, 'request_too_large', 'Request too large' );
	}

	// The lane reads through a counter that stops at the limit, because a
	// chunked body has no Content-Length and `text()` would buffer all of it.
	const bodyText = limits
		? await readBodyLimited( request, maxBodyBytes )
		: await request.text();
	// TextDecoder may replace invalid bytes with U+FFFD, expanding the byte count beyond the
	// limit that readBodyLimited() already enforced; the re-encode catches that edge case.
	const bytes =
		bodyText === null ? 0 : new TextEncoder().encode( bodyText ).length;
	if ( bodyText === null || bytes > maxBodyBytes ) {
		return refusal( 413, 'request_too_large', 'Request too large' );
	}
	return { text: bodyText, bytes };
}

/**
 * Whether chat content carries an image, a document or anything else with a
 * `source`. The size of a request is what its cost is estimated from, and an
 * attachment's size does not say what it costs. Chat sends none.
 *
 * @since NEXT_VERSION
 * @param {unknown} content Messages, a block, or a block's own content.
 * @return {boolean} True when an attachment is found.
 */
function hasAttachment( content: unknown ): boolean {
	if ( Array.isArray( content ) ) {
		return content.some( hasAttachment );
	}
	if ( typeof content !== 'object' || content === null ) {
		return false;
	}
	const block = content as { source?: unknown; content?: unknown };
	return block.source !== undefined || hasAttachment( block.content );
}

/**
 * Check the provider, the plan and the feature, noting what was asked for on the
 * metric. Nothing is read, held or charged here.
 *
 * @since NEXT_VERSION
 * @param {ProxyRequest} parsed Request as sent.
 * @param {SiteTier}     tier   The site's plan.
 * @param {ChatMetric}   metric Metric filled in as the checks pass.
 * @return {Response|null} The refusal, or null to carry on.
 */
function refuseRequest(
	parsed: ProxyRequest,
	tier: SiteTier,
	metric: ChatMetric
): Response | null {
	metric.surface = normaliseSurface( parsed.surface );
	const provider: string = parsed.provider ?? MANAGED_PROVIDER;
	const retired = RETIRED_PROVIDERS.includes( provider );
	if ( provider !== MANAGED_PROVIDER && ! retired ) {
		return refusal( 400, 'unknown_provider', 'Unknown provider' );
	}
	metric.provider = provider;
	metric.requestedProvider = provider;

	// BYOK sites call Anthropic directly via ClaudeProvider and must never reach here.
	if ( tier === 'pro_byok' ) {
		return refusal( 403, 'direct_key_only', 'BYOK tier must call Anthropic directly' );
	}

	// Before the rate limit, so nothing is read, held, sent or charged, and before
	// the feature check, because plugins before 1.11.0 send no feature.
	if ( retired ) {
		metric.errorCode = PLUGIN_UPDATE_CODE;
		return refusal( 400, PLUGIN_UPDATE_CODE, PLUGIN_UPDATE_TEXT );
	}

	if ( ! parsed.feature || ! CHAT_FEATURES.includes( parsed.feature ) ) {
		return refusal(
			400,
			'invalid_feature',
			'Missing or invalid feature — must be one of: chat, generator, seo, images'
		);
	}
	metric.feature = parsed.feature;

	// The other features are rebuilt by limitFlatRequest(), which keeps only what
	// they send.
	if ( parsed.feature === 'chat' && hasAttachment( parsed.messages ) ) {
		metric.errorCode = 'unsupported_content';
		return refusal(
			400,
			'unsupported_content',
			'This kind of attachment is not supported.'
		);
	}
	return null;
}

/**
 * Admit a direct call against the monthly allowance and set its estimated cost
 * aside until it ends. The background lane never comes here: it has its own pool
 * and `openBackgroundGate()`.
 *
 * @since NEXT_VERSION
 * @param {string}     siteToken Authenticated site token.
 * @param {ProxyTier}  tier      The site's plan.
 * @param {number}     units     Estimated credit units of the call.
 * @param {Env}        env       Worker environment.
 * @param {ChatMetric} metric    Metric receiving the allowance figures.
 * @return {Promise<{rateLimitCheck: RateLimitCheck, reservation?: string}|Response>} The read and the hold, or the refusal.
 */
async function admitInteractive(
	siteToken: string,
	tier: ProxyTier,
	units: number,
	env: Env,
	metric: ChatMetric
): Promise<
	{ rateLimitCheck: RateLimitCheck; reservation?: string } | Response
> {
	const limit = MONTHLY_CREDIT_LIMITS[ tier ];
	const month = getCurrentMonth();
	// Stored (and read here) as a float, not a rounded integer: each call is billed
	// the difference between the whole-credit roundings either side of it (#927).
	const answer = await counterFor( env, siteToken ).reserve(
		siteToken,
		month,
		units,
		limit
	);
	metric.creditsUsedAfter = Math.ceil( answer.used );
	metric.creditLimit = limit;
	if ( answer.ok ) {
		return {
			rateLimitCheck: { used: answer.used, limit, month },
			reservation: answer.token,
		};
	}
	if ( ! answer.reached ) {
		// 403, as in takeHold(): a 429 is worded by the plugin as the monthly
		// credit limit, and credits are left.
		metric.errorCode = UNCHARGED_BUSY_CODE;
		return refusal( 403, UNCHARGED_BUSY_CODE, CREDITS_BUSY_TEXT );
	}
	return refusal( 429, 'rate_limit_exceeded', 'Rate limit exceeded', {
		// used is the raw (unrounded) running total internally; round up
		// for display so this doesn't surface a fractional credit count.
		used: Math.ceil( answer.used ),
		limit,
		// The month `used` belongs to, so the plugin can store it as the
		// site-wide figure without guessing (#1107).
		credits_month: month,
	} );
}

/**
 * Set a seo or generator call's fee aside, or refuse the call when too many fees
 * have gone uncharged. A batch job never comes here: it has its own limit
 * (`BATCH_UNCHARGED_LIMIT`).
 *
 * @since NEXT_VERSION
 * @param {Env}                     env        Worker environment.
 * @param {string}                  siteToken  Authenticated site token.
 * @param {ProxyRequest['feature']} feature    Feature of the call.
 * @param {ChatMetric}              metric     Metric receiving a refusal's code.
 * @param {boolean}                 background Whether the call is on the background lane.
 * @return {Promise<string|undefined|Response>} The hold token, nothing when no
 *         hold is needed or the counter is down, or the refusal.
 */
async function takeHold(
	env: Env,
	siteToken: string,
	feature: ProxyRequest[ 'feature' ],
	metric: ChatMetric,
	background: boolean
): Promise< string | undefined | Response > {
	if ( ! countsWhenEmpty( feature ) ) {
		return undefined;
	}
	const held = await holdUncharged(
		env,
		siteToken,
		FLAT_FEATURE_CREDITS[ feature ]
	);
	if ( ! held || held.ok ) {
		return held?.token;
	}
	if ( background ) {
		return backgroundRefusal( metric, {
			status: 429,
			code: held.reached ? 'background_unbilled_limit' : 'background_busy',
			error: 'Background allowance limit reached',
		} );
	}
	// 403 on purpose: every plugin release words a 429 as the monthly
	// credit limit, and treats a 401 as a lost registration.
	const code = held.reached ? UNCHARGED_LIMIT_CODE : UNCHARGED_BUSY_CODE;
	metric.errorCode = code;
	return refusal(
		403,
		code,
		held.reached ? UNCHARGED_LIMIT_TEXT : UNCHARGED_BUSY_TEXT
	);
}

/**
 * Open the background gate: the last step before the call, and the only one that
 * marks it in flight. A refusal or a failure releases the hold here, because the
 * caller has nothing to release it with yet.
 *
 * @since NEXT_VERSION
 * @param {Env}              env    Worker environment.
 * @param {ChatMetric}       metric Metric receiving the pool figures.
 * @param {BackgroundLimits} limits The plan's background limits.
 * @param {JobContext}       site   Who is calling, and the token weights.
 * @param {Object}           call   The run, feature, served model, hold, and whether it is a batch job.
 * @return {Promise<{mark: BackgroundMark, rateLimitCheck: RateLimitCheck}|Response>} The mark and pool read, or the refusal.
 */
async function openBackgroundGate(
	env: Env,
	metric: ChatMetric,
	limits: BackgroundLimits,
	site: JobContext,
	call: {
		run: string;
		feature: ProxyRequest[ 'feature' ];
		model: string;
		hold?: string;
		job: boolean;
	}
): Promise< { mark: BackgroundMark; rateLimitCheck: RateLimitCheck } | Response > {
	const { siteToken } = site;
	const { run, feature, model, hold, job } = call;
	// Read here, once, and travels with the call.
	const month = getCurrentMonth();
	const counter = counterFor( env, siteToken );
	let gate;
	if ( job ) {
		// Jobs the site abandoned get their one last check first, so credits
		// held by a forgotten job are not held for ever.
		await sweepStaleJobs( env, site );
		const opened = await counter.jobOpen(
			{
				month,
				run,
				feature,
				model,
				provider: MANAGED_PROVIDER,
				reserved: jobReservation( feature, site.weights[ model ] ?? 1 ),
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
			.backgroundOpen( month, run, limits )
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
	return {
		mark: { month, run, token: gate.token, ...( job ? { job } : {} ) },
		rateLimitCheck: {
			used: gate.poolUsed,
			limit: limits.monthlyCredits,
			month,
		},
	};
}

/**
 * Run every check that happens before the upstream call, in this order: sign-in,
 * size, provider, plan and feature, the allowance, the model, the fee hold and,
 * on the background lane, the gate. Shared by the JSON and stream exits, so a
 * streamed request is rejected with exactly the same JSON as today.
 *
 * @since NEXT_VERSION
 * @param {Request}    request Incoming request.
 * @param {Env}        env     Worker environment.
 * @param {ChatMetric} metric  Metric filled in as the checks pass.
 * @param {ChatLane}   [lane]  Which address the call came in on.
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
		return refusal( 401, 'unauthorised', 'Unauthorised' );
	}

	// Set straight after auth so 413 and invalid-feature rows carry site/tier.
	// Copy only these two fields; never the whole record (holds secrets).
	metric.siteKey = siteKeyFromUrl( auth.site_url );
	metric.tier = auth.tier;
	// For reading in analytics only; nothing is decided by the country.
	metric.country = requestCountry( request );

	// Set only on the background lane.
	const limits = background ? getBackgroundLimits( auth.tier ) : undefined;
	const read = await readChatBody( request, limits );
	if ( read instanceof Response ) {
		return read;
	}

	const parsed = JSON.parse( read.text ) as ProxyRequest;
	const refused = refuseRequest( parsed, auth.tier, metric );
	if ( refused ) {
		return refused;
	}
	const { feature } = parsed;
	// Everything below reads the limited request, on every lane.
	const body = limitFlatRequest( parsed );

	const { model, max_tokens: maxTokens } = body;
	const { site_token: siteToken, tier } = auth;

	const effectiveTier = tier as ProxyTier;

	if ( limits ) {
		// A plan with no background pool (free) never reaches the lane.
		if ( limits.monthlyCredits <= 0 ) {
			return backgroundRefusal( metric, unavailable() );
		}
		const denied = await backgroundChecks( body, env, job );
		if ( denied ) {
			return backgroundRefusal( metric, denied );
		}
	}

	const cfg = await getModelConfig( env );
	// The lane names no model, so the plan's default answers: never a dearer one.
	const servedModel = getModelForTier(
		MANAGED_PROVIDER,
		effectiveTier,
		cfg.tierModels,
		background ? undefined : model,
		feature
	);
	metric.model = servedModel;
	// Anything but a positive number gets the plan's default: it decides how much
	// is set aside below, as well as what Anthropic is asked for.
	const askedTokens =
		typeof maxTokens === 'number' && maxTokens >= 1 ? maxTokens : undefined;
	const clampedMaxTokens = Math.min(
		askedTokens ?? ( effectiveTier === 'free' ? 1000 : 4000 ),
		MAX_TOKENS[ effectiveTier ],
		limits?.maxTokens ?? Infinity,
		feature === 'chat' ? Infinity : FLAT_LIMITS[ feature ].maxTokens
	);

	const upstreamBody = withStrictTools( body, cfg );
	// Worked out here because nothing after the allowance check below may throw:
	// what that sets aside is only ended once the call is handed back.
	const keepTools =
		! background &&
		feature === 'chat' &&
		cfg.keepToolsReady &&
		// A cheaper model's cold start costs too little to be worth keeping, and a
		// dearer one's would use up the keeper's budget.
		Object.values( DEFAULT_MODEL_BY_TIER[ MANAGED_PROVIDER ] ).includes( servedModel ) &&
		isKeepableToolList( upstreamBody.tools );

	// The lane never reads the interactive allowance: its own gate runs last,
	// and replaces these figures with what it reads.
	let rateLimitCheck: RateLimitCheck = {
		used: 0,
		limit: limits?.monthlyCredits ?? 0,
		month: '',
	};
	let reservation: string | undefined;
	if ( ! limits ) {
		const admitted = await admitInteractive(
			siteToken,
			effectiveTier,
			estimatedCreditUnits(
				feature,
				read.bytes,
				clampedMaxTokens,
				cfg.tokenWeights[ servedModel ] ?? 1
			),
			env,
			metric
		);
		if ( admitted instanceof Response ) {
			return admitted;
		}
		( { rateLimitCheck, reservation } = admitted );
	}

	// Before the background gate, so a refusal leaves nothing marked in flight.
	const hold = job
		? undefined
		: await takeHold( env, siteToken, feature, metric, background );
	if ( hold instanceof Response ) {
		await releaseReservation( env, { siteToken, reservation } );
		return hold;
	}

	// The gate is last: nothing after it can fail, and nothing before it marks
	// anything in flight.
	let mark: BackgroundMark | undefined;
	if ( limits ) {
		const gate = await openBackgroundGate(
			env,
			metric,
			limits,
			{
				request,
				siteToken,
				siteUrl: auth.site_url,
				tier: auth.tier,
				weights: cfg.tokenWeights,
			},
			{
				run: body.run_id as string,
				feature,
				model: servedModel,
				hold,
				job,
			}
		);
		if ( gate instanceof Response ) {
			return gate;
		}
		( { mark, rateLimitCheck } = gate );
	}

	return {
		background: mark,
		hold,
		body,
		feature,
		siteToken,
		rateLimitCheck,
		cfg,
		model: servedModel,
		clampedMaxTokens,
		upstreamBody,
		keepTools,
		reservation,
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
	{ status, code, error }: { status: number; code: BackgroundCode; error: string }
): Response {
	metric.errorCode = code;
	return refusal( status, code, error );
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
 * End the hold on an interactive call that is not charged. A charged call's hold
 * is ended by `charge()`. Never throws, and logs the error name only: a hold
 * that cannot be ended lapses by itself.
 *
 * @since NEXT_VERSION
 * @param {Env}                                            env  Worker environment.
 * @param {{siteToken: string, reservation: (string|undefined)}} prep The call.
 * @return {Promise<void>}
 */
async function releaseReservation(
	env: Env,
	prep: Pick< PreparedChat, 'siteToken' | 'reservation' >
): Promise< void > {
	if ( ! prep.reservation ) {
		return;
	}
	try {
		await counterFor( env, prep.siteToken ).release( prep.reservation );
	} catch ( error ) {
		// eslint-disable-next-line no-console
		console.error( 'usage: release failed', {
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
		prep.model,
		MANAGED_PROVIDER,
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
		model: prep.model,
		stop_reason: normalized.stop_reason,
		output_tokens: normalized.usage.output_tokens,
		input_tokens: normalized.usage.input_tokens,
	} );
	await releaseReservation( env, prep );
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
 * The allowance was checked before the call and the write happens here. The
 * write is atomic and the charge is worked out from the stored total, so
 * concurrent calls neither lose an increment nor share a stale starting total.
 * Calls admitted before the limit is reached still finish and are charged (#665);
 * reserve() bounds how many those can be.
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
	const { feature, rateLimitCheck, model, siteToken, body } = prep;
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
			).charge(
				siteToken,
				getCurrentMonth(),
				rawContribution,
				{
					feature,
					isAction: countsAsAction( feature, body.messages ),
				},
				prep.reservation
			) );
		}
	} catch ( error ) {
		usageSaved = false;
		await releaseBackground( env, prep );
		await releaseReservation( env, prep );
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
		model,
	};
	// Site-wide post-charge total (all users), so the plugin can show the
	// figure the Worker enforces (#1107). Labelled with the month that was
	// read: at a UTC month boundary the charge may go to the new month,
	// and the plugin then ignores this stale-month figure. Left out when the
	// write failed: the plugin shows the latest report, and this total holds a
	// charge that was never saved.
	// Left out of a background reply: the plugin stores these as the site-wide
	// interactive figure, and a pool figure there would corrupt the meters.
	if ( usageSaved && ! prep.background ) {
		responseData.credits_used = metric.creditsUsedAfter;
		responseData.credits_month = rateLimitCheck.month;
	}
	if ( ( normalized.tool_calls?.length ?? 0 ) > 0 ) {
		responseData.tool_calls = normalized.tool_calls;
	}
	// The plugin must not run a tool call that was cut off at the output limit, or
	// treat unfinished text as finished. No other stop reason is sent.
	if ( normalized.stop_reason === 'max_tokens' ) {
		responseData.stop_reason = normalized.stop_reason;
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
		return refusal( 401, 'unauthorised', 'Unauthorised' );
	}
	if ( auth.tier === 'pro_byok' ) {
		return refusal( 403, 'direct_key_only', 'BYOK tier must call Anthropic directly' );
	}
	if ( ! isJobId( jobId ) ) {
		return refusal( 404, 'background_job_not_found', 'No such background job' );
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
 * Whether a picture service is on for a site: the Worker's var, then the kill switch.
 *
 * Where the dev endpoints are on (the test Worker), only for the sites listed for them: it
 * draws on the same Cloudflare allowances as production.
 *
 * @since NEXT_VERSION
 * @param {Env}              env      Worker environment.
 * @param {string|undefined} served   The service's var.
 * @param {boolean}          switched Its kill switch in the model config.
 * @param {string}           siteUrl  Address in the site's record.
 * @return {boolean} True when the site may.
 */
function serviceOn(
	env: Env,
	served: string | undefined,
	switched: boolean,
	siteUrl: string
): boolean {
	return (
		served === '1' &&
		switched &&
		( ! env.DEV_ENDPOINTS_ENABLED || isDevSite( env, siteUrl ) )
	);
}

/**
 * Whether a site may have pictures drawn. The one answer behind `/v1/images` and the
 * `pictures` field of `/v1/config`.
 *
 * @since NEXT_VERSION
 * @param {Env}                 env       Worker environment.
 * @param {ResolvedModelConfig} cfg       Resolved model config, for the kill switch.
 * @param {string}              [siteUrl] Address in the site's record.
 * @return {boolean} True when the site may.
 */
function picturesOn(
	env: Env,
	cfg: ResolvedModelConfig,
	siteUrl = ''
): boolean {
	return serviceOn( env, env.PICTURES_ENABLED, cfg.pictures, siteUrl );
}

/**
 * Run a picture route and record one row of statistics for it.
 *
 * All of the work is handed to `waitUntil()` before it is awaited, so a caller who hangs
 * up while the AI works is still counted, and charged where the route charges.
 *
 * @since NEXT_VERSION
 * @param {Request}           request Incoming request.
 * @param {Env}               env     Worker environment.
 * @param {ExecutionContext}  ctx     Execution context.
 * @param {ChatMetric}        metric  Metric the route fills in.
 * @param {Promise<Response>} work    The route's work.
 * @return {Promise<Response>} Its reply, or a 500.
 */
function measured(
	request: Request,
	env: Env,
	ctx: ExecutionContext,
	metric: ChatMetric,
	work: Promise< Response >
): Promise< Response > {
	const answer = work
		.catch( ( error: unknown ) => {
			metric.errorCode = 'internal';
			// eslint-disable-next-line no-console
			console.error( `${ metric.feature }: request failed`, {
				name: ( error as { name?: unknown } )?.name,
			} );
			return refusal( 500, 'internal_error', INTERNAL_ERROR_TEXT );
		} )
		.then( ( response ) => {
			if ( ! statsOptedOut( request ) ) {
				recordMetric( env, () =>
					buildChatDataPoint( {
						...metric,
						status: response.status,
						latencyMs: Date.now() - metric.startedAt,
					} )
				);
			}
			return response;
		} );
	ctx.waitUntil( answer );
	return answer;
}

/**
 * Answer `POST /v1/images`: draw one picture and charge it.
 *
 * @since NEXT_VERSION
 * @param {Request}          request Incoming request.
 * @param {Env}              env     Worker environment.
 * @param {ExecutionContext} ctx     Execution context.
 * @return {Promise<Response>} `{ image, model, credits_charged, credits_used, credits_month }`, or a refusal.
 */
function handlePicture(
	request: Request,
	env: Env,
	ctx: ExecutionContext
): Promise< Response > {
	const metric = newChatMetric();
	metric.feature = 'picture';
	metric.provider = PICTURE_PROVIDER;
	metric.model = PICTURE_MODEL;
	return measured( request, env, ctx, metric, answerPicture( request, env, metric ) );
}

/** What a refused place in the background removal limits says. */
const CUTOUT_LIMIT_TEXT = {
	cutout_limit_site:
		"This month's background removals are used. More are available from the 1st of next month.",
	cutout_limit_day:
		'No more backgrounds can be removed today. Please try again tomorrow.',
	cutout_limit_month:
		'No more backgrounds can be removed this month. Please try again from the 1st of next month.',
	cutout_paused:
		'Background removal is not working for this site just now. Please try again tomorrow.',
} as const;

/**
 * Answer `POST /v1/images/background`: make the background of one photo transparent. Free on
 * every plan: no credits are read or charged.
 *
 * @since NEXT_VERSION
 * @param {Request}          request Incoming request; its body is the photo.
 * @param {Env}              env     Worker environment.
 * @param {ExecutionContext} ctx     Execution context.
 * @return {Promise<Response>} The new picture as `image/webp`, or a refusal.
 */
function handleCutout(
	request: Request,
	env: Env,
	ctx: ExecutionContext
): Promise< Response > {
	const metric = newChatMetric();
	metric.feature = 'cutout';
	metric.provider = CUTOUT_PROVIDER;
	metric.model = CUTOUT_MODEL;
	return measured( request, env, ctx, metric, answerCutout( request, env, metric ) );
}

/**
 * Every check before a photo is sent on, in this order: sign-in, the switch, the photo,
 * the limits.
 *
 * @since NEXT_VERSION
 * @param {Request}    request Incoming request.
 * @param {Env}        env     Worker environment.
 * @param {ChatMetric} metric  Metric filled in as the checks pass.
 * @return {Promise<Response>} The reply.
 */
async function answerCutout(
	request: Request,
	env: Env,
	metric: ChatMetric
): Promise< Response > {
	const auth = await authenticateRequest( request, env );
	if ( ! auth.authenticated || ! auth.site_token || ! auth.tier ) {
		return refusal( 401, 'unauthorised', 'Unauthorised' );
	}
	metric.siteKey = siteKeyFromUrl( auth.site_url );
	metric.tier = auth.tier;
	metric.country = requestCountry( request );

	const cfg = await getModelConfig( env );
	if (
		! serviceOn( env, env.CUTOUTS_ENABLED, cfg.cutouts, auth.site_url ?? '' )
	) {
		metric.errorCode = 'cutouts_off';
		return refusal( 403, 'cutouts_off', 'Background removal is not available.' );
	}

	const photo = await readBytesLimited( request, CUTOUT_MAX_BYTES );
	if ( photo === null ) {
		return refusal( 413, 'request_too_large', 'Request too large' );
	}
	if ( ! isPhoto( photo ) ) {
		return refusal(
			400,
			'invalid_cutout_request',
			'Send a JPEG, PNG or WebP picture.'
		);
	}

	const unavailable = () =>
		refusal( 503, 'provider_unavailable', PROVIDER_UNAVAILABLE_TEXT );
	const quotas = env.REGISTRATION_QUOTA;
	const quota = quotas?.get( quotas.idFromName( 'cutouts' ) );
	// No limits, no call: they are what keeps the account within its free allowance.
	if ( ! quota || ! env.IMAGES ) {
		metric.errorCode = 'quota_unavailable';
		return unavailable();
	}
	const siteKey = ( await sha256Hex( auth.site_token ) ).slice( 0, 16 );
	let place: CutoutPlace;
	try {
		place = await quota.takeCutout( siteKey, Math.floor( Date.now() / 1000 ) );
	} catch ( error ) {
		// eslint-disable-next-line no-console
		console.error( 'cutout: no place', {
			name: ( error as { name?: unknown } )?.name,
		} );
		metric.errorCode = 'quota_unavailable';
		return unavailable();
	}
	if ( ! place.ok ) {
		metric.errorCode = place.reason;
		return refusal( 403, place.reason, CUTOUT_LIMIT_TEXT[ place.reason ] );
	}

	const started = Date.now();
	const result = await removeBackground( env.IMAGES, photo );
	metric.upstreamMs = Date.now() - started;
	try {
		if ( result.kind === 'done' ) {
			await quota.cutoutDone( siteKey, place.day );
		} else {
			await quota.cutoutFailed( siteKey, place.day, place.month );
		}
	} catch ( error ) {
		// The answer is the same either way; the limits stay on the cautious side.
		// eslint-disable-next-line no-console
		console.error( 'cutout: not counted', {
			name: ( error as { name?: unknown } )?.name,
		} );
	}
	if ( result.kind === 'failed' ) {
		if ( result.monthUsedUp ) {
			metric.errorCode = 'cutout_limit_month';
			return refusal(
				403,
				'cutout_limit_month',
				CUTOUT_LIMIT_TEXT.cutout_limit_month
			);
		}
		metric.errorCode = 'upstream_cutout';
		return refusal(
			502,
			'cutout_failed',
			'The background could not be removed. Please try again later.'
		);
	}
	return new Response( result.image, {
		headers: { 'Content-Type': 'image/webp', 'Cache-Control': 'no-store' },
	} );
}

/**
 * Every check before a picture is started, in this order: sign-in and plan, the request
 * itself, the switch, the monthly allowance. Then the picture, with its credits set aside.
 *
 * @since NEXT_VERSION
 * @param {Request}    request Incoming request.
 * @param {Env}        env     Worker environment.
 * @param {ChatMetric} metric  Metric filled in as the checks pass.
 * @return {Promise<Response>} The reply.
 */
async function answerPicture(
	request: Request,
	env: Env,
	metric: ChatMetric
): Promise< Response > {
	const auth = await authenticateRequest( request, env );
	if ( ! auth.authenticated || ! auth.site_token || ! auth.tier ) {
		return refusal( 401, 'unauthorised', 'Unauthorised' );
	}
	metric.siteKey = siteKeyFromUrl( auth.site_url );
	metric.tier = auth.tier;
	metric.country = requestCountry( request );
	if ( auth.tier === 'pro_byok' ) {
		return refusal( 403, 'direct_key_only', 'This plan has no Plume credits' );
	}

	const text = await readBodyLimited( request, PICTURE_MAX_BODY_BYTES );
	if ( text === null ) {
		return refusal( 413, 'request_too_large', 'Request too large' );
	}
	const asked = parsePicture( text );
	if ( ! asked ) {
		return refusal(
			400,
			'invalid_picture_request',
			'A picture needs a description of up to 4,000 characters and a shape: 16:9, 9:16, 4:3 or 1:1.'
		);
	}
	metric.surface = asked.surface;

	if ( ! picturesOn( env, await getModelConfig( env ), auth.site_url ) ) {
		metric.errorCode = 'pictures_off';
		return refusal( 403, 'pictures_off', 'Pictures on Plume credits are not available.' );
	}

	const admitted = await admitInteractive(
		auth.site_token,
		auth.tier,
		PICTURE_CREDITS,
		env,
		metric
	);
	if ( admitted instanceof Response ) {
		return admitted;
	}
	const call = { siteToken: auth.site_token, ...admitted };
	try {
		return await drawPicture( env, metric, asked, auth.tier, call );
	} finally {
		// A charge has already ended the hold, and ending it twice does nothing.
		await releaseReservation( env, call );
	}
}

/**
 * Take a place in the day, have the picture made, and charge for it. Nothing is charged
 * unless there is a picture.
 *
 * @since NEXT_VERSION
 * @param {Env}            env    Worker environment.
 * @param {ChatMetric}     metric Metric to fill.
 * @param {PictureRequest} asked  What to draw.
 * @param {ProxyTier}      tier   The site's plan.
 * @param {Object}         call   The site, its allowance and the credits set aside.
 * @return {Promise<Response>} The reply.
 */
async function drawPicture(
	env: Env,
	metric: ChatMetric,
	asked: PictureRequest,
	tier: ProxyTier,
	call: Pick< PreparedChat, 'siteToken' | 'rateLimitCheck' | 'reservation' >
): Promise< Response > {
	const { siteToken, rateLimitCheck, reservation } = call;
	const pro = tier === 'pro_managed';
	const siteKey = ( await sha256Hex( siteToken ) ).slice( 0, 16 );
	const place = await takePicturePlace( env, siteKey, pro );
	if ( ! place ) {
		metric.errorCode = 'quota_unavailable';
		return refusal( 503, 'provider_unavailable', PROVIDER_UNAVAILABLE_TEXT );
	}
	if ( ! place.ok ) {
		metric.errorCode = place.reason;
		// 403, as in takeHold(): a 429 is worded by the plugin as the monthly
		// credit limit, and credits are left.
		return refusal(
			403,
			'picture_daily_limit',
			'No more pictures can be made on Plume credits today. Please try again tomorrow.'
		);
	}

	const started = Date.now();
	const result = await makePicture( env, asked );
	metric.upstreamMs = Date.now() - started;
	if ( result.kind === 'refused' ) {
		metric.errorCode = 'picture_refused';
		try {
			await pictureQuota( env )?.pictureRefused( siteKey, pro, place.day );
		} catch ( error ) {
			// The answer is a refusal either way.
			// eslint-disable-next-line no-console
			console.error( 'picture: refusal not counted', {
				name: ( error as { name?: unknown } )?.name,
			} );
		}
		return refusal(
			422,
			'picture_refused',
			"Plume can't make this picture. Try describing it differently."
		);
	}
	if ( result.kind === 'failed' ) {
		metric.errorCode = result.code;
		return refusal( 503, 'provider_unavailable', PROVIDER_UNAVAILABLE_TEXT );
	}

	// The picture is close to a megabyte. Everything heavy is done to it before the
	// charge, so a request stopped for its computing time has not been charged.
	const image = new TextEncoder().encode( JSON.stringify( result.image ) );
	const bill: Record< string, unknown > = { model: PICTURE_MODEL };
	let creditsCharged = chargedCredits( rateLimitCheck.used, PICTURE_CREDITS );
	let total = rateLimitCheck.used + PICTURE_CREDITS;
	try {
		( { creditsCharged, total } = await counterFor( env, siteToken ).charge(
			siteToken,
			getCurrentMonth(),
			PICTURE_CREDITS,
			{ feature: 'picture', isAction: true },
			reservation
		) );
		// Only a saved total is reported, as in settleCharge().
		bill.credits_used = Math.ceil( total );
		bill.credits_month = rateLimitCheck.month;
	} catch ( error ) {
		// The picture is there, so it is delivered. Never retried, as in settleCharge().
		metric.errorCode = 'usage_write_failed';
		// eslint-disable-next-line no-console
		console.error( 'usage: write failed', {
			name: ( error as { name?: unknown } )?.name,
		} );
	}
	bill.credits_charged = creditsCharged;
	metric.creditsCharged = creditsCharged;
	metric.creditsUsedAfter = Math.ceil( total );

	return new Response(
		new Blob( [ '{"image":', image, ',', JSON.stringify( bill ).slice( 1 ) ] ),
		{ headers: { 'Content-Type': 'application/json' } }
	);
}

/**
 * The object that counts the day's pictures. Its own object of the quota class, so it
 * shares no rows with the registration limits.
 *
 * @param {Env} env Worker environment.
 * @return {DurableObjectStub<RegistrationQuota>|undefined} The object, or nothing without the binding.
 */
function pictureQuota( env: Env ) {
	const quota = env.REGISTRATION_QUOTA;
	return quota?.get( quota.idFromName( 'pictures' ) );
}

/**
 * Ask for a place in the day. No answer means no picture: the daily limits are what keeps
 * the AI within the account's daily allocation.
 *
 * @param {Env}     env     Worker environment.
 * @param {string}  siteKey Stands for the site.
 * @param {boolean} pro     Whether the site is on Pro.
 * @return {Promise<PicturePlace|undefined>} The answer, or nothing when it cannot be had.
 */
async function takePicturePlace(
	env: Env,
	siteKey: string,
	pro: boolean
): Promise< PicturePlace | undefined > {
	try {
		return await pictureQuota( env )?.takePicture(
			siteKey,
			pro,
			Math.floor( Date.now() / 1000 )
		);
	} catch ( error ) {
		// eslint-disable-next-line no-console
		console.error( 'picture: daily limit failed', {
			name: ( error as { name?: unknown } )?.name,
		} );
		return undefined;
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
	// (e.g. a 429/401 from our Anthropic account) but must never be
	// forwarded verbatim, as their status semantics collide with the
	// proxy's own.
	if (
		upstream?.isValidationError === true &&
		typeof upstream.status === 'number' &&
		error instanceof Error
	) {
		return refusal( upstream.status, 'model_unavailable', error.message );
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
		return refusal( 403, REGION_UNSUPPORTED_CODE, REGION_UNSUPPORTED_TEXT );
	}
	// Any other upstream failure (retired model, depleted provider credit,
	// overload) gets a neutral code that never exposes billing or account
	// details; the plugin renders a translatable message for it.
	if ( typeof upstream?.status === 'number' ) {
		// Non-localised fallback for direct/legacy consumers only: the plugin
		// maps on `code` and renders its own translatable string
		// (ProxyClient.php), so this text is never surfaced to end users and
		// the two strings need not be kept in sync.
		return refusal( 503, 'provider_unavailable', PROVIDER_UNAVAILABLE_TEXT );
	}
	// `code` lets the plugin tell a genuine Worker fault apart from a legacy
	// Worker's code-less 500, which it still treats as a provider outage.
	return refusal( 500, 'internal_error', INTERNAL_ERROR_TEXT );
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
	return callClaudeStream(
		prep.upstreamBody,
		prep.model,
		prep.clampedMaxTokens,
		env,
		prep.keepTools
	);
}

/**
 * Longest a stream is kept open. It is then ended and billed for what it wrote,
 * before its hold can lapse, so a reply that is read very slowly stays counted
 * until it is charged.
 */
const STREAM_MAX_MS = HOLD_LAPSE_MS - 60_000;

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
				await releaseReservation( env, prep );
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
					credits: metric.creditsCharged,
					estimated: o.final.estimated,
				} );
			}
			recordOnce( 200 );
			return { kind: o.kind, body };
		} )
		.catch( async ( error: unknown ): Promise< Settlement > => {
			await releaseReservation( env, prep );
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
	let timedOut = false;
	const deadline = setTimeout( () => {
		timedOut = true;
		void eventReader.cancel().catch( () => undefined );
	}, Math.max( 0, upstreamStart + STREAM_MAX_MS - Date.now() ) );
	void settlement.finally( () => clearTimeout( deadline ) );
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
					} else if (
						closing &&
						// A reply cut off by the deadline has no text to close with.
						! ( timedOut && kind === 'cancelled' )
					) {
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

/** Result of the pre-call allowance check. @since NEXT_VERSION */
interface RateLimitCheck {
	used: number;
	limit: number;
	month: string;
}

export function getModelForTier(
	provider: Provider,
	tier: ProxyTier,
	tierModels: Record< string, Record< string, string[] > >,
	requestedModel?: string,
	feature?: ProxyRequest[ 'feature' ]
): string {
	const allowed = getAllowedModels( provider, tier, tierModels );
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
