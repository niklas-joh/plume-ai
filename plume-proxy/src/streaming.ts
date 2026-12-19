// src/streaming.ts
//
// Server-sent-events streaming for /v1/chat (spec §5.3). Reads a provider's
// native SSE stream, re-emits it in the provider-independent wire format, and
// rebuilds the provider's native final body so the reply is parsed by the
// same parseXResult() as the JSON path ("parity by construction").
//
// Never log or emit prompt text, upstream bodies or error messages here.

import type { Env, NormalizedResponse, NormalizedUsage, ProxyRequest } from './types';
import {
	buildClaudeRequest,
	buildGeminiRequest,
	buildOpenAIRequest,
	buildUsage,
	parseClaudeResult,
	parseGeminiResult,
	parseOpenAIResult,
	refusalCategory,
	refusalFallbackModel,
	upstreamHttpError,
	type UpstreamRequest,
} from './providers';

/**
 * Client-facing text of a provider failure. Non-localised fallback only: the
 * plugin maps on `code` and renders its own translatable string.
 *
 * @since NEXT_VERSION
 */
export const PROVIDER_UNAVAILABLE_TEXT = 'This AI model is temporarily unavailable.';

/**
 * Client-facing fallback text when a provider refuses a call because of the
 * region it came from. The plugin maps on `code` and shows its own translated
 * copy, so this is never shown to people.
 *
 * @since NEXT_VERSION
 */
export const REGION_UNSUPPORTED_TEXT =
	'The managed service is not available in the region this site is hosted in.';

/**
 * Client-facing fallback text when a generator or seo call answered with no
 * text. Neutral because both features share it. The plugin maps on `code` and
 * shows its own translatable copy, so this is only read by an older plugin.
 *
 * @since NEXT_VERSION
 */
export const EMPTY_ANSWER_TEXT =
	'The AI model returned no text, so nothing was charged. Please try again.';

/**
 * Client-facing text of an unexpected Worker fault.
 *
 * @since NEXT_VERSION
 */
export const INTERNAL_ERROR_TEXT = 'Internal proxy error';

/**
 * How long a cancelled OpenAI stream keeps reading for its usage chunk.
 * Deliberately below the spec's 30 s: Workers keep waitUntil() alive for about
 * 30 s after the client disconnects, and the drain, the usage write and the
 * metric must all fit inside that window.
 *
 * @since NEXT_VERSION
 */
export const OPENAI_CANCEL_DRAIN_MS = 20_000;

/** Characters per token used when a token count has to be estimated. */
const CHARS_PER_TOKEN = 4;

/**
 * One provider-independent wire event (spec §5.3). `credits` and `done` are
 * added by the handler, not by the streamer.
 *
 * `index` on the tool events is the tool call's position in the final
 * `tool_calls` array.
 *
 * @since NEXT_VERSION
 */
export type WireEvent =
	| { event: 'start'; data: { model: string; usage?: NormalizedUsage } }
	| { event: 'text'; data: { delta: string } }
	| { event: 'tool_start'; data: { index: number; id: string; name: string } }
	| { event: 'tool_delta'; data: { index: number; partial_json: string } }
	| {
			event: 'error';
			data: {
				code: 'provider_unavailable' | 'internal_error';
				error: string;
			};
	  };

/**
 * The normalised result of a stream, complete or partial.
 *
 * @since NEXT_VERSION
 */
export interface StreamFinal extends NormalizedResponse {
	/** True when the stream was cancelled before the upstream finished. */
	partial: boolean;
	/** True when any usage figure was estimated (logged, never sent). */
	estimated: boolean;
}

/**
 * How an upstream stream ended. Exactly one is produced per stream.
 *
 * @since NEXT_VERSION
 */
export type StreamOutcome =
	| { kind: 'complete'; final: StreamFinal }
	| { kind: 'cancelled'; final: StreamFinal }
	| { kind: 'error'; error: unknown; code: 'upstream_stream' | 'internal' };

/**
 * An open upstream stream.
 *
 * @since NEXT_VERSION
 */
export interface UpstreamStream {
	/** Wire events; always closes normally, an error is sent in-band. */
	events: ReadableStream< WireEvent >;
	/**
	 * Settle-once outcome. Resolves (never rejects) on every path: complete,
	 * cancel, mid-stream error, broken body or a Worker throw.
	 */
	outcome: Promise< StreamOutcome >;
	/** Best current usage estimate, for the `credits` event. */
	estimateUsage(): NormalizedUsage;
}

/**
 * Thrown for a failure on the upstream's side once the stream is open: an
 * upstream `error` event, a broken body or an unparseable chunk.
 *
 * @since NEXT_VERSION
 */
export class UpstreamStreamError extends Error {
	constructor( reason: string ) {
		super( reason );
		this.name = 'UpstreamStreamError';
	}
}

// ── SSE parsing ──────────────────────────────────────────────────────────────

/**
 * One parsed server-sent event.
 *
 * @since NEXT_VERSION
 */
export interface SseMessage {
	event?: string;
	data: string;
}

/**
 * Incremental SSE reader. `next()` calls are serialised, so a cancel drain and
 * a pending pull can share one reader without losing or reordering messages.
 *
 * @since NEXT_VERSION
 */
