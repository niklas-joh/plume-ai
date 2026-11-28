// @ts-check
/**
 * Builds the Anthropic request bodies the plugin and Worker send at c046f9b.
 *
 * managed: ClaudeProvider::complete_via_proxy() converts the Claude-format tools to
 *   the proxy format, and the Worker's callClaude() sends
 *   { model, max_tokens, messages, system, tools } with toClaudeTools() marking the
 *   last tool for caching. No tool_choice.
 * ownkey: ClaudeProvider::build_body() sends the same body plus
 *   tool_choice { type: 'any' } (force_tool_use), with cache_control on the last tool.
 * Both paths pass the system prompt through build_system_field().
 */

/** ClaudeProvider::CACHE_MIN_CHARS. */
export const CACHE_MIN_CHARS = 8192;

/** The Worker's MAX_TOKENS.pro_managed. */
export const MANAGED_MAX_TOKENS = 8000;

export const SHAPES = Object.freeze( [ 'managed', 'ownkey' ] );

/**
 * ClaudeProvider::build_system_field(): a plain string up to CACHE_MIN_CHARS
 * characters, otherwise one cached text block.
 *
 * @param {string} system System prompt.
 * @return {string|object[]} The `system` value sent.
 */
export function systemField( system ) {
	// mb_strlen counts code points, as the spread does.
	if ( [ ...system ].length <= CACHE_MIN_CHARS ) {
		return system;
	}
	return [ { type: 'text', text: system, cache_control: { type: 'ephemeral' } } ];
}

/**
 * ClaudeProvider::complete_via_proxy(): Claude wire format to the proxy format.
 *
 * @param {any[]} tools Claude-format tools.
 * @return {{ name: string, description: string, parameters: any }[]} Proxy-format tools.
 */
export function toProxyTools( tools ) {
	return tools.map( ( t ) => ( {
		name: t.name,
		description: t.description ?? '',
		parameters: t.input_schema ?? {},
	} ) );
}

/**
 * Port of toClaudeTools() in src/index.ts.
 *
 * @param {{ name: string, description: string, parameters: any }[]} tools Proxy-format tools.
 * @return {any[]} Anthropic tools with cache_control on the last one.
 */
export function toClaudeTools( tools ) {
	return tools.map( ( t, i ) => ( {
		name: t.name,
		description: t.description,
		input_schema: t.parameters,
		...( i === tools.length - 1 ? { cache_control: { type: 'ephemeral' } } : {} ),
	} ) );
}

/**
 * ClaudeProvider::apply_tools_cache_control().
 *
 * @param {any[]} tools Claude-format tools.
 * @return {any[]} Copy with cache_control on the last tool.
 */
function applyToolsCacheControl( tools ) {
	return tools.map( ( t, i ) =>
		i === tools.length - 1 ? { ...t, cache_control: { type: 'ephemeral' } } : { ...t }
	);
}

/**
 * Build the upstream Anthropic body for one loop iteration.
 *
 * @param {'managed'|'ownkey'} shape Which path to mirror.
 * @param {{ model: string, system: string, messages: any[], tools: any[], maxTokens?: number }} args
 *        Claude-format tools as ToolRegistry::get_for_provider('claude') returns them.
 * @return {Record<string, unknown>} Request body.
 */
export function buildBody( shape, { model, system, messages, tools, maxTokens = 8192 } ) {
	if ( ! SHAPES.includes( shape ) ) {
		throw new Error( `Unknown body shape "${ shape }"` );
	}
	/** @type {Record<string, unknown>} */
	const body = {
		model,
		max_tokens: shape === 'managed' ? Math.min( maxTokens, MANAGED_MAX_TOKENS ) : maxTokens,
		messages,
	};
	if ( system !== '' ) {
		body.system = systemField( system );
	}
	if ( tools.length > 0 ) {
		if ( shape === 'managed' ) {
			body.tools = toClaudeTools( toProxyTools( tools ) );
		} else {
			body.tools = applyToolsCacheControl( tools );
			body.tool_choice = { type: 'any' };
		}
	}
	return body;
}

/**
 * The fields /v1/messages/count_tokens accepts, taken from a messages body.
 *
 * @param {Record<string, unknown>} body Messages body.
 * @return {Record<string, unknown>} count_tokens body.
 */
export function toCountTokensBody( body ) {
	const { max_tokens: _maxTokens, ...rest } = body;
	return rest;
}
