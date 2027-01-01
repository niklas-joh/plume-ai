// src/types.ts

import type { LicenceReconcileQueue } from './freemius/reconcileQueue';
import type { RegistrationQuota } from './registrationQuota';
import type { ToolListKeeper } from './toolListKeeper';
import type { UsageCounter } from './usageCounter';

export interface Env {
	USAGE_KV: KVNamespace;
	/**
	 * Durable Object namespace holding each site's monthly credit counters (#1121).
	 *
	 * @since NEXT_VERSION
	 */
	USAGE_COUNTER: DurableObjectNamespace< UsageCounter >;
	/**
	 * Cloudflare's own AI, which draws the pictures of `/v1/images`. It has no
	 * local copy.
	 *
	 * @since NEXT_VERSION
	 */
	AI: Ai;
	/**
	 * `'1'` serves `/v1/images`. Absent or anything else: the route refuses every request
	 * and `/v1/config` reports pictures as off.
	 *
	 * @since NEXT_VERSION
	 */
	PICTURES_ENABLED?: string;
	/**
	 * Cloudflare Images, which removes the background of a photo for `/v1/images/background`.
	 * Without it that route answers 503.
	 *
	 * @since NEXT_VERSION
	 */
	IMAGES?: ImagesBinding;
	/**
	 * `'1'` serves `/v1/images/background`. Absent or anything else: the route refuses every
	 * request.
	 *
	 * @since NEXT_VERSION
	 */
	CUTOUTS_ENABLED?: string;
	/** Workers Analytics Engine dataset for usage metrics. Optional: absent binding disables metrics. @since NEXT_VERSION */
	PLUME_METRICS?: AnalyticsEngineDataset;
	/**
	 * Workers Analytics Engine dataset for opt-in plugin usage events (`/v1/events`).
	 * Optional: an absent binding keeps the endpoint answering 202 while writing nothing.
	 *
	 * @since NEXT_VERSION
	 */
	PLUME_EVENTS?: AnalyticsEngineDataset;
	/**
	 * Rate limiter for `/v1/events`, keyed on the client IP. Optional: absent or failing means allow.
	 *
	 * @since NEXT_VERSION
	 */
	EVENTS_IP_LIMITER?: RateLimit;
	/**
	 * Rate limiter for `/v1/events`, keyed on the install ID. Optional: absent or failing means allow.
	 *
	 * @since NEXT_VERSION
	 */
	EVENTS_INSTALL_LIMITER?: RateLimit;
	/**
	 * Burst limiter for site registration, keyed on scope and client IP. Optional: absent or failing means allow.
	 */
	REGISTRATION_IP_LIMITER?: RateLimit;
	/**
	 * Limiter for `POST /v1/licence/link`, keyed on the site token: one check a minute.
	 * Optional: absent or failing means allow.
	 *
	 * @since NEXT_VERSION
	 */
	LICENCE_LINK_LIMITER?: RateLimit;
	/**
	 * Limiter for `POST /rotate-secret`, keyed on the site token. Optional: absent or
	 * failing means allow.
	 *
	 * @since NEXT_VERSION
	 */
	ROTATE_SECRET_LIMITER?: RateLimit;
	/**
	 * Burst limiter for site registration, keyed on scope and network (ASN). Optional: absent or failing means allow.
	 */
	REGISTRATION_ASN_LIMITER?: RateLimit;
	/**
	 * Burst limiter for new sites, keyed on the client IP (IPv6: its /48), checked
	 * only after a new site has verified. Optional: absent or failing means allow.
	 *
	 * @since NEXT_VERSION
	 */
	REGISTRATION_NEW_SITE_LIMITER?: RateLimit;
	/**
	 * Durable Object namespace holding the new-site caps (per IP an hour, overall a
	 * day). Absent or failing means new sites are refused with 503 (fail closed);
	 * existing sites are unaffected.
	 *
	 * @since NEXT_VERSION
	 */
	REGISTRATION_QUOTA?: DurableObjectNamespace< RegistrationQuota >;
	/**
	 * Durable Object namespace holding, per Freemius licence, the sites still to re-check after an
	 * event. Optional: an absent binding keeps the old cut at MAX_INSTALLS_PER_EVENT.
	 *
	 * @since NEXT_VERSION
	 */
	LICENCE_RECONCILE?: DurableObjectNamespace< LicenceReconcileQueue >;
	/**
	 * Durable Object that keeps the chat tool list in Anthropic's prompt cache. Optional:
	 * without it a list simply lapses an hour after its last use.
	 *
	 * @since NEXT_VERSION
	 */
	TOOL_LIST_KEEPER?: DurableObjectNamespace< ToolListKeeper >;
	/**
	 * Secret that signs registration challenges and keys the quota's IP hashes.
	 * Missing or shorter than 32 characters: both registration endpoints answer 503.
	 *
	 * @since NEXT_VERSION
	 */
	REGISTRATION_CHALLENGE_SECRET?: string;
	/**
	 * New sites allowed per UTC day across all callers. Not a positive integer: 200.
	 *
	 * @since NEXT_VERSION
	 */
	REGISTRATION_DAILY_NEW_SITE_LIMIT?: string;
	/**
	 * `'1'` lets localhost, IP-literal, `.local`, `.internal` and custom-port site
	 * URLs register. Honoured only when the request itself is addressed to
	 * localhost (local `wrangler dev`); set it in `.dev.vars`, never in `wrangler.toml`.
	 *
	 * @since NEXT_VERSION
	 */
	REGISTRATION_ALLOW_PRIVATE_HOSTS?: string;
	ANTHROPIC_API_KEY: string;
	// PROXY_SIGNATURE_SECRET intentionally removed — replaced by site token Bearer auth.
	/** Present only in non-production environments; gates /dev/* endpoints to return 404 in production. */
	DEV_ENDPOINTS_ENABLED?: string;
	/**
	 * Comma-separated hosts (each with its subdomains) whose sites may use the /dev/*
	 * routes. Absent or empty, none may.
	 */
	DEV_ENDPOINTS_SITES?: string;
	/**
	 * Freemius product (plugin) id of Plume Pro. Webhooks for any other product are
	 * refused. Absent means the Freemius route answers 503 (not configured).
	 *
	 * @since NEXT_VERSION
	 */
	FREEMIUS_PRODUCT_ID?: string;
	/**
	 * Freemius product secret key (secret). Verifies the webhook `X-Signature`.
	 *
	 * @since NEXT_VERSION
	 */
	FREEMIUS_SECRET_KEY?: string;
	/**
	 * Product-scoped Freemius API Bearer token (secret). Reads licences and installs.
	 *
	 * @since NEXT_VERSION
	 */
	FREEMIUS_API_TOKEN?: string;
	/**
	 * How Freemius webhooks are handled. `shadow` logs and writes nothing. `link` also
	 * re-checks the sites that linked the install or licence an event names and lowers or
	 * raises them, and does so only while `FREEMIUS_LINK_ENABLED` is `1` and the API token
	 * is set. Absent means `shadow`, and any other value makes the route answer 503.
	 *
	 * @since NEXT_VERSION
	 */
	FREEMIUS_MODE?: string;
	/**
	 * `'1'` only on the dev Worker: accept Freemius sandbox events. Anywhere else
	 * events recognised as sandbox are acknowledged and ignored.
	 *
	 * @since NEXT_VERSION
	 */
	FREEMIUS_ACCEPT_SANDBOX?: string;
	/**
	 * `'1'` turns on `POST /v1/licence/link`, which lets a site with a valid Freemius
	 * licence hold the Pro tier. Absent or anything else: the route answers 503 and
	 * nothing changes.
	 *
	 * @since NEXT_VERSION
	 */
	FREEMIUS_LINK_ENABLED?: string;
}

