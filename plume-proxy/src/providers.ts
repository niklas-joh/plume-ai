// src/providers.ts
//
// Upstream provider adapters: request builders, native-body parsers and the
// non-streaming callers. The builders and parsers are shared with the
// streaming path (src/streaming.ts), so a streamed reply is parsed by exactly
// the same code as a JSON one ("parity by construction").

import { strictForms } from './strictSchema';
import type {
	Env,
	NormalizedResponse,
	NormalizedUsage,
	ProxyRequest,
	ToolParam,
} from './types';

/**
 * A ready-to-send upstream HTTP request.
 *
 * @since NEXT_VERSION
 */
export interface UpstreamRequest {
	url: string;
	init: RequestInit;
}

/**
 * Options for the request builders.
 *
 * @since NEXT_VERSION
 */
export interface BuildOptions {
	/** Ask the provider for a server-sent-events stream. */
	stream?: boolean;
}

/**
 * Tools whose arguments the plugin shows while they are still being written,
 * so a managed Claude stream asks Anthropic not to buffer their input
 * (`eager_input_streaming`). Mirrors the PHP tool names in spec §5.2; no other
 * tool gets the flag.
 *
 * @since NEXT_VERSION
 */
export const EAGER_STREAM_TOOLS: readonly string[] = Object.freeze( [
	'chat_response',
	'plan_post',
	'plan_update',
	'submit_post_content',
] );

/**
 * Build a NormalizedUsage, adding the cache fields only when non-zero so a
 * call with no prompt caching keeps exactly the pre-cache response shape.
 *
 * @since NEXT_VERSION
 * @param {number} input      Uncached input tokens.
 * @param {number} output     Output tokens.
 * @param {number} cacheWrite Tokens written to the prompt cache.
 * @param {number} cacheRead  Tokens served from the prompt cache.
 * @return {NormalizedUsage} Normalised usage.
 */
export function buildUsage(
	input: number,
	output: number,
	cacheWrite: number,
	cacheRead: number
): NormalizedUsage {
	const usage: NormalizedUsage = {
		input_tokens: input,
		output_tokens: output,
	};
	if ( cacheWrite > 0 ) {
		usage.cache_creation_input_tokens = cacheWrite;
	}
	if ( cacheRead > 0 ) {
		usage.cache_read_input_tokens = cacheRead;
	}
	return usage;
}

/**
 * Build the tagged error thrown for an upstream non-2xx answer. The handler
 * maps any error carrying a numeric `status` to a 503 `provider_unavailable`.
 *
 * @since NEXT_VERSION
 * @param {string}  label  Error message, e.g. 'Claude API error'.
 * @param {number}  status Upstream HTTP status.
 * @param {unknown} body   Upstream body (never logged).
 * @return {Error} Tagged error.
 */
export function upstreamHttpError(
	label: string,
	status: number,
	body: unknown
): Error {
	return Object.assign( new Error( label ), { status, body } );
}

/**
 * Pull the `error` object out of a provider's JSON error body, or null.
 *
 * @param {unknown} body Upstream body (never logged).
 * @return {Record<string, unknown>|null} The error object.
 */
function upstreamErrorObject( body: unknown ): Record< string, unknown > | null {
	if ( typeof body !== 'object' || body === null ) {
		return null;
	}
	const error = ( body as { error?: unknown } ).error;
	return typeof error === 'object' && error !== null
		? ( error as Record< string, unknown > )
		: null;
}

/**
 * A short, safe label for what Anthropic said: its `error.type`. It is kept
 * only when it is a plain identifier (letters, digits and underscores, up to 64
 * characters), so free text such as an echoed prompt can never reach analytics.
 * The message is never read here.
 *
 * @since NEXT_VERSION
 * @param {unknown} body Upstream body (never logged).
 * @return {string} The label, or '' when there is nothing safe to keep.
 */
export function upstreamErrorType( body: unknown ): string {
	const error = upstreamErrorObject( body );
	if ( ! error ) {
		return '';
	}
	return typeof error.type === 'string' &&
		/^[A-Za-z0-9_]{1,64}$/.test( error.type )
		? error.type
		: '';
}

