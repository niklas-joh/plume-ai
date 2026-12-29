/**
 * The single place the client builds an assistant message (contract C3, #1119).
 *
 * The JSON reply body today, and the streaming `done` payload later (see
 * docs/superpowers/specs/2026-11-22-streaming-design.md §4), both go through
 * toAssistantMessage(), so a message only gains `post_actions` (and with them
 * next steps) once its turn has completed. Error bubbles and the applied-plan
 * message are built here too, so they look the same in both modes.
 */
import { __, sprintf } from '@wordpress/i18n';
import { CHAT_ACTIONS } from './chatPostActions';

let localCount = 0;

/**
 * A key for a message made in the browser, until it has a stored id.
 *
 * The `local-` prefix keeps it apart from stored rows, which MessageList keys
 * as `row-<id>`.
 *
 * @return {string} A key unique on this page.
 */
function nextLocalKey() {
	localCount += 1;
	return `local-${ localCount }`;
}

/**
 * Build the message for something the person sent.
 *
 * @param {string} content Message text.
 * @param {string} [quote] The words of the part picked in the post.
 * @return {Object} Message for the conversation state.
 */
export function toUserMessage( content, quote = '' ) {
	return {
		role: 'user',
		content,
		localKey: nextLocalKey(),
		...( quote && { quote } ),
	};
}

/**
 * Build the assistant message for a completed turn.
 *
 * @param {Object}   body                  Reply body from POST /conversations/{id}/messages.
 * @param {string}   body.content          Reply text.
 * @param {string}   [body.model]          Provider model id.
 * @param {string}   [body.model_label]    Human model name.
 * @param {number}   [body.credits]        Credits the turn cost.
 * @param {number}   [body.prompt_tokens]  Tokens sent.
 * @param {number}   [body.completion_tokens] Tokens received.
 * @param {Object}   [body.pending_plan]   Plan awaiting approval.
 * @param {number}   [body.id]             Stored reply id; absent when it was not stored.
 * @param {Array}    [body.steps]          Tool calls of the turn, `{tool, label, ok}` (ChatSteps::hydrate()).
 * @param {Array}    [body.post_actions]   Posts the turn changed (ChatPostActions::hydrate()).
 * @param {Object}   [body.page_card]      A page the turn wrote, `{id, title, sections}`.
 * @param {Object}   [body.edit_card]      A change to make in the page editor, `{id, title, request, edit_url}`, with `change` and `preview` when chat worked it out.
 * @param {Object}   [body.link_card]      A way on to a Plume screen, `{title, from, to, button, url, note}`.
 * @return {Object} Message for the conversation state.
 */
export function toAssistantMessage( body ) {
	const id = Number( body.id );
	const tokens =
		( Number( body.prompt_tokens ) || 0 ) +
		( Number( body.completion_tokens ) || 0 );
	return {
		...( tokens > 0 ? { tokens } : {} ),
		...( id > 0 ? { id } : {} ),
		localKey: nextLocalKey(),
		role: 'assistant',
		content: body.content,
		model: body.model,
		model_label: body.model_label,
		credits: body.credits,
		pending_plan: body.pending_plan ?? null,
		steps: Array.isArray( body.steps ) ? body.steps : [],
		post_actions: Array.isArray( body.post_actions )
			? body.post_actions
			: [],
		...( body.unfinished ? { unfinished: true } : {} ),
		...( body.page_card ? { page_card: body.page_card } : {} ),
		...( body.edit_card ? { edit_card: body.edit_card } : {} ),
		...( body.link_card ? { link_card: body.link_card } : {} ),
	};
}

/**
 * Build the message shown after a plan from the review drawer is applied.
 *
 * @param {Object}  applied
 * @param {string}  [applied.changes]       Plan summary shown as the reply.
 * @param {string}  [applied.editUrl]       Editor link of the changed post.
 * @param {number}  applied.postId          The changed post.
 * @param {string}  [applied.planType]      'create' for a new post, otherwise an update.
 * @param {string}  [applied.postType]      Post type of the changed post.
 * @param {string}  [applied.scheduledFor]  Date and time a new post will be published, when scheduled.
 * @param {boolean} [applied.allowedAlways] The person also let the assistant make this kind of change without asking.
 * @param {string}  [applied.notSaved]      The server's sentence naming the fields it left out.
 * @param {Object}  [applied.postAction]    The server's post action for the change, with the post's state.
 * @return {Object} Message for the conversation state.
 */
export function toAppliedPlanMessage( {
	changes,
	editUrl,
	postId,
	planType = 'update',
	postType = 'post',
	scheduledFor = '',
	allowedAlways = false,
	notSaved = '',
	postAction,
} ) {
	const isCreate = planType === 'create';
	const notes = [ changes ?? '' ];
	if ( scheduledFor ) {
		notes.push(
			sprintf(
				/* translators: %s: the date and time the post will be published, in the site's time zone. */
				__( 'Post scheduled for %s.', 'plume' ),
				scheduledFor.replace( 'T', ' ' )
			)
		);
	}
	notes.push( notSaved );
	if ( allowedAlways ) {
		notes.push(
			__(
				'From now on the assistant makes this kind of change without asking. You can change that in Settings.',
				'plume'
			)
		);
	}
	return {
		localKey: nextLocalKey(),
		role: 'assistant',
		content: notes.filter( Boolean ).join( '\n\n' ),
		post_actions: [
			postAction ?? {
				action: isCreate
					? CHAT_ACTIONS.POST_CREATED
					: CHAT_ACTIONS.POST_UPDATED,
				post_id: postId,
				post_type: postType,
				edit_url: editUrl ?? '',
			},
		],
	};
}

/**
 * Build the error bubble for a failed turn.
 *
 * @param {string}      content                Text from getErrorMessage().
 * @param {Object}      [options]
 * @param {boolean}     [options.outOfCredits] Render as the credits notice instead of a red line.
 * @param {Object|null} [options.retry]        What Retry re-sends, or null when not retryable. Left off the message when omitted.
 * @return {Object} Message for the conversation state.
 */
export function toErrorMessage(
	content,
	{ outOfCredits = false, retry } = {}
) {
	return {
		localKey: nextLocalKey(),
		role: 'assistant',
		content,
		isError: true,
		outOfCredits,
		...( retry !== undefined && { retry } ),
	};
}