export class SseReader {
	private readonly reader: ReadableStreamDefaultReader< Uint8Array >;
	// Decoding here, not through a TextDecoderStream, saves a stream hop per
	// upstream chunk. Stream mode keeps a multi-byte character that is split
	// across two chunks intact.
	private readonly decoder = new TextDecoder();
	private buffer = '';
	private event: string | undefined;
	private data: string[] = [];
	private readonly queue: SseMessage[] = [];
	private done = false;
	private chain: Promise< unknown > = Promise.resolve();

	/**
	 * @param {ReadableStream<Uint8Array>} body Upstream body.
	 */
	constructor( body: ReadableStream< Uint8Array > ) {
		this.reader = body.getReader();
	}

	/**
	 * Read the next message.
	 *
	 * @return {Promise<SseMessage|null>} The message, or null at the end of the body.
	 */
	next(): Promise< SseMessage | null > {
		const result = this.chain.then( () => this.read() );
		this.chain = result.catch( () => undefined );
		return result;
	}

	/** Release the upstream body. Never throws. */
	async cancel(): Promise< void > {
		try {
			await this.reader.cancel();
		} catch {
			// Already errored or closed.
		}
	}

	private async read(): Promise< SseMessage | null > {
		while ( this.queue.length === 0 ) {
			if ( this.done ) {
				return null;
			}
			let chunk: ReadableStreamReadResult< Uint8Array >;
			try {
				chunk = await this.reader.read();
			} catch {
				throw new UpstreamStreamError( 'upstream body failed' );
			}
			if ( chunk.done ) {
				this.done = true;
				// Flushes a character the last chunk left half sent.
				this.buffer += this.decoder.decode();
				if ( this.buffer !== '' ) {
					this.line( this.buffer );
					this.buffer = '';
				}
				this.dispatch();
			} else {
				this.feed( this.decoder.decode( chunk.value, { stream: true } ) );
			}
		}
		return this.queue.shift() ?? null;
	}

	private feed( text: string ): void {
		this.buffer += text;
		let newline = this.buffer.indexOf( '\n' );
		while ( newline !== -1 ) {
			this.line( this.buffer.slice( 0, newline ) );
			this.buffer = this.buffer.slice( newline + 1 );
			newline = this.buffer.indexOf( '\n' );
		}
	}

	private line( raw: string ): void {
		const text = raw.endsWith( '\r' ) ? raw.slice( 0, -1 ) : raw;
		if ( text === '' ) {
			this.dispatch();
			return;
		}
		if ( text.startsWith( ':' ) ) {
			return;
		}
		const colon = text.indexOf( ':' );
		const field = colon === -1 ? text : text.slice( 0, colon );
		let value = colon === -1 ? '' : text.slice( colon + 1 );
		if ( value.startsWith( ' ' ) ) {
			value = value.slice( 1 );
		}
		if ( field === 'event' ) {
			this.event = value;
		} else if ( field === 'data' ) {
			this.data.push( value );
		}
	}

	private dispatch(): void {
		if ( this.data.length > 0 ) {
			this.queue.push( {
				...( this.event !== undefined ? { event: this.event } : {} ),
				data: this.data.join( '\n' ),
			} );
		}
		this.event = undefined;
		this.data = [];
	}
}

/**
 * Iterate the messages of an SSE body.
 *
 * @since NEXT_VERSION
 * @param {ReadableStream<Uint8Array>} body SSE body.
 * @return {AsyncGenerator<SseMessage>} Messages in order.
 */
export async function* parseSse(
	body: ReadableStream< Uint8Array >
): AsyncGenerator< SseMessage > {
	const reader = new SseReader( body );
	for ( let msg = await reader.next(); msg; msg = await reader.next() ) {
		yield msg;
	}
}

/**
 * Encode one SSE message.
 *
 * @since NEXT_VERSION
 * @param {string}  event Event name.
 * @param {unknown} data  JSON-serialisable payload.
 * @return {string} Encoded message, terminated by a blank line.
 */
export function encodeSse( event: string, data: unknown ): string {
	return `event: ${ event }\ndata: ${ JSON.stringify( data ) }\n\n`;
}

function parseJson( data: string ): Record< string, unknown > {
	try {
		const parsed: unknown = JSON.parse( data );
		if ( parsed && typeof parsed === 'object' && ! Array.isArray( parsed ) ) {
			return parsed as Record< string, unknown >;
		}
	} catch {
		// Fall through.
	}
	throw new UpstreamStreamError( 'unparseable upstream chunk' );
}

function estimateTokens( chars: number ): number {
	return Math.ceil( chars / CHARS_PER_TOKEN );
}

function num( value: unknown ): number {
	return typeof value === 'number' && Number.isFinite( value ) ? value : 0;
}

// ── Accumulators ─────────────────────────────────────────────────────────────

/**
 * Usage of a cancelled call.
 *
 * @since NEXT_VERSION
 */
export interface PartialUsage {
	usage: NormalizedUsage;
	estimated: boolean;
}

