/**
 * The open chat, kept in the address: a reload returns to it, and the menu link
 * opens the home.
 */

/** Query argument that names the open chat. */
export const CHAT_PARAM = 'chat';

/**
 * The chat named in the address.
 *
 * @return {?number} A positive whole number, or null for anything else.
 *
 * @example
 * // admin.php?page=plume&chat=12
 * chatFromUrl(); // 12
 */
export function chatFromUrl() {
	try {
		const raw = new URL( window.location.href ).searchParams.get(
			CHAT_PARAM
		);
		return /^[1-9]\d*$/.test( raw ?? '' ) ? Number( raw ) : null;
	} catch {
		return null;
	}
}

/**
 * Put the open chat in the address, or take it out. No history entry is added.
 *
 * @param {?number} id Chat ID, or null on the home.
 * @return {void}
 *
 * @example
 * writeChatToUrl( 12 );
 */
export function writeChatToUrl( id ) {
	try {
		const url = new URL( window.location.href );
		if ( id ) {
			url.searchParams.set( CHAT_PARAM, String( id ) );
		} else {
			url.searchParams.delete( CHAT_PARAM );
		}
		window.history.replaceState( window.history.state, '', url.toString() );
	} catch {
		// Without the History API a reload opens the home.
	}
}
