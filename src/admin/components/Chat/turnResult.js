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

/** Tools that are internal plumbing rather than something worth a chip. */
const HIDDEN_TOOLS = [ 'chat_response', 'plan_post', 'plan_update' ];

/**
 * Build the assistant message for a completed turn.
 *
 * @param {Object}   body                  Reply body from POST /conversations/{id}/messages.
 * @param {string}   body.content          Reply text.
 * @param {string}   [body.model]          Provider model id.
 * @param {string}   [body.model_label]    Human model name.
 * @param {number}   [body.credits]        Credits the turn cost.
 * @param {Object}   [body.pending_plan]   Plan awaiting approval.
 * @param {string[]} [body.tools_called]   Tool names called this turn.
 * @param {Array}    [body.post_actions]   Posts the turn changed (ChatPostActions::hydrate()).
 * @return {Object} Message for the conversation state.
 */
export function toAssistantMessage( body ) {
	const passiveTools = ( body.tools_called ?? [] ).filter(
		( t ) => ! HIDDEN_TOOLS.includes( t )
	);
	return {
		role: 'assistant',
		content: body.content,
		model: body.model,
		model_label: body.model_label,
		credits: body.credits,
		pending_plan: body.pending_plan ?? null,
		tools_used: passiveTools.length > 0 ? passiveTools : null,
		post_actions: Array.isArray( body.post_actions )
			? body.post_actions
			: [],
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
 * @param {string}  [applied.postType]      Post type of a new post; updates are always posts.
 * @param {string}  [applied.scheduledFor]  Date and time a new post will be published, when scheduled.
 * @param {boolean} [applied.allowedAlways] The person also let the assistant make this kind of change without asking.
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
	if ( allowedAlways ) {
		notes.push(
			__(
				'From now on the assistant makes this kind of change without asking. You can change that in Settings.',
				'plume'
			)
		);
	}
	return {
		role: 'assistant',
		content: notes.filter( Boolean ).join( '\n\n' ),
		// An update comes from ReviewDrawer, which only loads /wp/v2/posts/{id}.
		post_actions: [
			{
				action: isCreate
					? CHAT_ACTIONS.POST_CREATED
					: CHAT_ACTIONS.POST_UPDATED,
				post_id: postId,
				post_type: isCreate ? postType : 'post',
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
		role: 'assistant',
		content,
		isError: true,
		outOfCredits,
		...( retry !== undefined && { retry } ),
	};
}
