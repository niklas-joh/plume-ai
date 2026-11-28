// @ts-check
/**
 * Variant B of the #1135 experiment: an optional `suggestions` field on the chat
 * reply tools. Schema only: the system prompt is unchanged.
 */

/** Tools that carry the reply text, so the ones that would carry suggestions. */
export const SUGGESTION_TOOLS = Object.freeze( [ 'chat_response', 'plan_post', 'plan_update' ] );

/** Properties the reply text lives in; suggestions go straight after them. */
const REPLY_PROPERTIES = [ 'message', 'analysis' ];

export const MAX_SUGGESTIONS = 3;
export const MAX_SUGGESTION_CHARS = 60;

export const SUGGESTIONS_PROPERTY = Object.freeze( {
	type: 'array',
	maxItems: MAX_SUGGESTIONS,
	items: { type: 'string', maxLength: MAX_SUGGESTION_CHARS },
	description:
		'Optional. Up to 3 short next steps the user could ask you for next, each under 8 words and phrased as the user\'s request (for example "Write SEO fields for this post"). Omit when there is no useful next step.',
} );

/**
 * Return a copy of Claude-format tools with `suggestions` added to the named
 * tools, placed after the reply property so a streamed reply still comes first.
 * `required` is left unchanged and the input is not mutated.
 *
 * @param {any[]}    tools     Claude-format tools ({ name, description, input_schema }).
 * @param {readonly string[]} [toolNames] Tools to change (defaults to SUGGESTION_TOOLS).
 * @return {any[]} New tool list.
 */
export function applySuggestionsVariant( tools, toolNames = SUGGESTION_TOOLS ) {
	return tools.map( ( tool ) => {
		const copy = structuredClone( tool );
		if ( ! toolNames.includes( copy.name ) ) {
			return copy;
		}
		const properties = copy.input_schema?.properties ?? {};
		/** @type {Record<string, unknown>} */
		const next = {};
		let placed = false;
		for ( const [ key, value ] of Object.entries( properties ) ) {
			next[ key ] = value;
			if ( ! placed && REPLY_PROPERTIES.includes( key ) ) {
				next.suggestions = structuredClone( SUGGESTIONS_PROPERTY );
				placed = true;
			}
		}
		if ( ! placed ) {
			next.suggestions = structuredClone( SUGGESTIONS_PROPERTY );
		}
		copy.input_schema = { ...copy.input_schema, properties: next };
		return copy;
	} );
}

/**
 * Whether a tool list offers `suggestions` on the named tool.
 *
 * @param {any[]}  tools Claude-format tools.
 * @param {string} name  Tool name.
 * @return {boolean} True when the tool's schema has a suggestions property.
 */
export function toolOffersSuggestions( tools, name ) {
	const tool = tools.find( ( t ) => t.name === name );
	return Boolean( tool?.input_schema?.properties?.suggestions );
}

/**
 * Check emitted suggestions against the schema limits.
 *
 * @param {unknown} suggestions Value the model emitted.
 * @return {{ count: number, violation: boolean }} Item count and whether a limit was broken.
 */
export function checkSuggestions( suggestions ) {
	if ( suggestions === undefined || suggestions === null ) {
		return { count: 0, violation: false };
	}
	if ( ! Array.isArray( suggestions ) ) {
		return { count: 0, violation: true };
	}
	const violation =
		suggestions.length > MAX_SUGGESTIONS ||
		suggestions.some( ( s ) => typeof s !== 'string' || [ ...s ].length > MAX_SUGGESTION_CHARS );
	return { count: suggestions.length, violation };
}
