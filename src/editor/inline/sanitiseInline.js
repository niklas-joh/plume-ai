import DOMPurify from 'dompurify';

// What a reply may carry into the post. Everything else, including scripts,
// images and block-level tags, is dropped so the diff the author reviews is
// what Accept writes.
const INLINE_TAGS = [
	'a',
	'strong',
	'em',
	'b',
	'i',
	's',
	'sub',
	'sup',
	'code',
	'mark',
	'br',
	'kbd',
];
const INLINE_ATTRS = [ 'href', 'rel', 'target' ];
const LIST_TAGS = [ 'ul', 'ol', 'li' ];

const INLINE_SELECTOR = INLINE_TAGS.filter( ( tag ) => tag !== 'br' ).join(
	','
);

/**
 * Reduces a model reply to inline formatting (and list tags for lists).
 *
 * @param {string}  html           Reply HTML.
 * @param {boolean} [lists]  Also allow `ul`, `ol` and `li`.
 * @return {string} Sanitised HTML.
 */
export function sanitiseInline( html, lists = false ) {
	return DOMPurify.sanitize( String( html ?? '' ), {
		ALLOWED_TAGS: lists ? [ ...INLINE_TAGS, ...LIST_TAGS ] : INLINE_TAGS,
		ALLOWED_ATTR: INLINE_ATTRS,
	} ).trim();
}

/**
 * Whether sanitised HTML carries formatting that the diff preview cannot draw.
 *
 * The diff sanitises its word-level output to `p`, `h1-h6`, `del` and `ins`,
 * so links and bold are written by Accept but not drawn in the preview.
 *
 * @param {string} html Sanitised HTML.
 * @return {boolean} True when the HTML has links, bold, italics and so on.
 */
export function hasInlineFormatting( html ) {
	const doc = new window.DOMParser().parseFromString( html, 'text/html' );
	return doc.body.querySelector( INLINE_SELECTOR ) !== null;
}