/** Tiers handled by this proxy (rate-limited and counted). */
export type ProxyTier = 'free' | 'pro_managed';

/** All possible tier values a site JWT may carry. */
export type SiteTier = ProxyTier | 'pro_byok';

export interface SiteRecord {
	site_url: string;
	tier: SiteTier;
	created_at: number;
	/**
	 * Shared HMAC secret used to sign tier-update pushes from the Worker to the
	 * WordPress site. Optional so legacy KV records (issued before this field
	 * existed) still decode. Such a site may hold its secret under `tier_secret:{token}`
	 * instead; read it with readTierSyncSecret(). With neither, nothing is pushed.
	 */
	tier_sync_secret?: string;
	/**
	 * Last check of this site's Freemius install by `POST /v1/licence/link`. Absent for
	 * a site that never asked.
	 *
	 * @since NEXT_VERSION
	 */
	freemius?: {
		install_id: string;
		/** Licence the install held when last checked; null when it held none. */
		license_id: string | null;
		/** True when that check found a valid licence. */
		linked: boolean;
		/** True when that check raised the site from free, so a later check may lower it again. */
		raised: boolean;
		/** Milliseconds since the epoch of the last write, which happens when something changed or once a month. */
		checked_at: number;
	};
}

export interface ToolParam {
	name: string;
	description: string;
	parameters: {
		type: 'object';
		properties: Record< string, unknown >;
		required?: string[];
	};
	/**
	 * Set to `false` by the Worker, from config only, when strict tool use is
	 * switched off. A value the client sends never turns strict on.
	 */
	strict?: boolean;
}

