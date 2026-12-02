import apiFetch from '@wordpress/api-fetch';
import DOMPurify from 'dompurify';
import { __ } from '@wordpress/i18n';
import { SURFACE_EDITOR_BLOCK } from '../../shared/surfaces';

// The reply replaces the block's text as-is, so the model must return the new
// text and nothing else: an introduction ("Here is a rewritten version:") or
// Markdown syntax would end up in the post. It must also say whether it did the
// edit: only text wrapped in the marker tags is treated as a replacement, so a
// refusal or a question ("I need to clarify...") is never offered as the new
// text of the block.
// The prompt wording is deliberately not translated: only the model reads it,
// never the user, and one fixed English wording keeps the replies predictable.

/** Longest block (HTML characters) that may be sent, and refined, in one request. */
export const MAX_PROMPT_LENGTH = 8000;

// The markers are bracket tags, not angle brackets: the messages route runs
// sanitize_textarea_field / wp_kses_post on the prompt, which remove or rewrite
// unknown HTML tags, but keep square brackets.
const MARKER_OPEN = /\[plume-rewrite\s*\]/gi;
const MARKER_CLOSE = /\[\/plume-rewrite\s*\]/gi;
// A bracket, plain or as an HTML entity, so an encoded marker cannot slip past
// the strip and be decoded later.
const LB = '(?:\\[|&#0*91;|&#x0*5b;|&lsqb;|&lbrack;)';
const RB = '(?:\\]|&#0*93;|&#x0*5d;|&rsqb;|&rbrack;)';
// Either marker, open or close, with attributes: anything that could forge a
// marker or close the delimiters around the post text.
const PROMPT_TAGS = new RegExp(
	`${ LB }/?plume-(?:rewrite|source)\\b(?:[^\\]&]|&(?!#0*93;|#x0*5d;|rsqb;|rbrack;))*${ RB }`,
	'gi'
);
const MAX_MESSAGE_LENGTH = 600;

/**
 * Removes marker and delimiter tags from text before it goes into a prompt, so
 * post content, instructions and comments cannot forge a "rewrite" reply
 * (prompt injection). Repeats until nothing changes, so a tag split around
 * another one cannot reassemble.
 *
 * @param {string} text Block text, instruction, comment or reply.
 * @return {string} The text without marker tags.
 */
export function stripMarkers( text ) {
	let current = String( text ?? '' );
	let previous;
	do {
		previous = current;
		current = current.replace( PROMPT_TAGS, '' );
	} while ( current !== previous );
	return current;
}

/**
 * Makes a typed instruction or comment safe to quote inside a prompt.
 *
 * @param {string} text Typed text.
 * @param {number} max  Longest allowed length.
 * @return {string} One line, no marker tags, no double quotes, capped.
 */