/**
 * Turns one provider's SSE messages into wire events and rebuilds its native
 * final body.
 *
 * @since NEXT_VERSION
 */
export interface Accumulator {
	/** Characters of text and tool arguments produced so far. */
	readonly streamedChars: number;
	/**
	 * True once the provider's own end marker has arrived (Claude message_stop,
	 * OpenAI [DONE], Gemini finishReason). A body that ends before it is an error.
	 */
	readonly ended: boolean;
	/** True once the provider has reported real usage (no estimate needed). */
	readonly usageKnown: boolean;
	push( msg: SseMessage ): WireEvent[];
	finalBody( fallbackInput: number ): Record< string, unknown >;
	finalResponse( fallbackInput: number ): NormalizedResponse;
	partialUsage( fallbackInput: number, maxTokens: number ): PartialUsage;
}

type ClaudeBlock =
	| { type: 'text'; text: string }
	| { type: 'tool_use'; id: string; name: string; json: string; ordinal: number }
	// Kept whole so the model's next call can be given them back unchanged.
	| { type: 'thinking'; thinking: string; signature: string }
	| { type: 'redacted_thinking'; data: string }
	| { type: 'other' };

/**
 * Anthropic Messages stream accumulator.
 *
 * @since NEXT_VERSION
 */
export class ClaudeAccumulator implements Accumulator {
	streamedChars = 0;
	ended = false;
	get usageKnown(): boolean {
		return this.sawStart;
	}
	private sawStart = false;
	private input = 0;
	private output = 0;
	private cacheWrite = 0;
	private cacheRead = 0;
	private stopReason: unknown = null;
	private stopDetails: unknown = null;
	private readonly blocks = new Map< number, ClaudeBlock >();
	private replyTextIndex: number | null = null;
	private toolCount = 0;

	/**
	 * @param {string} model Served model, reported in `start`.
	 */
	constructor( private readonly model: string ) {}

	/** True once the stream has said the model declined the request. */
	get refused(): boolean {
		return this.stopReason === 'refusal';
	}

	/** The category Anthropic gave the refusal (plain text only), or null. */
	get refusalCategory(): string | null {
		return refusalCategory( this.stopDetails );
	}

	push( msg: SseMessage ): WireEvent[] {
		const data = parseJson( msg.data );
		const type = typeof data.type === 'string' ? data.type : msg.event;
		switch ( type ) {
			case 'message_start':
				return this.onStart( data );
			case 'content_block_start':
				return this.onBlockStart( data );
			case 'content_block_delta':
				return this.onDelta( data );
			case 'message_delta': {
				const delta = data.delta as
					| { stop_reason?: unknown; stop_details?: unknown }
					| undefined;
				if ( delta?.stop_reason !== undefined ) {
					this.stopReason = delta.stop_reason;
				}
				if ( delta?.stop_details !== undefined ) {
					this.stopDetails = delta.stop_details;
				}
				this.takeUsage( data.usage );
				return [];
			}
			case 'message_stop':
				this.ended = true;
				return [];
			case 'error':
				throw new UpstreamStreamError( 'upstream error event' );
			default:
				return [];
		}
	}

	private onStart( data: Record< string, unknown > ): WireEvent[] {
		if ( this.sawStart ) {
			return [];
		}
		this.sawStart = true;
		const message = ( data.message ?? {} ) as { usage?: unknown };
		this.takeUsage( message.usage );
		return [
			{
				event: 'start',
				data: {
					model: this.model,
					usage: buildUsage(
						this.input,
						this.output,
						this.cacheWrite,
						this.cacheRead
					),
				},
			},
		];
	}

	// message_delta usage is cumulative: its output_tokens replaces the earlier
	// figure, and it may repeat or omit message_start's input and cache counts,
	// so those keep the maximum seen.
	private takeUsage( raw: unknown ): void {
		if ( ! raw || typeof raw !== 'object' ) {
			return;
		}
		const u = raw as Record< string, unknown >;
		this.input = Math.max( this.input, num( u.input_tokens ) );
		if ( typeof u.output_tokens === 'number' ) {
			this.output = num( u.output_tokens );
		}
		this.cacheWrite = Math.max(
			this.cacheWrite,
			num( u.cache_creation_input_tokens )
		);
		this.cacheRead = Math.max( this.cacheRead, num( u.cache_read_input_tokens ) );
	}

	private onBlockStart( data: Record< string, unknown > ): WireEvent[] {
		const index = num( data.index );
		const block = ( data.content_block ?? {} ) as Record< string, unknown >;
		if ( block.type === 'text' ) {
			this.blocks.set( index, { type: 'text', text: '' } );
			const initial = typeof block.text === 'string' ? block.text : '';
			return initial ? this.appendText( index, initial ) : [];
		}
		if ( block.type === 'tool_use' ) {
			const id = typeof block.id === 'string' ? block.id : '';
			const name = typeof block.name === 'string' ? block.name : '';
			// Mirrors parseClaudeResult(), which drops a tool block without id or name.
			const ordinal = id && name ? this.toolCount++ : -1;
			this.blocks.set( index, { type: 'tool_use', id, name, json: '', ordinal } );
			return ordinal >= 0
				? [ { event: 'tool_start', data: { index: ordinal, id, name } } ]
				: [];
		}
		if ( block.type === 'thinking' ) {
			this.blocks.set( index, {
				type: 'thinking',
				thinking: typeof block.thinking === 'string' ? block.thinking : '',
				signature: typeof block.signature === 'string' ? block.signature : '',
			} );
			return [];
		}
		if ( block.type === 'redacted_thinking' ) {
			this.blocks.set( index, {
				type: 'redacted_thinking',
				data: typeof block.data === 'string' ? block.data : '',
			} );
			return [];
		}
		this.blocks.set( index, { type: 'other' } );
		return [];
	}