/**
 * Upstream AI provider the Worker can route a call to.
 *
 * @since NEXT_VERSION
 */
export type Provider = 'claude';

/**
 * Provider-agnostic token usage for one upstream call.
 *
 * `input_tokens` never includes cached tokens: Anthropic already reports them
 * separately, so no token is billed twice. The cache fields are only set
 * when the provider reported a non-zero value, so a call with no caching has
 * exactly the same shape as before.
 */
export interface NormalizedUsage {
	input_tokens: number;
	output_tokens: number;
	/** Tokens written to the prompt cache (Anthropic only). @since NEXT_VERSION */
	cache_creation_input_tokens?: number;
	/** Tokens served from the prompt cache. @since NEXT_VERSION */
	cache_read_input_tokens?: number;
}

export interface NormalizedResponse {
	content: string;
	usage: NormalizedUsage;
	/**
	 * Claude only: why the model stopped, as a plain identifier (for example
	 * `max_tokens`). Read to log an answer with no text. Only `max_tokens` is sent
	 * on to the caller, so the plugin knows a reply is unfinished.
	 */
	stop_reason?: string;
	/**
	 * Claude only, and only on a reply that has both tool calls and thinking
	 * blocks: the assistant turn as the model produced it (`thinking`,
	 * `redacted_thinking`, non-empty `text` and `tool_use` blocks, in order). A model
	 * that thinks (Claude Sonnet 5.5) expects these blocks back, unchanged, with
	 * the tool results, so the plugin sends this as the assistant message of the
	 * next call instead of rebuilding it from `tool_calls`.
	 *
	 * @since NEXT_VERSION
	 */
	assistant_content?: Array< Record< string, unknown > >;
	tool_calls?: Array< {
		id: string;
		name: string;
		arguments: Record< string, unknown >;
	} >;
}

export interface SystemBlock {
	type: 'text';
	text: string;
	cache_control?: { type: 'ephemeral' };
}

export interface ProxyRequest {
	messages: MessageParam[];
	model?: string;
	max_tokens?: number;
	/** A plain string, or SystemBlock[] for prompt caching. */
	system?: string | SystemBlock[];
	tools?: ToolParam[];
	/** `claude` or nothing. Anything else is refused, see the chat handler. */
	provider?: string;
	/**
	 * Required, not inferred — the Worker must know what it's charging for before
	 * the upstream call, and must never guess the feature from request shape.
	 */
	feature: 'chat' | 'generator' | 'seo' | 'images';
	/**
	 * Plugin screen the request came from. Statistics only: never forwarded
	 * upstream, allow-listed by normaliseSurface() (anything else becomes '').
	 *
	 * @since NEXT_VERSION
	 */
	surface?: string;
	/**
	 * Ask for a `text/event-stream` reply. Only exactly `true` streams, and only
	 * for the chat and generator features; anything else gets the JSON reply.
	 *
	 * @since NEXT_VERSION
	 */
	stream?: boolean;
	/** Background lane only: opaque id of the run this call belongs to. */
	run_id?: unknown;
}

