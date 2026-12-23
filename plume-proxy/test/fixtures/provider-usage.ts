/**
 * Shared Claude fixtures: each describes one upstream reply and can be rendered
 * as the JSON body or as the SSE stream with the same tokens, so the JSON and
 * stream paths are driven by identical numbers.
 */

import { sseText, type SseOut } from '../helpers/stream';

export interface FixtureTool {
	id: string;
	name: string;
	args: Record< string, unknown >;
}

/** A reply description, independent of how it is rendered. */
export interface ReplyFixture {
	/** Text blocks in order. */
	texts: string[];
	tools: FixtureTool[];
	input: number;
	output: number;
	cacheWrite?: number;
	cacheRead?: number;
	/**
	 * The model's thinking blocks, which come before its text and tool
	 * calls. `text` may be empty (the default display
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

/** Text next to a tool call. Kept out of FIXTURES so it is checked on its own. */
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