	private onDelta( data: Record< string, unknown > ): WireEvent[] {
		const index = num( data.index );
		const delta = ( data.delta ?? {} ) as Record< string, unknown >;
		if ( delta.type === 'text_delta' && typeof delta.text === 'string' ) {
			if ( ! this.blocks.has( index ) ) {
				this.blocks.set( index, { type: 'text', text: '' } );
			}
			return this.appendText( index, delta.text );
		}
		if ( delta.type === 'thinking_delta' || delta.type === 'signature_delta' ) {
			const block = this.blocks.get( index );
			if ( block?.type === 'thinking' ) {
				if ( delta.type === 'thinking_delta' ) {
					block.thinking +=
						typeof delta.thinking === 'string' ? delta.thinking : '';
				} else if ( typeof delta.signature === 'string' ) {
					block.signature = delta.signature;
				}
			}
			return [];
		}
		if (
			delta.type === 'input_json_delta' &&
			typeof delta.partial_json === 'string'
		) {
			const block = this.blocks.get( index );
			if ( block?.type !== 'tool_use' ) {
				return [];
			}
			block.json += delta.partial_json;
			this.streamedChars += delta.partial_json.length;
			return block.ordinal >= 0 && delta.partial_json !== ''
				? [
						{
							event: 'tool_delta',
							data: {
								index: block.ordinal,
								partial_json: delta.partial_json,
							},
						},
				  ]
				: [];
		}
		return [];
	}

	private appendText( index: number, text: string ): WireEvent[] {
		const block = this.blocks.get( index );
		if ( block?.type !== 'text' ) {
			return [];
		}
		block.text += text;
		this.streamedChars += text.length;
		// parseClaudeResult() keeps only the first non-empty text block, so only
		// that block streams; later blocks are kept for the final body only.
		if ( this.replyTextIndex === null && text !== '' ) {
			this.replyTextIndex = index;
		}
		return this.replyTextIndex === index && text !== ''
			? [ { event: 'text', data: { delta: text } } ]
			: [];
	}

	finalBody( fallbackInput: number ): Record< string, unknown > {
		const content = [ ...this.blocks.entries() ]
			.sort( ( a, b ) => a[ 0 ] - b[ 0 ] )
			.map( ( [ , block ] ) => {
				if ( block.type === 'text' ) {
					return { type: 'text', text: block.text };
				}
				if ( block.type === 'tool_use' ) {
					return {
						type: 'tool_use',
						id: block.id,
						name: block.name,
						input: parseToolInput( block.json, block.name ),
					};
				}
				if ( block.type === 'thinking' ) {
					// Without its signature a block cannot be given back, so it is
					// left out rather than sent half made.
					return block.signature
						? {
								type: 'thinking',
								thinking: block.thinking,
								signature: block.signature,
						  }
						: { type: 'other' };
				}
				if ( block.type === 'redacted_thinking' ) {
					return { type: 'redacted_thinking', data: block.data };
				}
				return { type: 'other' };
			} );
		return {
			content,
			stop_reason: this.stopReason,
			usage: {
				input_tokens: this.sawStart ? this.input : fallbackInput,
				output_tokens: this.output,
				cache_creation_input_tokens: this.cacheWrite,
				cache_read_input_tokens: this.cacheRead,
			},
		};
	}

	finalResponse( fallbackInput: number ): NormalizedResponse {
		return parseClaudeResult( this.finalBody( fallbackInput ) );
	}

	partialUsage( fallbackInput: number, maxTokens: number ): PartialUsage {
		const output = Math.min(
			Math.max( this.output, estimateTokens( this.streamedChars ) ),
			maxTokens
		);
		return {
			usage: buildUsage(
				this.sawStart ? this.input : fallbackInput,
				output,
				this.cacheWrite,
				this.cacheRead
			),
			estimated: ! this.sawStart,
		};
	}
}

/**
 * Parse a Claude tool's accumulated arguments. With eager input streaming the
 * API no longer validates them, so invalid or truncated JSON becomes `{}`; the
 * plugin's required-argument checks then report a tool error.
 *
 * @param {string} json Accumulated `partial_json`.
 * @param {string} name Tool name (logged, never the arguments).
 * @return {Record<string, unknown>} Arguments.
 */
function parseToolInput( json: string, name: string ): Record< string, unknown > {
	if ( json === '' ) {
		return {};
	}
	try {
		const parsed: unknown = JSON.parse( json );
		if ( parsed && typeof parsed === 'object' && ! Array.isArray( parsed ) ) {
			return parsed as Record< string, unknown >;
		}
	} catch {
		// Logged below.
	}
	// eslint-disable-next-line no-console
	console.warn( 'stream: tool_args_invalid', { tool: name } );
	return {};
}

