/// <reference types="@cloudflare/workers-types" />

import { describe, it, expect, vi, afterEach } from 'vitest';
import worker from '../src/index';
import { enableAllProviders, makeEnv } from './helpers/kv-mock';
import { currentMonthKey } from './helpers/month';
import {
	FREE_CLAUDE_WEIGHT,
	rawFreeClaudeUnits,
	freeClaudeTokensFor,
} from './helpers/free-claude-weight';
import {
	chatCredits,
	rawChatCreditUnits,
	GENERATOR_CREDITS,
	SEO_CREDITS,
	IMAGE_CREDITS,
} from '../src/credits';
import { BLOB, DOUBLE } from '../src/metrics';
import type { SiteRecord, ToolParam } from '../src/types';

afterEach( () => {
	vi.restoreAllMocks();
} );

const TEST_TOKEN =
	'deadbeef1234567890abcdef1234567890abcdef1234567890abcdef12345678';

const VALID_BODY = JSON.stringify( {
	messages: [ { role: 'user', content: 'Hello' } ],
	provider: 'claude',
	feature: 'chat',
} );

async function makeEnvWithSiteToken( tier: SiteRecord[ 'tier' ] ) {
	const env = makeEnv();
	const record: SiteRecord = {
		site_url: 'https://example.com',
		tier,
		created_at: Date.now(),
	};
	await env.USAGE_KV.put( `site:${ TEST_TOKEN }`, JSON.stringify( record ) );
	return env;
}

function makeChatRequest( body = VALID_BODY ) {
	return new Request( 'https://worker.example.com/v1/chat', {
		method: 'POST',
		headers: {
			Authorization: `Bearer ${ TEST_TOKEN }`,
			'Content-Type': 'application/json',
		},
		body,
	} );
}

async function getStoredUsage(
	env: ReturnType< typeof makeEnv >
): Promise< number > {
	const stored = await env.USAGE_KV.get(
		`usage:${ TEST_TOKEN }:${ currentMonthKey() }`
	);
	return Number( stored );
}

const mockTool: ToolParam = {
	name: 'get_post_content',
	description: 'Get post content',
	parameters: {
		type: 'object',
		properties: { post_id: { type: 'integer' } },
		required: [ 'post_id' ],
	},
};

