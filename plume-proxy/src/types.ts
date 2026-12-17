// src/types.ts

import type { LicenceReconcileQueue } from './freemius/reconcileQueue';
import type { RegistrationQuota } from './registrationQuota';
import type { UsageCounter } from './usageCounter';

export interface Env {
	USAGE_KV: KVNamespace;
	/**
	 * Durable Object namespace holding each site's monthly credit counters (#1121).
	 * Optional: an absent binding keeps the KV counters.
	 *
	 * @since NEXT_VERSION
	 */
	USAGE_COUNTER?: DurableObjectNamespace< UsageCounter >;
	/**
	 * `kv` keeps the old KV counters even when `USAGE_COUNTER` is bound; any other
	 * value (or none) uses the Durable Object when it is bound.
	 *
	 * @since NEXT_VERSION
	 */
	USAGE_BACKEND?: string;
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
	 * Burst limiter for site registration, keyed on scope and network (ASN). Optional: absent or failing means allow.
	 */
	REGISTRATION_ASN_LIMITER?: RateLimit;
	/**
	 * Burst limiter for new sites, keyed on the client IP (IPv6: its /64), checked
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
	OPENAI_API_KEY: string;
	GEMINI_API_KEY: string;
	// PROXY_SIGNATURE_SECRET intentionally removed — replaced by site token Bearer auth.
	/** Present only in non-production environments; gates /dev/* endpoints to return 404 in production. */
	DEV_ENDPOINTS_ENABLED?: string;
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
	 * existed) still decode; the Worker treats absent secrets as "no push".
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
export type Provider = 'claude' | 'openai' | 'gemini';

/**
 * Provider-agnostic token usage for one upstream call.
 *
 * `input_tokens` never includes cached tokens: Anthropic already reports them
 * separately, and the OpenAI/Gemini adapters subtract their cached count from
 * the prompt total so no token is billed twice. The cache fields are only set
 * when the provider reported a non-zero value, so a call with no caching has
 * exactly the same shape as before.
 */
export interface NormalizedUsage {
	input_tokens: number;
	output_tokens: number;
	/** Tokens written to the prompt cache (Anthropic only). @since NEXT_VERSION */
	cache_creation_input_tokens?: number;
	/** Tokens served from the prompt cache (all providers). @since NEXT_VERSION */
	cache_read_input_tokens?: number;
}

export interface NormalizedResponse {
	content: string;
	usage: NormalizedUsage;
	/**
	 * Claude only: why the model stopped, as a plain identifier (for example
	 * `max_tokens`). Read to log an answer with no text; never sent to the caller.
	 */
	stop_reason?: string;
	tool_calls?: Array< {
		id: string;
		name: string;
		arguments: Record< string, unknown >;
		/**
		 * Gemini-only. Must be echoed back verbatim on the functionCall part when this
		 * tool-use turn is replayed on the next request — Gemini 3.x rejects a
		 * functionCall part that omits it ("required thought_signature").
		 */
		thoughtSignature?: string;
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
	/** Plain string for OpenAI/Gemini; SystemBlock[] for Claude with prompt caching. */
	system?: string | SystemBlock[];
	tools?: ToolParam[];
	provider?: 'claude' | 'openai' | 'gemini';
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
	/**
	 * Ask the model to call one of the offered tools instead of answering in
	 * plain text. Only exactly `'any'` counts, and only when the KV switch and
	 * the model allow-list in `config:models` agree (see prepareChat()); anything
	 * else is dropped before the request leaves the Worker.
	 *
	 * @since NEXT_VERSION
	 */
	tool_choice?: 'any';
}

/**
 * One chat history message as the plugin sends it.
 *
 * Besides plain `{ role, content }` turns, this covers the provider-shaped
 * tool-exchange messages built by ChatRestController::append_tool_exchange():
 * Claude-shaped block arrays in `content`, OpenAI-shaped assistant `tool_calls`
 * plus `role: 'tool'` results, and Gemini-shaped `role: 'model'` turns with `parts`.
 */
export interface MessageParam {
	role: 'user' | 'assistant' | 'model' | 'tool' | 'system';
	/** Plain text, or Claude content blocks (text/tool_use/tool_result). */
	content?: string | Array< Record< string, unknown > >;
	/**
	 * Pre-built Gemini-native parts (functionCall/functionResponse) for tool-exchange
	 * turns — set by ChatRestController::append_tool_exchange()'s 'gemini' case
	 * instead of `content`. callGemini() must forward these verbatim rather than
	 * re-wrapping `content`, since Gemini rejects a Part with none of its oneof
	 * fields (text/functionCall/functionResponse/...) initialized.
	 */
	parts?: Array< Record< string, unknown > >;
	/**
	 * OpenAI-shaped tool calls on an assistant turn. `arguments` is the
	 * JSON-encoded tool input (`"[]"` for a tool called with no input).
	 *
	 * @since NEXT_VERSION
	 */
	tool_calls?: Array< {
		id: string;
		type?: string;
		function: { name: string; arguments: string };
	} >;
	/**
	 * Id of the tool call a `role: 'tool'` message answers (OpenAI shape).
	 *
	 * @since NEXT_VERSION
	 */
	tool_call_id?: string;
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
	 * Managed providers served for chat. Claude is always included; unknown
	 * slugs are dropped; absent or not an array → compiled default
	 * (DEFAULT_ENABLED_PROVIDERS in index.ts).
	 *
	 * @since NEXT_VERSION
	 */
	enabled_providers?: string[];
	/**
	 * Kill switch for forced tool choice on the managed route. On by default:
	 * absent or exactly `true` leaves it on, and any other value (`false`
	 * included) turns it off.
	 *
	 * @since NEXT_VERSION
	 */
	force_tool_choice?: boolean;
	/**
	 * Kill switch for strict tool definitions on the managed Claude route. On by
	 * default: absent or exactly `true` leaves it on, and any other value
	 * (`false` included) turns it off.
	 *
	 * @since NEXT_VERSION
	 */
	strict_tools?: boolean;
	/**
	 * Models allowed to receive a forced tool choice. Absent or not an array
	 * gives the compiled default (DEFAULT_TOOL_CHOICE_MODELS in index.ts).
	 *
	 * @since NEXT_VERSION
	 */
	tool_choice_models?: string[];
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
	/** Sanitised enabled providers, in canonical order; always contains Claude. */
	enabledProviders: Provider[];
	/** Whether forced tool choice may be sent upstream at all; on unless KV turns it off. */
	forceToolChoice: boolean;
	/** Whether Claude tool definitions are sent with `strict: true`; on unless KV turns it off. */
	strictTools: boolean;
	/** Models that may receive a forced tool choice when the switch is on. */
	toolChoiceModels: string[];
}

/**
 * Which provider and model actually serve a /v1/chat request.
 *
 * @since NEXT_VERSION
 */
export interface ChatRoute {
	/** Provider the client asked for. */
	requestedProvider: Provider;
	/** Provider that serves the request. */
	provider: Provider;
	/** Model that serves the request; reported back to the client and used for billing. */
	model: string;
	/**
	 * TEMPORARY(#1020): true when a disabled provider is served by Claude.
	 * On removal: delete this field (disabled providers then get a 400).
	 */
	substituted: boolean;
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
