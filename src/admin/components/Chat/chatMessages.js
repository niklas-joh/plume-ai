/**
 * What the chat screen works out from stored and shown messages. No state and no requests.
 */

/**
 * Whether a chat that could not be read is gone or not the person's own.
 *
 * The messages route answers that with a message and no error code; WordPress
 * and network errors always carry a code.
 *
 * @param {Object} error apiFetch rejection.
 * @return {boolean} True when there is no chat to show.
 */
export function isMissingChat( error ) {
	if ( error?.data?.status === 404 ) {
		return true;
	}
	return (
		!! error &&
		! ( error instanceof Error ) &&
		! error.code &&
		typeof error.message === 'string'
	);
}

/**
 * Whether a pending plan is reviewed in the side drawer.
 *
 * Every plan for a post is, new or changed, so the whole post can be read.
 * A plan of SEO details is short and stays as a card in the conversation, and
 * a change to a designed page has a screen of its own, reached from its card.
 *
 * @param {Object|null|undefined} plan Pending plan from the REST response.
 * @return {boolean} True for a post plan.
 */
export function opensInReviewDrawer( plan ) {
	return !! plan && ! [ 'seo', 'page' ].includes( plan.plan_type );
}

/**
 * Attach a restored pending plan to the conversation's latest reply.
 *
 * Messages loaded from the server carry no plan, so after a reload the
 * "New post" card would vanish although the plan is still waiting for
 * approval. It is shown under the latest assistant message, unless a message
 * already carries it (the plan arrived in this page session).
 *
 * @param {Array}       messages Conversation messages.
 * @param {Object|null} plan     Pending plan restored from the server.
 * @return {Array} The messages, with the plan attached where needed.
 */
export function withRestoredPlan( messages, plan ) {
	if ( ! plan || messages.some( ( m ) => m.pending_plan?.id === plan.id ) ) {
		return messages;
	}
	for ( let i = messages.length - 1; i >= 0; i-- ) {
		if ( messages[ i ].role === 'assistant' && ! messages[ i ].isError ) {
			const next = [ ...messages ];
			next[ i ] = { ...messages[ i ], pending_plan: plan };
			return next;
		}
	}
	return messages;
}

/**
 * Adds a chat's failed send under its stored messages.
 *
 * @param {Array}             stored Rows from the server.
 * @param {Array|undefined} failed The question and error bubbles of the failed send, if any.
 * @return {Array} The messages to show.
 */
export function withFailedSend( stored, failed ) {
	if ( ! failed ) {
		return stored;
	}
	const [ asked, error ] = failed;
	const last = stored[ stored.length - 1 ];
	// Read before the server removed the question: it is already there.
	return last?.role === 'user' && last.content === asked.content
		? [ ...stored, error ]
		: [ ...stored, asked, error ];
}

/**
 * Find the stored reply to a send in a list of stored rows.
 *
 * With the user message id from `run.open`, the reply is the first assistant
 * row after it. Without it (Stop gave up before `run.open`), the list must
 * have grown by the question and an answer, and end with the answer.
 *
 * @param {Array}   rows          Rows from GET …/messages.
 * @param {?number} userMessageId Stored user message, or null.
 * @param {number}  storedBefore  Stored rows before the send.
 * @return {?Object} The reply row, or null.
 */
export function findStoredReply( rows, userMessageId, storedBefore ) {
	if ( userMessageId ) {
		const asked = rows.findIndex(
			( row ) => Number( row.id ) === Number( userMessageId )
		);
		return asked === -1
			? null
			: ( rows
					.slice( asked + 1 )
					.find( ( row ) => row.role === 'assistant' ) ?? null );
	}
	const last = rows[ rows.length - 1 ];
	return rows.length >= storedBefore + 2 && last?.role === 'assistant'
		? last
		: null;
}
