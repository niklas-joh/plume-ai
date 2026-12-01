import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import { SURFACE_EDITOR_BLOCK } from '../../shared/surfaces';

// The reply replaces the block's text as-is, so the model must return the new
// text and nothing else: an introduction ("Here is a rewritten version:") or
// Markdown syntax would end up in the post.
// These instructions are deliberately not translated: only the model reads them,
// never the user, and one fixed English wording keeps the replies predictable.
export const OUTPUT_RULE =
	'Return only the new text: no introduction, no explanation, no surrounding quotation marks and no Markdown.';

// A list is read and written as HTML, so the reply must be a list in HTML.
export const LIST_OUTPUT_RULE =
	'Return only the new list as HTML, using <ul> or <ol> with <li> items (nested lists inside <li>): no introduction, no explanation, no surrounding quotation marks and no Markdown.';

// The three fixed actions share these instructions between the sidebar's
// block actions and the block toolbar, so the wording lives in one place.
export const FIXED_INSTRUCTIONS = {
	rewrite: 'Rewrite the following content to improve clarity and style.',
	shorten: 'Shorten the following content while preserving the key message.',
	elaborate: 'Expand on the following content with more detail.',
};

// Canonical slug list — FIXED_ACTIONS in InlineRewrite.jsx is built from this
// so adding a new entry to FIXED_INSTRUCTIONS only requires one edit here.
export const FIXED_SLUGS = /** @type {const} */ ( [
	'rewrite',
	'shorten',
	'elaborate',
] );
if ( process.env.NODE_ENV !== 'production' ) {
	FIXED_SLUGS.forEach( ( s ) =>
		// eslint-disable-next-line no-console
		console.assert(
			s in FIXED_INSTRUCTIONS,
			`FIXED_SLUGS references unknown FIXED_INSTRUCTIONS key: ${ s }`
		)
	);
}

/**
 * Builds the prompt for one of the fixed actions, without the block content.
 *
 * @param {string} slug Key of FIXED_INSTRUCTIONS.
 * @param {string} rule Output rule appended to the instruction.
 * @return {string} The instruction followed by a blank line.
 */
export function fixedPrompt( slug, rule = OUTPUT_RULE ) {
	return `${ FIXED_INSTRUCTIONS[ slug ] } ${ rule }\n\n`;
}

/**
 * Asks the AI about a piece of block content in a throwaway conversation.
 *
 * The conversation is created with a title only. It must NEVER carry a
 * `post_id` (nor must the message carry `context_post_id`): the sidebar chat
 * resumes the newest conversation of the current post (`?post_id=`), so a
 * throwaway one linked to the post would displace the author's real chat even
 * if the clean-up DELETE failed. `context_post_id` would also make the server
 * add a "call get_post_content" hint that triggers tool calls and extra cost.
 *
 * The conversation is deleted afterwards, whether the request worked or not.
 *
 * @param {Object} args
 * @param {string} args.title  Conversation title (kept short, shown only if the clean-up fails).
 * @param {string} args.prompt Full prompt: instruction plus the block content.
 * @return {Promise<string>} The reply text.
 * @throws {Error} When the request fails or the reply is empty.
 */
export async function askAboutBlock( { title, prompt } ) {
	let conversationId = null;
	try {
		const conversation = await apiFetch( {
			path: '/plume/v1/conversations',
			method: 'POST',
			data: { title },
		} );
		conversationId = conversation.id;

		const res = await apiFetch( {
			path: `/plume/v1/conversations/${ conversationId }/messages`,
			method: 'POST',
			data: { content: prompt, surface: SURFACE_EDITOR_BLOCK },
		} );
		if ( ! res?.content ) {
			throw new Error(
				__( 'The AI returned no text. Please try again.', 'plume' )
			);
		}
		return res.content;
	} finally {
		if ( conversationId ) {
			// Best effort: a failed clean-up only leaves a stray conversation.
			apiFetch( {
				path: `/plume/v1/conversations/${ conversationId }`,
				method: 'DELETE',
			} ).catch( () => {} );
		}
	}
}