/**
 * OpenAI Chat Completions stream accumulator.
 *
 * @since NEXT_VERSION
 */
export class OpenAIAccumulator implements Accumulator {
	streamedChars = 0;
	ended = false;
	get usageKnown(): boolean {
		return this.usage !== null;
	}
	private text = '';
	private finishReason: unknown = null;
	private usage: Record< string, unknown > | null = null;
	private readonly tools: Array< {
		id: string;
		name: string;
		args: string;
		started: boolean;
	} > = [];

	push( msg: SseMessage ): WireEvent[] {
		if ( msg.data.trim() === '[DONE]' ) {
			this.ended = true;
			return [];
		}
		const data = parseJson( msg.data );
		if ( data.error ) {
			throw new UpstreamStreamError( 'upstream error event' );
		}
		if ( data.usage && typeof data.usage === 'object' ) {
			this.usage = data.usage as Record< string, unknown >;
		}
		const choice = Array.isArray( data.choices )
			? ( data.choices[ 0 ] as Record< string, unknown > | undefined )
			: undefined;
		if ( ! choice ) {
			return [];
		}
		if ( choice.finish_reason ) {
			this.finishReason = choice.finish_reason;
		}
		const delta = ( choice.delta ?? {} ) as Record< string, unknown >;
		const events: WireEvent[] = [];
		if ( typeof delta.content === 'string' && delta.content !== '' ) {
			this.text += delta.content;
			this.streamedChars += delta.content.length;
			events.push( { event: 'text', data: { delta: delta.content } } );
		}
		if ( Array.isArray( delta.tool_calls ) ) {
			for ( const raw of delta.tool_calls as Array< Record< string, unknown > > ) {
				events.push( ...this.onToolDelta( raw ) );
			}
		}
		return events;
	}

	private onToolDelta( raw: Record< string, unknown > ): WireEvent[] {
		const index = num( raw.index );
		const fn = ( raw.function ?? {} ) as Record< string, unknown >;
		const tool = ( this.tools[ index ] ??= {
			id: '',
			name: '',
			args: '',
			started: false,
		} );
		if ( typeof raw.id === 'string' && raw.id ) {
			tool.id = raw.id;
		}
		if ( typeof fn.name === 'string' && fn.name ) {
			tool.name = fn.name;
		}
		const fragment = typeof fn.arguments === 'string' ? fn.arguments : '';
		tool.args += fragment;
		this.streamedChars += fragment.length;
		const events: WireEvent[] = [];
		if ( ! tool.started && tool.id && tool.name ) {
			tool.started = true;
			events.push( {
				event: 'tool_start',
				data: { index, id: tool.id, name: tool.name },
			} );
			// Arguments that arrived before the id and name are sent in one piece.
			if ( tool.args !== '' ) {
				events.push( {
					event: 'tool_delta',
					data: { index, partial_json: tool.args },
				} );
			}
		} else if ( tool.started && fragment !== '' ) {
			events.push( {
				event: 'tool_delta',
				data: { index, partial_json: fragment },
			} );
		}
		return events;
	}

	private usageOrEstimate( fallbackInput: number ): Record< string, unknown > {
		return (
			this.usage ?? {
				prompt_tokens: fallbackInput,
				completion_tokens: estimateTokens( this.streamedChars ),
			}
		);
	}

	finalBody( fallbackInput: number ): Record< string, unknown > {
		const toolCalls = this.tools
			.filter( ( t ) => t !== undefined )
			.map( ( t ) => ( {
				id: t.id,
				type: 'function',
				function: { name: t.name, arguments: t.args },
			} ) );
		return {
			choices: [
				{
					message: {
						content: this.text,
						...( toolCalls.length > 0 ? { tool_calls: toolCalls } : {} ),
					},
					finish_reason: this.finishReason,
				},
			],
			usage: this.usageOrEstimate( fallbackInput ),
		};
	}

	finalResponse( fallbackInput: number ): NormalizedResponse {
		return parseOpenAIResult( this.finalBody( fallbackInput ) );
	}

	partialUsage( fallbackInput: number, maxTokens: number ): PartialUsage {
		if ( this.usage ) {
			return {
				usage: parseOpenAIResult( {
					choices: [],
					usage: this.usage,
				} ).usage,
				estimated: false,
			};
		}
		return {
			usage: buildUsage(
				fallbackInput,
				Math.min( estimateTokens( this.streamedChars ), maxTokens ),
				0,
				0
			),
			estimated: true,
		};
	}
}

type GeminiPart = Record< string, unknown > & {
	text?: string;
	functionCall?: { name: string; args?: Record< string, unknown > };
};

/**
 * Gemini streamGenerateContent (SSE) accumulator.
 *
 * @since NEXT_VERSION
 */
export class GeminiAccumulator implements Accumulator {
	streamedChars = 0;
	ended = false;
	get usageKnown(): boolean {
		return this.usageMetadata !== null;
	}
	private readonly parts: GeminiPart[] = [];
	private readonly toolIds: string[] = [];
	private usageMetadata: Record< string, unknown > | null = null;

