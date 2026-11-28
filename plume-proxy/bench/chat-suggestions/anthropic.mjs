// @ts-check
/**
 * Clients for the harness. `createAnthropicClient` talks to api.anthropic.com
 * (count/live modes only); `createMockClient` never touches the network and
 * replays each prompt's `mock_flow` from prompts.json.
 */

import { postContent } from './loop.mjs';
import { toCountTokensBody } from './body.mjs';
import { toolOffersSuggestions } from './variant.mjs';

export const ANTHROPIC_URL = 'https://api.anthropic.com';
export const ANTHROPIC_VERSION = '2023-06-01';
export const ERROR_BODY_CHARS = 300;
const RETRY_DELAYS_MS = [ 2000, 8000 ];
const RETRY_STATUSES = new Set( [ 429, 500, 502, 503, 504, 529 ] );

/**
 * Remove every occurrence of a secret from a string.
 *
 * @param {string}             text   Text that may contain the secret.
 * @param {string | undefined} secret Value to hide.
 * @return {string} Redacted text.
 */
export function redact( text, secret ) {
	return secret ? text.split( secret ).join( '[redacted]' ) : text;
}

/**
 * @typedef {import('./loop.mjs').MessagesResult} MessagesResult
 * @typedef {{
 *   mock: boolean,
 *   messages: (body: Record<string, unknown>) => Promise<MessagesResult>,
 *   countTokens: (body: Record<string, unknown>) => Promise<number>,
 * }} BenchClient
 */

/**
 * Real Anthropic client. The key is only ever placed in the request header; error
 * messages are redacted and truncated.
 *
 * @param {{ apiKey: string, fetchImpl?: typeof fetch, sleep?: (ms: number) => Promise<void>,
 *   now?: () => number }} options Options.
 * @return {BenchClient} Client.
 */
export function createAnthropicClient( { apiKey, fetchImpl = fetch, sleep, now = Date.now } ) {
	if ( ! apiKey ) {
		throw new Error( 'CLAUDE_API_KEY is not set.' );
	}
	const wait = sleep ?? ( ( ms ) => new Promise( ( resolve ) => setTimeout( resolve, ms ) ) );

	/**
	 * @param {string}                  path Endpoint path.
	 * @param {Record<string, unknown>} body JSON body.
	 * @return {Promise<{ json: any, latency: number }>} Parsed response.
	 */
	async function post( path, body ) {
		for ( let attempt = 0; ; attempt++ ) {
			const started = now();
			/** @type {Response} */
			let response;
			try {
				response = await fetchImpl( `${ ANTHROPIC_URL }${ path }`, {
					method: 'POST',
					headers: {
						'x-api-key': apiKey,
						'anthropic-version': ANTHROPIC_VERSION,
						'content-type': 'application/json',
					},
					body: JSON.stringify( body ),
				} );
			} catch ( err ) {
				const message = err instanceof Error ? err.message : String( err );
				throw new Error( `Anthropic ${ path } request failed: ${ redact( message, apiKey ).slice( 0, ERROR_BODY_CHARS ) }` );
			}
			const text = await response.text();
			if ( response.ok ) {
				return { json: JSON.parse( text ), latency: now() - started };
			}
			if ( RETRY_STATUSES.has( response.status ) && attempt < RETRY_DELAYS_MS.length ) {
				await wait( RETRY_DELAYS_MS[ attempt ] );
				continue;
			}
			throw new Error(
				`Anthropic ${ path } returned ${ response.status }: ${ redact( text, apiKey ).slice( 0, ERROR_BODY_CHARS ) }`
			);
		}
	}

	return {
		mock: false,
		async messages( body ) {
			const { json, latency } = await post( '/v1/messages', body );
			return {
				content: json.content ?? [],
				usage: json.usage ?? { input_tokens: 0, output_tokens: 0 },
				stop_reason: json.stop_reason ?? '',
				model: json.model,
				latency_ms: latency,
			};
		},
		async countTokens( body ) {
			const { json } = await post( '/v1/messages/count_tokens', toCountTokensBody( body ) );
			return Number( json.input_tokens );
		},
	};
}

/** Suggestions the mock emits when a prompt names none. */
export const DEFAULT_MOCK_SUGGESTIONS = Object.freeze( [
	'Write SEO fields for this post',
	'Suggest three related post ideas',
	'Draft a short introduction',
] );

/**
 * Synthetic token count: roughly four characters per token.
 *
 * @param {unknown} value Anything JSON-serialisable.
 * @return {number} Tokens.
 */
export function mockTokens( value ) {
	return Math.ceil( JSON.stringify( value ).length / 4 );
}

/**
 * @typedef {{ tool: string, input?: Record<string, any> }} MockStep
 * @typedef {{ id: string, category: string, prompt: string, expected_flow: string,
 *   mock_flow: MockStep[], mock_suggestions?: string[] }} BenchPrompt
 */

/**
 * Offline client. Step N of a prompt's mock_flow answers its N-th call; inputs that
 * carry a post body are filled from the site fixture so token counts stay realistic.
 * When the offered tool has a suggestions property, the mock fills it (variant B).
 *
 * @param {{ prompts: BenchPrompt[], site: import('./loop.mjs').SiteFixture }} options Data.
 * @return {BenchClient} Client.
 */
export function createMockClient( { prompts, site } ) {
	const byText = new Map( prompts.map( ( p ) => [ p.prompt, p ] ) );
	const posts = [ ...site.posts, ...site.pages ];

	return {
		mock: true,
		async messages( body ) {
			const messages = /** @type {any[]} */ ( body.messages );
			const tools = /** @type {any[]} */ ( body.tools ?? [] );
			const prompt = byText.get( messages[ 0 ]?.content );
			if ( ! prompt ) {
				throw new Error( 'Mock client: no prompt matches the first user message.' );
			}
			const stepIndex = messages.filter( ( m ) => m.role === 'assistant' ).length;
			const step = prompt.mock_flow[ stepIndex ];
			if ( ! step ) {
				throw new Error( `Mock client: ${ prompt.id } has no step ${ stepIndex + 1 }.` );
			}
			if ( ! tools.some( ( t ) => t.name === step.tool ) ) {
				throw new Error( `Mock client: ${ prompt.id } step ${ stepIndex + 1 } calls ${ step.tool }, which this call does not offer.` );
			}
			/** @type {Record<string, any>} */
			const input = structuredClone( step.input ?? {} );
			if ( step.tool === 'submit_post_content' && input.content === undefined ) {
				const post = posts.find( ( p ) => p.id === Number( input.post_id ) );
				input.content = post ? postContent( post ) : '';
			}
			if ( toolOffersSuggestions( tools, step.tool ) ) {
				input.suggestions = [ ...( prompt.mock_suggestions ?? DEFAULT_MOCK_SUGGESTIONS ) ];
			}
			const content = [ { type: 'tool_use', id: `toolu_mock_${ prompt.id }_${ stepIndex + 1 }`, name: step.tool, input } ];
			return {
				content,
				usage: { input_tokens: await this.countTokens( body ), output_tokens: mockTokens( content ) },
				stop_reason: 'tool_use',
				model: /** @type {string} */ ( body.model ),
				latency_ms: 0,
			};
		},
		async countTokens( body ) {
			return mockTokens( { system: body.system ?? '', tools: body.tools ?? [], messages: body.messages } );
		},
	};
}