/**
 * Whether Anthropic refused the call because of where it came from.
 *
 * It says so in its own words, which is better than a country list we would have
 * to keep current: inside its `{ "type": "error", "error": { ... } }` wrapper, a
 * 400 or 403 whose message says access is not allowed from unsupported
 * countries, regions or territories. A bare 403 `permission_error` is also
 * accepted, because that is what the Worker saw from sites in Iran and Russia,
 * and the body was never logged to confirm the text. The catch is that a fault
 * with the Worker's own Anthropic key would read the same way, so narrow this
 * once `upstream_error_type` in analytics shows the real reply.
 *
 * Anything else, including every other 403 and 400, is not a region refusal.
 * The message is only compared here, never stored, logged or forwarded.
 *
 * @since NEXT_VERSION
 * @param {number}  status Upstream HTTP status.
 * @param {unknown} body   Upstream body (never logged).
 * @return {boolean} True for a region refusal.
 */
export function isRegionRefusal( status: number, body: unknown ): boolean {
	const error = upstreamErrorObject( body );
	if ( ! error ) {
		return false;
	}
	const message =
		typeof error.message === 'string' ? error.message.toLowerCase() : '';

	const isAnthropic = ( body as { type?: unknown } ).type === 'error';
	if ( ! isAnthropic || ( status !== 400 && status !== 403 ) ) {
		return false;
	}
	return (
		message.includes( 'unsupported countries, regions' ) ||
		( status === 403 && error.type === 'permission_error' )
	);
}

// Anthropic caches everything up to and including the tool carrying cache_control
// as a single prefix, so marking only the last tool covers the whole array.
function toClaudeTools( tools: ToolParam[], stream: boolean ) {
	// Strict tools get the strict form of their schema, so the API guarantees the
	// arguments match. A tool outside the subset, or past Anthropic's limits, goes
	// as before. The switch is decided upstream by withStrictTools(), which sets
	// `strict: false` on every tool; a client's own value is never read as "on".
	const strict = tools.some( ( t ) => t.strict === false )
		? new Map< number, Record< string, unknown > >()
		: strictForms( tools );
	return tools.map( ( t, i ) => ( {
		name: t.name,
		description: t.description,
		input_schema: strict.get( i ) ?? t.parameters,
		...( strict.has( i ) ? { strict: true } : {} ),
		...( stream && EAGER_STREAM_TOOLS.includes( t.name )
			? { eager_input_streaming: true }
			: {} ),
		...( i === tools.length - 1
			? { cache_control: { type: 'ephemeral' as const } }
			: {} ),
	} ) );
}

// ── Claude ───────────────────────────────────────────────────────────────────

/**
 * Claude Haiku 5.5: the current Haiku, answering the one-shot SEO feature.
 *
 * @since NEXT_VERSION
 */
export const CLAUDE_HAIKU_5_5 = 'claude-haiku-5-5';

/**
 * Claude Haiku 4.5: retained on the chat allow-list so a saved model choice
 * keeps working, and used as the refusal fallback for Claude Haiku 5.5.
 *
 * @since NEXT_VERSION
 */
export const CLAUDE_HAIKU_4_5 = 'claude-haiku-4-5-20251001';

/**
 * Claude Sonnet 5.6: the current Sonnet, answering chat and the Generator.
 *
 * It always thinks and expects its thinking blocks back between tool calls. The
 * Worker returns them to the plugin (`assistant_content`) and chat gives them
 * back. A feature model never serves a request that carries tools, because only
 * chat gives the blocks back.
 *
 * @since NEXT_VERSION
 */
export const CLAUDE_SONNET_5_6 = 'claude-sonnet-5-6';

/**
 * Claude Opus 5.6: the current Opus, on the Pro chat list. It thinks and takes
 * its thinking blocks back as Claude Sonnet 5.6 does.
 *
 * @since NEXT_VERSION
 */
