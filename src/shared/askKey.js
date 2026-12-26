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
