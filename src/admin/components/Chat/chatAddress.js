/**
 * The open chat, kept in the address: a reload returns to it, and the menu link
 * opens the home.
 */

/** Query argument that names the open chat. */
export const CHAT_PARAM = 'chat';

/** Query argument that names the chat on an editor address. */
export const CONVERSATION_PARAM = 'plume_conversation';

/** Query argument that tells the editor to open the chat. */
export const OPEN_PARAM = 'plume_chat';

/**
 * The chat named in the address.
 *
 * @param {string} [name] The query argument to read.
 * @return {?number} A positive whole number, or null for anything else.
 *
 * @example
 * // admin.php?page=plume&chat=12
 * chatFromUrl(); // 12
 */
export function chatFromUrl( name = CHAT_PARAM ) {
	try {
		const raw = new URL( window.location.href ).searchParams.get( name );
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

/** The chat in view, which the editor's own chat leaves out of the address. */
let openChat = null;

/**
 * Remember which chat is in view.
 *
 * @param {?number} id Chat ID, or null on the home.
 * @return {void}
 *
 * @example
 * noteOpenChat( 12 );
 */
export function noteOpenChat( id ) {
	openChat = id;
}

/**
 * The chat in view, on Plume's screen or beside a post.
 *
 * @return {?number} Chat ID, or null when there is none.
 *
 * @example
 * keepAsk( 7, 'New hours', {}, openChatId() );
 */
export function openChatId() {
	return openChat ?? chatFromUrl();
}

/**
 * A link into the editor that takes this chat along, so it is there beside the
 * page or post. The chat is in the address, so a new tab keeps it.
 *
 * @param {string}  editUrl The editor's address.
 * @param {?number} [chat]  The chat in view, or null if none.
 * @return {string} The address, '' when there is none.
 *
 * @example
 * editorLink( card.edit_url );
 */
export function editorLink( editUrl, chat = openChatId() ) {
	if ( ! editUrl ) {
		return '';
	}
	const url = new URL( editUrl, window.location.href );
	url.searchParams.set( OPEN_PARAM, '1' );
	if ( chat ) {
		url.searchParams.set( CONVERSATION_PARAM, String( chat ) );
	}
	return url.toString();
}