	push( msg: SseMessage ): WireEvent[] {
		const data = parseJson( msg.data );
		if ( data.error ) {
			throw new UpstreamStreamError( 'upstream error event' );
		}
		if ( data.usageMetadata && typeof data.usageMetadata === 'object' ) {
			// Cumulative: the last report wins.
			this.usageMetadata = data.usageMetadata as Record< string, unknown >;
		}
		const candidates = Array.isArray( data.candidates ) ? data.candidates : [];
		const candidate = candidates[ 0 ] as
			| { content?: { parts?: unknown }; finishReason?: unknown }
			| undefined;
		// Gemini's SSE has no sentinel; the chunk carrying finishReason (with the
		// final usageMetadata) is the last one.
		if ( candidate?.finishReason ) {
			this.ended = true;
		}
		const content = candidate?.content;
		const parts = Array.isArray( content?.parts )
			? ( content.parts as GeminiPart[] )
			: [];
		const events: WireEvent[] = [];
		for ( const part of parts ) {
			this.parts.push( part );
			if ( part.functionCall ) {
				// functionCall parts arrive whole, so the arguments go out in one delta.
				const index = this.toolIds.length;
				const id = `gemini_${ crypto.randomUUID() }`;
				this.toolIds.push( id );
				const json = JSON.stringify( part.functionCall.args ?? {} );
				this.streamedChars += json.length;
				events.push(
					{
						event: 'tool_start',
						data: { index, id, name: part.functionCall.name },
					},
					{ event: 'tool_delta', data: { index, partial_json: json } }
				);
			} else if ( typeof part.text === 'string' && part.text !== '' ) {
				this.streamedChars += part.text.length;
				events.push( { event: 'text', data: { delta: part.text } } );
			}
		}
		return events;
	}

	finalBody( fallbackInput: number ): Record< string, unknown > {
		return {
			candidates: [ { content: { parts: this.parts } } ],
			usageMetadata: this.usageMetadata ?? {
				promptTokenCount: fallbackInput,
				candidatesTokenCount: estimateTokens( this.streamedChars ),
			},
		};
	}

	finalResponse( fallbackInput: number ): NormalizedResponse {
		return parseGeminiResult(
			this.finalBody( fallbackInput ),
			( index ) => this.toolIds[ index ]
		);
	}

	partialUsage( fallbackInput: number, maxTokens: number ): PartialUsage {
		if ( this.usageMetadata ) {
			return {
				usage: parseGeminiResult( {
					candidates: [],
					usageMetadata: this.usageMetadata,
				} ).usage,
				estimated: false,
			};
		}
		return {
			usage: buildUsage(
				fallbackInput,
				Math.min( estimateTokens( this.streamedChars ), maxTokens ),
				0,
				0
			),
			estimated: true,
		};
	}
}

// ── Streamers ────────────────────────────────────────────────────────────────

/**
 * How a streamer handles a downstream cancel: `abort` the upstream now and
 * bill what is known, or `drain` it for the final usage first.
 *
 * @since NEXT_VERSION
 */
export type CancelMode = 'abort' | 'drain';

/**
 * Settings for createUpstreamStream().
 *
 * @since NEXT_VERSION
 */
export interface StreamerOptions {
	body: ReadableStream< Uint8Array >;
	abort: AbortController;
	acc: Accumulator;
	/** Served model; sent in `start` when `startFirst` is set. */
	model: string;
	/** Emit `start` before the first upstream message (OpenAI, Gemini). */
	startFirst: boolean;
	cancelMode: CancelMode;
	/** Input tokens assumed when the upstream reported none (Decision 6). */
	fallbackInput: number;
	maxTokens: number;
	drainMs?: number;
}

/**
 * Wrap an open upstream SSE body as wire events plus a settle-once outcome.
 *
 * The events stream never errors: any failure resolves the outcome as
 * `error`, sends one in-band `error` event and closes normally, because an
 * errored source would make pipeThrough() drop that event.
 *
 * @since NEXT_VERSION
 * @param {StreamerOptions} opts Streamer settings.
 * @return {UpstreamStream} Upstream stream.
 */
