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
 * A plan of SEO details is short and stays as a card in the conversation.
 *
 * @param {Object|null|undefined} plan Pending plan from the REST response.
 * @return {boolean} True for a post plan.
 */
export function opensInReviewDrawer( plan ) {
	return !! plan && plan.plan_type !== 'seo';
}

/**
 * Whether a plan is a new post waiting to be saved, which the chat screen shows
 * beside the chat.
 *
 * @param {Object|null|undefined} plan Pending plan from the REST response.
 * @return {boolean} True for a new post.
 */
export function isPostDraft( plan ) {
	return (
		plan?.plan_type === 'create' && ( plan.post_type ?? 'post' ) === 'post'
	);
}

/**
 * Whether a plan is a change to a post waiting for review, which the chat screen
 * draws in the theme beside the chat.
 *
 * @param {Object|null|undefined} plan Pending plan from the REST response.
 * @return {boolean} True for an update to a post.
 */
export function isPostChange( plan ) {
	return (
		plan?.plan_type === 'update' && ( plan.post_type ?? 'post' ) === 'post'
	);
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
 * An id for one typed message, so the server never runs it twice.
 * `crypto.randomUUID` is missing on sites served over plain http.
 *
 * @return {string} Lowercase letters, numbers and a dash.
 */
export function newRequestId() {
	return `${ Date.now().toString( 36 ) }-${ Math.random()
		.toString( 36 )
		.slice( 2, 10 ) }`;
}

/**
 * Find a send and its reply in a list of stored rows.
 *
 * @param {Array}  rows      Rows from GET …/messages.
 * @param {string} requestId Id the message was sent with.
 * @return {{asked: boolean, reply: ?Object}} Whether the question is stored,
 *                                            and the answer that follows it.
 */
export function findStoredSend( rows, requestId ) {
	const at = rows.findIndex( ( row ) => row.request_id === requestId );
	if ( at === -1 ) {
		return { asked: false, reply: null };
	}
	const next = rows
		.slice( at + 1 )
		.find( ( row ) => row.role === 'user' || row.role === 'assistant' );
	return { asked: true, reply: next?.role === 'assistant' ? next : null };
}

/** As long as the change route takes each side of an exchange. */
const EXCHANGE_LENGTH = 2000;

/**
 * The last two things asked and answered, so that "yes, add that" means
 * something to a change asked for next.
 *
 * @param {Object[]} messages Messages on screen.
 * @return {Array<{asked: string, answered: string}>}
 */
export function lastExchanges( messages ) {
	const found = [];
	messages.forEach( ( message, i ) => {
		const reply = messages[ i + 1 ];
		if (
			'user' === message.role &&
			'assistant' === reply?.role &&
			! reply.isError &&
			reply.content
		) {
			found.push( {
				asked: message.content.slice( 0, EXCHANGE_LENGTH ),
				answered: reply.content.slice( 0, EXCHANGE_LENGTH ),
			} );
		}
	} );
	return found.slice( -2 );
}