describe( 'handleChatProxy', () => {
	it( 'returns 403 for pro_byok tier', async () => {
		const env = await makeEnvWithSiteToken( 'pro_byok' );
		const response = await worker.fetch( makeChatRequest(), env );

		expect( response.status ).toBe( 403 );
		const json = await response.json();
		expect( json ).toEqual( {
			error: 'BYOK tier must call Anthropic directly',
		} );
	} );

	it( 'BYOK request never reaches credit charging — no usage KV write after a 403', async () => {
		const env = await makeEnvWithSiteToken( 'pro_byok' );
		await worker.fetch( makeChatRequest(), env );

		const stored = await env.USAGE_KV.get(
			`usage:${ TEST_TOKEN }:${ currentMonthKey() }`
		);
		expect( stored ).toBeNull();
	} );

	it( 'returns 400 when feature field is missing from the request body', async () => {
		const env = await makeEnvWithSiteToken( 'free' );
		const body = JSON.stringify( {
			messages: [ { role: 'user', content: 'Hello' } ],
			provider: 'claude',
		} );

		const response = await worker.fetch( makeChatRequest( body ), env );
		expect( response.status ).toBe( 400 );
		const json = ( await response.json() ) as { error: string };
		expect( json.error ).toMatch( /feature/i );
	} );

	it( 'returns 400 when feature field is an invalid value (not chat/generator/seo/images)', async () => {
		const env = await makeEnvWithSiteToken( 'free' );
		const body = JSON.stringify( {
			messages: [ { role: 'user', content: 'Hello' } ],
			provider: 'claude',
			feature: 'unicorn',
		} );

		const response = await worker.fetch( makeChatRequest( body ), env );
		expect( response.status ).toBe( 400 );
		const json = ( await response.json() ) as { error: string };
		expect( json.error ).toMatch( /feature/i );
	} );

	it( 'Claude adapter: sends input_schema in upstream request', async () => {
		const env = await makeEnvWithSiteToken( 'free' );

		let capturedBody: Record< string, unknown > | null = null;
		vi.stubGlobal(
			'fetch',
			vi
				.fn()
				.mockImplementation(
					async ( _url: string, init: RequestInit ) => {
						capturedBody = JSON.parse( init.body as string );
						return new Response(
							JSON.stringify( {
								content: [ { type: 'text', text: 'Summary' } ],
								usage: { input_tokens: 10, output_tokens: 5 },
							} ),
							{ status: 200 }
						);
					}
				)
		);

		const body = JSON.stringify( {
			messages: [ { role: 'user', content: 'Summarise post 140' } ],
			provider: 'claude',
			tools: [ mockTool ],
			feature: 'chat',
		} );

		const response = await worker.fetch( makeChatRequest( body ), env );
		expect( response.status ).toBe( 200 );
		expect( capturedBody ).not.toBeNull();

		const sentTools = ( capturedBody as Record< string, unknown > )
			.tools as Array< Record< string, unknown > >;
		expect( sentTools ).toHaveLength( 1 );
		expect( sentTools[ 0 ] ).toEqual( {
			name: 'get_post_content',
			description: 'Get post content',
			// Strict tool use: the schema is closed and the tool is marked strict.
			input_schema: {
				type: 'object',
				properties: { post_id: { type: 'integer' } },
				required: [ 'post_id' ],
				additionalProperties: false,
			},
			strict: true,
			cache_control: { type: 'ephemeral' },
		} );
	} );

	it( 'Claude adapter: marks only the last tool with cache_control', async () => {
		const env = await makeEnvWithSiteToken( 'free' );
		const secondTool: ToolParam = {
			name: 'get_recent_posts',
			description: 'List recent posts',
			parameters: { type: 'object', properties: {} },
		};

		let capturedBody: Record< string, unknown > | null = null;
		vi.stubGlobal(
			'fetch',
			vi
				.fn()
				.mockImplementation(
					async ( _url: string, init: RequestInit ) => {
						capturedBody = JSON.parse( init.body as string );
						return new Response(
							JSON.stringify( {
								content: [ { type: 'text', text: 'Summary' } ],
								usage: { input_tokens: 10, output_tokens: 5 },
							} ),
							{ status: 200 }
						);
					}
				)
		);

		const body = JSON.stringify( {
			messages: [ { role: 'user', content: 'Summarise post 140' } ],
			provider: 'claude',
			tools: [ mockTool, secondTool ],
			feature: 'chat',
		} );

		const response = await worker.fetch( makeChatRequest( body ), env );
		expect( response.status ).toBe( 200 );

		const sentTools = ( capturedBody as Record< string, unknown > )
			.tools as Array< Record< string, unknown > >;
		expect( sentTools ).toHaveLength( 2 );
		expect( sentTools[ 0 ] ).not.toHaveProperty( 'cache_control' );
		expect( sentTools[ 1 ].cache_control ).toEqual( { type: 'ephemeral' } );
	} );

	it( 'Claude adapter: relays tool_calls when Claude returns a tool_use block', async () => {
		const env = await makeEnvWithSiteToken( 'free' );

		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation( async () => {
				return new Response(
					JSON.stringify( {
						content: [
							{
								type: 'text',
								text: "I'll fetch that post for you.",
							},
							{
								type: 'tool_use',
								id: 'toolu_01',
								name: 'get_post_content',
								input: { post_id: 42 },
							},
						],
						usage: { input_tokens: 20, output_tokens: 10 },
					} ),
					{ status: 200 }
				);
			} )
		);

		const body = JSON.stringify( {
			messages: [ { role: 'user', content: 'Summarise post 42' } ],
			provider: 'claude',
			tools: [ mockTool ],
			feature: 'chat',
		} );

		const response = await worker.fetch( makeChatRequest( body ), env );
		expect( response.status ).toBe( 200 );

		const json = ( await response.json() ) as {
			content: string;
			usage: { input_tokens: number; output_tokens: number };
			credits_charged: number;
			tool_calls?: Array< {
				id: string;
				name: string;
				arguments: Record< string, unknown >;
			} >;
		};
		expect( json.content ).toBe( "I'll fetch that post for you." );
		expect( json.tool_calls ).toEqual( [
			{
				id: 'toolu_01',
				name: 'get_post_content',
				arguments: { post_id: 42 },
			},
		] );
		expect( json.usage ).toEqual( { input_tokens: 20, output_tokens: 10 } );
		// A tool-carrying response is billed like any other successful call, on its
		// own real usage — there is no more "intermediate step" free pass (#927).
		// First call from a fresh balance: delta === ceil(raw) === chatCredits().
		expect( json.credits_charged ).toBe(
			chatCredits( 20, 10, FREE_CLAUDE_WEIGHT )
		);
		expect( await getStoredUsage( env ) ).toBe(
			rawChatCreditUnits( 20, 10, FREE_CLAUDE_WEIGHT )
		);
	} );

	it( 'regression #927: two small agentic-loop calls bill their combined real usage, not double the naive per-call rounding', async () => {
		const env = await makeEnvWithSiteToken( 'free' );
		const smallUsage = { input_tokens: 150, output_tokens: 50 };
		const eachRaw = rawChatCreditUnits( 150, 50, FREE_CLAUDE_WEIGHT );
		// The regression only exists while each call is a small fraction of a
		// credit and the pair still fits inside one whole credit.
		expect( eachRaw ).toBeGreaterThan( 0 );
		expect( eachRaw * 2 ).toBeLessThanOrEqual( 1 );

		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation( async () => {
				return new Response(
					JSON.stringify( {
						content: [
							{
								type: 'tool_use',
								id: 'toolu_01',
								name: 'get_post_content',
								input: { post_id: 1 },
							},
						],
						usage: smallUsage,
					} ),
					{ status: 200 }
				);
			} )
		);
		const body = JSON.stringify( {
			messages: [ { role: 'user', content: 'Look something up' } ],
			provider: 'claude',
			tools: [ mockTool ],
			feature: 'chat',
		} );

		// Naively rounding each small call up independently (the bug caught in
		// review) would bill ceil(raw)=1 twice, i.e. 2 credits for 400 combined
		// tokens. The fair delta-of-cumulative-ceiling accounting must instead
		// bill this pair the same as one equivalent combined-size call:
		// ceil(raw + raw) = 1, not 2.
		const first = await worker.fetch( makeChatRequest( body ), env );
		const firstJson = ( await first.json() ) as { credits_charged: number };
		expect( firstJson.credits_charged ).toBe( 1 ); // ceil(raw) - ceil(0)

		const second = await worker.fetch( makeChatRequest( body ), env );
		const secondJson = ( await second.json() ) as { credits_charged: number };
		expect( secondJson.credits_charged ).toBe( 0 ); // ceil(2 * raw) - ceil(raw) = 1 - 1

		const combined = firstJson.credits_charged + secondJson.credits_charged;
		expect( combined ).toBe( 1 );
		expect( combined ).toBe(
			Math.ceil( rawChatCreditUnits( 300, 100, FREE_CLAUDE_WEIGHT ) ) // one equivalent 400-token call
		);
		expect( await getStoredUsage( env ) ).toBeCloseTo( eachRaw * 2, 10 );
	} );

	it( 'regression #927: a call that crosses a whole-credit boundary bills the crossing, calls that stay within a window bill 0', async () => {
		const env = await makeEnvWithSiteToken( 'free' );
		const usageKey = `usage:${ TEST_TOKEN }:${ currentMonthKey() }`;
		// Seed a raw running total already partway through a credit window.
		await env.USAGE_KV.put( usageKey, '0.5' );

		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation( async () => {
				return new Response(
					JSON.stringify( {
						content: [ { type: 'text', text: 'ok' } ],
						// raw = 0.3 credits whatever the free weight is.
						usage: {
							input_tokens: freeClaudeTokensFor( 0.3 ),
							output_tokens: 0,
						},
					} ),
					{ status: 200 }
				);
			} )
		);

		// freeClaudeTokensFor( 0.3 ) rounds to a whole token. At the free weight
		// of 2.1 that is 286 tokens, so each call is about 0.3 raw (0.3003); the
		// boundaries below stay clear of the sums either way.
		const each = rawFreeClaudeUnits( freeClaudeTokensFor( 0.3 ) );

		// 0.5 -> 0.8: still under the next whole-credit boundary (ceil(0.8) === ceil(0.5) === 1) — bills 0.
		const first = await worker.fetch( makeChatRequest(), env );
		expect( ( ( await first.json() ) as { credits_charged: number } ).credits_charged ).toBe( 0 );

		// 0.8 -> 1.1: crosses the boundary (ceil(1.1)=2, ceil(0.8)=1) — bills 1.
		const second = await worker.fetch( makeChatRequest(), env );
		expect( ( ( await second.json() ) as { credits_charged: number } ).credits_charged ).toBe( 1 );

		// 1.1 -> 1.4: back under the next boundary (ceil(1.4)=2=ceil(1.1)) — bills 0 again.
		const third = await worker.fetch( makeChatRequest(), env );
		expect( ( ( await third.json() ) as { credits_charged: number } ).credits_charged ).toBe( 0 );

		expect( await getStoredUsage( env ) ).toBeCloseTo( 0.5 + 3 * each, 10 );
	} );

	it( 'zero-token tool-use response bills 0 credits (usage-driven, not a hardcoded free pass)', async () => {
		const env = await makeEnvWithSiteToken( 'free' );

		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation( async () => {
				return new Response(
					JSON.stringify( {
						content: [
							{
								type: 'tool_use',
								id: 'toolu_01',
								name: 'get_post_content',
								input: { post_id: 1 },
							},
						],
						usage: { input_tokens: 0, output_tokens: 0 },
					} ),
					{ status: 200 }
				);
			} )
		);
		const body = JSON.stringify( {
			messages: [ { role: 'user', content: 'x' } ],
			provider: 'claude',
			tools: [ mockTool ],
			feature: 'chat',
		} );

		const response = await worker.fetch( makeChatRequest( body ), env );
		expect( response.status ).toBe( 200 );
		const json = ( await response.json() ) as { credits_charged: number };
		expect( json.credits_charged ).toBe( 0 );
		expect( await getStoredUsage( env ) ).toBe( 0 );
	} );

	it( 'Claude adapter: returns text-only response when no tool_use block is present', async () => {
		const env = await makeEnvWithSiteToken( 'free' );

		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation( async () => {
				return new Response(
					JSON.stringify( {
						content: [
							{ type: 'text', text: 'Here is the summary.' },
						],
						usage: { input_tokens: 15, output_tokens: 8 },
					} ),
					{ status: 200 }
				);
			} )
		);

		const response = await worker.fetch( makeChatRequest(), env );
		expect( response.status ).toBe( 200 );

		const json = ( await response.json() ) as {
			content: string;
			tool_calls?: unknown;
		};
		expect( json.content ).toBe( 'Here is the summary.' );
		expect( json.tool_calls ).toBeUndefined();
	} );

	it( 'OpenAI adapter: sends correct OpenAI-format body and returns normalised response', async () => {
		const env = await makeEnvWithSiteToken( 'pro_managed' );
		await enableAllProviders( env );

		let capturedUrl: string | null = null;
		let capturedBody: Record< string, unknown > | null = null;
		vi.stubGlobal(
			'fetch',
			vi
				.fn()
				.mockImplementation(
					async ( url: string, init: RequestInit ) => {
						capturedUrl = url;
						capturedBody = JSON.parse( init.body as string );
						return new Response(
							JSON.stringify( {
								choices: [
									{ message: { content: 'OpenAI reply' } },
								],
								usage: {
									prompt_tokens: 8,
									completion_tokens: 4,
								},
							} ),
							{ status: 200 }
						);
					}
				)
		);

		const body = JSON.stringify( {
			messages: [ { role: 'user', content: 'Hello OpenAI' } ],
			provider: 'openai',
			tools: [ mockTool ],
			max_tokens: 500,
			feature: 'chat',
		} );

		const response = await worker.fetch( makeChatRequest( body ), env );
		expect( response.status ).toBe( 200 );

		expect( capturedUrl ).toBe(
			'https://api.openai.com/v1/chat/completions'
		);

		// The plugin→Worker contract keeps `max_tokens`; the Worker→OpenAI body
		// must use `max_completion_tokens` and reasoning_effort 'none', without
		// which gpt-6-luna/sol refuse function calling on Chat Completions (#1006).
		const sent = capturedBody as unknown as Record< string, unknown >;
		expect( sent.model ).toBe( 'gpt-6-sol' );
		expect( sent.max_completion_tokens ).toBe( 500 );
		expect( sent.reasoning_effort ).toBe( 'none' );
		expect( sent ).not.toHaveProperty( 'max_tokens' );

		const sentTools = ( capturedBody as Record< string, unknown > )
			.tools as Array< Record< string, unknown > >;
		expect( sentTools ).toHaveLength( 1 );
		expect( sentTools[ 0 ] ).toEqual( {
			type: 'function',
			function: {
				name: 'get_post_content',
				description: 'Get post content',
				parameters: {
					type: 'object',
					properties: { post_id: { type: 'integer' } },
					required: [ 'post_id' ],
				},
			},
		} );

		const json = ( await response.json() ) as {
			content: string;
			usage: { input_tokens: number; output_tokens: number };
		};
		expect( json.content ).toBe( 'OpenAI reply' );
		expect( json.usage ).toEqual( { input_tokens: 8, output_tokens: 4 } );
	} );

	it( 'Gemini adapter: sends correct Gemini-format body and returns normalised response', async () => {
		const env = await makeEnvWithSiteToken( 'pro_managed' );
		await enableAllProviders( env );

		let capturedUrl: string | null = null;
		let capturedBody: Record< string, unknown > | null = null;
		vi.stubGlobal(
			'fetch',
			vi
				.fn()
				.mockImplementation(
					async ( url: string, init: RequestInit ) => {
						capturedUrl = url as string;
						capturedBody = JSON.parse( init.body as string );
						return new Response(
							JSON.stringify( {
								candidates: [
									{
										content: {
											parts: [ { text: 'Gemini reply' } ],
										},
									},
								],
								usageMetadata: {
									promptTokenCount: 6,
									candidatesTokenCount: 3,
								},
							} ),
							{ status: 200 }
						);
					}
				)
		);

		const body = JSON.stringify( {
			messages: [ { role: 'user', content: 'Hello Gemini' } ],
			provider: 'gemini',
			tools: [ mockTool ],
			feature: 'chat',
		} );

		const response = await worker.fetch( makeChatRequest( body ), env );
		expect( response.status ).toBe( 200 );

		expect( capturedUrl ).toMatch( /generativelanguage\.googleapis\.com/ );

		const contents = ( capturedBody as Record< string, unknown > )
			.contents as Array< {
			role: string;
			parts: Array< { text: string } >;
		} >;
		expect( contents ).toEqual( [
			{ role: 'user', parts: [ { text: 'Hello Gemini' } ] },
		] );

		const sentTools = ( capturedBody as Record< string, unknown > )
			.tools as Array< Record< string, unknown > >;
		expect( sentTools ).toHaveLength( 1 );
		const decls = (
			sentTools[ 0 ] as {
				functionDeclarations: Array< Record< string, unknown > >;
			}
		 ).functionDeclarations;
		expect( decls[ 0 ].name ).toBe( 'get_post_content' );
		expect(
			( decls[ 0 ].parameters as Record< string, unknown > ).type
		).toBe( 'OBJECT' );

		const json = ( await response.json() ) as {
			content: string;
			usage: { input_tokens: number; output_tokens: number };
		};
		expect( json.content ).toBe( 'Gemini reply' );
		expect( json.usage ).toEqual( { input_tokens: 6, output_tokens: 3 } );
	} );

	it( 'Gemini adapter: concatenates all text parts instead of only reading parts[0]', async () => {
		// Gemini 3.x can prepend a signature-only part (no `text`) ahead of the
		// actual answer; reading only parts[0] previously produced an empty reply.
		const env = await makeEnvWithSiteToken( 'pro_managed' );
		await enableAllProviders( env );

		vi.stubGlobal(
			'fetch',
			vi.fn().mockResolvedValue(
				new Response(
					JSON.stringify( {
						candidates: [
							{
								content: {
									parts: [
										{ thoughtSignature: 'sig_xyz' },
										{ text: 'Here is my ' },
										{ text: 'full answer.' },
									],
								},
							},
						],
						usageMetadata: {
							promptTokenCount: 6,
							candidatesTokenCount: 3,
						},
					} ),
					{ status: 200 }
				)
			)
		);

		const body = JSON.stringify( {
			messages: [ { role: 'user', content: 'Hello Gemini' } ],
			provider: 'gemini',
			feature: 'chat',
		} );

		const response = await worker.fetch( makeChatRequest( body ), env );
		expect( response.status ).toBe( 200 );

		const json = ( await response.json() ) as { content: string };
		expect( json.content ).toBe( 'Here is my full answer.' );
	} );

	it( 'Gemini adapter: strips additionalProperties from nested tool parameter schemas', async () => {
		// Gemini's function-declaration Schema is a restricted OpenAPI subset that
		// 400s on unknown keywords — additionalProperties (valid JSON Schema, used
		// by e.g. the meta_fields param in ToolRegistry.php for an open string map)
		// must be stripped recursively before the request reaches Gemini.
		const env = await makeEnvWithSiteToken( 'pro_managed' );
		await enableAllProviders( env );

		const toolWithOpenMap: ToolParam = {
			name: 'update_post',
			description: 'Update a post',
			parameters: {
				type: 'object',
				properties: {
					post_id: { type: 'integer' },
					meta_fields: {
						type: 'object',
						description: 'Optional post meta key/value pairs.',
						additionalProperties: { type: 'string' },
					},
				},
				required: [ 'post_id' ],
			},
		};

		let capturedBody: Record< string, unknown > | null = null;
		vi.stubGlobal(
			'fetch',
			vi
				.fn()
				.mockImplementation(
					async ( _url: string, init: RequestInit ) => {
						capturedBody = JSON.parse( init.body as string );
						return new Response(
							JSON.stringify( {
								candidates: [
									{
										content: {
											parts: [ { text: 'Gemini reply' } ],
										},
									},
								],
								usageMetadata: {
									promptTokenCount: 6,
									candidatesTokenCount: 3,
								},
							} ),
							{ status: 200 }
						);
					}
				)
		);

		const body = JSON.stringify( {
			messages: [ { role: 'user', content: 'Update post 7' } ],
			provider: 'gemini',
			tools: [ toolWithOpenMap ],
			feature: 'chat',
		} );

		const response = await worker.fetch( makeChatRequest( body ), env );
		expect( response.status ).toBe( 200 );

		const sentTools = ( capturedBody as Record< string, unknown > )
			.tools as Array< Record< string, unknown > >;
		const decls = (
			sentTools[ 0 ] as {
				functionDeclarations: Array< Record< string, unknown > >;
			}
		 ).functionDeclarations;
		const metaFieldsSchema = (
			(
				decls[ 0 ].parameters as {
					properties: Record< string, unknown >;
				}
			 ).properties.meta_fields as Record< string, unknown >
		 );
		expect( metaFieldsSchema ).not.toHaveProperty( 'additionalProperties' );
		expect( metaFieldsSchema.description ).toBe(
			'Optional post meta key/value pairs.'
		);
	} );

	it( 'Gemini adapter: forwards pre-built functionCall/functionResponse parts verbatim on a tool-exchange follow-up turn', async () => {
		// ChatRestController::append_tool_exchange()'s 'gemini' case sends messages
		// shaped as { role, parts } (Gemini-native functionCall/functionResponse),
		// not { role, content } — callGemini() must not re-wrap these as {text: ...},
		// which would produce an empty, invalid Part (see plume-proxy/src/index.ts).
		const env = await makeEnvWithSiteToken( 'pro_managed' );
		await enableAllProviders( env );

		let capturedBody: Record< string, unknown > | null = null;
		vi.stubGlobal(
			'fetch',
			vi
				.fn()
				.mockImplementation(
					async ( _url: string, init: RequestInit ) => {
						capturedBody = JSON.parse( init.body as string );
						return new Response(
							JSON.stringify( {
								candidates: [
									{
										content: {
											parts: [
												{ text: 'Here is the update.' },
											],
										},
									},
								],
								usageMetadata: {
									promptTokenCount: 6,
									candidatesTokenCount: 3,
								},
							} ),
							{ status: 200 }
						);
					}
				)
		);

		const body = JSON.stringify( {
			messages: [
				{ role: 'user', content: 'Fetch post 7 and review it' },
				{
					role: 'model',
					parts: [
						{
							functionCall: {
								id: 'call_1',
								name: 'get_post_content',
								args: { post_id: 7 },
							},
						},
					],
				},
				{
					role: 'user',
					parts: [
						{
							functionResponse: {
								id: 'call_1',
								name: 'get_post_content',
								response: { content: 'Post body text' },
							},
						},
					],
				},
			],
			provider: 'gemini',
			feature: 'chat',
		} );

		const response = await worker.fetch( makeChatRequest( body ), env );
		expect( response.status ).toBe( 200 );

		const contents = ( capturedBody as Record< string, unknown > )
			.contents as Array< { role: string; parts: unknown[] } >;
		expect( contents[ 1 ] ).toEqual( {
			role: 'model',
			parts: [
				{
					functionCall: {
						id: 'call_1',
						name: 'get_post_content',
						args: { post_id: 7 },
					},
				},
			],
		} );
		expect( contents[ 2 ] ).toEqual( {
			role: 'user',
			parts: [
				{
					functionResponse: {
						id: 'call_1',
						name: 'get_post_content',
						response: { content: 'Post body text' },
					},
				},
			],
		} );
	} );

	it( 'returns a UUID-format tool_call id in tool_calls[0] when Gemini functionCall part is returned', async () => {
		const env = await makeEnvWithSiteToken( 'pro_managed' );
		await enableAllProviders( env );

		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation( async () => {
				return new Response(
					JSON.stringify( {
						candidates: [
							{
								content: {
									parts: [
										{
											functionCall: {
												name: 'get_post_content',
												args: { post_id: 7 },
											},
										},
									],
								},
							},
						],
						usageMetadata: {
							promptTokenCount: 10,
							candidatesTokenCount: 5,
						},
					} ),
					{ status: 200 }
				);
			} )
		);

		const body = JSON.stringify( {
			messages: [ { role: 'user', content: 'Fetch post 7' } ],
			provider: 'gemini',
			tools: [ mockTool ],
			feature: 'chat',
		} );

		const response = await worker.fetch( makeChatRequest( body ), env );
		expect( response.status ).toBe( 200 );

		const json = ( await response.json() ) as {
			content: string;
			usage: { input_tokens: number; output_tokens: number };
			tool_calls?: Array< {
				id: string;
				name: string;
				arguments: Record< string, unknown >;
			} >;
		};

		expect( json.tool_calls ).toBeDefined();
		expect( json.tool_calls ).toHaveLength( 1 );
		const toolCall = json.tool_calls![ 0 ];
		expect( toolCall.id ).toMatch(
			/^gemini_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/
		);
		expect( toolCall.name ).toBe( 'get_post_content' );
		expect( toolCall.arguments ).toEqual( { post_id: 7 } );
	} );

	it( 'returns 400 for unknown provider', async () => {
		const env = await makeEnvWithSiteToken( 'free' );

		const body = JSON.stringify( {
			messages: [ { role: 'user', content: 'Hello' } ],
			provider: 'groq',
			feature: 'chat',
		} );

		const response = await worker.fetch( makeChatRequest( body ), env );
		expect( response.status ).toBe( 400 );
		const json = ( await response.json() ) as { error: string };
		expect( json.error ).toBe( 'Unknown provider' );
	} );

	it( 'returns 200 when a higher-tier OpenAI model is requested by a free site — falls back to default', async () => {
		const env = await makeEnvWithSiteToken( 'free' );
		await enableAllProviders( env );

		let capturedBody: Record< string, unknown > | null = null;
		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation( async ( _url: string, init: RequestInit ) => {
				capturedBody = JSON.parse( init.body as string );
				return new Response(
					JSON.stringify( {
						choices: [ { message: { content: 'ok' } } ],
						usage: { prompt_tokens: 5, completion_tokens: 2 },
					} ),
					{ status: 200 }
				);
			} )
		);

		const body = JSON.stringify( {
			messages: [ { role: 'user', content: 'Hello' } ],
			provider: 'openai',
			model: 'gpt-6-sol',
			feature: 'chat',
		} );

		// gpt-6-sol is pro_managed only — a free site is routed to the free-tier
		// default (gpt-6-luna) rather than rejected.
		const response = await worker.fetch( makeChatRequest( body ), env );
		expect( response.status ).toBe( 200 );
		expect( ( capturedBody as Record< string, unknown > | null )?.model ).toBe(
			'gpt-6-luna'
		);
	} );

	it( 'free tier: GPT-6 Luna is allowed and billed at its fractional weight (0.1)', async () => {
		const env = await makeEnvWithSiteToken( 'free' );
		await enableAllProviders( env );

		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation( async () => {
				return new Response(
					JSON.stringify( {
						choices: [ { message: { content: 'ok' } } ],
						usage: { prompt_tokens: 30000, completion_tokens: 10000 },
					} ),
					{ status: 200 }
				);
			} )
		);

		const body = JSON.stringify( {
			messages: [ { role: 'user', content: 'Hello' } ],
			provider: 'openai',
			model: 'gpt-6-luna',
			feature: 'chat',
		} );

		const response = await worker.fetch( makeChatRequest( body ), env );
		expect( response.status ).toBe( 200 );

		// (30000 + 10000) * 0.1 / 2000 = 2 credits.
		const stored = await getStoredUsage( env );
		expect( stored ).toBe( chatCredits( 30000, 10000, 0.1 ) );
		expect( stored ).toBe( 2 );
	} );

	it( 'falls back to the free-tier default when a pro-only Gemini model is requested by a free site', async () => {
		const env = await makeEnvWithSiteToken( 'free' );
		await enableAllProviders( env );

		let capturedUrl: string | null = null;
		vi.stubGlobal(
			'fetch',
			vi
				.fn()
				.mockImplementation( async ( url: string ) => {
					capturedUrl = url as string;
					return new Response(
						JSON.stringify( {
							candidates: [
								{ content: { parts: [ { text: 'Gemini reply' } ] } },
							],
							usageMetadata: {
								promptTokenCount: 6,
								candidatesTokenCount: 3,
							},
						} ),
						{ status: 200 }
					);
				} )
		);

		const body = JSON.stringify( {
			messages: [ { role: 'user', content: 'Hello' } ],
			provider: 'gemini',
			model: 'gemini-3.1-pro-preview',
			feature: 'chat',
		} );

		// gemini-3.1-pro-preview isn't in free's allow-list — getModelForTier
		// falls back to allowed[0] (gemini-3.1-flash-lite) rather than rejecting.
		const response = await worker.fetch( makeChatRequest( body ), env );
		expect( response.status ).toBe( 200 );
		expect( capturedUrl ).toContain( 'gemini-3.1-flash-lite' );
	} );

	it( 'uses KV model config override when config:models is set in USAGE_KV', async () => {
		const env = await makeEnvWithSiteToken( 'pro_managed' );

		// Override: add a custom model to pro_managed for claude
		await env.USAGE_KV.put(
			'config:models',
			JSON.stringify( {
				tier_models: {
					claude: {
						free: [ 'claude-haiku-4-5-20251001' ],
						pro_managed: [
							'claude-haiku-4-5-20251001',
							'claude-opus-4-7',
						],
					},
				},
				model_token_weight: { 'claude-opus-4-7': 20 },
			} )
		);
		// Merges into the override above rather than replacing it.
		await enableAllProviders( env );

		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation( async () => {
				return new Response(
					JSON.stringify( {
						content: [ { type: 'text', text: 'ok' } ],
						usage: { input_tokens: 2000, output_tokens: 2000 },
					} ),
					{ status: 200 }
				);
			} )
		);

		const body = JSON.stringify( {
			messages: [ { role: 'user', content: 'Hello' } ],
			provider: 'claude',
			model: 'claude-opus-4-7',
			feature: 'chat',
		} );

		const response = await worker.fetch( makeChatRequest( body ), env );
		expect( response.status ).toBe( 200 );

		// Verify the KV-specified model was used
		const sentBody = JSON.parse(
			(
				vi.mocked( globalThis.fetch ).mock
					.calls[ 0 ][ 1 ] as RequestInit
			 ).body as string
		) as Record< string, unknown >;
		expect( sentBody.model ).toBe( 'claude-opus-4-7' );

		// Verify chatCredits(input=2000, output=2000, weight=20) credits stored.
		const stored = await getStoredUsage( env );
		expect( stored ).toBe( chatCredits( 2000, 2000, 20 ) );
		expect( stored ).toBe( 40 );
	} );

	it( 'chat credits: KV value equals chatCredits(input, output, weight) for a heavy model', async () => {
		const env = await makeEnvWithSiteToken( 'pro_managed' );

		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation( async () => {
				return new Response(
					JSON.stringify( {
						content: [ { type: 'text', text: 'response' } ],
						usage: { input_tokens: 10_000, output_tokens: 5_000 },
					} ),
					{ status: 200 }
				);
			} )
		);

		// claude-opus-4-6 has weight 5.
		const body = JSON.stringify( {
			messages: [ { role: 'user', content: 'Hello' } ],
			provider: 'claude',
			model: 'claude-opus-4-6',
			feature: 'chat',
		} );

		const response = await worker.fetch( makeChatRequest( body ), env );
		const json = ( await response.json() ) as { credits_charged: number };

		// KV now stores the raw (unrounded) running total, not chatCredits()'s rounded
		// value — 15,000 * 5 / 2,000 = 37.5, not a whole number. The billed amount
		// (credits_charged), which for a first call from a fresh balance equals
		// ceil(raw) === chatCredits(), is the one that still matches the rounded figure.
		const stored = await getStoredUsage( env );
		expect( stored ).toBe( rawChatCreditUnits( 10_000, 5_000, 5 ) );
		expect( stored ).toBe( 37.5 );
		expect( json.credits_charged ).toBe( chatCredits( 10_000, 5_000, 5 ) );
		expect( json.credits_charged ).toBe( 38 );
	} );

	it( 'free tier: chat call charges credits per chatCredits(input, output, weight) and stores result in usage KV', async () => {
		const env = await makeEnvWithSiteToken( 'free' );

		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation( async () => {
				return new Response(
					JSON.stringify( {
						content: [ { type: 'text', text: 'response' } ],
						usage: { input_tokens: 1000, output_tokens: 1000 },
					} ),
					{ status: 200 }
				);
			} )
		);

		// The free tier's Claude default decides the weight.
		const response = await worker.fetch( makeChatRequest(), env );
		expect( response.status ).toBe( 200 );

		const json = ( await response.json() ) as { credits_charged: number };
		const stored = await getStoredUsage( env );
		// KV holds the raw total (2,000 tokens at weight 2.1 = 2.1 credits); the
		// billed amount is that rounded up to a whole credit.
		expect( stored ).toBe( rawFreeClaudeUnits( 2000 ) );
		expect( stored ).toBe( rawChatCreditUnits( 1000, 1000, FREE_CLAUDE_WEIGHT ) );
		expect( json.credits_charged ).toBe(
			chatCredits( 1000, 1000, FREE_CLAUDE_WEIGHT )
		);
		expect( json.credits_charged ).toBe( Math.ceil( rawFreeClaudeUnits( 2000 ) ) );
	} );

	it( 'chat credits: Math.ceil rounding applies when (input+output)*weight is not a multiple of 2000', async () => {
		const env = await makeEnvWithSiteToken( 'free' );

		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation( async () => {
				return new Response(
					JSON.stringify( {
						content: [ { type: 'text', text: 'response' } ],
						usage: { input_tokens: 100, output_tokens: 1 },
					} ),
					{ status: 200 }
				);
			} )
		);

		// raw = 101 × weight / 2000, never a whole number, so it rounds up to 1.
		const response = await worker.fetch( makeChatRequest(), env );
		expect( response.status ).toBe( 200 );

		const json = ( await response.json() ) as { credits_charged: number };
		// KV stores the raw total (0.0505), not the rounded chatCredits() value;
		// credits_charged is what's actually billed and still equals chatCredits()
		// for this first call from a fresh balance.
		const stored = await getStoredUsage( env );
		expect( stored ).toBe( rawChatCreditUnits( 100, 1, FREE_CLAUDE_WEIGHT ) );
		expect( json.credits_charged ).toBe(
			chatCredits( 100, 1, FREE_CLAUDE_WEIGHT )
		);
		expect( json.credits_charged ).toBe( 1 );
	} );

	it( 'chat credits: no spurious rounding when (input+output)*weight is an exact multiple of 2000', async () => {
		const env = await makeEnvWithSiteToken( 'free' );

		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation( async () => {
				return new Response(
					JSON.stringify( {
						content: [ { type: 'text', text: 'response' } ],
						// 20,000 tokens: at the free weight of 2.1 that is exactly 21
						// credits, so a stray rounding step would show as 22.
						usage: { input_tokens: 10_000, output_tokens: 10_000 },
					} ),
					{ status: 200 }
				);
			} )
		);

		// raw = 20,000 × weight / 2000, a whole number of credits.
		const response = await worker.fetch( makeChatRequest(), env );
		expect( response.status ).toBe( 200 );

		const json = ( await response.json() ) as { credits_charged: number };
		const stored = await getStoredUsage( env );
		expect( stored ).toBe( chatCredits( 10_000, 10_000, FREE_CLAUDE_WEIGHT ) );
		expect( stored ).toBe( rawFreeClaudeUnits( 20_000 ) );
		expect( stored ).toBe( 21 );
		expect( json.credits_charged ).toBe( rawFreeClaudeUnits( 20_000 ) );
	} );

	it.each( [
		[ 'generator', GENERATOR_CREDITS ],
		[ 'seo', SEO_CREDITS ],
		[ 'images', IMAGE_CREDITS ],
	] as const )(
		'%s feature charges the flat credit amount (%i) regardless of token usage',
		async ( feature, expectedCredits ) => {
			const env = await makeEnvWithSiteToken( 'pro_managed' );

			vi.stubGlobal(
				'fetch',
				vi.fn().mockImplementation( async () => {
					return new Response(
						JSON.stringify( {
							content: [ { type: 'text', text: 'response' } ],
							// Large token counts to prove the flat charge ignores them.
							usage: {
								input_tokens: 9999,
								output_tokens: 9999,
							},
						} ),
						{ status: 200 }
					);
				} )
			);

			const body = JSON.stringify( {
				messages: [ { role: 'user', content: 'Hello' } ],
				provider: 'claude',
				feature,
			} );

			const response = await worker.fetch( makeChatRequest( body ), env );
			expect( response.status ).toBe( 200 );

			const stored = await getStoredUsage( env );
			expect( stored ).toBe( expectedCredits );
		}
	);

	it.each( [
		[ 'generator', GENERATOR_CREDITS ],
		[ 'seo', SEO_CREDITS ],
		[ 'images', IMAGE_CREDITS ],
	] as const )(
		'%s feature bills exactly its flat amount (%i) even when the running KV total is fractional',
		async ( feature, expectedCredits ) => {
			const env = await makeEnvWithSiteToken( 'pro_managed' );

			// A prior chat turn leaves the shared usage KV holding a fractional
			// raw total; the flat feature must still bill exactly N credits and
			// advance the total by exactly N (relies on ceil(x+N) === ceil(x)+N
			// for integer N — see #944).
			const fractionalSeed = 0.5;
			await env.USAGE_KV.put(
				`usage:${ TEST_TOKEN }:${ currentMonthKey() }`,
				String( fractionalSeed )
			);

			vi.stubGlobal(
				'fetch',
				vi.fn().mockImplementation( async () => {
					return new Response(
						JSON.stringify( {
							content: [ { type: 'text', text: 'response' } ],
							usage: {
								input_tokens: 9999,
								output_tokens: 9999,
							},
						} ),
						{ status: 200 }
					);
				} )
			);

			const body = JSON.stringify( {
				messages: [ { role: 'user', content: 'Hello' } ],
				provider: 'claude',
				feature,
			} );

			const response = await worker.fetch( makeChatRequest( body ), env );
			expect( response.status ).toBe( 200 );

			const json = ( await response.json() ) as { credits_charged: number };
			expect( json.credits_charged ).toBe( expectedCredits );
			expect( await getStoredUsage( env ) ).toBe(
				fractionalSeed + expectedCredits
			);
		}
	);

	it( 'returns 429 once monthly credit allowance is exhausted for a free-tier site', async () => {
		const env = await makeEnvWithSiteToken( 'free' );
		await env.USAGE_KV.put(
			`usage:${ TEST_TOKEN }:${ currentMonthKey() }`,
			'100'
		);

		const response = await worker.fetch( makeChatRequest(), env );
		expect( response.status ).toBe( 429 );
		const json = ( await response.json() ) as {
			error: string;
			used: number;
			limit: number;
		};
		expect( json ).toEqual( {
			error: 'Rate limit exceeded',
			used: 100,
			limit: 100,
			// #1107: the month the figure belongs to, so the plugin can store it site-wide.
			credits_month: currentMonthKey(),
		} );
	} );

	it( 'returns 429 once monthly credit allowance is exhausted for a pro_managed-tier site', async () => {
		const env = await makeEnvWithSiteToken( 'pro_managed' );
		await env.USAGE_KV.put(
			`usage:${ TEST_TOKEN }:${ currentMonthKey() }`,
			'500'
		);

		const response = await worker.fetch( makeChatRequest(), env );
		expect( response.status ).toBe( 429 );
		const json = ( await response.json() ) as {
			error: string;
			used: number;
			limit: number;
		};
		expect( json ).toEqual( {
			error: 'Rate limit exceeded',
			used: 500,
			limit: 500,
			credits_month: currentMonthKey(),
		} );
	} );

	it( 'tool-use step is billed on its own real usage like any other successful call', async () => {
		const env = await makeEnvWithSiteToken( 'free' );

		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation( async () => {
				return new Response(
					JSON.stringify( {
						content: [
							{
								type: 'text',
								text: "I'll look that up.",
							},
							{
								type: 'tool_use',
								id: 'toolu_02',
								name: 'get_post_content',
								input: { post_id: 7 },
							},
						],
						usage: { input_tokens: 200, output_tokens: 50 },
					} ),
					{ status: 200 }
				);
			} )
		);

		const body = JSON.stringify( {
			messages: [ { role: 'user', content: 'Get post 7' } ],
			provider: 'claude',
			tools: [ mockTool ],
			feature: 'chat',
		} );

		const response = await worker.fetch( makeChatRequest( body ), env );
		expect( response.status ).toBe( 200 );

		// First call from a fresh balance: delta === ceil(raw) === chatCredits().
		const json = ( await response.json() ) as { credits_charged: number };
		expect( json.credits_charged ).toBe(
			chatCredits( 200, 50, FREE_CLAUDE_WEIGHT )
		);
		expect( await getStoredUsage( env ) ).toBe(
			rawChatCreditUnits( 200, 50, FREE_CLAUDE_WEIGHT )
		);
	} );

	it( 'final chat response: credits_charged in response body matches chatCredits(); KV holds the raw total', async () => {
		const env = await makeEnvWithSiteToken( 'free' );

		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation( async () => {
				return new Response(
					JSON.stringify( {
						content: [ { type: 'text', text: 'Here is the answer.' } ],
						usage: { input_tokens: 500, output_tokens: 500 },
					} ),
					{ status: 200 }
				);
			} )
		);

		const response = await worker.fetch( makeChatRequest(), env );
		expect( response.status ).toBe( 200 );

		// The billed amount is the rounded-up raw figure.
		const json = ( await response.json() ) as { credits_charged: number };
		expect( json.credits_charged ).toBe(
			chatCredits( 500, 500, FREE_CLAUDE_WEIGHT )
		);
		// KV stores the raw (unrounded) total, not the rounded billed amount.
		expect( await getStoredUsage( env ) ).toBe(
			rawChatCreditUnits( 500, 500, FREE_CLAUDE_WEIGHT )
		);
	} );

	it( 'allows a request at used = limit-1, then blocks the next one at used = limit', async () => {
		const env = await makeEnvWithSiteToken( 'free' );
		const usageKey = `usage:${ TEST_TOKEN }:${ currentMonthKey() }`;
		await env.USAGE_KV.put( usageKey, '99' );

		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation( async () => {
				return new Response(
					JSON.stringify( {
						content: [ { type: 'text', text: 'ok' } ],
						// Any call from 99 takes the running total to the limit or past it.
						usage: { input_tokens: 2000, output_tokens: 0 },
					} ),
					{ status: 200 }
				);
			} )
		);

		// used=99 < limit=100: allowed and billed in full, even though it crosses the limit.
		const first = await worker.fetch( makeChatRequest(), env );
		expect( first.status ).toBe( 200 );
		const afterFirst = Number( await env.USAGE_KV.get( usageKey ) );
		expect( afterFirst ).toBe(
			99 + rawChatCreditUnits( 2000, 0, FREE_CLAUDE_WEIGHT )
		);
		expect( afterFirst ).toBeGreaterThanOrEqual( 100 );

		// used is no longer < limit=100: blocked.
		const second = await worker.fetch( makeChatRequest(), env );
		expect( second.status ).toBe( 429 );
	} );

	it( '#1107: success response carries the site-wide credits_used and the credits_month it belongs to', async () => {
		const env = await makeEnvWithSiteToken( 'free' );
		const fractionalSeed = 41.3;
		await env.USAGE_KV.put(
			`usage:${ TEST_TOKEN }:${ currentMonthKey() }`,
			String( fractionalSeed )
		);

		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation( async () => {
				return new Response(
					JSON.stringify( {
						content: [ { type: 'text', text: 'ok' } ],
						usage: { input_tokens: 500, output_tokens: 500 },
					} ),
					{ status: 200 }
				);
			} )
		);

		const response = await worker.fetch( makeChatRequest(), env );
		expect( response.status ).toBe( 200 );
		const json = ( await response.json() ) as {
			credits_charged: number;
			credits_used: number;
			credits_month: string;
		};
		// The post-charge running total, rounded up like every other displayed figure.
		expect( json.credits_used ).toBe(
			Math.ceil(
				fractionalSeed +
					rawChatCreditUnits( 500, 500, FREE_CLAUDE_WEIGHT )
			)
		);
		expect( json.credits_used ).toBe(
			Math.ceil( await getStoredUsage( env ) )
		);
		expect( Number.isInteger( json.credits_used ) ).toBe( true );
		expect( json.credits_month ).toBe( currentMonthKey() );
	} );

	it( '#1107: credits_used counts every site user, not just the caller', async () => {
		const env = await makeEnvWithSiteToken( 'pro_managed' );
		// Another author on the same site has already spent 200 credits this month.
		await env.USAGE_KV.put(
			`usage:${ TEST_TOKEN }:${ currentMonthKey() }`,
			'200'
		);
		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation(
				async () =>
					new Response(
						JSON.stringify( {
							content: [ { type: 'text', text: 'ok' } ],
							usage: { input_tokens: 10, output_tokens: 5 },
						} ),
						{ status: 200 }
					)
			)
		);

		const body = JSON.stringify( {
			messages: [ { role: 'user', content: 'Hello' } ],
			provider: 'claude',
			feature: 'generator',
		} );
		const response = await worker.fetch( makeChatRequest( body ), env );
		expect( response.status ).toBe( 200 );
		const json = ( await response.json() ) as {
			credits_charged: number;
			credits_used: number;
		};
		expect( json.credits_used ).toBe( 200 + json.credits_charged );
	} );
} );

