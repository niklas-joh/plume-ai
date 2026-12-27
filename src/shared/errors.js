// Tags a server's error page is made of, so that "fewer than <5" stays a sentence.
const MARKUP =
	/<\/?(?:!doctype|html|body|p|a|br|div|h[1-6]|strong|em|ul|ol|li)\b[^>]*>/i;

/**
 * Extracts the user-facing text from an apiFetch rejection.
 *
 * apiFetch rejects with the parsed JSON body of the failed response. Core REST
 * errors carry the text in `message`, but several Plume routes (SEO,
 * Images) send it in `error` — reading `message` alone silently replaced every
 * real server message from those routes with a generic fallback.
 *
 * A message holding HTML, such as WordPress's page for a fatal error, is not
 * shown: React would print its tags as text.
 *
 * @param {{message?: string, error?: string}|Error|null|undefined} error    apiFetch rejection value.
 * @param {string}                                                  fallback Text returned when the rejection carries no message to show.
 * @return {string} The server's message, or `fallback`.
 *
 * @example
 * setError( getErrorMessage( e, __( 'Generation failed.', 'plume' ) ) );
 */
export function getErrorMessage( error, fallback ) {
	const candidates = [ error?.message, error?.error ];
	const text = candidates.find(
		( value ) =>
			typeof value === 'string' &&
			value.trim() !== '' &&
			! MARKUP.test( value )
	);
	return text ?? fallback;
}
