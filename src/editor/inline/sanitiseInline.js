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
 * Whether a block holds something that no reply can carry back, so Accept
 * would remove it: a picture, a colour, a footnote and the like.
 *
 * @param {string}  html    The block's HTML.
 * @param {boolean} [lists] Whether list tags are part of the block.
 * @return {boolean} True when the sanitiser would drop an element or attribute.
 */
export function losesOnAccept( html, lists = false ) {
	const tags = new Set(
		lists ? [ ...INLINE_TAGS, ...LIST_TAGS ] : INLINE_TAGS
	);
	const doc = new window.DOMParser().parseFromString(
		String( html ?? '' ),
		'text/html'
	);
	return Array.from( doc.body.querySelectorAll( '*' ) ).some(
		( el ) =>
			! tags.has( el.localName ) ||
			Array.from( el.attributes ).some(
				// The sanitiser keeps data and ARIA attributes.
				( { name } ) =>
					! INLINE_ATTRS.includes( name ) &&
					! /^(data|aria)-/.test( name )
			)
	);
}
