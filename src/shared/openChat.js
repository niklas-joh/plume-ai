/**
 * Asks for the chat beside the post. Sent by the command palette and answered
 * by the editor's chat column, which live in separate script bundles.
 */

/** Window event, cancelled once the column takes it. */
export const OPEN_CHAT_EVENT = 'plume:open-chat';

/**
 * @return {boolean} Whether a chat beside the post opened.
 */
export function requestOpenChat() {
	return ! window.dispatchEvent(
		new window.CustomEvent( OPEN_CHAT_EVENT, { cancelable: true } )
	);
}
