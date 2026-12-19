/// <reference types="@cloudflare/workers-types" />

import { describe, it, expect, vi, afterEach } from 'vitest';
import {
	ClaudeAccumulator,
	GeminiAccumulator,
	OpenAIAccumulator,
	encodeSse,
	parseSse,
	UpstreamStreamError,
	type Accumulator,
	type SseMessage,
	type WireEvent,
} from '../src/streaming';
import {
	parseClaudeResult,
	parseGeminiResult,
	parseOpenAIResult,
} from '../src/providers';
import { fakeSseBody, sseText } from './helpers/stream';
import {
	FIXTURES,
	THINKING_FIXTURES,
	claudeJson,
	claudeSseMessages,
	geminiJson,
	geminiSseMessages,
	openaiJson,
	openaiSseMessages,
} from './fixtures/provider-usage';

afterEach( () => {
	vi.restoreAllMocks();
} );

async function collect( body: ReadableStream< Uint8Array > ): Promise< SseMessage[] > {
	const out: SseMessage[] = [];
	for await ( const msg of parseSse( body ) ) {
		out.push( msg );
	}
	return out;
}

async function feed( acc: Accumulator, text: string ): Promise< WireEvent[] > {
	const events: WireEvent[] = [];
	for await ( const msg of parseSse( fakeSseBody( text ) ) ) {
		events.push( ...acc.push( msg ) );
	}
	return events;
}

describe( 'parseClaudeResult stop_reason', () => {
	const usage = { input_tokens: 5, output_tokens: 3 };

	it( 'carries a plain stop_reason on a text reply', () => {
		expect(
			parseClaudeResult( {
				content: [ { type: 'text', text: 'hi' } ],
				stop_reason: 'end_turn',
				usage,
			} ).stop_reason
		).toBe( 'end_turn' );
	} );

	it( 'carries it on a tool-call reply too', () => {
		const parsed = parseClaudeResult( {
			content: [ { type: 'tool_use', id: 't1', name: 'x', input: {} } ],
			stop_reason: 'tool_use',
			usage,
		} );
		expect( parsed.tool_calls ).toHaveLength( 1 );
		expect( parsed.stop_reason ).toBe( 'tool_use' );
	} );

	it( 'leaves it out when absent or not a plain identifier', () => {
		expect( parseClaudeResult( { content: [], usage } ) ).not.toHaveProperty(
			'stop_reason'
		);
		for ( const stop_reason of [ 'has space', 'a'.repeat( 65 ), 7, null ] ) {
			expect(
				parseClaudeResult( { content: [], stop_reason, usage } )
			).not.toHaveProperty( 'stop_reason' );
		}
	} );
} );

describe( 'parseSse', () => {
	it( 'handles CRLF, comments, multi-line data and a trailing message without a blank line', async () => {
		const text =
			': keep-alive\r\n' +
			'event: one\r\ndata: {"a":1}\r\n\r\n' +
			'data: line1\ndata: line2\n\n' +
			'id: 7\nretry: 10\ndata: [DONE]';
		expect( await collect( fakeSseBody( text ) ) ).toEqual( [
			{ event: 'one', data: '{"a":1}' },
			{ data: 'line1\nline2' },
			{ data: '[DONE]' },
		] );
	} );

	it( 'gives the same messages when split at every byte, including inside a UTF-8 character', async () => {
		const text = sseText( [
			{ event: 'x', data: { t: 'ünïcödé — 🎉' } },
			{ data: { t: 'second' } },
		] );
		const whole = await collect( fakeSseBody( text ) );
		const split = await collect( fakeSseBody( text, { chunkBytes: 1 } ) );
		expect( split ).toEqual( whole );
		expect( JSON.parse( split[ 0 ].data ).t ).toBe( 'ünïcödé — 🎉' );
	} );

	it( 'rejects with UpstreamStreamError when the body fails', async () => {
		await expect(
			collect( fakeSseBody( 'data: {}\n\n', { failAfter: true } ) )
		).rejects.toBeInstanceOf( UpstreamStreamError );
	} );
} );

describe( 'encodeSse', () => {
	it( 'encodes an event with JSON data and a blank line', () => {
		expect( encodeSse( 'text', { delta: 'a\nb' } ) ).toBe(
			'event: text\ndata: {"delta":"a\\nb"}\n\n'
		);
	} );
} );