export function createUpstreamStream( opts: StreamerOptions ): UpstreamStream {
	const { acc, abort, fallbackInput, maxTokens } = opts;
	const reader = new SseReader( opts.body );
	let settled = false;
	let cancelling = false;
	let errorSent = false;
	let resolveOutcome!: ( o: StreamOutcome ) => void;
	const outcome = new Promise< StreamOutcome >( ( resolve ) => {
		resolveOutcome = resolve;
	} );
	const settle = ( o: StreamOutcome ): void => {
		if ( settled ) {
			return;
		}
		settled = true;
		resolveOutcome( o );
	};
	const release = (): void => {
		abort.abort();
		void reader.cancel();
	};

	const completeFinal = (): StreamFinal => ( {
		...acc.finalResponse( fallbackInput ),
		partial: false,
		estimated: ! acc.usageKnown,
	} );
	const partialFinal = (): StreamFinal => {
		const { usage, estimated } = acc.partialUsage( fallbackInput, maxTokens );
		return { content: '', usage, partial: true, estimated };
	};
	const safePush = ( msg: SseMessage ): void => {
		try {
			acc.push( msg );
		} catch {
			// While cancelling, a bad chunk only ends the drain early.
		}
	};

	const settleCancelled = async (): Promise< void > => {
		if ( opts.cancelMode === 'drain' ) {
			let timer: ReturnType< typeof setTimeout > | undefined;
			const timeout = new Promise< 'timeout' >( ( resolve ) => {
				timer = setTimeout(
					() => resolve( 'timeout' ),
					opts.drainMs ?? OPENAI_CANCEL_DRAIN_MS
				);
			} );
			try {
				while ( ! acc.usageKnown && ! acc.ended ) {
					const msg = await Promise.race( [ reader.next(), timeout ] );
					if ( msg === 'timeout' || msg === null ) {
						break;
					}
					safePush( msg );
				}
			} catch {
				// A broken body ends the drain; bill what is known.
			} finally {
				if ( timer !== undefined ) {
					clearTimeout( timer );
				}
			}
		}
		release();
		let final: StreamFinal;
		try {
			final = partialFinal();
		} catch ( error ) {
			settle( { kind: 'error', error, code: 'internal' } );
			return;
		}
		settle( { kind: 'cancelled', final } );
	};

	const events = new ReadableStream< WireEvent >(
		{
			start( controller ) {
				if ( opts.startFirst ) {
					controller.enqueue( {
						event: 'start',
						data: { model: opts.model },
					} );
				}
			},
			async pull( controller ) {
				try {
					for (;;) {
						const msg = await reader.next();
						if ( cancelling || settled ) {
							// The downstream is gone; keep the message for the drain bill.
							if ( cancelling && msg ) {
								safePush( msg );
							}
							return;
						}
						if ( msg === null ) {
							// The body ended before the provider's end marker: a truncated
							// reply, handled like the JSON path's failed call (503, unbilled).
							throw new UpstreamStreamError( 'upstream body ended early' );
						}
						const wire = acc.push( msg );
						for ( const ev of wire ) {
							controller.enqueue( ev );
						}
						if ( acc.ended ) {
							settle( { kind: 'complete', final: completeFinal() } );
							controller.close();
							void reader.cancel();
							return;
						}
						if ( wire.length > 0 ) {
							return;
						}
					}
				} catch ( error ) {
					if ( cancelling || settled ) {
						return;
					}
					const upstream = error instanceof UpstreamStreamError;
					settle( {
						kind: 'error',
						error,
						code: upstream ? 'upstream_stream' : 'internal',
					} );
					release();
					if ( ! errorSent ) {
						errorSent = true;
						controller.enqueue( {
							event: 'error',
							data: upstream
								? {
										code: 'provider_unavailable',
										error: PROVIDER_UNAVAILABLE_TEXT,
								  }
								: {
										code: 'internal_error',
										error: INTERNAL_ERROR_TEXT,
								  },
						} );
					}
					controller.close();
				}
			},
			cancel() {
				if ( cancelling || settled ) {
					return;
				}
				cancelling = true;
				// Not returned: the OpenAI drain can take seconds, and the billing
				// promise is already kept alive through the handler's waitUntil().
				void settleCancelled();
			},
		},
		{ highWaterMark: 0 }
	);

	return {
		events,
		outcome,
		estimateUsage: () => acc.partialUsage( fallbackInput, maxTokens ).usage,
	};
}

/**
 * Open a provider stream: send the request and fail before anything is
 * committed when the upstream answers non-2xx (the caller then returns
 * today's 503 JSON).
 *
 * @param {UpstreamRequest} request Built upstream request.
 * @param {string}          label   Tagged error message.
 * @return {Promise<{ body: ReadableStream<Uint8Array>; abort: AbortController }>} Open body.
 */
async function openStream(
	request: UpstreamRequest,
	label: string
): Promise< { body: ReadableStream< Uint8Array >; abort: AbortController } > {
	const abort = new AbortController();
	const response = await fetch( request.url, {
		...request.init,
		signal: abort.signal,
	} );
	if ( ! response.ok || ! response.body ) {
		let result: unknown = null;
		try {
			result = await response.json();
		} catch {
			// The body is never forwarded or logged; its shape does not matter.
		}
		throw upstreamHttpError( label, response.status, result );
	}
	return { body: response.body, abort };
}

/** Input tokens assumed when a provider has reported none yet (Decision 6). */
function fallbackInputTokens( request: UpstreamRequest ): number {
	return estimateTokens( String( request.init.body ?? '' ).length );
}

/**
 * Stream a Claude reply.
 *
 * @since NEXT_VERSION
 * @param {ProxyRequest} body          Proxy request (possibly substituted).
 * @param {string}       resolvedModel Served model id.
 * @param {number}       maxTokens     Clamped max tokens.
 * @param {Env}          env           Worker environment.
 * @return {Promise<UpstreamStream>} Open stream.
 */