describe( 'chat proxy — prompt-cache billing (#946, #859)', () => {
	function stubUpstream( payload: Record< string, unknown > ) {
		vi.stubGlobal(
			'fetch',
			vi
				.fn()
				.mockImplementation(
					async () =>
						new Response( JSON.stringify( payload ), { status: 200 } )
				)
		);
	}

	function chatBody( provider: 'claude' | 'openai' | 'gemini' ) {
		return JSON.stringify( {
			messages: [ { role: 'user', content: 'Hello' } ],
			provider,
			feature: 'chat',
		} );
	}

	type CacheJson = {
		usage: Record< string, number >;
		credits_charged: number;
	};

	it( 'Claude: cache writes are billed at 1.25× on top of input_tokens', async () => {
		const env = await makeEnvWithSiteToken( 'free' );
		stubUpstream( {
			content: [ { type: 'text', text: 'ok' } ],
			usage: {
				input_tokens: 1000,
				output_tokens: 0,
				cache_creation_input_tokens: 1000,
				cache_read_input_tokens: 0,
			},
		} );

		const response = await worker.fetch( makeChatRequest( chatBody( 'claude' ) ), env );
		expect( response.status ).toBe( 200 );
		const json = ( await response.json() ) as CacheJson;

		// (1000 + 1.25 × 1000) × weight / 2000, against 1000 × weight / 2000 uncached.
		const expectedRaw = ( 2250 * FREE_CLAUDE_WEIGHT ) / 2000;
		const stored = await getStoredUsage( env );
		expect( stored ).toBe( expectedRaw );
		expect( stored ).toBeGreaterThan(
			rawChatCreditUnits( 1000, 0, FREE_CLAUDE_WEIGHT )
		);
		expect( json.credits_charged ).toBe( Math.ceil( expectedRaw ) );
		// Zero cache reads are omitted from the normalised usage.
		expect( json.usage ).toEqual( {
			input_tokens: 1000,
			output_tokens: 0,
			cache_creation_input_tokens: 1000,
		} );
	} );

	it( 'Claude: cache reads are billed at 0.1×', async () => {
		const env = await makeEnvWithSiteToken( 'free' );
		stubUpstream( {
			content: [ { type: 'text', text: 'ok' } ],
			usage: {
				input_tokens: 0,
				output_tokens: 0,
				cache_read_input_tokens: 4000,
			},
		} );

		const response = await worker.fetch( makeChatRequest( chatBody( 'claude' ) ), env );
		const json = ( await response.json() ) as CacheJson;

		// 0.1 × 4000 × weight / 2000
		const expectedRaw = ( 0.1 * 4000 * FREE_CLAUDE_WEIGHT ) / 2000;
		expect( await getStoredUsage( env ) ).toBeCloseTo( expectedRaw, 10 );
		expect( json.credits_charged ).toBe( Math.ceil( expectedRaw ) );
		expect( json.usage.cache_read_input_tokens ).toBe( 4000 );
	} );

	it( 'OpenAI: cached_tokens are split out of prompt_tokens and billed at 0.1×', async () => {
		const env = await makeEnvWithSiteToken( 'free' );
		await enableAllProviders( env );
		stubUpstream( {
			choices: [ { message: { content: 'ok' } } ],
			usage: {
				prompt_tokens: 10000,
				completion_tokens: 0,
				prompt_tokens_details: { cached_tokens: 8000 },
			},
		} );

		const response = await worker.fetch( makeChatRequest( chatBody( 'openai' ) ), env );
		expect( response.status ).toBe( 200 );
		const json = ( await response.json() ) as CacheJson;

		// gpt-6-luna weight 0.1: (2000 + 0.1 × 8000) × 0.1 / 2000 = 0.14,
		// down from 10000 × 0.1 / 2000 = 0.5 when cached tokens were billed in full.
		const stored = await getStoredUsage( env );
		expect( stored ).toBeCloseTo( 0.14, 10 );
		expect( stored ).toBeLessThan( rawChatCreditUnits( 10000, 0, 0.1 ) );
		expect( json.usage ).toEqual( {
			input_tokens: 2000,
			output_tokens: 0,
			cache_read_input_tokens: 8000,
		} );
	} );

	it( 'Gemini: cachedContentTokenCount is split out of promptTokenCount and billed at 0.1×', async () => {
		const env = await makeEnvWithSiteToken( 'free' );
		await enableAllProviders( env );
		stubUpstream( {
			candidates: [ { content: { parts: [ { text: 'ok' } ] } } ],
			usageMetadata: {
				promptTokenCount: 4000,
				candidatesTokenCount: 0,
				cachedContentTokenCount: 2000,
			},
		} );

		const response = await worker.fetch( makeChatRequest( chatBody( 'gemini' ) ), env );
		expect( response.status ).toBe( 200 );
		const json = ( await response.json() ) as CacheJson;

		// gemini-3.1-flash-lite weight 1: (2000 + 0.1 × 2000) / 2000 = 1.1
		expect( await getStoredUsage( env ) ).toBeCloseTo( 1.1, 10 );
		expect( json.credits_charged ).toBe( 2 );
		expect( json.usage ).toEqual( {
			input_tokens: 2000,
			output_tokens: 0,
			cache_read_input_tokens: 2000,
		} );
	} );
} );

