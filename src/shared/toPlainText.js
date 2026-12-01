/**
 * Plain text of a rendered post title, for an accessible name.
 *
 * DOMParser decodes entities such as `&#8217;` and never runs scripts.
 *
 * @param {string} html Rendered title HTML.
 * @return {string} Text content.
 */
export function toPlainText( html ) {
	return (
		new window.DOMParser().parseFromString( html, 'text/html' ).body
			.textContent ?? ''
	);
}
