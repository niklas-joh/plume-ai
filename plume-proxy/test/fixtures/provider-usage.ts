/**
 * Shared provider fixtures: each describes one upstream reply and can be
 * rendered as the provider's JSON body or as its SSE stream with the same
 * tokens, so the JSON and stream paths are driven by identical numbers.
 */

import { sseText, type SseOut } from '../helpers/stream';

export type FixtureProvider = 'claude' | 'openai' | 'gemini';

export interface FixtureTool {
	id: string;
	name: string;
	args: Record< string, unknown >;
	/** Gemini only. */
	thoughtSignature?: string;
}

/** A provider-neutral reply description. */
export interface ReplyFixture {
	/** Text blocks in order (Claude may have several; others use the first). */
	texts: string[];
	tools: FixtureTool[];
	input: number;
	output: number;
	cacheWrite?: number;
	cacheRead?: number;
	/**
	 * Claude only: the model's thinking blocks, which come before its text and tool
	 * calls. Other providers ignore it. `text` may be empty (the default display
	 * of Claude Sonnet 5.5 sends the signature alone).
	 */
	thinking?: Array<
		| { kind: 'thinking'; text: string; signature: string }
		| { kind: 'redacted'; data: string }
	>;
}

/** Split a string into pieces of at most `size` characters. */
function pieces( text: string, size: number ): string[] {
	const out: string[] = [];
	for ( let i = 0; i < text.length; i += size ) {
		out.push( text.slice( i, i + size ) );
	}
	return out;
}

// ── Claude ───────────────────────────────────────────────────────────────────

export function claudeJson( f: ReplyFixture ): Record< string, unknown > {
	return {
		content: [
			...( f.thinking ?? [] ).map( ( t ) =>
				t.kind === 'thinking'
					? { type: 'thinking', thinking: t.text, signature: t.signature }
					: { type: 'redacted_thinking', data: t.data }
			),
			...f.texts.map( ( text ) => ( { type: 'text', text } ) ),
			...f.tools.map( ( t ) => ( {
				type: 'tool_use',
				id: t.id,
				name: t.name,
				input: t.args,
			} ) ),
		],
		stop_reason: f.tools.length > 0 ? 'tool_use' : 'end_turn',
		usage: {
			input_tokens: f.input,
			output_tokens: f.output,
			cache_creation_input_tokens: f.cacheWrite ?? 0,
			cache_read_input_tokens: f.cacheRead ?? 0,
		},
	};
}

export function claudeSseMessages( f: ReplyFixture ): SseOut[] {
	const out: SseOut[] = [
		{
			event: 'message_start',
			data: {
				type: 'message_start',
				message: {
					id: 'msg_1',
					model: 'upstream-model-name',
					content: [],
					usage: {
						input_tokens: f.input,
						output_tokens: 1,
						cache_creation_input_tokens: f.cacheWrite ?? 0,
						cache_read_input_tokens: f.cacheRead ?? 0,
					},
				},
			},
		},
		{ event: 'ping', data: { type: 'ping' } },
	];
	let index = 0;
	for ( const t of f.thinking ?? [] ) {
		if ( t.kind === 'redacted' ) {
			out.push( {
				event: 'content_block_start',
				data: {
					type: 'content_block_start',
					index,
					content_block: { type: 'redacted_thinking', data: t.data },
				},
			} );
		} else {
			out.push( {
				event: 'content_block_start',
				data: {
					type: 'content_block_start',
					index,
					content_block: { type: 'thinking', thinking: '', signature: '' },
				},
			} );
			for ( const piece of pieces( t.text, 5 ) ) {
				out.push( {
					event: 'content_block_delta',
					data: {
						type: 'content_block_delta',
						index,
						delta: { type: 'thinking_delta', thinking: piece },
					},
				} );
			}
			out.push( {
				event: 'content_block_delta',
				data: {
					type: 'content_block_delta',
					index,
					delta: { type: 'signature_delta', signature: t.signature },
				},
			} );
		}
		out.push( {
			event: 'content_block_stop',
			data: { type: 'content_block_stop', index },
		} );
		index++;
	}
	for ( const text of f.texts ) {
		out.push( {
			event: 'content_block_start',
			data: {
				type: 'content_block_start',
				index,
				content_block: { type: 'text', text: '' },
			},
		} );
		for ( const piece of pieces( text, 5 ) ) {
			out.push( {
				event: 'content_block_delta',
				data: {
					type: 'content_block_delta',
					index,
					delta: { type: 'text_delta', text: piece },
				},
			} );
		}
		out.push( {
			event: 'content_block_stop',
			data: { type: 'content_block_stop', index },
		} );
		index++;
	}
	for ( const tool of f.tools ) {
		out.push( {
			event: 'content_block_start',
			data: {
				type: 'content_block_start',
				index,
				content_block: {
					type: 'tool_use',
					id: tool.id,
					name: tool.name,
					input: {},
				},
			},
		} );
		for ( const piece of pieces( JSON.stringify( tool.args ), 4 ) ) {
			out.push( {
				event: 'content_block_delta',
				data: {
					type: 'content_block_delta',
					index,
					delta: { type: 'input_json_delta', partial_json: piece },
				},
			} );
		}
		out.push( {
			event: 'content_block_stop',
			data: { type: 'content_block_stop', index },
		} );
		index++;
	}
	out.push(
		{
			event: 'message_delta',
			data: {
				type: 'message_delta',
				delta: {
					stop_reason: f.tools.length > 0 ? 'tool_use' : 'end_turn',
				},
				usage: { output_tokens: f.output },
			},
		},
		{ event: 'message_stop', data: { type: 'message_stop' } }
	);
	return out;
}

