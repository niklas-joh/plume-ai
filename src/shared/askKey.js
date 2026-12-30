/**
 * Where chat leaves the words for a page it sends the person to, so the page
 * editor can put them in its box.
 *
 * @param {number} postId Page.
 * @return {string} Session storage key.
 */
export function askKey( postId ) {
	return `plume_ask_${ postId }`;
}

/**
 * Leave the words, and any change already worked out, for the page's editor. A
 * tab opened from here takes a copy.
 *
 * @param {number} postId   Page.
 * @param {string} request  What the person asked.
 * @param {string} [change] The change kept by the server, for the editor to apply.
 */
export function keepAsk( postId, request, change ) {
	try {
		window.sessionStorage.setItem(
			askKey( postId ),
			change ? JSON.stringify( { request, change } ) : request
		);
	} catch {
		// Storage is blocked: the page opens and the person types it again.
	}
}