describe( 'ClaudeAccumulator', () => {
	it( 'emits exactly one start with the message_start usage, even if message_start repeats', async () => {
		const acc = new ClaudeAccumulator( 'claude-haiku-4-5-20251001' );
		const msgs = claudeSseMessages( FIXTURES.cache_read );
		msgs.splice( 1, 0, msgs[ 0 ] );
		const events = await feed( acc, sseText( msgs ) );
		const starts = events.filter( ( e ) => e.event === 'start' );
		expect( starts ).toEqual( [
			{
				event: 'start',
				data: {
					model: 'claude-haiku-4-5-20251001',
					usage: {
						input_tokens: 2000,
						output_tokens: 1,
						cache_read_input_tokens: 2000,
					},
				},
			},
		] );
		expect( events[ 0 ].event ).toBe( 'start' );
	} );

	it( 'streams text only from the first non-empty text block but keeps every block', async () => {
		const acc = new ClaudeAccumulator( 'm' );
		const events = await feed(
			acc,
			sseText( claudeSseMessages( FIXTURES.two_text_blocks ) )
		);
		const text = events
			.filter( ( e ) => e.event === 'text' )
			.map( ( e ) => ( e.data as { delta: string } ).delta )
			.join( '' );
		expect( text ).toBe( 'First block A.' );
		const body = acc.finalBody( 0 ) as { content: Array< { text?: string } > };
		expect( body.content.map( ( b ) => b.text ) ).toEqual( [
			'',
			'First block A.',
			'Second block B.',
		] );
		expect( acc.finalResponse( 0 ).content ).toBe( 'First block A.' );
		// Characters of the unsent block still count towards a cancel bill.
		expect( acc.streamedChars ).toBe( 'First block A.Second block B.'.length );
	} );

	it.each( Object.keys( FIXTURES ) )(
		'finalBody() parses like the JSON body (%s)',
		async ( name ) => {
			const acc = new ClaudeAccumulator( 'm' );
			await feed( acc, sseText( claudeSseMessages( FIXTURES[ name ] ) ) );
			expect( acc.ended ).toBe( true );
			expect( acc.finalResponse( 0 ) ).toEqual(
				parseClaudeResult( claudeJson( FIXTURES[ name ] ) )
			);
		}
	);

	it.each( Object.keys( THINKING_FIXTURES ) )(
		'finalBody() parses like the JSON body when the model thinks (%s)',
		async ( name ) => {
			const acc = new ClaudeAccumulator( 'm' );
			await feed( acc, sseText( claudeSseMessages( THINKING_FIXTURES[ name ] ) ) );
			expect( acc.ended ).toBe( true );
			expect( acc.finalResponse( 0 ) ).toEqual(
				parseClaudeResult( claudeJson( THINKING_FIXTURES[ name ] ) )
			);
		}
	);

	it( 'returns the assistant turn of a thinking reply that has tool calls, unchanged and in order', async () => {
		const acc = new ClaudeAccumulator( 'm' );
		await feed(
			acc,
			sseText( claudeSseMessages( THINKING_FIXTURES.redacted_then_thinking ) )
		);
		const response = acc.finalResponse( 0 );
		expect( response.assistant_content ).toEqual( [
			{ type: 'redacted_thinking', data: 'opaque-redacted-data' },
			{
				type: 'thinking',
				thinking: 'Then a visible one.',
				signature: 'EqQBsig-three',
			},
			// The empty text block is left out: the API rejects it.
			{ type: 'text', text: 'Looking now.' },
			{
				type: 'tool_use',
				id: 'toolu_t3',
				name: 'get_post_content',
				input: { post_id: 1 },
			},
			{ type: 'tool_use', id: 'toolu_t4', name: 'get_site_info', input: {} },
		] );
		expect( response.tool_calls?.map( ( t ) => t.id ) ).toEqual( [
			'toolu_t3',
			'toolu_t4',
		] );
	} );

	it( 'keeps an empty thinking block with its signature (the default display)', async () => {
		const acc = new ClaudeAccumulator( 'm' );
		await feed(
			acc,
			sseText( claudeSseMessages( THINKING_FIXTURES.omitted_display ) )
		);
		expect( acc.finalResponse( 0 ).assistant_content?.[ 0 ] ).toEqual( {
			type: 'thinking',
			thinking: '',
			signature: 'EqQBsig-one',
		} );
	} );

	it( 'sends no assistant turn when the reply ends in text or does not think', async () => {
		for ( const f of [
			THINKING_FIXTURES.text_answer_only,
			FIXTURES.tool_call,
			FIXTURES.plain,
		] ) {
			const acc = new ClaudeAccumulator( 'm' );
			await feed( acc, sseText( claudeSseMessages( f ) ) );
			expect( acc.finalResponse( 0 ) ).not.toHaveProperty( 'assistant_content' );
		}
	} );

	it( 'leaves out a thinking block whose signature never arrived', async () => {
		const acc = new ClaudeAccumulator( 'm' );
		const messages = claudeSseMessages( THINKING_FIXTURES.summarised ).filter(
			( m ) =>
				( m.data as { delta?: { type?: string } } ).delta?.type !==
				'signature_delta'
		);
		await feed( acc, sseText( messages ) );
		expect( acc.finalResponse( 0 ) ).not.toHaveProperty( 'assistant_content' );
	} );

	it( 'lets a cumulative message_delta usage override message_start', async () => {
		const acc = new ClaudeAccumulator( 'm' );
		await feed(
			acc,
			sseText( [
				{
					data: {
						type: 'message_start',
						message: { usage: { input_tokens: 10, output_tokens: 1 } },
					},
				},
				{
					data: {
						type: 'message_delta',
						delta: {},
						usage: { input_tokens: 12, output_tokens: 40 },
					},
				},
			] )
		);
		expect( acc.finalResponse( 0 ).usage ).toEqual( {
			input_tokens: 12,
			output_tokens: 40,
		} );
	} );

	it( 'turns invalid tool JSON into empty arguments and logs the tool name only', async () => {
		const warn = vi.spyOn( console, 'warn' ).mockImplementation( () => undefined );
		const acc = new ClaudeAccumulator( 'm' );
		await feed(
			acc,
			sseText( [
				{ data: { type: 'message_start', message: { usage: { input_tokens: 1 } } } },
				{
					data: {
						type: 'content_block_start',
						index: 0,
						content_block: { type: 'tool_use', id: 't1', name: 'chat_response' },
					},
				},
				{
					data: {
						type: 'content_block_delta',
						index: 0,
						delta: { type: 'input_json_delta', partial_json: '{"message":"SECRET_PROMPT' },
					},
				},
				{ data: { type: 'message_stop' } },
			] )
		);
		expect( acc.finalResponse( 0 ).tool_calls ).toEqual( [
			{ id: 't1', name: 'chat_response', arguments: {} },
		] );
		expect( warn ).toHaveBeenCalledWith( 'stream: tool_args_invalid', {
			tool: 'chat_response',
		} );
		expect( JSON.stringify( warn.mock.calls ) ).not.toContain( 'SECRET_PROMPT' );
	} );

	it( 'throws UpstreamStreamError on an upstream error event or an unparseable chunk', () => {
		const acc = new ClaudeAccumulator( 'm' );
		expect( () =>
			acc.push( { event: 'error', data: '{"type":"error","error":{"type":"overloaded_error"}}' } )
		).toThrow( UpstreamStreamError );
		expect( () => acc.push( { data: 'not json' } ) ).toThrow( UpstreamStreamError );
	} );

	it( 'estimates partial output from streamed characters, capped at max tokens', async () => {
		const acc = new ClaudeAccumulator( 'm' );
		await feed(
			acc,
			sseText( [
				{ data: { type: 'message_start', message: { usage: { input_tokens: 1000, cache_read_input_tokens: 4000, output_tokens: 1 } } } },
				{ data: { type: 'content_block_start', index: 0, content_block: { type: 'text', text: '' } } },
				{ data: { type: 'content_block_delta', index: 0, delta: { type: 'text_delta', text: 'x'.repeat( 400 ) } } },
				{ data: { type: 'message_delta', delta: {}, usage: { output_tokens: 20 } } },
			] )
		);
		expect( acc.partialUsage( 0, 4000 ) ).toEqual( {
			usage: { input_tokens: 1000, output_tokens: 100, cache_read_input_tokens: 4000 },
			estimated: false,
		} );
		expect( acc.partialUsage( 0, 50 ).usage.output_tokens ).toBe( 50 );
	} );

	it( 'falls back to the request-size input estimate when message_start never arrived', () => {
		const acc = new ClaudeAccumulator( 'm' );
		expect( acc.partialUsage( 321, 4000 ) ).toEqual( {
			usage: { input_tokens: 321, output_tokens: 0 },
			estimated: true,
		} );
	} );
} );

