/**
 * Where chat leaves the words for a post or page it sends the person to, so the
 * editor can pick them up.
 *
 * @param {number} postId Post or page.
 * @return {string} Session storage key.
 */
export function askKey( postId ) {
	return `plume_ask_${ postId }`;
}

/**
 * Leave the words, and any change already worked out, for the editor. A tab
 * opened from here takes a copy. The chat open now is noted too, so that the
 * editor's chat is the same one.
 *
 * @example
 * keepAsk( 7, 'New hours', { change: card.change }, chatFromUrl() );
 *
 * @param {number}  postId      Post or page.
 * @param {string}  request     What the person asked, '' to put no words back.
 * @param {Object}  [more]      A change waiting for the editor.
 * @param {string}  [more.change] A change to a page made with blocks, as the server keeps it.
 * @param {string}  [more.plan]   A waiting change to a post.
 * @param {?number} [chat]      The chat open in the address, or null if none.
 */
export function keepAsk( postId, request, more = {}, chat = null ) {
	const kept = { ...more };
	if ( chat ) {
		kept.chat = chat;
	}
	try {
		window.sessionStorage.setItem(
			askKey( postId ),
			Object.keys( kept ).length
				? JSON.stringify( { request, ...kept } )
				: request
		);
	} catch {
		// Storage is blocked: the editor opens and the person asks again.
	}
}

/**
 * Take back what was left, once it has been dealt with in the chat.
 *
 * @param {number} postId Post or page.
 */
export function dropAsk( postId ) {
	try {
		window.sessionStorage.removeItem( askKey( postId ) );
	} catch {
		// Nothing was kept.
	}
}