// ── Usage metrics (Analytics Engine) ────────────────────────────────────────

describe( 'handleChatProxy usage metrics', () => {
	const SECRET_SYNC = 'SECRET_SYNC_abc123';
	const SECRET_LICENCE = 'LICENCE_xyz789';
	const PROMPT_TEXT = 'PROMPT_TEXT_unique_marker';
	const UPSTREAM_ERR = 'UPSTREAM_ERROR_BODY_marker';

	function makeMetricsEnv( tier: SiteRecord[ 'tier' ] = 'free' ) {
		const points: AnalyticsEngineDataPoint[] = [];
		const env = makeEnv( {
			PLUME_METRICS: {
				writeDataPoint: ( dp: AnalyticsEngineDataPoint ) => {
					points.push( dp );
				},
			} as unknown as AnalyticsEngineDataset,
		} );
		return { env, points, tier };
	}

	async function seedSite(
		env: ReturnType< typeof makeEnv >,
		tier: SiteRecord[ 'tier' ]
	) {
		await env.USAGE_KV.put(
			`site:${ TEST_TOKEN }`,
			JSON.stringify( {
				site_url: 'https://www.Example.com/blog/',
				tier,
				created_at: Date.now(),
				tier_sync_secret: SECRET_SYNC,
				// Not a SiteRecord field: a canary that nothing stored on the record is echoed.
				licence_key: SECRET_LICENCE,
			} )
		);
	}

	function stubOk() {
		vi.stubGlobal(
			'fetch',
			vi.fn().mockResolvedValue(
				new Response(
					JSON.stringify( {
						content: [ { type: 'text', text: 'Hi' } ],
						usage: { input_tokens: 10, output_tokens: 5 },
					} ),
					{ status: 200 }
				)
			)
		);
	}

	const promptBody = JSON.stringify( {
		messages: [ { role: 'user', content: PROMPT_TEXT } ],
		provider: 'claude',
		feature: 'chat',
	} );

	it( 'emits exactly one point on success with the expected fields', async () => {
		const { env, points } = makeMetricsEnv();
		await seedSite( env, 'free' );
		stubOk();

		const res = await worker.fetch( makeChatRequest( promptBody ), env );
		expect( res.status ).toBe( 200 );
		expect( points ).toHaveLength( 1 );
		const dp = points[ 0 ];
		// #1107: the response reports the same post-charge total the metric records
		// (metric.creditsUsedAfter), so the two can never disagree.
		const json = ( await res.json() ) as { credits_used: number };
		expect( json.credits_used ).toBe( dp.doubles?.[ 4 ] );
		expect( dp.indexes ).toEqual( [ 'example.com/blog' ] );
		expect( dp.blobs?.[ 0 ] ).toBe( 'chat' );
		expect( dp.blobs?.[ 1 ] ).toBe( 'chat' );
		expect( dp.blobs?.[ 2 ] ).toBe( 'claude' );
		expect( dp.blobs?.[ 3 ] ).not.toBe( '' );
		expect( dp.blobs?.[ 4 ] ).toBe( 'free' );
		expect( dp.blobs?.[ 5 ] ).toBe( 'ok' );
		expect( dp.doubles?.[ 0 ] ).toBe( 200 );
		expect( dp.doubles?.[ 3 ] ).toBeGreaterThanOrEqual( 1 );
		expect( dp.doubles?.[ 6 ] ).toBe( 10 );
		expect( dp.doubles?.[ 7 ] ).toBe( 5 );
		expect( dp.doubles?.[ 5 ] ).toBe( 100 );
	} );

	it( 'records both the requested and the served provider when substituted', async () => {
		const { env, points } = makeMetricsEnv();
		await seedSite( env, 'free' );
		stubOk();
		vi.spyOn( console, 'log' ).mockImplementation( () => undefined );

		const res = await worker.fetch(
			makeChatRequest(
				JSON.stringify( {
					messages: [ { role: 'user', content: PROMPT_TEXT } ],
					provider: 'openai',
					feature: 'chat',
				} )
			),
			env
		);
		expect( res.status ).toBe( 200 );
		expect( points ).toHaveLength( 1 );
		expect( points[ 0 ].blobs?.[ 2 ] ).toBe( 'claude' );
		expect( points[ 0 ].blobs?.[ 8 ] ).toBe( 'openai' );
	} );

	it( 'carries used and limit on a 429', async () => {
		const { env, points } = makeMetricsEnv();
		await seedSite( env, 'free' );
		await env.USAGE_KV.put(
			`usage:${ TEST_TOKEN }:${ currentMonthKey() }`,
			'100'
		);
		const res = await worker.fetch( makeChatRequest( promptBody ), env );
		expect( res.status ).toBe( 429 );
		expect( points ).toHaveLength( 1 );
		expect( points[ 0 ].blobs?.[ 5 ] ).toBe( 'rate_limited' );
		expect( points[ 0 ].doubles?.[ 4 ] ).toBe( 100 );
		expect( points[ 0 ].doubles?.[ 5 ] ).toBe( 100 );
	} );

	it( 'records an unknown token as unauthorised with empty index1', async () => {
		const { env, points } = makeMetricsEnv();
		await seedSite( env, 'free' );
		const req = new Request( 'https://worker.example.com/v1/chat', {
			method: 'POST',
			headers: {
				Authorization: 'Bearer ' + 'f'.repeat( 64 ),
				'Content-Type': 'application/json',
			},
			body: promptBody,
		} );
		const res = await worker.fetch( req, env );
		expect( res.status ).toBe( 401 );
		expect( points ).toHaveLength( 1 );
		expect( points[ 0 ].indexes ).toEqual( [ '' ] );
		expect( points[ 0 ].blobs?.[ 5 ] ).toBe( 'unauthorised' );
	} );

	it( 'records an absent token as unauthorised with empty index1', async () => {
		const { env, points } = makeMetricsEnv();
		const req = new Request( 'https://worker.example.com/v1/chat', {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: promptBody,
		} );
		const res = await worker.fetch( req, env );
		expect( res.status ).toBe( 401 );
		expect( points ).toHaveLength( 1 );
		expect( points[ 0 ].indexes?.[ 0 ] ).toBe( '' );
		expect( points[ 0 ].blobs?.[ 5 ] ).toBe( 'unauthorised' );
	} );

	it( 'leaks no secret, token, prompt or upstream body in any datapoint', async () => {
		const { env, points } = makeMetricsEnv();
		await seedSite( env, 'free' );

		// success
		stubOk();
		await worker.fetch( makeChatRequest( promptBody ), env );

		// upstream error (body contains prompt and secrets)
		const errorSpy = vi
			.spyOn( console, 'error' )
			.mockImplementation( () => {} );
		vi.stubGlobal(
			'fetch',
			vi.fn().mockResolvedValue(
				new Response(
					JSON.stringify( {
						error: {
							message: `${ UPSTREAM_ERR } ${ PROMPT_TEXT } ${ SECRET_SYNC } ${ SECRET_LICENCE }`,
						},
					} ),
					{ status: 502 }
				)
			)
		);
		const errRes = await worker.fetch( makeChatRequest( promptBody ), env );
		expect( errRes.status ).toBe( 503 );
		expect( await errRes.json() ).toEqual( {
			error: 'This AI model is temporarily unavailable.',
			code: 'provider_unavailable',
		} );
		// Logs carry only the code, status and error name: no upstream body or prompt.
		const logged = JSON.stringify( errorSpy.mock.calls );
		for ( const forbidden of [
			SECRET_SYNC,
			SECRET_LICENCE,
			PROMPT_TEXT,
			UPSTREAM_ERR,
		] ) {
			expect( logged ).not.toContain( forbidden );
		}

		// 429
		await env.USAGE_KV.put(
			`usage:${ TEST_TOKEN }:${ currentMonthKey() }`,
			'100'
		);
		await worker.fetch( makeChatRequest( promptBody ), env );

		// 401 with a valid-looking but absent token
		await worker.fetch(
			new Request( 'https://worker.example.com/v1/chat', {
				method: 'POST',
				headers: {
					Authorization: `Bearer ${ 'a'.repeat( 64 ) }`,
					'Content-Type': 'application/json',
				},
				body: promptBody,
			} ),
			env
		);

		// BYOK
		await seedSite( env, 'pro_byok' );
		await worker.fetch( makeChatRequest( promptBody ), env );

		expect( points.length ).toBe( 5 );
		const dump = JSON.stringify( points );
		for ( const forbidden of [
			SECRET_SYNC,
			SECRET_LICENCE,
			TEST_TOKEN,
			PROMPT_TEXT,
			UPSTREAM_ERR,
		] ) {
			expect( dump ).not.toContain( forbidden );
		}
		expect( points[ 1 ].blobs?.[ 5 ] ).toBe( 'upstream_error' );
		expect( points[ 1 ].blobs?.[ 6 ] ).toBe( 'upstream_502' );
		expect( points[ 4 ].blobs?.[ 5 ] ).toBe( 'byok_blocked' );
	} );

	it( 'statusless upstream failure falls back to a generic 500 tagged internal_error', async () => {
		const { env } = makeMetricsEnv();
		await seedSite( env, 'free' );

		// Unlike an upstream HTTP error (which carries a `status` and maps to the
		// neutral 503 provider_unavailable branch), a thrown error with no `status`
		// — e.g. a network failure or a JSON.parse throw — hits the internal-error
		// fallback. Both catch-block branches are thereby pinned. The
		// `internal_error` code lets the plugin tell this apart from a legacy
		// Worker's code-less 500, which it still maps to provider_unavailable.
		vi.spyOn( console, 'error' ).mockImplementation( () => undefined );
		vi.stubGlobal(
			'fetch',
			vi.fn().mockRejectedValue( new Error( 'boom' ) )
		);

		const res = await worker.fetch( makeChatRequest( promptBody ), env );
		expect( res.status ).toBe( 500 );
		const json = ( await res.json() ) as Record< string, unknown >;
		expect( json ).toEqual( {
			error: 'Internal proxy error',
			code: 'internal_error',
		} );
	} );

	it( 'authenticated 413 emits one point with site key and too_large', async () => {
		const { env, points } = makeMetricsEnv();
		await seedSite( env, 'free' );
		const req = new Request( 'https://worker.example.com/v1/chat', {
			method: 'POST',
			headers: {
				Authorization: `Bearer ${ TEST_TOKEN }`,
				'Content-Type': 'application/json',
				'Content-Length': '99999999',
			},
			body: promptBody,
		} );
		const res = await worker.fetch( req, env );
		expect( res.status ).toBe( 413 );
		expect( points ).toHaveLength( 1 );
		expect( points[ 0 ].indexes ).toEqual( [ 'example.com/blog' ] );
		expect( points[ 0 ].blobs?.[ 4 ] ).toBe( 'free' );
		expect( points[ 0 ].blobs?.[ 5 ] ).toBe( 'too_large' );
		const dump = JSON.stringify( points );
		for ( const f of [ SECRET_SYNC, SECRET_LICENCE, TEST_TOKEN, PROMPT_TEXT ] ) {
			expect( dump ).not.toContain( f );
		}
	} );

	it( 'authenticated invalid-feature 400 emits one point with site key and bad_request', async () => {
		const { env, points } = makeMetricsEnv();
		await seedSite( env, 'free' );
		const body = JSON.stringify( {
			messages: [ { role: 'user', content: PROMPT_TEXT } ],
			provider: 'claude',
			feature: 'unicorn',
		} );
		const res = await worker.fetch( makeChatRequest( body ), env );
		expect( res.status ).toBe( 400 );
		expect( points ).toHaveLength( 1 );
		expect( points[ 0 ].indexes ).toEqual( [ 'example.com/blog' ] );
		expect( points[ 0 ].blobs?.[ 4 ] ).toBe( 'free' );
		expect( points[ 0 ].blobs?.[ 5 ] ).toBe( 'bad_request' );
		const dump = JSON.stringify( points );
		for ( const f of [ SECRET_SYNC, SECRET_LICENCE, TEST_TOKEN, PROMPT_TEXT ] ) {
			expect( dump ).not.toContain( f );
		}
	} );

	it( 'response is identical when writeDataPoint throws', async () => {
		const throwing = makeEnv( {
			PLUME_METRICS: {
				writeDataPoint: () => {
					throw new Error( 'boom' );
				},
			} as unknown as AnalyticsEngineDataset,
		} );
		const plain = makeEnv();
		await seedSite( throwing, 'free' );
		await seedSite( plain, 'free' );
		vi.spyOn( console, 'warn' ).mockImplementation( () => {} );

		stubOk();
		const a = await worker.fetch( makeChatRequest( promptBody ), throwing );
		stubOk();
		const b = await worker.fetch( makeChatRequest( promptBody ), plain );
		expect( a.status ).toBe( b.status );
		expect( await a.json() ).toEqual( await b.json() );
	} );

	it( 'records no point but still bills credits when the site sends X-Plume-No-Stats (#1015)', async () => {
		const { env, points } = makeMetricsEnv();
		await seedSite( env, 'free' );
		stubOk();

		const res = await worker.fetch(
			new Request( 'https://worker.example.com/v1/chat', {
				method: 'POST',
				headers: {
					Authorization: `Bearer ${ TEST_TOKEN }`,
					'Content-Type': 'application/json',
					'X-Plume-No-Stats': '1',
				},
				body: promptBody,
			} ),
			env
		);

		expect( res.status ).toBe( 200 );
		expect( points ).toHaveLength( 0 );
		expect( await getStoredUsage( env ) ).toBeGreaterThan( 0 );
	} );

	describe( 'surface (blob10)', () => {
		const surfaceBody = ( extra: Record< string, unknown > ) =>
			JSON.stringify( {
				messages: [ { role: 'user', content: PROMPT_TEXT } ],
				provider: 'claude',
				feature: 'chat',
				...extra,
			} );

		it( 'records an allow-listed surface', async () => {
			const { env, points } = makeMetricsEnv();
			await seedSite( env, 'free' );
			stubOk();
			const res = await worker.fetch(
				makeChatRequest( surfaceBody( { surface: 'editor_chat' } ) ),
				env
			);
			expect( res.status ).toBe( 200 );
			expect( points ).toHaveLength( 1 );
			expect( points[ 0 ].blobs?.[ 9 ] ).toBe( 'editor_chat' );
		} );

		it( 'records an empty surface for an older plugin that sends none', async () => {
			const { env, points } = makeMetricsEnv();
			await seedSite( env, 'free' );
			stubOk();
			const res = await worker.fetch( makeChatRequest( promptBody ), env );
			expect( res.status ).toBe( 200 );
			expect( points[ 0 ].blobs?.[ 9 ] ).toBe( '' );
		} );

		it.each( [ 'evil', 'Editor_Chat', 42, [ 'editor_chat' ], null ] )(
			'never fails a request for an invalid surface (%j)',
			async ( surface ) => {
				const { env, points } = makeMetricsEnv();
				await seedSite( env, 'free' );
				stubOk();
				const res = await worker.fetch(
					makeChatRequest( surfaceBody( { surface } ) ),
					env
				);
				expect( res.status ).toBe( 200 );
				expect( points[ 0 ].blobs?.[ 9 ] ).toBe( '' );
			}
		);

		it( 'keeps the surface on an invalid-feature 400', async () => {
			const { env, points } = makeMetricsEnv();
			await seedSite( env, 'free' );
			const res = await worker.fetch(
				makeChatRequest(
					surfaceBody( { feature: 'unicorn', surface: 'editor_block' } )
				),
				env
			);
			expect( res.status ).toBe( 400 );
			expect( points[ 0 ].blobs?.[ 5 ] ).toBe( 'bad_request' );
			expect( points[ 0 ].blobs?.[ 9 ] ).toBe( 'editor_block' );
		} );

		it.each( [
			[
				'claude',
				{
					content: [ { type: 'text', text: 'ok' } ],
					usage: { input_tokens: 1, output_tokens: 1 },
				},
			],
			[
				'openai',
				{
					choices: [ { message: { content: 'ok' } } ],
					usage: { prompt_tokens: 1, completion_tokens: 1 },
				},
			],
			[
				'gemini',
				{
					candidates: [ { content: { parts: [ { text: 'ok' } ] } } ],
					usageMetadata: { promptTokenCount: 1, candidatesTokenCount: 1 },
				},
			],
		] )(
			'never forwards the surface to the %s upstream body',
			async ( provider, upstream ) => {
				const { env } = makeMetricsEnv();
				await seedSite( env, 'free' );
				await enableAllProviders( env );
				const sent: string[] = [];
				vi.stubGlobal(
					'fetch',
					vi
						.fn()
						.mockImplementation(
							async ( url: string, init: RequestInit ) => {
								sent.push( `${ url } ${ String( init.body ) }` );
								return new Response( JSON.stringify( upstream ), {
									status: 200,
								} );
							}
						)
				);
				const res = await worker.fetch(
					makeChatRequest(
						surfaceBody( { provider, surface: 'editor_block' } )
					),
					env
				);
				expect( res.status ).toBe( 200 );
				expect( sent ).toHaveLength( 1 );
				expect( sent[ 0 ] ).not.toContain( 'surface' );
				expect( sent[ 0 ] ).not.toContain( 'editor_block' );
			}
		);
	} );
} );