describe( 'OpenAIAccumulator', () => {
	it.each( [ 'plain', 'tool_call', 'cache_read' ] )(
		'finalBody() parses like the JSON body (%s)',
		async ( name ) => {
			const acc = new OpenAIAccumulator();
			const events = await feed( acc, sseText( openaiSseMessages( FIXTURES[ name ] ) ) );
			expect( acc.ended ).toBe( true );
			expect( acc.finalResponse( 0 ) ).toEqual(
				parseOpenAIResult( openaiJson( FIXTURES[ name ] ) )
			);
			expect( events.some( ( e ) => e.event === 'start' ) ).toBe( false );
		}
	);

	it( 'buffers arguments that arrive before the tool id and name', () => {
		const acc = new OpenAIAccumulator();
		const first = acc.push( {
			data: JSON.stringify( {
				choices: [ { delta: { tool_calls: [ { index: 0, function: { arguments: '{"a"' } } ] } } ],
			} ),
		} );
		expect( first ).toEqual( [] );
		const second = acc.push( {
			data: JSON.stringify( {
				choices: [ { delta: { tool_calls: [ { index: 0, id: 'c1', function: { name: 'f', arguments: ':1}' } } ] } } ],
			} ),
		} );
		expect( second ).toEqual( [
			{ event: 'tool_start', data: { index: 0, id: 'c1', name: 'f' } },
			{ event: 'tool_delta', data: { index: 0, partial_json: '{"a":1}' } },
		] );
	} );

	it( 'estimates usage until the usage chunk arrives', () => {
		const acc = new OpenAIAccumulator();
		acc.push( { data: JSON.stringify( { choices: [ { delta: { content: 'x'.repeat( 40 ) } } ] } ) } );
		expect( acc.usageKnown ).toBe( false );
		expect( acc.partialUsage( 77, 5 ) ).toEqual( {
			usage: { input_tokens: 77, output_tokens: 5 },
			estimated: true,
		} );
		acc.push( { data: JSON.stringify( { choices: [], usage: { prompt_tokens: 50, completion_tokens: 9 } } ) } );
		expect( acc.partialUsage( 77, 5 ) ).toEqual( {
			usage: { input_tokens: 50, output_tokens: 9 },
			estimated: false,
		} );
	} );
} );