// ── OpenAI ───────────────────────────────────────────────────────────────────

function openaiUsage( f: ReplyFixture ): Record< string, unknown > {
	return {
		prompt_tokens: f.input + ( f.cacheRead ?? 0 ),
		completion_tokens: f.output,
		...( f.cacheRead
			? { prompt_tokens_details: { cached_tokens: f.cacheRead } }
			: {} ),
	};
}

export function openaiJson( f: ReplyFixture ): Record< string, unknown > {
	const hasTools = f.tools.length > 0;
	return {
		choices: [
			{
				message: {
					content: f.texts[ 0 ] ?? ( hasTools ? null : '' ),
					...( hasTools
						? {
								tool_calls: f.tools.map( ( t ) => ( {
									id: t.id,
									type: 'function',
									function: {
										name: t.name,
										arguments: JSON.stringify( t.args ),
									},
								} ) ),
						  }
						: {} ),
				},
				finish_reason: hasTools ? 'tool_calls' : 'stop',
			},
		],
		usage: openaiUsage( f ),
	};
}

export function openaiSseMessages( f: ReplyFixture ): SseOut[] {
	const hasTools = f.tools.length > 0;
	const out: SseOut[] = [
		{ data: { choices: [ { index: 0, delta: { role: 'assistant', content: '' } } ] } },
	];
	// OpenAI may stream text before its tool calls; the Worker's final reply then drops it.
	for ( const piece of pieces( f.texts[ 0 ] ?? '', 5 ) ) {
		out.push( { data: { choices: [ { index: 0, delta: { content: piece } } ] } } );
	}
	f.tools.forEach( ( t, i ) => {
		out.push( {
			data: {
				choices: [
					{
						index: 0,
						delta: {
							tool_calls: [
								{
									index: i,
									id: t.id,
									type: 'function',
									function: { name: t.name, arguments: '' },
								},
							],
						},
					},
				],
			},
		} );
		for ( const piece of pieces( JSON.stringify( t.args ), 4 ) ) {
			out.push( {
				data: {
					choices: [
						{
							index: 0,
							delta: {
								tool_calls: [ { index: i, function: { arguments: piece } } ],
							},
						},
					],
				},
			} );
		}
	} );
	out.push(
		{
			data: {
				choices: [
					{ index: 0, delta: {}, finish_reason: hasTools ? 'tool_calls' : 'stop' },
				],
			},
		},
		{ data: { choices: [], usage: openaiUsage( f ) } },
		{ data: '[DONE]' }
	);
	return out;
}

// ── Gemini ───────────────────────────────────────────────────────────────────

function geminiUsage( f: ReplyFixture, output = f.output ): Record< string, unknown > {
	return {
		promptTokenCount: f.input + ( f.cacheRead ?? 0 ),
		candidatesTokenCount: output,
		...( f.cacheRead ? { cachedContentTokenCount: f.cacheRead } : {} ),
	};
}

function geminiToolPart( t: FixtureTool ): Record< string, unknown > {
	return {
		functionCall: { name: t.name, args: t.args },
		...( t.thoughtSignature ? { thoughtSignature: t.thoughtSignature } : {} ),
	};
}

export function geminiJson( f: ReplyFixture ): Record< string, unknown > {
	return {
		candidates: [
			{
				content: {
					parts: [
						...f.texts.map( ( text ) => ( { text } ) ),
						...f.tools.map( geminiToolPart ),
					],
				},
			},
		],
		usageMetadata: geminiUsage( f ),
	};
}