export const CLAUDE_OPUS_5_6 = 'claude-opus-5-6';

/**
 * Claude Opus 4.6: retained on the Pro chat list so a saved model choice keeps
 * working, and the refusal fallback for Claude Opus 5.6.
 *
 * @since NEXT_VERSION
 */
export const CLAUDE_OPUS_4_6 = 'claude-opus-4-6';

/**
 * Claude Sonnet 5.5: on no list, but a KV `config:models` entry can put chat
 * back on it, and a background job sent before the move to 5.6 settles on it.
 *
 * @since NEXT_VERSION
 */
export const CLAUDE_SONNET_5_5 = 'claude-sonnet-5-5';

/**
 * Claude Sonnet 4.6: a Pro chat model, and the refusal fallback for Claude
 * Sonnet 5.6 and 5.5.
 *
 * @since NEXT_VERSION
 */
export const CLAUDE_SONNET_4_6 = 'claude-sonnet-4-6';

/**
 * Newer models that decline some requests the model before them answered
 * (Anthropic's safeguards reply `stop_reason: "refusal"` with HTTP 200), mapped
 * to the model that answers such a request instead. The Worker has never had to
 * handle a refusal on the models it serves today, so a model is added to this
 * list only with its fallback, and a refusal is retried once, never looped.
 *
 * @since NEXT_VERSION
 */
const REFUSAL_FALLBACK_MODELS: Readonly< Record< string, string > > = {
	[ CLAUDE_HAIKU_5_5 ]: CLAUDE_HAIKU_4_5,
	[ CLAUDE_SONNET_5_5 ]: CLAUDE_SONNET_4_6,
	[ CLAUDE_SONNET_5_6 ]: CLAUDE_SONNET_4_6,
	[ CLAUDE_OPUS_5_6 ]: CLAUDE_OPUS_4_6,
};

/**
 * The model that answers when `model` refuses a request, if it has one.
 *
 * @since NEXT_VERSION
 * @param {string} model Served model id.
 * @return {string|undefined} Fallback model id, or undefined.
 */
export function refusalFallbackModel( model: string ): string | undefined {
	return REFUSAL_FALLBACK_MODELS[ model ];
}

/**
 * Models that think by default when a request does not say, with the setting
 * that turns it off or down. Claude Haiku 4.5 never thought, and a short one-shot
 * answer must not have its budget spent on thinking that is billed as output, so
 * calls send this, chat included. Claude Sonnet 5.5 answers `disabled` with a 400:
 * `between_tools` is its lowest setting, and chat adds an effort for it
 * (`CHAT_EFFORT`). Claude Haiku 5.5 takes `disabled`, so its chat turns carry no
 * thinking blocks to give back. Any model not named here is left to its own
 * default. Claude 5.6 is one: its thinking cannot be turned off, so only its
 * effort is set (ALWAYS_THINKING_EFFORT).
 *
 * @since NEXT_VERSION
 */
const MODEL_THINKING: Readonly< Record< string, { type: string } > > = {
	[ CLAUDE_HAIKU_5_5 ]: { type: 'disabled' },
	[ CLAUDE_SONNET_5_5 ]: { type: 'between_tools' },
};

/**
 * Effort level chat sends for a model that thinks. It is the same on every
 * request to that model, because Anthropic answers an effort that differs from
 * one message to the next of a conversation with a 400. `between_tools` works at
 * `high` or below, and Anthropic suggests `medium` or `low` for chat.
 *
 * @since NEXT_VERSION
 */
const CHAT_EFFORT: Readonly< Record< string, string > > = {
	[ CLAUDE_SONNET_5_5 ]: 'medium',
};

/**
 * Models whose thinking cannot be turned off, with the effort every request to
 * them carries, whatever the feature. Effort is the only control, and `low`
 * keeps the thinking, which is billed as output, small. It is constant per model
 * for the same reason as CHAT_EFFORT.
 *
 * @since NEXT_VERSION
 */
