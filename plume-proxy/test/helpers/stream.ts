/// <reference types="@cloudflare/workers-types" />

/**
 * Test helpers for the streaming /v1/chat path.
 */

/** A collected ExecutionContext plus a way to wait for its waitUntil() work. */
export interface TestCtx {
	ctx: ExecutionContext;
	/** Every promise handed to waitUntil(), in order. */
	promises: Promise< unknown >[];
	/** Await every waitUntil() promise, including ones added while waiting. */
	flushWaitUntil(): Promise< void >;
}

/**
 * Build an ExecutionContext that records waitUntil() promises.
 *
 * @return {TestCtx} Context and flush helper.
 */
export function makeCtx(): TestCtx {
	const promises: Promise< unknown >[] = [];
	const ctx = {
		waitUntil: ( p: Promise< unknown > ) => {
			promises.push( p );
		},
		passThroughOnException: () => {},
		props: {},
	} as unknown as ExecutionContext;
	return {
		ctx,
		promises,
		async flushWaitUntil() {
			let seen = 0;
			while ( seen < promises.length ) {
				const batch = promises.slice( seen );
				seen = promises.length;
				await Promise.all( batch );
			}
		},
	};
}

/** One upstream SSE message. */
export interface SseOut {
	event?: string;
	data: string | Record< string, unknown >;
}

/**
 * Serialise SSE messages to text.
 *
 * @param {SseOut[]} messages Messages.
 * @return {string} SSE text.
 */
export function sseText( messages: SseOut[] ): string {
	return messages
		.map(
			( m ) =>
				( m.event ? `event: ${ m.event }\n` : '' ) +
				`data: ${
					typeof m.data === 'string' ? m.data : JSON.stringify( m.data )
				}\n\n`
		)
		.join( '' );
}

/** Options for a fake upstream body. */
export interface FakeBodyOptions {
	/** Split the encoded text into chunks of this many bytes. */
	chunkBytes?: number;
	/** Keep the body open after the last chunk until the signal aborts. */
	hang?: boolean;
	/** Error the body after the last chunk. */
	failAfter?: boolean;
	/** Abort signal of the upstream fetch; aborting errors the body. */
	signal?: AbortSignal | null;
	/** Delay before each chunk, in milliseconds (uses setTimeout). */
	delayMs?: number;
	/** Called before each chunk is delivered (e.g. to advance a fake clock). */
	onPull?: () => void;
	/** Wait for `release` after this many chunks have been delivered. */
	holdAfter?: number;
	release?: Promise< void >;
}

/**
 * A fake upstream SSE body that honours the fetch's abort signal.
 *
 * @param {string|string[]}  text Whole SSE text, or pre-split message chunks.
 * @param {FakeBodyOptions}  opts Options.
 * @return {ReadableStream<Uint8Array>} Body.
 */
export function fakeSseBody(
	text: string | string[],
	opts: FakeBodyOptions = {}
): ReadableStream< Uint8Array > {
	const encoder = new TextEncoder();
	const pieces: Uint8Array[] = [];
	for ( const part of Array.isArray( text ) ? text : [ text ] ) {
		const bytes = encoder.encode( part );
		const size = opts.chunkBytes ?? bytes.length;
		for ( let i = 0; i < bytes.length; i += Math.max( 1, size ) ) {
			pieces.push( bytes.slice( i, i + Math.max( 1, size ) ) );
		}
	}
	let delivered = 0;
	let aborted = false;
	let onAbort: ( () => void ) | null = null;
	opts.signal?.addEventListener( 'abort', () => {
		aborted = true;
		onAbort?.();
	} );
	return new ReadableStream< Uint8Array >( {
		async pull( controller ) {
			if ( aborted ) {
				controller.error( new DOMException( 'aborted', 'AbortError' ) );
				return;
			}
			if ( opts.delayMs ) {
				await new Promise( ( r ) => setTimeout( r, opts.delayMs ) );
			}
			if ( opts.holdAfter !== undefined && delivered === opts.holdAfter ) {
				await opts.release;
			}
			const next = pieces.shift();
			if ( next ) {
				delivered++;
				opts.onPull?.();
				controller.enqueue( next );
				return;
			}
			if ( opts.failAfter ) {
				controller.error( new TypeError( 'network lost' ) );
				return;
			}
			if ( opts.hang ) {
				await new Promise< void >( ( resolve ) => {
					onAbort = resolve;
					if ( aborted ) {
						resolve();
					}
				} );
				controller.error( new DOMException( 'aborted', 'AbortError' ) );
				return;
			}
			controller.close();
		},
	} );
}

/**
 * A 200 upstream SSE response.
 *
 * @param {string|string[]} text SSE text.
 * @param {FakeBodyOptions} opts Body options.
 * @return {Response} Response.
 */
export function sseResponse(
	text: string | string[],
	opts: FakeBodyOptions = {}
): Response {
	return new Response( fakeSseBody( text, opts ), {
		status: 200,
		headers: { 'content-type': 'text/event-stream' },
	} );
}

/** One parsed downstream event. */
export interface ParsedEvent {
	event: string;
	data: Record< string, unknown >;
}

/**
 * Parse SSE text from the Worker into events.
 *
 * @param {string} text SSE text.
 * @return {ParsedEvent[]} Events.
 */
export function parseSseText( text: string ): ParsedEvent[] {
	return text
		.split( '\n\n' )
		.filter( ( block ) => block.trim() !== '' )
		.map( ( block ) => {
			let event = 'message';
			const data: string[] = [];
			for ( const line of block.split( '\n' ) ) {
				if ( line.startsWith( 'event: ' ) ) {
					event = line.slice( 7 );
				} else if ( line.startsWith( 'data: ' ) ) {
					data.push( line.slice( 6 ) );
				}
			}
			return {
				event,
				data: JSON.parse( data.join( '\n' ) ) as Record< string, unknown >,
			};
		} );
}

/**
 * Read a whole downstream SSE response.
 *
 * @param {Response} response Worker response.
 * @return {Promise<ParsedEvent[]>} Events.
 */
export async function readSse( response: Response ): Promise< ParsedEvent[] > {
	return parseSseText( await response.text() );
}

/**
 * Read downstream events until `count` events have arrived, then cancel the
 * body (what WordPress does on Stop).
 *
 * @param {Response} response Worker response.
 * @param {number}   count    Events to read before cancelling.
 * @return {Promise<ParsedEvent[]>} Events read.
 */
export async function readThenCancel(
	response: Response,
	count: number
): Promise< ParsedEvent[] > {
	const reader = response.body!.getReader();
	const decoder = new TextDecoder();
	let text = '';
	while ( parseSseText( text.slice( 0, text.lastIndexOf( '\n\n' ) + 2 ) ).length < count ) {
		const { value, done } = await reader.read();
		if ( done ) {
			break;
		}
		text += decoder.decode( value, { stream: true } );
	}
	await reader.cancel();
	return parseSseText( text.slice( 0, text.lastIndexOf( '\n\n' ) + 2 ) );
}