describe( 'GeminiAccumulator', () => {
	it.each( [ 'plain', 'tool_call', 'cache_read' ] )(
		'finalBody() parses like the JSON body (%s), reusing the streamed tool ids',
		async ( name ) => {
			const acc = new GeminiAccumulator();
			const events = await feed( acc, sseText( geminiSseMessages( FIXTURES[ name ] ) ) );
			const final = acc.finalResponse( 0 );
			const json = parseGeminiResult( geminiJson( FIXTURES[ name ] ), ( i ) => `id_${ i }` );
			const starts = events.filter( ( e ) => e.event === 'tool_start' );
			expect( final.tool_calls?.map( ( t ) => t.id ) ).toEqual(
				starts.length > 0
					? starts.map( ( e ) => ( e.data as { id: string } ).id )
					: undefined
			);
			const strip = ( r: typeof final ) => ( {
				...r,
				tool_calls: r.tool_calls?.map( ( { id: _id, ...rest } ) => rest ),
			} );
			expect( strip( final ) ).toEqual( strip( json ) );
		}
	);

	it( 'keeps thoughtSignature on the function call', async () => {
		const acc = new GeminiAccumulator();
		await feed( acc, sseText( geminiSseMessages( FIXTURES.tool_call ) ) );
		expect( acc.finalResponse( 0 ).tool_calls?.[ 0 ].thoughtSignature ).toBe( 'sig_abc' );
	} );

	it( 'uses the last cumulative usageMetadata for a partial bill', async () => {
		const acc = new GeminiAccumulator();
		const msgs = geminiSseMessages( FIXTURES.plain ).slice( 0, 3 );
		await feed( acc, sseText( msgs ) );
		expect( acc.partialUsage( 0, 4000 ) ).toEqual( {
			usage: { input_tokens: 1200, output_tokens: 3 },
			estimated: false,
		} );
	} );
} );