const ALWAYS_THINKING_EFFORT: Readonly< Record< string, string > > = {
	[ CLAUDE_SONNET_5_6 ]: 'low',
	[ CLAUDE_OPUS_5_6 ]: 'low',
};

/**
 * Output tokens added to the limit sent upstream for a model that always thinks,
 * because thinking counts towards `max_tokens` and would otherwise eat into a
 * short answer.
 *
 * @since NEXT_VERSION
 */
export const THINKING_HEADROOM_TOKENS = 1024;

// Lets a request ask the API to drop a replayed thinking block it can no longer
// verify, instead of refusing the whole request.
const THINKING_BINDING_BETA = 'thinking-binding-controls-2026-08-01';

/**
 * Whether any message gives a thinking block back to the model.
 *
 * @param {unknown} messages Request messages.
 * @return {boolean} True if one does.
 */
function replaysThinking( messages: unknown ): boolean {
	return (
		Array.isArray( messages ) &&
		messages.some( ( message ) => {
			const content = ( message as { content?: unknown } | null )?.content;
			return (
				Array.isArray( content ) &&
				content.some( ( block ) => {
					const type = ( block as { type?: unknown } | null )?.type;
					return type === 'thinking' || type === 'redacted_thinking';
				} )
			);
		} )
	);
}

/**
 * The headers of a request to the Messages or Message Batches API. A batch needs
 * the same beta header as a direct call when its parameters use the beta.
 *
 * @since NEXT_VERSION
 * @param {Record<string, unknown>} params Messages API parameters.
 * @param {Env}                     env    Worker environment.
 * @return {Record<string, string>} Request headers.
 */
export function claudeHeaders(
	params: Record< string, unknown >,
	env: Env
): Record< string, string > {
	const thinking = params.thinking as { block_binding?: unknown } | undefined;
	return {
		'x-api-key': env.ANTHROPIC_API_KEY,
		'anthropic-version': '2023-06-01',
		'content-type': 'application/json',
		...( thinking?.block_binding
			? { 'anthropic-beta': THINKING_BINDING_BETA }
			: {} ),
	};
}

/**
 * The Messages API parameters for one Claude call: the body of a direct request
 * and the `params` of a batch request, so the two can never drift. Never sets
 * `stream` unless asked, which a batch must not.
 *
 * @since NEXT_VERSION
 * @param {ProxyRequest} body          Proxy request.
 * @param {string}       resolvedModel Served model id.
 * @param {number}       maxTokens     Clamped max tokens.
 * @param {boolean}      [stream]      Whether the request streams.
 * @return {Record<string, unknown>} Request parameters.
 */
export function buildClaudeParams(
	body: ProxyRequest,
	resolvedModel: string,
	maxTokens: number,
	stream = false
): Record< string, unknown > {
	const alwaysThinking = ALWAYS_THINKING_EFFORT[ resolvedModel ];
	const claudeBody: Record< string, unknown > = {
		model: resolvedModel,
		max_tokens: alwaysThinking
			? maxTokens + THINKING_HEADROOM_TOKENS
			: maxTokens,
		messages: body.messages,
	};
	if ( body.system ) {
		claudeBody.system = body.system;
	}
	const effort =
		alwaysThinking ??
		( body.feature === 'chat' ? CHAT_EFFORT[ resolvedModel ] : undefined );
	if ( MODEL_THINKING[ resolvedModel ] ) {
		claudeBody.thinking = { ...MODEL_THINKING[ resolvedModel ] };
	}
	// A turn can change the tools after the model has thought (plugins drop the
	// plan tools after refused plans), which the API would answer with a 400.
	if ( alwaysThinking && replaysThinking( body.messages ) ) {
		claudeBody.thinking = {
			type: 'adaptive',
			block_binding: { prefix_mismatch_behavior: 'drop_block' },
		};
	}
	if ( effort ) {
		claudeBody.output_config = { effort };
	}
	if ( body.tools && body.tools.length > 0 ) {
		claudeBody.tools = toClaudeTools( body.tools, stream );
	}
	if ( stream ) {
		claudeBody.stream = true;
	}
	return claudeBody;
}

