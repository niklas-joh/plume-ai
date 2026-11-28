// @ts-check
/**
 * Replays ChatRestController::send_message() at c046f9b for one single-turn chat,
 * against a canned site (site-fixture.json) instead of WordPress.
 *
 * Mirrored rules: up to max_tool_iterations calls; single-use tools are stripped
 * once called; after `awaiting_content` the next call is restricted to
 * submit_post_content; the turn ends on chat_response, on `pending_approval`, on a
 * response without tool calls, or at the cap. The shown message (and here the
 * suggestions) comes from chat_response, otherwise from the call that returned
 * awaiting_content / pending_approval, so edit flows keep plan_update's value
 * although the turn ends on submit_post_content.
 */

import { buildBody } from './body.mjs';
import { toolSetKey } from './stats.mjs';

const PLAN_FALLBACK_MESSAGE = "I've prepared the changes for your review.";
const MAX_STEPS_MESSAGE =
	'The assistant reached the maximum number of steps without finishing. Please try rephrasing your request or breaking it into smaller tasks.';

/**
 * wp_json_encode() with default flags: escapes "/" and non-ASCII characters, as
 * the tool_result strings the plugin sends do.
 *
 * @param {unknown} value Value to encode.
 * @return {string} PHP-style JSON.
 */
export function phpJsonEncode( value ) {
	return JSON.stringify( value )
		.replace( /\//g, '\\/' )
		.replace( /[\u0080-￿]/g, ( ch ) => '\\u' + ch.charCodeAt( 0 ).toString( 16 ).padStart( 4, '0' ) );
}

/**
 * wp_trim_words() with the default "&hellip;" suffix.
 *
 * @param {string} text  Plain text.
 * @param {number} limit Word count.
 * @return {string} Trimmed text.
 */
function trimWords( text, limit ) {
	const words = text.trim().split( /\s+/ );
	return words.length > limit ? words.slice( 0, limit ).join( ' ' ) + '&hellip;' : words.join( ' ' );
}

/**
 * @typedef {{ id: number, title: string, slug: string, date: string, status?: string, type?: string,
 *   excerpt?: string, paragraphs: string[], seo?: Record<string, string> }} SitePost
 * @typedef {{ site: { name: string, description: string, url: string, wp_version: string, active_theme: string },
 *   posts: SitePost[], pages: SitePost[] }} SiteFixture
 */

/**
 * Plain post body as get_post_content returns it.
 *
 * @param {SitePost} post Fixture post.
 * @return {string} Content.
 */
export function postContent( post ) {
	return post.paragraphs.join( '\n\n' );
}

/**
 * A canned ToolExecutor over the fake site. Result shapes mirror
 * includes/Tools/ToolExecutor.php. Fresh per turn, because plan_update keeps a draft.
 *
 * @param {SiteFixture} fixture Loaded site-fixture.json.
 * @return {(name: string, input: Record<string, any>) => Record<string, any>} Executor.
 */
export function createExecutor( fixture ) {
	const url = fixture.site.url.replace( /\/$/, '' );
	const all = [ ...fixture.posts, ...fixture.pages ];
	const permalink = ( /** @type {SitePost} */ p ) => `${ url }/${ p.slug }/`;
	const byDateDesc = ( /** @type {SitePost[]} */ list ) =>
		[ ...list ].sort( ( a, b ) => ( a.date < b.date ? 1 : -1 ) );
	const clampCount = ( /** @type {unknown} */ value, /** @type {number} */ fallback ) =>
		Math.min( Math.max( 1, Number.parseInt( String( value ?? fallback ), 10 ) || 1 ), 20 );
	const excerptOf = ( /** @type {SitePost} */ p, /** @type {number} */ words ) =>
		trimWords( p.excerpt ?? postContent( p ), words );
	const find = ( /** @type {unknown} */ id ) => all.find( ( p ) => p.id === Number( id ) );
	/** @type {Record<string, any>|null} */
	let draft = null;
	let planCounter = 0;
	const storePlan = ( /** @type {Record<string, any>} */ data ) => {
		planCounter += 1;
		return { ...data, id: `plan${ String( planCounter ).padStart( 4, '0' ) }`, status: 'pending_approval' };
	};

	/** @type {Record<string, (input: Record<string, any>) => Record<string, any>>} */
	const tools = {
		get_recent_posts( input ) {
			const type = input.post_type ?? 'post';
			if ( ! [ 'post', 'page' ].includes( type ) ) {
				return { error: 'Post type not permitted.' };
			}
			const list = byDateDesc( type === 'page' ? fixture.pages : fixture.posts );
			return {
				posts: list.slice( 0, clampCount( input.count, 5 ) ).map( ( p ) => ( {
					id: p.id,
					title: p.title,
					status: p.status ?? 'publish',
					date: p.date,
					excerpt: excerptOf( p, 100 ),
					permalink: permalink( p ),
				} ) ),
			};
		},
		get_post_content( input ) {
			const post = find( input.post_id );
			if ( ! Number( input.post_id ) ) {
				return { error: 'A valid post_id is required.' };
			}
			if ( ! post ) {
				return { error: 'Post not found.' };
			}
			return {
				id: post.id,
				title: post.title,
				content: postContent( post ),
				status: post.status ?? 'publish',
				date: post.date,
				permalink: permalink( post ),
			};
		},
		search_posts( input ) {
			const query = String( input.query ?? '' ).trim();
			if ( query === '' ) {
				return { error: 'A search query is required.' };
			}
			const type = input.post_type ?? 'post';
			const terms = query.toLowerCase().split( /\s+/ );
			const list = byDateDesc( type === 'page' ? fixture.pages : fixture.posts ).filter( ( p ) => {
				const haystack = `${ p.title } ${ postContent( p ) }`.toLowerCase();
				return terms.every( ( term ) => haystack.includes( term ) );
			} );
			return {
				posts: list.slice( 0, clampCount( input.count, 5 ) ).map( ( p ) => ( {
					id: p.id,
					title: p.title,
					excerpt: excerptOf( p, 50 ),
					status: p.status ?? 'publish',
					permalink: permalink( p ),
				} ) ),
			};
		},
		get_pages( input ) {
			return {
				pages: fixture.pages.slice( 0, clampCount( input.count, 10 ) ).map( ( p ) => ( {
					id: p.id,
					title: p.title,
					slug: p.slug,
					status: p.status ?? 'publish',
					permalink: permalink( p ),
				} ) ),
			};
		},
		get_site_info() {
			return { ...fixture.site };
		},
		generate_seo_meta( input ) {
			const post = find( input.post_id );
			if ( ! Number( input.post_id ) ) {
				return { error: 'A valid post_id is required.' };
			}
			if ( ! post ) {
				return { error: 'Post not found.' };
			}
			const seo = post.seo ?? {};
			return {
				post_id: post.id,
				meta_title: seo.meta_title ?? post.title,
				og_description: seo.og_description ?? excerptOf( post, 25 ),
				excerpt: seo.excerpt ?? excerptOf( post, 40 ),
				alt_text: seo.alt_text ?? '',
				applied: [ 'meta_title', 'og_description', 'excerpt' ],
				tokens_used: 1,
			};
		},
		plan_post( input ) {
			if ( ! String( input.title ?? '' ).trim() ) {
				return { error: 'A post title is required.' };
			}
			if ( ! String( input.content ?? '' ) ) {
				return { error: 'The full post content (content) is required.' };
			}
			return storePlan( {
				plan_type: 'create',
				title: input.title,
				outline: input.outline ?? '',
				content: input.content,
				post_type: input.post_type ?? 'post',
				post_status: [ 'draft', 'publish', 'pending' ].includes( input.status ) ? input.status : 'draft',
			} );
		},
		plan_update( input ) {
			const post = find( input.post_id );
			if ( ! Number( input.post_id ) ) {
				return { error: 'A valid post_id is required.' };
			}
			if ( ! post ) {
				return { error: 'Post not found.' };
			}
			if ( ! String( input.changes ?? '' ).trim() ) {
				return { error: 'A description of changes is required.' };
			}
			draft = {
				plan_type: 'update',
				post_id: post.id,
				post_type: post.type ?? 'post',
				changes: input.changes,
				post_status: [ 'draft', 'publish', 'pending' ].includes( input.status ) ? input.status : '',
				...( input.new_title ? { new_title: input.new_title } : {} ),
			};
			return { status: 'awaiting_content', post_id: post.id };
		},
		submit_post_content( input ) {
			const postId = Number( input.post_id ) || 0;
			if ( postId === 0 ) {
				return { error: 'A valid post_id is required.' };
			}
			if ( ! draft || draft.post_id !== postId ) {
				return { error: 'No pending update found for this post. Call plan_update first.' };
			}
			if ( ! String( input.content ?? '' ) ) {
				return { error: 'The updated post content is required.' };
			}
			const plan = storePlan( { ...draft, new_content: input.content } );
			draft = null;
			return plan;
		},
	};

	return ( name, input ) => {
		const handler = tools[ name ];
		return handler ? handler( input ?? {} ) : { error: `Unknown tool: ${ name }` };
	};
}

/**
 * @typedef {{ type: string, id?: string, name?: string, input?: any, text?: string }} ContentBlock
 * @typedef {{ content: ContentBlock[], usage: import('./credits.mjs').Usage, stop_reason?: string,
 *   model?: string, latency_ms?: number }} MessagesResult
 * @typedef {{ messages: (body: Record<string, unknown>) => Promise<MessagesResult> }} MessagesClient
 * @typedef {{ system: string, tools: any[], single_use_tools: string[], max_tool_iterations: number,
 *   max_tokens: number }} RequestFixture
 */

/**
 * Append one tool exchange in Claude format (append_tool_exchange(), case 'claude').
 * Managed responses reach the plugin as a flat string, so the plugin rebuilds one
 * tool_use block per call; own-key responses keep Anthropic's content blocks.
 *
 * @param {any[]}                       messages History so far.
 * @param {'managed'|'ownkey'}          shape    Which path is mirrored.
 * @param {ContentBlock[]}              content  Response content blocks.
 * @param {Record<string, any>}         results  Tool results keyed by tool_use id.
 * @return {any[]} New history.
 */
export function appendToolExchange( messages, shape, content, results ) {
	const toolUses = content.filter( ( b ) => b.type === 'tool_use' );
	const assistant =
		shape === 'managed'
			? toolUses.map( ( b ) => ( { type: 'tool_use', id: b.id, name: b.name, input: b.input ?? {} } ) )
			: content;
	return [
		...messages,
		{ role: 'assistant', content: assistant },
		{
			role: 'user',
			content: toolUses.map( ( b ) => ( {
				type: 'tool_result',
				tool_use_id: b.id,
				content: phpJsonEncode( results[ /** @type {string} */ ( b.id ) ] ?? [] ),
			} ) ),
		},
	];
}

/**
 * Keep only the named tools (restrict_tools_to()).
 *
 * @param {any[]}    tools Claude-format tools.
 * @param {string[]} keep  Names to keep.
 * @return {any[]} Filtered list.
 */
export function restrictTools( tools, keep ) {
	return tools.filter( ( t ) => keep.includes( t.name ) );
}

/**
 * Drop single-use tools already called this turn (strip_single_use_tools()).
 *
 * @param {any[]}    tools      Claude-format tools.
 * @param {string[]} singleUse  ToolRegistry::SINGLE_USE_TOOLS.
 * @param {string[]} called     Tool names called so far.
 * @return {any[]} Filtered list.
 */
export function stripSingleUseTools( tools, singleUse, called ) {
	const strip = singleUse.filter( ( name ) => called.includes( name ) );
	return strip.length === 0 ? tools : tools.filter( ( t ) => ! strip.includes( t.name ) );
}

/**
 * @typedef {{
 *   iteration: number, tool_set: string[], tool_set_key: string, tool_calls: string[],
 *   usage: import('./credits.mjs').Usage, stop_reason: string, latency_ms: number,
 * }} CallRecord
 * @typedef {{
 *   exit: 'chat_response'|'pending_approval'|'text'|'max_iterations', reply: string,
 *   suggestions: unknown, suggestions_from: string|null, tools_called: string[],
 *   calls: CallRecord[], model: string,
 * }} TurnResult
 */

/**
 * Run one single-message chat turn.
 *
 * @param {{
 *   prompt: string, client: MessagesClient, shape: 'managed'|'ownkey', model: string,
 *   fixture: RequestFixture, tools: any[], executor: (name: string, input: any) => any,
 * }} args `tools` is the (possibly variant) Claude-format tool list.
 * @return {Promise<TurnResult>} What the turn did and what each call cost.
 */
export async function runTurn( { prompt, client, shape, model, fixture, tools, executor } ) {
	/** @type {any[]} */
	let messages = [ { role: 'user', content: prompt } ];
	/** @type {string[]} */
	const toolsCalled = [];
	/** @type {CallRecord[]} */
	const calls = [];
	let forceSubmit = false;
	let pendingPlan = null;
	let pendingPlanMessage = '';
	/** @type {unknown} */
	let pendingPlanSuggestions;
	let pendingPlanSuggestionsFrom = null;
	let servedModel = model;

	for ( let iteration = 1; iteration <= fixture.max_tool_iterations; iteration++ ) {
		const offered = forceSubmit
			? restrictTools( tools, [ 'submit_post_content' ] )
			: stripSingleUseTools( tools, fixture.single_use_tools, toolsCalled );
		forceSubmit = false;

		const body = buildBody( shape, {
			model,
			system: fixture.system,
			messages,
			tools: offered,
			maxTokens: fixture.max_tokens,
		} );
		const response = await client.messages( body );
		servedModel = response.model ?? servedModel;
		const content = Array.isArray( response.content ) ? response.content : [];
		const toolUses = content.filter( ( b ) => b.type === 'tool_use' );
		const names = offered.map( ( t ) => t.name );
		calls.push( {
			iteration,
			tool_set: names,
			tool_set_key: toolSetKey( names ),
			tool_calls: toolUses.map( ( b ) => /** @type {string} */ ( b.name ) ),
			usage: response.usage,
			stop_reason: response.stop_reason ?? '',
			latency_ms: response.latency_ms ?? 0,
		} );

		if ( toolUses.length === 0 ) {
			const text = content
				.filter( ( b ) => b.type === 'text' )
				.map( ( b ) => b.text ?? '' )
				.join( '' );
			return turn( 'text', text, undefined, null );
		}

		const chatResponse = toolUses.find( ( b ) => b.name === 'chat_response' );
		/** @type {Record<string, any>} */
		const results = {};
		for ( const tu of toolUses ) {
			if ( tu.name === 'chat_response' ) {
				continue;
			}
			const name = /** @type {string} */ ( tu.name );
			const result = executor( name, tu.input ?? {} );
			results[ /** @type {string} */ ( tu.id ) ] = result;
			toolsCalled.push( name );
			const status = result?.status ?? '';
			if ( status === 'awaiting_content' ) {
				forceSubmit = true;
			} else if ( status === 'pending_approval' ) {
				pendingPlan = result;
			}
			if ( status === 'awaiting_content' || status === 'pending_approval' ) {
				if ( tu.input?.analysis ) {
					pendingPlanMessage = String( tu.input.analysis );
				}
				// Same capture rule as the message: submit_post_content has no such field,
				// so plan_update's value survives the forced call.
				if ( tu.input && 'suggestions' in tu.input ) {
					pendingPlanSuggestions = tu.input.suggestions;
					pendingPlanSuggestionsFrom = name;
				}
			}
		}

		if ( chatResponse ) {
			return turn( 'chat_response', String( chatResponse.input?.message ?? '' ), chatResponse.input?.suggestions, 'chat_response' );
		}
		if ( pendingPlan ) {
			return turn(
				'pending_approval',
				pendingPlanMessage !== '' ? pendingPlanMessage : PLAN_FALLBACK_MESSAGE,
				pendingPlanSuggestions,
				pendingPlanSuggestionsFrom
			);
		}
		messages = appendToolExchange( messages, shape, content, results );
	}

	return turn( 'max_iterations', MAX_STEPS_MESSAGE, undefined, null );

	/**
	 * @param {TurnResult['exit']} exit        How the turn ended.
	 * @param {string}             reply       Message shown.
	 * @param {unknown}            suggestions Suggestions emitted, if any.
	 * @param {string|null}        from        Tool that carried them.
	 * @return {TurnResult} Result.
	 */
	function turn( exit, reply, suggestions, from ) {
		return {
			exit,
			reply,
			suggestions: suggestions === undefined ? null : suggestions,
			suggestions_from: suggestions === undefined ? null : from,
			tools_called: toolsCalled,
			calls,
			model: servedModel,
		};
	}
}