// TEMPORARY(#1020): Claude substitution of disabled providers. On removal:
// delete this block and assert a 400 provider_unavailable for a disabled provider.
describe( 'TEMPORARY(#1020) substitution', () => {
	type Captured = { url: string; body: string };

	function stubClaude(
		captured: Captured[],
		usage: Record< string, number > = { input_tokens: 10, output_tokens: 5 },
		content: unknown[] = [ { type: 'text', text: 'Claude reply' } ]
	) {
		vi.stubGlobal(
			'fetch',
			vi
				.fn()
				.mockImplementation( async ( url: string, init: RequestInit ) => {
					captured.push( { url, body: init.body as string } );
					return new Response( JSON.stringify( { content, usage } ), {
						status: 200,
					} );
				} )
		);
	}

	function silenceLog() {
		return vi.spyOn( console, 'log' ).mockImplementation( () => {} );
	}

	it( 'serves a free OpenAI request with Claude Sonnet and reports the real model', async () => {
		const env = await makeEnvWithSiteToken( 'free' );
		silenceLog();
		const captured: Captured[] = [];
		stubClaude( captured, {
			input_tokens: 1000,
			output_tokens: 0,
			cache_creation_input_tokens: 1000,
		} );

		const response = await worker.fetch(
			makeChatRequest(
				JSON.stringify( {
					messages: [ { role: 'user', content: 'Hello' } ],
					provider: 'openai',
					model: 'gpt-6-sol',
					feature: 'chat',
				} )
			),
			env
		);
		expect( response.status ).toBe( 200 );

		expect( captured ).toHaveLength( 1 );
		expect( captured[ 0 ].url ).toBe( 'https://api.anthropic.com/v1/messages' );
		expect( JSON.parse( captured[ 0 ].body ).model ).toBe(
			'claude-sonnet-5-5'
		);

		const json = ( await response.json() ) as Record< string, unknown >;
		expect( Object.keys( json ).sort() ).toEqual( [
			'content',
			'credits_charged',
			'credits_month',
			'credits_used',
			'model',
			'usage',
		] );
		expect( json.model ).toBe( 'claude-sonnet-5-5' );
		expect( json.content ).toBe( 'Claude reply' );

		// The free Claude weight with Claude's 1.25× cache-write multiplier:
		// (1000 + 1.25 × 1000) × weight / 2000. OpenAI multipliers (write 0) at
		// the gpt-6-luna weight would have given 0.05.
		const expectedRaw = ( 2250 * FREE_CLAUDE_WEIGHT ) / 2000;
		expect( await getStoredUsage( env ) ).toBe( expectedRaw );
		expect( json.credits_charged ).toBe( Math.ceil( expectedRaw ) );
	} );

	it( 'serves a pro_managed Gemini request with Claude Sonnet (the tier default)', async () => {
		const env = await makeEnvWithSiteToken( 'pro_managed' );
		silenceLog();
		const captured: Captured[] = [];
		stubClaude( captured, { input_tokens: 2000, output_tokens: 0 } );

		const response = await worker.fetch(
			makeChatRequest(
				JSON.stringify( {
					messages: [ { role: 'user', content: 'Hello' } ],
					provider: 'gemini',
					model: 'gemini-3.6-flash',
					feature: 'chat',
				} )
			),
			env
		);
		expect( response.status ).toBe( 200 );
		expect( captured[ 0 ].url ).toBe( 'https://api.anthropic.com/v1/messages' );
		expect( JSON.parse( captured[ 0 ].body ).model ).toBe( 'claude-sonnet-5-5' );

		const json = ( await response.json() ) as { model: string };
		expect( json.model ).toBe( 'claude-sonnet-5-5' );
		// Sonnet 5.5 weight 2.1: 2000 × 2.1 / 2000 = 2.1 raw.
		expect( await getStoredUsage( env ) ).toBe( 2.1 );
	} );

	it( 'translates a second-iteration OpenAI-shaped history before it reaches Anthropic', async () => {
		const env = await makeEnvWithSiteToken( 'free' );
		silenceLog();
		const captured: Captured[] = [];
		stubClaude( captured );

		const response = await worker.fetch(
			makeChatRequest(
				JSON.stringify( {
					messages: [
						{ role: 'user', content: 'List my recent posts' },
						{
							role: 'assistant',
							tool_calls: [
								{
									id: 'toolu_01',
									type: 'function',
									function: {
										name: 'get_recent_posts',
										arguments: '[]',
									},
								},
							],
						},
						{
							role: 'tool',
							tool_call_id: 'toolu_01',
							content: '[{"id":7}]',
						},
					],
					system: 'Be brief.',
					tools: [ mockTool ],
					provider: 'openai',
					feature: 'chat',
				} )
			),
			env
		);
		expect( response.status ).toBe( 200 );

		const sent = JSON.parse( captured[ 0 ].body ) as Record< string, unknown >;
		expect( sent.system ).toBe( 'Be brief.' );
		expect( sent.messages ).toEqual( [
			{ role: 'user', content: 'List my recent posts' },
			{
				role: 'assistant',
				content: [
					{
						type: 'tool_use',
						id: 'toolu_01',
						name: 'get_recent_posts',
						input: {},
					},
				],
			},
			{
				role: 'user',
				content: [
					{
						type: 'tool_result',
						tool_use_id: 'toolu_01',
						content: '[{"id":7}]',
					},
				],
			},
		] );
		expect( ( sent.tools as unknown[] ).length ).toBe( 1 );
	} );

	it( 'translates a second-iteration Gemini-shaped history before it reaches Anthropic', async () => {
		const env = await makeEnvWithSiteToken( 'free' );
		silenceLog();
		const captured: Captured[] = [];
		stubClaude( captured );

		const response = await worker.fetch(
			makeChatRequest(
				JSON.stringify( {
					messages: [
						{ role: 'user', content: 'List my recent posts' },
						{
							role: 'model',
							parts: [
								{
									functionCall: {
										id: 'toolu_01',
										name: 'get_recent_posts',
										args: [],
									},
									thoughtSignature: 'sig',
								},
							],
						},
						{
							role: 'user',
							parts: [
								{
									functionResponse: {
										id: 'toolu_01',
										name: 'get_recent_posts',
										response: { posts: [ 7 ] },
									},
								},
							],
						},
					],
					provider: 'gemini',
					feature: 'chat',
				} )
			),
			env
		);
		expect( response.status ).toBe( 200 );

		const sent = JSON.parse( captured[ 0 ].body ) as Record< string, unknown >;
		expect( sent.messages ).toEqual( [
			{ role: 'user', content: 'List my recent posts' },
			{
				role: 'assistant',
				content: [
					{
						type: 'tool_use',
						id: 'toolu_01',
						name: 'get_recent_posts',
						input: {},
					},
				],
			},
			{
				role: 'user',
				content: [
					{
						type: 'tool_result',
						tool_use_id: 'toolu_01',
						content: '{"posts":[7]}',
					},
				],
			},
		] );
	} );

	it( 'relays Claude tool calls to an old plugin on the OpenAI path', async () => {
		const env = await makeEnvWithSiteToken( 'free' );
		silenceLog();
		const captured: Captured[] = [];
		stubClaude( captured, { input_tokens: 10, output_tokens: 5 }, [
			{
				type: 'tool_use',
				id: 'toolu_09',
				name: 'get_recent_posts',
				input: {},
			},
		] );

		const response = await worker.fetch(
			makeChatRequest(
				JSON.stringify( {
					messages: [ { role: 'user', content: 'List posts' } ],
					tools: [ mockTool ],
					provider: 'openai',
					feature: 'chat',
				} )
			),
			env
		);
		const json = ( await response.json() ) as {
			tool_calls: Array< { id: string; name: string } >;
		};
		expect( json.tool_calls ).toEqual( [
			{ id: 'toolu_09', name: 'get_recent_posts', arguments: {} },
		] );
	} );

	it.each( [
		[ 'generator', GENERATOR_CREDITS ],
		[ 'seo', SEO_CREDITS ],
	] as const )(
		'%s with provider openai is served by Claude and billed the flat amount (%i)',
		async ( feature, expectedCredits ) => {
			const env = await makeEnvWithSiteToken( 'pro_managed' );
			silenceLog();
			const captured: Captured[] = [];
			stubClaude( captured, { input_tokens: 9999, output_tokens: 9999 } );

			const response = await worker.fetch(
				makeChatRequest(
					JSON.stringify( {
						messages: [ { role: 'user', content: 'Write a post' } ],
						provider: 'openai',
						feature,
					} )
				),
				env
			);
			expect( response.status ).toBe( 200 );
			expect( captured[ 0 ].url ).toBe(
				'https://api.anthropic.com/v1/messages'
			);
			expect( await getStoredUsage( env ) ).toBe( expectedCredits );
		}
	);

	it( 'logs provider_substituted without any message content', async () => {
		const env = await makeEnvWithSiteToken( 'free' );
		const log = silenceLog();
		stubClaude( [] );

		await worker.fetch(
			makeChatRequest(
				JSON.stringify( {
					messages: [ { role: 'user', content: 'SECRET-PROMPT' } ],
					system: 'SECRET-SYSTEM',
					provider: 'openai',
					feature: 'chat',
				} )
			),
			env
		);

		expect( log ).toHaveBeenCalledTimes( 1 );
		expect( log ).toHaveBeenCalledWith( 'provider_substituted', {
			requested: 'openai',
			served: 'claude',
			model: 'claude-sonnet-5-5',
			feature: 'chat',
		} );
		expect( JSON.stringify( log.mock.calls ) ).not.toMatch( /SECRET|deadbeef/ );
	} );
} );

