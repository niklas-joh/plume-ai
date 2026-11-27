/**
 * The single place a finished Chat turn becomes a message (contract C3, #1119).
 *
 * The JSON reply body today, and the streaming `done` payload later (see
 * docs/superpowers/specs/2026-11-22-streaming-design.md §4), both go through
 * toAssistantMessage(), so a message only gains `post_actions` (and with them
 * next steps) once its turn has completed.
 */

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