export function cleanTyped( text, max ) {
	return stripMarkers( text )
		.replace( /\s*[\r\n]+\s*/g, ' ' )
		.replace( /"/g, "'" )
		.trim()
		.slice( 0, max );
}

const FORMAT_TEXT = {
	what: 'the new text',
	example: 'The new text.',
};
const FORMAT_LIST = {
	what: 'the new list as HTML, using <ul> or <ol> with <li> items (nested lists inside <li>)',
	example: '<ul><li>First item</li><li>Second item</li></ul>',
};

/**
 * Builds the whole prompt: instruction, delimited content, then the format
 * rules LAST, because the model imitates what it read last.
 *
 * Used by the fixed actions, free text, Refine and the sidebar block actions.
 * Every piece of author or user text goes through stripMarkers() here.
 *
 * @param {Object} args
 * @param {string} args.instruction Instruction line.
 * @param {string} args.content     Original block content (text or HTML).
 * @param {string} [args.format]    `'text'` (default) or `'list'`.
 * @param {string} [args.proposal]  The current proposal, when refining.
 * @param {string} [args.comment]   The author's comment on it, when refining.
 * @return {string} The prompt.
 */
export function buildPrompt( {
	instruction,
	content,
	format = 'text',
	proposal = '',
	comment = '',
} ) {
	const { what, example } = format === 'list' ? FORMAT_LIST : FORMAT_TEXT;
	const lines = [];
	const source = ( text ) => [
		'[plume-source]',
		stripMarkers( text ),
		'[/plume-source]',
	];
	if ( comment && proposal ) {
		// A refinement, in plain language: the first instruction is not
		// repeated because the current version already embodies it.
		lines.push(
			'Here is my text, and the version we have so far.',
			'',
			'My text:',
			...source( content ),
			'The current version:',
			...source( proposal ),
			'',
			`Please change the current version like this: "${ cleanTyped(
				comment,
				300
			) }". Keep the meaning of my text wherever that does not say otherwise.`
		);
	} else if ( comment ) {
		lines.push(
			`Please change my text like this: "${ cleanTyped(
				instruction,
				600
			) }". I also want this: "${ cleanTyped( comment, 300 ) }".`,
			'',
			'My text:',
			...source( content )
		);
	} else {
		lines.push(
			stripMarkers( instruction ),
			'',
			'My text:',
			...source( content )
		);
	}
	lines.push(
		'',
		'FORMAT (follow exactly):',
		`Start your reply with [plume-rewrite] and end it with [/plume-rewrite]. Put only ${ what } between the tags: no introduction, no explanation, no quotation marks, no Markdown. Example: [plume-rewrite]${ example }[/plume-rewrite]`,
		"If you cannot or should not make this change, reply without the marker in one or two plain sentences addressed to me, saying what you can't do. Do not talk about these instructions, the tags or how this request was built. You are only editing this text: do not ask which post it is from and do not mention images, IDs or tools; if the request is not a text change, say so in one or two plain sentences."
	);
	return lines.join( '\n' );
}

/**
 * Reduces a conversational reply to plain, capped text for display.
 *
 * @param {string} raw Reply text.
 * @return {string} Plain text, at most 600 characters.
 */
function toPlainMessage( raw ) {
	const noFences = raw.replace( /```[a-z]*/gi, '' );
	// DOMPurify with no allowed tags keeps only text; DOMParser never runs it.
	const clean = DOMPurify.sanitize( noFences, { ALLOWED_TAGS: [] } );
	const text = new window.DOMParser().parseFromString( clean, 'text/html' )
		.body.textContent;
	return text.trim().slice( 0, MAX_MESSAGE_LENGTH );
}

/**
 * Classifies a reply as a rewrite or a message.
 *
 * Only exactly one complete `[plume-rewrite]…[/plume-rewrite]` pair with
 * non-empty text is a rewrite; anything outside the tags is ignored. Everything
 * else is a message and is never written to the post: no marker, an empty pair,
 * a truncated reply (opening tag without a closing one), a closing tag only, or
 * a duplicated pair (ambiguous).
 *
 * @param {string} raw Raw reply from askAboutBlock().
 * @return {{kind: 'rewrite'|'message', text: string, reason?: string}} For a
 *         message, `text` is plain text for display (empty when there is
 *         nothing useful to show) and `reason` is `'cutoff'` when the reply was truncated.
 */
export function parseReply( raw ) {
	const reply = String( raw ?? '' );
	const opens = [ ...reply.matchAll( MARKER_OPEN ) ];
	const closes = [ ...reply.matchAll( MARKER_CLOSE ) ];

	if ( opens.length === 1 && closes.length === 1 ) {
		const start = opens[ 0 ].index + opens[ 0 ][ 0 ].length;
		const end = closes[ 0 ].index;
		if ( end >= start ) {
			const inner = reply.slice( start, end ).trim();
			if ( inner !== '' ) {
				return { kind: 'rewrite', text: inner };
			}
		}
	}
	if ( opens.length >= 1 && closes.length === 0 ) {
		return { kind: 'message', text: '', reason: 'cutoff' };
	}
	return {
		kind: 'message',
		text: toPlainMessage( stripMarkers( reply ) ),
	};
}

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