export function geminiSseMessages( f: ReplyFixture ): SseOut[] {
	const out: SseOut[] = [];
	const textPieces = f.texts.flatMap( ( t ) => pieces( t, 5 ) );
	textPieces.forEach( ( piece, i ) => {
		out.push( {
			data: {
				candidates: [ { content: { role: 'model', parts: [ { text: piece } ] } } ],
				usageMetadata: geminiUsage( f, i + 1 ),
			},
		} );
	} );
	for ( const t of f.tools ) {
		out.push( {
			data: {
				candidates: [ { content: { role: 'model', parts: [ geminiToolPart( t ) ] } } ],
				usageMetadata: geminiUsage( f, 1 ),
			},
		} );
	}
	out.push( {
		data: {
			candidates: [
				{ content: { role: 'model', parts: [] }, finishReason: 'STOP' },
			],
			usageMetadata: geminiUsage( f ),
		},
	} );
	return out;
}

// ── Generic ──────────────────────────────────────────────────────────────────

export function nativeJson(
	provider: FixtureProvider,
	f: ReplyFixture
): Record< string, unknown > {
	if ( provider === 'claude' ) {
		return claudeJson( f );
	}
	return provider === 'openai' ? openaiJson( f ) : geminiJson( f );
}

export function nativeSse( provider: FixtureProvider, f: ReplyFixture ): string {
	if ( provider === 'claude' ) {
		return sseText( claudeSseMessages( f ) );
	}
	return sseText(
		provider === 'openai' ? openaiSseMessages( f ) : geminiSseMessages( f )
	);
}

/** Named fixtures used by the contract test. */
export const FIXTURES: Record< string, ReplyFixture > = {
	plain: {
		texts: [ 'Hello there, this is a streamed reply — with ünïcödé.' ],
		tools: [],
		input: 1200,
		output: 340,
	},
	tool_call: {
		texts: [],
		tools: [
			{
				id: 'toolu_01',
				name: 'get_post_content',
				args: { post_id: 42, fields: [ 'title', 'body' ] },
				thoughtSignature: 'sig_abc',
			},
		],
		input: 900,
		output: 55,
	},
	cache_write: {
		texts: [ 'ok' ],
		tools: [],
		input: 1000,
		output: 0,
		cacheWrite: 1000,
	},
	cache_read: {
		texts: [ 'ok' ],
		tools: [],
		input: 2000,
		output: 0,
		cacheRead: 2000,
	},
	two_text_blocks: {
		texts: [ '', 'First block A.', 'Second block B.' ],
		tools: [],
		input: 300,
		output: 20,
	},
};

/**
 * Claude replies that think. Kept out of FIXTURES because only Claude has thinking
 * blocks; the Claude stream and JSON parity test runs them as well. Each has a tool
 * call, which is when the Worker returns the assistant turn.
 */
export const THINKING_FIXTURES: Record< string, ReplyFixture > = {
	omitted_display: {
		thinking: [ { kind: 'thinking', text: '', signature: 'EqQBsig-one' } ],
		texts: [],
		tools: [ { id: 'toolu_t1', name: 'get_site_info', args: {} } ],
		input: 900,
		output: 80,
	},
	summarised: {
		thinking: [
			{ kind: 'thinking', text: 'I should look the post up first.', signature: 'EqQBsig-two' },
		],
		texts: [ 'Let me check.' ],
		tools: [ { id: 'toolu_t2', name: 'get_post_content', args: { post_id: 9 } } ],
		input: 900,
		output: 90,
	},
	redacted_then_thinking: {
		thinking: [
			{ kind: 'redacted', data: 'opaque-redacted-data' },
			{ kind: 'thinking', text: 'Then a visible one.', signature: 'EqQBsig-three' },
		],
		texts: [ '', 'Looking now.' ],
		tools: [
			{ id: 'toolu_t3', name: 'get_post_content', args: { post_id: 1 } },
			{ id: 'toolu_t4', name: 'get_site_info', args: {} },
		],
		input: 900,
		output: 120,
	},
	text_answer_only: {
		thinking: [ { kind: 'thinking', text: '', signature: 'EqQBsig-four' } ],
		texts: [ 'A plain answer.' ],
		tools: [],
		input: 500,
		output: 60,
	},
};

/**
 * Text next to a tool call. Kept out of FIXTURES on purpose: the streamed text deltas
 * are a preview that the final reply does not repeat for OpenAI and Gemini, so the
 * contract test's "deltas add up to the reply" check does not apply to it.
 */
export const TEXT_AND_TOOL: ReplyFixture = {
	texts: [ 'Let me look that post up.' ],
	tools: [
		{
			id: 'toolu_02',
			name: 'get_post_content',
			args: { post_id: 7 },
		},
	],
	input: 800,
	output: 60,
};