export async function callClaudeStream(
	body: ProxyRequest,
	resolvedModel: string,
	maxTokens: number,
	env: Env
): Promise< UpstreamStream > {
	const build = ( model: string ): UpstreamRequest =>
		buildClaudeRequest( body, model, maxTokens, env, { stream: true } );
	let served = resolvedModel;
	let request = build( served );
	let open = await openStream( request, 'Claude API error' );

	const fallback = refusalFallbackModel( resolvedModel );
	if ( fallback ) {
		const peeked = await peekForRefusal( open, resolvedModel );
		if ( peeked.refusal ) {
			// Category only: never the prompt or the reply.
			// eslint-disable-next-line no-console
			console.log( 'claude_refusal_fallback', {
				from: resolvedModel,
				to: fallback,
				category: peeked.refusal.category,
				stream: true,
			} );
			served = fallback;
			request = build( served );
			open = await openStream( request, 'Claude API error' );
		} else {
			open = { ...open, body: peeked.body };
		}
	}

	return createUpstreamStream( {
		...open,
		acc: new ClaudeAccumulator( served ),
		model: served,
		startFirst: false,
		cancelMode: 'abort',
		fallbackInput: fallbackInputTokens( request ),
		maxTokens,
	} );
}

/**
 * Watch the start of a Claude stream for a refusal, without consuming it.
 *
 * A model that declines a request usually does so before it writes anything, so
 * the stream ends with `stop_reason: "refusal"` and no text. The body is split
 * in two: one half is read here until the first text or tool call (the point
 * after which something would have reached the client, so a retry is no longer
 * possible) or until the stream ends; the other half is returned untouched for
 * the real reader. A refusal after the first text passes through as it does for
 * any model, because the client has already seen part of the reply.
 *
 * A read error here is left for the real reader to report, so this never
 * throws.
 *
 * @since NEXT_VERSION
 * @param {{ body: ReadableStream<Uint8Array>; abort: AbortController }} open  Open upstream.
 * @param {string} model Served model id.
 * @return {Promise<{ body: ReadableStream<Uint8Array>; refusal: { category: string|null }|null }>}
 *         The body to read, and the refusal when the model declined before any output.
 */
async function peekForRefusal(
	open: { body: ReadableStream< Uint8Array >; abort: AbortController },
	model: string
): Promise< {
	body: ReadableStream< Uint8Array >;
	refusal: { category: string | null } | null;
} > {
	const [ watched, body ] = open.body.tee();
	const scratch = new ClaudeAccumulator( model );
	let reader: SseReader | null = null;
	try {
		reader = new SseReader( watched );
		for (;;) {
			const msg = await reader.next();
			if ( msg === null ) {
				break;
			}
			const wire = scratch.push( msg );
			const output = wire.some(
				( ev ) => ev.event === 'text' || ev.event === 'tool_start'
			);
			if ( output || scratch.ended ) {
				break;
			}
		}
	} catch {
		// The real reader meets the same error and reports it.
	} finally {
		void reader?.cancel().catch( () => undefined );
	}
	if ( scratch.refused ) {
		open.abort.abort();
		void body.cancel().catch( () => undefined );
		return { body, refusal: { category: scratch.refusalCategory } };
	}
	return { body, refusal: null };
}

/**
 * Stream an OpenAI reply.
 *
 * @since NEXT_VERSION
 * @param {ProxyRequest} body          Proxy request.
 * @param {string}       resolvedModel Served model id.
 * @param {number}       maxTokens     Clamped max tokens.
 * @param {Env}          env           Worker environment.
 * @return {Promise<UpstreamStream>} Open stream.
 */
export async function callOpenAIStream(
	body: ProxyRequest,
	resolvedModel: string,
	maxTokens: number,
	env: Env
): Promise< UpstreamStream > {
	const request = buildOpenAIRequest( body, resolvedModel, maxTokens, env, {
		stream: true,
	} );
	const open = await openStream( request, 'OpenAI API error' );
	return createUpstreamStream( {
		...open,
		acc: new OpenAIAccumulator(),
		model: resolvedModel,
		startFirst: true,
		// OpenAI reports usage only in its last chunk, so a cancel keeps reading.
		cancelMode: 'drain',
		fallbackInput: fallbackInputTokens( request ),
		maxTokens,
	} );
}

/**
 * Stream a Gemini reply.
 *
 * @since NEXT_VERSION
 * @param {ProxyRequest} body          Proxy request.
 * @param {string}       resolvedModel Served model id.
 * @param {number}       maxTokens     Clamped max tokens.
 * @param {Env}          env           Worker environment.
 * @return {Promise<UpstreamStream>} Open stream.
 */
export async function callGeminiStream(
	body: ProxyRequest,
	resolvedModel: string,
	maxTokens: number,
	env: Env
): Promise< UpstreamStream > {
	const request = buildGeminiRequest( body, resolvedModel, maxTokens, env, {
		stream: true,
	} );
	const open = await openStream( request, 'Gemini API error' );
	return createUpstreamStream( {
		...open,
		acc: new GeminiAccumulator(),
		model: resolvedModel,
		startFirst: true,
		cancelMode: 'abort',
		fallbackInput: fallbackInputTokens( request ),
		maxTokens,
	} );
}