describe( 'native provider routing (permanent, #1020)', () => {
	it( 'routes OpenAI natively again once KV enables it (re-enable regression)', async () => {
		const env = await makeEnvWithSiteToken( 'free' );
		await env.USAGE_KV.put(
			'config:models',
			JSON.stringify( { enabled_providers: [ 'claude', 'openai' ] } )
		);
		const log = vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		let capturedUrl = '';
		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation( async ( url: string ) => {
				capturedUrl = url;
				return new Response(
					JSON.stringify( {
						choices: [ { message: { content: 'ok' } } ],
						usage: { prompt_tokens: 5, completion_tokens: 2 },
					} ),
					{ status: 200 }
				);
			} )
		);

		const response = await worker.fetch(
			makeChatRequest(
				JSON.stringify( {
					messages: [ { role: 'user', content: 'Hello' } ],
					provider: 'openai',
					feature: 'chat',
				} )
			),
			env
		);
		expect( response.status ).toBe( 200 );
		expect( capturedUrl ).toBe( 'https://api.openai.com/v1/chat/completions' );
		expect( ( ( await response.json() ) as { model: string } ).model ).toBe(
			'gpt-6-luna'
		);
		expect( log ).not.toHaveBeenCalled();
	} );

	it( 'sends a byte-identical upstream body for provider claude', async () => {
		const env = await makeEnvWithSiteToken( 'pro_managed' );
		const log = vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		let sentBody = '';
		vi.stubGlobal(
			'fetch',
			vi
				.fn()
				.mockImplementation( async ( _url: string, init: RequestInit ) => {
					sentBody = init.body as string;
					return new Response(
						JSON.stringify( {
							content: [ { type: 'text', text: 'ok' } ],
							usage: { input_tokens: 1, output_tokens: 1 },
						} ),
						{ status: 200 }
					);
				} )
		);

		// Claude-shaped history the translator would otherwise rewrite: a
		// single cached text block, an empty text block, consecutive user turns
		// and a short system string.
		const messages = [
			{
				role: 'user',
				content: [
					{
						type: 'text',
						text: 'Hello',
						cache_control: { type: 'ephemeral' },
					},
				],
			},
			{ role: 'user', content: [ { type: 'text', text: '' } ] },
			{ role: 'assistant', content: 'Hi' },
			{ role: 'user', content: 'Again' },
		];
		const system = [ { type: 'text', text: 'Sys' } ];

		const response = await worker.fetch(
			makeChatRequest(
				JSON.stringify( {
					messages,
					system,
					tools: [ mockTool ],
					provider: 'claude',
					model: 'claude-opus-4-6',
					max_tokens: 123,
					feature: 'chat',
				} )
			),
			env
		);
		expect( response.status ).toBe( 200 );

		expect( sentBody ).toBe(
			JSON.stringify( {
				model: 'claude-opus-4-6',
				max_tokens: 123,
				messages,
				system,
				tools: [
					{
						name: mockTool.name,
						description: mockTool.description,
						// The tool is sent in its strict form, nothing else changes.
						input_schema: {
							type: 'object',
							required: [ 'post_id' ],
							properties: { post_id: { type: 'integer' } },
							additionalProperties: false,
						},
						strict: true,
						cache_control: { type: 'ephemeral' },
					},
				],
			} )
		);
		expect( log ).not.toHaveBeenCalled();
	} );
} );