/**
 * One chat history message as the plugin sends it: a plain `{ role, content }`
 * turn, or the tool exchange built by ToolExchange on the plugin side.
 */
export interface MessageParam {
	role: 'user' | 'assistant';
	/**
	 * Plain text, or Claude content blocks (text/tool_use/tool_result, and the
	 * thinking/redacted_thinking blocks of an assistant turn, which pass through to
	 * Claude unchanged).
	 */
	content?: string | Array< Record< string, unknown > >;
}

/**
 * Model configuration stored in USAGE_KV under the key `config:models`.
 * All fields are optional — absent fields fall back to the compiled defaults in index.ts.
 *
 * A KV put replaces the whole JSON value, so an update must repeat every field
 * it wants to keep.
 */
export interface ModelConfig {
	tier_models?: Record< string, Record< string, string[] > >;
	model_token_weight?: Record< string, number >;
	/**
	 * Kill switch for strict tool definitions on the managed Claude route. On by
	 * default: absent or exactly `true` leaves it on, and any other value
	 * (`false` included) turns it off.
	 *
	 * @since NEXT_VERSION
	 */
	strict_tools?: boolean;
	/**
	 * Kill switch for keeping the chat tool list ready at Anthropic. On by default: absent or
	 * exactly `true` leaves it on, and any other value turns it off.
	 *
	 * @since NEXT_VERSION
	 */
	keep_tools_ready?: boolean;
	/**
	 * Kill switch for pictures, where `PICTURES_ENABLED` serves them. On by default: absent or
	 * exactly `true` leaves them on, and any other value turns them off.
	 *
	 * @since NEXT_VERSION
	 */
	pictures?: boolean;
	/**
	 * Kill switch for background removal, where `CUTOUTS_ENABLED` serves it. On by default:
	 * absent or exactly `true` leaves it on, and any other value turns it off.
	 *
	 * @since NEXT_VERSION
	 */
	cutouts?: boolean;
}

/**
 * Model configuration after merging the KV `config:models` value over the
 * compiled defaults.
 *
 * @since NEXT_VERSION
 */
export interface ResolvedModelConfig {
	tierModels: Record< string, Record< string, string[] > >;
	tokenWeights: Record< string, number >;
	/** Whether Claude tool definitions are sent with `strict: true`; on unless KV turns it off. */
	strictTools: boolean;
	/** Whether the chat tool list may be kept ready at Anthropic. */
	keepToolsReady: boolean;
	/** Whether pictures may be drawn, as far as the kill switch goes. */
	pictures: boolean;
	/** Whether backgrounds may be removed, as far as the kill switch goes. */
	cutouts: boolean;
}

/**
 * Classification of why the /register activation-verify callback to the
 * site's `/wp-json/plume/v1/activation-verify` endpoint failed.
 *
 * `timeout`, `http_error`, `bad_response` (the callback did not answer
 * `{"verified":true}`) and `redirect_refused` (a redirect other than one
 * same-host http-to-https upgrade) are treated as **transient** by the plugin
 * (SiteRegistration::PERMANENT_VERIFICATION_REASONS excludes them) — the
 * plugin's existing 5-minute backoff-and-retry behaviour is unchanged for
 * these. The other four reasons are treated as **permanent**: retrying will
 * never succeed (local-only install, invalid TLS certificate, a login wall,
 * or a firewall/VPN/IP-allowlist block), so the plugin stops silently
 * retrying and surfaces a conclusive message to the admin instead.
 */
export type VerificationFailureReason =
	| 'timeout'
	| 'tls_error'
	| 'network_error'
	| 'http_unauthorized'
	| 'http_forbidden'
	| 'http_error'
	| 'bad_response'
	| 'redirect_refused';
