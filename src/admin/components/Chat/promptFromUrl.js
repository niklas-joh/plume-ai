/**
 * Reads the text the home screen's ask box hands to Chat in the address.
 *
 * The text only fills the composer. It is never sent from a link, so opening a
 * crafted address cannot spend credits or start a conversation.
 */

/** Query argument that carries the text. */
export const PROMPT_PARAM = 'plume_prompt';

/** Longest text taken, in characters. */
export const PROMPT_MAX_LENGTH = 500;

/**
 * Clean a value from the address into plain text for the composer.
 *
 * Control characters other than a line break are dropped and the result is
 * trimmed and cut to PROMPT_MAX_LENGTH. The composer shows it as text, never
 * as markup.
 *
 * @param {unknown} raw Value of the query argument.
 * @return {string} Text to show, or '' when there is none.
 *
 * @example
 * cleanPrompt( '  Plan next week  ' ); // 'Plan next week'
 */
export function cleanPrompt( raw ) {
	if ( typeof raw !== 'string' ) {
		return '';
	}
	const text = raw.replace( /[\u0000-\u0009\u000B-\u001F\u007F]/g, '' );
	return text.trim().slice( 0, PROMPT_MAX_LENGTH );
}

/**
 * Take the prompt out of the current address, once.
 *
 * The argument is removed from the address bar afterwards, so a reload or a
 * bookmark does not fill the composer again and the text stays out of the
 * browser history entry the person returns to.
 *
 * @return {string} The cleaned text, or '' when the address has none.
 *
 * @example
 * const [ initialPrompt ] = useState( consumePromptFromUrl );
 */
export function consumePromptFromUrl() {
	try {
		const url = new URL( window.location.href );
		if ( ! url.searchParams.has( PROMPT_PARAM ) ) {
			return '';
		}
		const text = cleanPrompt( url.searchParams.get( PROMPT_PARAM ) );
		url.searchParams.delete( PROMPT_PARAM );
		window.history.replaceState( window.history.state, '', url.toString() );
		return text;
	} catch {
		return '';
	}
}