/**
 * Build the Anthropic Messages API request.
 *
 * @since NEXT_VERSION
 * @param {ProxyRequest} body          Proxy request.
 * @param {string}       resolvedModel Served model id.
 * @param {number}       maxTokens     Clamped max tokens.
 * @param {Env}          env           Worker environment.
 * @param {BuildOptions} [opts]        Build options.
 * @return {UpstreamRequest} Request to send.
 */
export function buildClaudeRequest(
	body: ProxyRequest,
	resolvedModel: string,
	maxTokens: number,
	env: Env,
	opts: BuildOptions = {}
): UpstreamRequest {
	const claudeBody = buildClaudeParams(
		body,
		resolvedModel,
		maxTokens,
		opts.stream === true
	);
	return {
		url: 'https://api.anthropic.com/v1/messages',
		init: {
			method: 'POST',
			headers: claudeHeaders( claudeBody, env ),
			body: JSON.stringify( claudeBody ),
		},
	};
}

/**
 * Parse a native Anthropic Messages body into the normalised response.
 *
 * @since NEXT_VERSION
 * @param {Record<string, unknown>} result Native response body.
 * @return {NormalizedResponse} Normalised response.
 */
export function parseClaudeResult(
	result: Record< string, unknown >
): NormalizedResponse {
	const blocks = Array.isArray( result.content )
		? ( result.content as Array< {
				type: string;
				text?: string;
				id?: string;
				name?: string;
				input?: Record< string, unknown >;
		  } & Record< string, unknown > > )
		: [];
	const rawUsage = ( result.usage as
		| {
				input_tokens: number;
				output_tokens: number;
				cache_creation_input_tokens?: number;
				cache_read_input_tokens?: number;
		  }
		| undefined ) ?? { input_tokens: 0, output_tokens: 0 };
	// Anthropic's input_tokens already excludes cache writes and reads, so the
	// cache counts are additive rather than a split of input_tokens.
	const usage = buildUsage(
		rawUsage.input_tokens,
		rawUsage.output_tokens,
		rawUsage.cache_creation_input_tokens ?? 0,
		rawUsage.cache_read_input_tokens ?? 0
	);

	const textBlock = blocks.find( ( b ) => b.type === 'text' && b.text );
	const toolBlocks = blocks.filter(
		( b ) => b.type === 'tool_use' && b.id && b.name
	);
	const textContent = textBlock?.text ?? '';
	// Kept so an answer with no text can be logged with its cause. Only a plain
	// identifier is carried, so nothing else can reach the logs.
	const stopReason =
		typeof result.stop_reason === 'string' &&
		/^[A-Za-z0-9_]{1,64}$/.test( result.stop_reason )
			? result.stop_reason
			: undefined;

	if ( toolBlocks.length > 0 ) {
		const assistantContent = assistantContentOf( blocks );
		return {
			content: textContent,
			usage,
			...( stopReason ? { stop_reason: stopReason } : {} ),
			...( assistantContent ? { assistant_content: assistantContent } : {} ),
			tool_calls: toolBlocks.map( ( b ) => ( {
				id: b.id as string,
				name: b.name as string,
				arguments: ( b.input as Record< string, unknown > ) ?? {},
			} ) ),
		};
	}

	return {
		content: textContent,
		usage,
		...( stopReason ? { stop_reason: stopReason } : {} ),
	};
}

/**
 * The assistant turn of a reply that has tool calls and thinking blocks, to be
 * given back to the model with the tool results. Thinking blocks are copied
 * whole: the API rejects an edited one, and a dropped one is not allowed on a
 * model that expects them. A text block with no text and a tool block with no id
 * or name are left out, as `tool_calls` leaves them out, because the API rejects
 * the first and the second would be a call the plugin never answers.
 *
 * @since NEXT_VERSION
 * @param {Array<Record<string, unknown>>} blocks Content blocks of the reply.
 * @return {Array<Record<string, unknown>>|undefined} The turn, or undefined when
 *                                                    the reply has no thinking.
 */