// Free plan chat is answered by Sonnet 5.5 or, when asked for, Haiku 5.5; Haiku
// 5.5 is also the SEO default on both managed plans. Literal model ids here are deliberate: they pin the routing
// outcome, while the weight helper keeps the pure billing tests model-agnostic.
describe( 'free plan model routing end to end', () => {
	const HAIKU = 'claude-haiku-4-5-20251001';
	const HAIKU_5_5 = 'claude-haiku-5-5';
	const SONNET_4_6 = 'claude-sonnet-4-6';
	const SONNET_5_5 = 'claude-sonnet-5-5';
	// Chat answers on Sonnet 5.5 by default.
	const SONNET = SONNET_5_5;

	/**
	 * Run one request through the Worker with a stubbed upstream.
	 *
	 * @param {SiteRecord['tier']} tier     Site tier.
	 * @param {string}             feature  Request feature.
	 * @param {string}             [model]  Model named by the caller, if any.
	 * @param {number}             tokens   Input tokens reported upstream (output is 0).
	 * @return {Promise<object>} The upstream model, the charged credits and the stored usage.
	 */
	async function run(
		tier: SiteRecord[ 'tier' ],
		feature: string,
		model: string | undefined,
		tokens = 2000
	) {
		const env = await makeEnvWithSiteToken( tier );
		let upstreamModel: unknown;
		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation( async ( _url: string, init: RequestInit ) => {
				upstreamModel = JSON.parse( init.body as string ).model;
				return new Response(
					JSON.stringify( {
						content: [ { type: 'text', text: 'response' } ],
						usage: { input_tokens: tokens, output_tokens: 0 },
					} ),
					{ status: 200 }
				);
			} )
		);
		const body = JSON.stringify( {
			messages: [ { role: 'user', content: 'Hello' } ],
			provider: 'claude',
			feature,
			...( model ? { model } : {} ),
		} );
		const response = await worker.fetch( makeChatRequest( body ), env );
		expect( response.status ).toBe( 200 );
		const json = ( await response.json() ) as {
			credits_charged: number;
			model?: string;
		};
		return {
			upstreamModel,
			charged: json.credits_charged,
			stored: await getStoredUsage( env ),
		};
	}

	it.each( [ 'free', 'pro_managed' ] as const )(
		'%s: seo with no model is answered by Haiku 5.5 and charged exactly the flat credit',
		async ( tier ) => {
			const result = await run( tier, 'seo', undefined );
			expect( result.upstreamModel ).toBe( HAIKU_5_5 );
			expect( result.charged ).toBe( SEO_CREDITS );
			expect( result.charged ).toBe( 1 );
			expect( result.stored ).toBe( SEO_CREDITS );
		}
	);

	it( 'free: generator naming Sonnet 4.6 is answered by Sonnet 5.5 and charged the flat generator credits', async () => {
		const result = await run( 'free', 'generator', SONNET_4_6 );
		expect( result.upstreamModel ).toBe( SONNET_5_5 );
		expect( result.charged ).toBe( GENERATOR_CREDITS );
		expect( result.charged ).toBe( 10 );
	} );

	it( 'free: chat with no model is answered by Sonnet', async () => {
		const result = await run( 'free', 'chat', undefined );
		expect( result.upstreamModel ).toBe( SONNET );
	} );

	it( 'free: chat naming Haiku 4.5 is served Sonnet 5.5 at its weight (2,000 tokens is 2.1 credits, billed as 3)', async () => {
		const result = await run( 'free', 'chat', HAIKU );
		expect( result.upstreamModel ).toBe( SONNET_5_5 );
		expect( FREE_CLAUDE_WEIGHT ).toBe( 2.1 );
		expect( result.charged ).toBe( 3 );
		expect( result.stored ).toBe( rawChatCreditUnits( 2000, 0, 2.1 ) );
		expect( result.stored ).toBe( 2.1 );
	} );

	it( 'free: chat naming Haiku 5.5 is served Haiku 5.5 at weight 0.1 (20,000 tokens is 1 credit)', async () => {
		const result = await run( 'free', 'chat', HAIKU_5_5, 20_000 );
		expect( result.upstreamModel ).toBe( HAIKU_5_5 );
		expect( result.stored ).toBe( rawChatCreditUnits( 20_000, 0, 0.1 ) );
		expect( result.stored ).toBe( 1 );
		expect( result.charged ).toBe( 1 );
		// Billed per token like any chat call, not as the flat SEO credit.
		const small = await run( 'free', 'chat', HAIKU_5_5, 2000 );
		expect( small.stored ).toBeCloseTo( 0.1 );
		expect( small.charged ).toBe( 1 );
	} );

	it( 'free: chat naming Haiku 5.5 sends thinking disabled and no output_config', async () => {
		const sent: Array< Record< string, unknown > > = [];
		const env = await makeEnvWithSiteToken( 'free' );
		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation( async ( _url: string, init: RequestInit ) => {
				sent.push( JSON.parse( init.body as string ) );
				return new Response(
					JSON.stringify( {
						content: [ { type: 'text', text: 'response' } ],
						usage: { input_tokens: 2000, output_tokens: 0 },
					} ),
					{ status: 200 }
				);
			} )
		);
		const response = await worker.fetch(
			makeChatRequest(
				JSON.stringify( {
					messages: [ { role: 'user', content: 'Hello' } ],
					provider: 'claude',
					feature: 'chat',
					model: HAIKU_5_5,
				} )
			),
			env
		);
		expect( response.status ).toBe( 200 );
		expect( sent ).toHaveLength( 1 );
		expect( sent[ 0 ].model ).toBe( HAIKU_5_5 );
		expect( sent[ 0 ].thinking ).toEqual( { type: 'disabled' } );
		expect( sent[ 0 ] ).not.toHaveProperty( 'output_config' );
	} );

	it( 'free: chat naming Sonnet 4.6 is answered by Sonnet 5.5, not 4.6', async () => {
		const result = await run( 'free', 'chat', SONNET_4_6 );
		expect( result.upstreamModel ).toBe( SONNET_5_5 );
		expect( result.stored ).toBe( 2.1 );
	} );

	it( 'free: chat naming Opus is answered by Sonnet 5.5', async () => {
		const result = await run( 'free', 'chat', 'claude-opus-4-6' );
		expect( result.upstreamModel ).toBe( SONNET_5_5 );
		expect( result.stored ).toBe( 2.1 );
	} );

	it( 'pro_managed: chat with no model is answered by Sonnet 5.5 at weight 2.1', async () => {
		const result = await run( 'pro_managed', 'chat', undefined );
		expect( result.upstreamModel ).toBe( SONNET_5_5 );
		expect( result.stored ).toBe( 2.1 );
		expect( result.charged ).toBe( 3 );
	} );

	it( 'pro_managed: chat naming Haiku 5.5 is served Haiku 5.5 at weight 0.1', async () => {
		const result = await run( 'pro_managed', 'chat', HAIKU_5_5, 20_000 );
		expect( result.upstreamModel ).toBe( HAIKU_5_5 );
		expect( result.stored ).toBe( 1 );
		expect( result.charged ).toBe( 1 );
	} );

	it( 'pro_managed: chat naming Sonnet 4.6 is still served Sonnet 4.6 at weight 3 (2,000 tokens charges 3)', async () => {
		const result = await run( 'pro_managed', 'chat', SONNET_4_6 );
		expect( result.upstreamModel ).toBe( SONNET_4_6 );
		expect( result.stored ).toBe( rawChatCreditUnits( 2000, 0, 3 ) );
		expect( result.charged ).toBe( 3 );
	} );

	it( 'pro_managed: chat naming Haiku is served Haiku at weight 1 (2,000 tokens charges 1)', async () => {
		const result = await run( 'pro_managed', 'chat', HAIKU );
		expect( result.upstreamModel ).toBe( HAIKU );
		expect( result.charged ).toBe( 1 );
	} );
} );

