/**
 * Block markup as a reader sees it, on one line.
 *
 * @param {string} content Post content.
 * @return {string} Its words, in lower case.
 */
function words( content ) {
	const html = content
		.replace( /<!--[\s\S]*?-->/g, ' ' )
		// So that words in neighbouring elements do not run together.
		.replace( /<[^>]*>/g, ' ' );
	// An inert document: nothing in it loads or runs.
	const { body } = new window.DOMParser().parseFromString(
		html,
		'text/html'
	);
	return body.textContent.replace( /\s+/g, ' ' ).toLowerCase();
}

/**
 * The details that are still on the page, so still to be filled in.
 *
 * @param {Array<{label: string, text: string}>} details What the page was made with.
 * @param {string}                               content The page as it is now.
 * @return {Array<{label: string, text: string}>} Those not yet replaced.
 *
 * @example
 * openDetails( [ { label: 'Hours', text: 'Your opening hours' } ], content );
 */
export default function openDetails( details, content ) {
	const page = words( content );
	return details.filter( ( { text } ) =>
		page.includes( text.replace( /\s+/g, ' ' ).toLowerCase() )
	);
}
