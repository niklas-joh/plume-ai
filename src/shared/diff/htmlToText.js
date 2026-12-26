/**
 * Extracts the plain-text content of an HTML string.
 *
 * Shared by the diff views and Ask Plume: `DiffView` uses it to build clean
 * aria-label text, `InlineDiff` uses it for its screen-reader before/after text,
 * and `InlineRewrite` uses it to compare and check block text. They all need the
 * same HTML to `textContent` parse.
 *
 * The non-DOM fallback returns an empty string rather than stripping tags with
 * a regex: the callers only ever run in the browser, and `/<[^>]*>/g` is
 * flagged by static analysis as incomplete HTML sanitisation
 * (CodeQL rule: js/incomplete-html-tag-sanitization).
 *
 * @param {string} html  HTML fragment to flatten to text.
 * @return {string}      The fragment's text content (empty when no DOM).
 */
export function htmlToText( html ) {
	if ( typeof document !== 'undefined' ) {
		// A template's content loads nothing, unlike an element of this page.
		const template = document.createElement( 'template' );
		template.innerHTML = html;
		return template.content.textContent;
	}
	return '';
}