// Claude Haiku 5.5 thinks unless told not to, and Haiku 4.5 (which it replaces
// for SEO) never did. SEO is capped at 512 tokens, so thinking would eat the
// answer and be billed as output. A refusal is a normal 200 reply from the
// newer model's safeguards, so SEO retries it once on Haiku 4.5.
describe( 'Claude Haiku 5.5 on the SEO route', () => {
	const HAIKU = 'claude-haiku-4-5-20251001';
	const HAIKU_5_5 = 'claude-haiku-5-5';
	const SONNET_4_6 = 'claude-sonnet-4-6';
	const SONNET_5_5 = 'claude-sonnet-5-5';
	const OPUS = 'claude-opus-4-6';

	const ok = ( text: string ) =>
		new Response(
			JSON.stringify( {
				content: [ { type: 'text', text } ],
				usage: { input_tokens: 100, output_tokens: 10 },
			} ),
			{ status: 200 }
		);
	const refused = () =>
		new Response(
			JSON.stringify( {
				content: [],
				stop_reason: 'refusal',
				stop_details: {
					type: 'refusal',
					category: 'cyber',
					explanation: 'secret explanation',
				},
				usage: { input_tokens: 100, output_tokens: 0 },
			} ),
			{ status: 200 }
		);

	/**
	 * Run one request and return every body the Worker sent upstream.
	 *
	 * @param {string}                   feature   Request feature.
	 * @param {Array<() => Response>}    replies   Upstream replies, in call order.
	 * @param {string}                   [model]   Model the caller named.
	 * @param {SiteRecord['tier']}       [tier]    Site tier.
	 * @return {Promise<object>} The bodies sent, the HTTP status and the JSON reply.
	 */
	async function run(
		feature: string,
		replies: Array< () => Response >,
		model?: string,
		tier: SiteRecord[ 'tier' ] = 'free'
	) {
		const env = await makeEnvWithSiteToken( tier );
		const sent: Array< Record< string, unknown > > = [];
		vi.stubGlobal(
			'fetch',
			vi.fn().mockImplementation( async ( _url: string, init: RequestInit ) => {
				sent.push( JSON.parse( init.body as string ) );
				const reply = replies[ Math.min( sent.length, replies.length ) - 1 ];
				return reply();
			} )
		);
		const response = await worker.fetch(
			makeChatRequest(
				JSON.stringify( {
					messages: [ { role: 'user', content: 'Hello' } ],
					provider: 'claude',
					feature,
					...( model ? { model } : {} ),
				} )
			),
			env
		);
		return {
			sent,
			status: response.status,
			json: ( await response.json() ) as Record< string, unknown >,
		};
	}

	it( 'turns thinking off for SEO, as Haiku 4.5 always ran', async () => {
		const { sent } = await run( 'seo', [ () => ok( 'meta' ) ] );
		expect( sent ).toHaveLength( 1 );
		expect( sent[ 0 ].model ).toBe( HAIKU_5_5 );
		expect( sent[ 0 ].thinking ).toEqual( { type: 'disabled' } );
	} );

	it( 'sends no thinking or effort setting to the other models chat offers', async () => {
		// Pro Managed may still choose Sonnet 4.6, Haiku 4.5 or Opus 4.6 in chat,
		// and each is served as asked, with neither field only Sonnet 5.5 takes.
		for ( const model of [ SONNET_4_6, HAIKU, OPUS ] ) {
			const result = await run( 'chat', [ () => ok( 'hi' ) ], model, 'pro_managed' );
			expect( result.sent[ 0 ].model ).toBe( model );
			expect( result.sent[ 0 ] ).not.toHaveProperty( 'thinking' );
			expect( result.sent[ 0 ] ).not.toHaveProperty( 'output_config' );
		}
	} );

	it( 'asks for brief thinking at medium effort from the default chat model, Sonnet 5.5', async () => {
		for ( const tier of [ 'free', 'pro_managed' ] as const ) {
			const result = await run( 'chat', [ () => ok( 'hi' ) ], undefined, tier );
			expect( result.sent[ 0 ].model ).toBe( SONNET_5_5 );
			expect( result.sent[ 0 ].thinking ).toEqual( { type: 'between_tools' } );
			expect( result.sent[ 0 ].output_config ).toEqual( { effort: 'medium' } );
		}
	} );

	it( 'serves a free request for Sonnet 4.6 on Sonnet 5.5, so it carries the thinking setting too', async () => {
		const result = await run( 'chat', [ () => ok( 'hi' ) ], SONNET_4_6 );
		expect( result.sent[ 0 ].model ).toBe( SONNET_5_5 );
		expect( result.sent[ 0 ].thinking ).toEqual( { type: 'between_tools' } );
		expect( result.sent[ 0 ].output_config ).toEqual( { effort: 'medium' } );
	} );

	it( 'sends no temperature, prefill or tool choice field, which Haiku 5.5 rejects or ignores', async () => {
		const { sent } = await run( 'seo', [ () => ok( 'meta' ) ] );
		for ( const key of [ 'temperature', 'top_p', 'top_k', 'tool_choice' ] ) {
			expect( sent[ 0 ] ).not.toHaveProperty( key );
		}
		const messages = sent[ 0 ].messages as Array< { role: string } >;
		expect( messages[ messages.length - 1 ].role ).toBe( 'user' );
	} );

	it( 'retries a refusal once on Haiku 4.5 and charges the flat credit once', async () => {
		const { sent, status, json } = await run( 'seo', [
			refused,
			() => ok( 'a meta description' ),
		] );
		expect( status ).toBe( 200 );
		expect( sent.map( ( b ) => b.model ) ).toEqual( [ HAIKU_5_5, HAIKU ] );
		expect( sent[ 1 ] ).not.toHaveProperty( 'thinking' );
		expect( json.content ).toBe( 'a meta description' );
		expect( json.credits_charged ).toBe( 1 );
	} );

	it( 'does not loop when the fallback refuses too, and charges nothing for the empty reply', async () => {
		vi.spyOn( console, 'warn' ).mockImplementation( () => {} );
		const { sent, status, json } = await run( 'seo', [ refused, refused ] );
		// Two refusals leave no text, which is an empty answer, not a billed one.
		expect( status ).toBe( 502 );
		expect( sent ).toHaveLength( 2 );
		expect( json.code ).toBe( 'empty_answer' );
		expect( json ).not.toHaveProperty( 'credits_charged' );
	} );

	it( 'does not retry a refusal on a model with no fallback', async () => {
		for ( const model of [ HAIKU, SONNET_4_6, OPUS ] ) {
			const { sent } = await run( 'chat', [ refused ], model, 'pro_managed' );
			expect( sent ).toHaveLength( 1 );
			expect( sent[ 0 ].model ).toBe( model );
		}
	} );

	it( 'retries a refusal from chat on Sonnet 5.5 once on Sonnet 4.6, without the fields only 5.5 takes', async () => {
		const { sent, status } = await run( 'chat', [ refused, () => ok( 'hi' ) ] );
		expect( status ).toBe( 200 );
		expect( sent.map( ( b ) => b.model ) ).toEqual( [ SONNET_5_5, SONNET_4_6 ] );
		expect( sent[ 1 ] ).not.toHaveProperty( 'thinking' );
		expect( sent[ 1 ] ).not.toHaveProperty( 'output_config' );
	} );

	it( 'logs the refusal category and nothing about the request or reply', async () => {
		const log = vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		await run( 'seo', [ refused, () => ok( 'x' ) ] );
		const call = log.mock.calls.find( ( c ) => c[ 0 ] === 'claude_refusal_fallback' );
		expect( call?.[ 1 ] ).toEqual( {
			from: HAIKU_5_5,
			to: HAIKU,
			category: 'cyber',
		} );
		expect( JSON.stringify( log.mock.calls ) ).not.toContain( 'secret explanation' );
		log.mockRestore();
	} );
} );

// A generator or SEO call whose answer has no text is a failed call: no credits
// are charged and the Worker records why. The empty cases fail on the code
// before this change (it answered 200 and billed the flat fee). The cases marked
// "regression guard" pass before and after: they pin what must stay billed.
describe( 'an answer with no text is not billed', () => {
	const PROMPT = 'PROMPT_marker_for_empty_answer';

	function claudeJson( content: unknown[], stopReason: string | undefined, output = 4096 ) {
		return new Response(
			JSON.stringify( {
				content,
				...( stopReason ? { stop_reason: stopReason } : {} ),
				usage: { input_tokens: 120, output_tokens: output },
			} ),
			{ status: 200 }
		);
	}

	async function runFeature(
		feature: string,
		reply: () => Response,
		prior = 3
	) {
		const points: AnalyticsEngineDataPoint[] = [];
		const env = makeEnv( {
			PLUME_METRICS: {
				writeDataPoint: ( dp: AnalyticsEngineDataPoint ) => {
					points.push( dp );
				},
			} as unknown as AnalyticsEngineDataset,
		} );
		await env.USAGE_KV.put(
			`site:${ TEST_TOKEN }`,
			JSON.stringify( {
				site_url: 'https://example.com',
				tier: 'free',
				created_at: Date.now(),
			} )
		);
		await env.USAGE_KV.put(
			`usage:${ TEST_TOKEN }:${ currentMonthKey() }`,
			String( prior )
		);
		vi.stubGlobal( 'fetch', vi.fn().mockImplementation( async () => reply() ) );
		const response = await worker.fetch(
			makeChatRequest(
				JSON.stringify( {
					messages: [ { role: 'user', content: PROMPT } ],
					provider: 'claude',
					feature,
				} )
			),
			env
		);
		return {
			env,
			points,
			status: response.status,
			json: ( await response.json() ) as Record< string, unknown >,
		};
	}

	it( 'generator: 502 empty_answer, total unchanged, one row naming the cause', async () => {
		const warn = vi.spyOn( console, 'warn' ).mockImplementation( () => {} );
		const { env, points, status, json } = await runFeature( 'generator', () =>
			claudeJson( [ { type: 'text', text: '' } ], 'max_tokens' )
		);
		expect( status ).toBe( 502 );
		expect( json.code ).toBe( 'empty_answer' );
		expect( json ).not.toHaveProperty( 'credits_charged' );
		expect( json ).not.toHaveProperty( 'content' );
		expect( await getStoredUsage( env ) ).toBe( 3 );

		expect( points ).toHaveLength( 1 );
		const dp = points[ 0 ];
		expect( dp.doubles?.[ DOUBLE.HTTP_STATUS ] ).toBe( 502 );
		expect( dp.blobs?.[ BLOB.OUTCOME ] ).toBe( 'empty_answer' );
		expect( dp.blobs?.[ BLOB.ERROR_CODE ] ).toBe( 'empty_answer' );
		expect( dp.blobs?.[ BLOB.UPSTREAM_ERROR_TYPE ] ).toBe( 'max_tokens' );
		expect( dp.blobs?.[ BLOB.FEATURE ] ).toBe( 'generator' );
		expect( dp.doubles?.[ DOUBLE.CREDITS_CHARGED ] ).toBe( 0 );
		expect( dp.doubles?.[ DOUBLE.OUTPUT_TOKENS ] ).toBe( 4096 );

		// One structured warning, with identifiers and counts only.
		const call = warn.mock.calls.find( ( c ) => c[ 0 ] === 'empty_answer' );
		expect( call?.[ 1 ] ).toMatchObject( {
			feature: 'generator',
			stop_reason: 'max_tokens',
			output_tokens: 4096,
			input_tokens: 120,
		} );
		expect( JSON.stringify( warn.mock.calls ) ).not.toContain( PROMPT );
	} );

	it( 'generator: a whitespace-only answer is empty too', async () => {
		const { env, status, json } = await runFeature( 'generator', () =>
			claudeJson( [ { type: 'text', text: ' \n\t ' } ], 'end_turn', 5 )
		);
		expect( status ).toBe( 502 );
		expect( json.code ).toBe( 'empty_answer' );
		expect( await getStoredUsage( env ) ).toBe( 3 );
	} );

	it( 'generator: a reply with no content blocks at all is empty', async () => {
		const { env, status, json } = await runFeature( 'generator', () =>
			claudeJson( [], undefined, 0 )
		);
		expect( status ).toBe( 502 );
		expect( json.code ).toBe( 'empty_answer' );
		expect( await getStoredUsage( env ) ).toBe( 3 );
	} );

	it( 'seo: the same, 502 and the total unchanged', async () => {
		const { env, points, status, json } = await runFeature( 'seo', () =>
			claudeJson( [ { type: 'text', text: '' } ], 'max_tokens', 512 )
		);
		expect( status ).toBe( 502 );
		expect( json.code ).toBe( 'empty_answer' );
		expect( await getStoredUsage( env ) ).toBe( 3 );
		expect( points[ 0 ].blobs?.[ BLOB.OUTCOME ] ).toBe( 'empty_answer' );
		expect( points[ 0 ].doubles?.[ DOUBLE.CREDITS_CHARGED ] ).toBe( 0 );
	} );

	it( 'regression guard: a generator answer with text is still billed the flat fee', async () => {
		const { env, status, json } = await runFeature( 'generator', () =>
			claudeJson( [ { type: 'text', text: 'A post.' } ], 'end_turn', 800 ),
			0
		);
		expect( status ).toBe( 200 );
		expect( json.content ).toBe( 'A post.' );
		expect( json.credits_charged ).toBe( GENERATOR_CREDITS );
		expect( await getStoredUsage( env ) ).toBe( GENERATOR_CREDITS );
	} );

	it( 'regression guard: a chat turn with empty text and a tool call is still billed', async () => {
		const { env, status, json } = await runFeature(
			'chat',
			() =>
				claudeJson(
					[ { type: 'tool_use', id: 't1', name: 'get_post_content', input: {} } ],
					'tool_use',
					50
				),
			0
		);
		expect( status ).toBe( 200 );
		expect( json.content ).toBe( '' );
		expect( json.tool_calls ).toHaveLength( 1 );
		expect( await getStoredUsage( env ) ).toBeGreaterThan( 0 );
	} );

	it( 'regression guard: chat with empty text and no tool call is left as it was (billed)', async () => {
		const { env, status } = await runFeature(
			'chat',
			() => claudeJson( [ { type: 'text', text: '' } ], 'end_turn', 50 ),
			0
		);
		expect( status ).toBe( 200 );
		expect( await getStoredUsage( env ) ).toBeGreaterThan( 0 );
	} );
} );