function assistantContentOf(
	blocks: Array< Record< string, unknown > >
): Array< Record< string, unknown > > | undefined {
	const turn: Array< Record< string, unknown > > = [];
	let thinks = false;
	for ( const block of blocks ) {
		if ( block.type === 'thinking' || block.type === 'redacted_thinking' ) {
			thinks = true;
			turn.push( { ...block } );
		} else if ( block.type === 'text' && block.text ) {
			turn.push( { type: 'text', text: block.text } );
		} else if ( block.type === 'tool_use' && block.id && block.name ) {
			turn.push( {
				type: 'tool_use',
				id: block.id,
				name: block.name,
				input: block.input ?? {},
			} );
		}
	}
	return thinks ? turn : undefined;
}

/**
 * The category Anthropic gave a refusal, or null when it gave none or gave
 * something that is not plain text, so nothing else can reach the logs.
 *
 * @since NEXT_VERSION
 * @param {unknown} stopDetails The reply's `stop_details`, if any.
 * @return {string|null} Category such as "cyber", or null.
 */
export function refusalCategory( stopDetails: unknown ): string | null {
	const category = ( stopDetails as { category?: unknown } | null )?.category;
	return typeof category === 'string' ? category.slice( 0, 40 ) : null;
}

/**
 * Whether a reply's tool calls could not be held to their schema. None of such a
 * reply may be used.
 *
 * @since NEXT_VERSION
 * @param {unknown} stopReason The reply's `stop_reason`.
 * @return {boolean} True if it must be thrown away.
 */
export function schemaEnforcementFailed( stopReason: unknown ): boolean {
	return stopReason === 'schema_enforcement_failed';
}

/**
 * Call Claude without streaming.
 *
 * A model listed in REFUSAL_FALLBACK_MODELS that refuses the request is retried
 * once on its fallback, so the caller gets an answer rather than empty text. A
 * reply that stopped because a strict tool could not be enforced is thrown away
 * and asked for once more.
 *
 * @since NEXT_VERSION
 * @param {ProxyRequest} body             Proxy request.
 * @param {string}       resolvedModel    Served model id.
 * @param {number}       clampedMaxTokens Clamped max tokens.
 * @param {Env}          env              Worker environment.
 * @return {Promise<NormalizedResponse>} Normalised response.
 */
export async function callClaude(
	body: ProxyRequest,
	resolvedModel: string,
	clampedMaxTokens: number,
	env: Env
): Promise< NormalizedResponse > {
	const send = async (
		model: string
	): Promise< { response: Response; result: Record< string, unknown > } > => {
		const { url, init } = buildClaudeRequest(
			body,
			model,
			clampedMaxTokens,
			env
		);
		const response = await fetch( url, init );
		return {
			response,
			result: ( await response.json() ) as Record< string, unknown >,
		};
	};

	let served = resolvedModel;
	let { response, result } = await send( served );
	const fallback = refusalFallbackModel( resolvedModel );
	if ( response.ok && result.stop_reason === 'refusal' && fallback ) {
		// Category only: never the prompt or the reply.
		console.log( 'claude_refusal_fallback', {
			from: resolvedModel,
			to: fallback,
			category: refusalCategory( result.stop_details ),
		} );
		served = fallback;
		( { response, result } = await send( served ) );
	}
	if ( response.ok && schemaEnforcementFailed( result.stop_reason ) ) {
		// eslint-disable-next-line no-console
		console.log( 'claude_schema_enforcement_failed', { model: served } );
		( { response, result } = await send( served ) );
		if ( response.ok && schemaEnforcementFailed( result.stop_reason ) ) {
			// Nothing in the reply may be used, so it reads as the provider failing.
			throw upstreamHttpError( 'Claude schema enforcement failed', 503, {
				error: { type: 'schema_enforcement_failed' },
			} );
		}
	}
	if ( ! response.ok ) {
		throw upstreamHttpError( 'Claude API error', response.status, result );
	}
	return parseClaudeResult( result );
}
