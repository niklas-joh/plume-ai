import DOMPurify from 'dompurify';
import { createBlock } from '@wordpress/blocks';
import { LIST_OUTPUT_RULE, OUTPUT_RULE } from './blockRequest';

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

/**
 * Serialises a list block, nested lists included, to HTML.
 *
 * @param {Object} list `core/list` block object.
 * @return {string} `<ul>` or `<ol>` markup.
 */
function listToHtml( list ) {
	const tag = list.attributes?.ordered ? 'ol' : 'ul';
	const items = ( list.innerBlocks ?? [] )
		.map( ( item ) => {
			const nested = ( item.innerBlocks ?? [] )
				.map( listToHtml )
				.join( '' );
			return `<li>${ String( item.attributes?.content ?? '' ) }${ nested }</li>`;
		} )
		.join( '' );
	return `<${ tag }>${ items }</${ tag }>`;
}

/**
 * Parses a `<ul>` or `<ol>` element into `core/list-item` blocks, recursing into nested lists.
 *
 * @param {Element} listEl A `ul` or `ol` element.
 * @return {Array<Object>} Blocks, empty when the list has no items.
 */
function listItemsToBlocks( listEl ) {
	return Array.from( listEl.children )
		.filter( ( child ) => child.tagName === 'LI' )
		.map( ( li ) => {
			const nested = Array.from( li.children ).filter( ( child ) =>
				[ 'UL', 'OL' ].includes( child.tagName )
			);
			const clone = li.cloneNode( true );
			clone
				.querySelectorAll( ':scope > ul, :scope > ol' )
				.forEach( ( el ) => el.remove() );
			const inner = nested
				.map( ( el ) => {
					const items = listItemsToBlocks( el );
					return items.length
						? createBlock(
								'core/list',
								{ ordered: el.tagName === 'OL' },
								items
							)
						: null;
				} )
				.filter( Boolean );
			return createBlock(
				'core/list-item',
				{ content: clone.innerHTML.trim() },
				inner
			);
		} );
}

/**
 * Finds the top-level list of a reply and returns its item blocks.
 *
 * @param {string} html Sanitised reply HTML.
 * @return {Array<Object>} `core/list-item` blocks; empty when there is no list item.
 */
function parseListReply( html ) {
	const doc = new window.DOMParser().parseFromString( html, 'text/html' );
	const listEl = doc.body.querySelector( 'ul, ol' );
	return listEl ? listItemsToBlocks( listEl ) : [];
}

const textAdapter = {
	lists: false,
	outputRule: OUTPUT_RULE,
	read: ( block ) => String( block?.attributes?.content ?? '' ),
	validate: ( html ) => html !== '',
	write: ( clientId, html, { updateBlockAttributes } ) =>
		updateBlockAttributes( clientId, { content: html } ),
};

const listAdapter = {
	lists: true,
	outputRule: LIST_OUTPUT_RULE,
	read: ( block ) => ( block ? listToHtml( block ) : '' ),
	validate: ( html ) => /<li[\s>]/i.test( html ) && Boolean( html ),
	write: ( clientId, html, { replaceInnerBlocks } ) => {
		const items = parseListReply( html );
		if ( items.length === 0 ) {
			throw new Error( 'The reply contains no list items.' );
		}
		// One dispatch, so one undo step; `ordered` and `start` stay as they are.
		replaceInnerBlocks( clientId, items, false );
	},
};

/**
 * Blocks that can be asked about, with how each reads and writes its content.
 */
export const ADAPTERS = {
	'core/paragraph': textAdapter,
	'core/heading': textAdapter,
	'core/list': listAdapter,
};
