import { createBlock } from '@wordpress/blocks';
import { losesOnAccept } from './sanitiseInline';

export { sanitiseInline, hasInlineFormatting } from './sanitiseInline';

// Settings of a list or an item that its HTML does not carry.
const ITEM_SETTINGS = [
	'style',
	'textColor',
	'backgroundColor',
	'gradient',
	'borderColor',
	'fontSize',
	'fontFamily',
	'anchor',
	'className',
	'metadata',
];
const NESTED_LIST_SETTINGS = [ ...ITEM_SETTINGS, 'start', 'reversed', 'type' ];

/**
 * Whether any item or nested list has a setting of its own. Accept writes new
 * blocks from the reply's HTML, so those settings would be gone.
 *
 * @param {Object} list `core/list` block object.
 * @return {boolean} True when something would be lost.
 */
function holdsSettings( list ) {
	const isSet = ( block, names ) =>
		names.some(
			( name ) =>
				! [ undefined, '', false ].includes(
					block.attributes?.[ name ]
				)
		);
	return ( list?.innerBlocks ?? [] ).some(
		( item ) =>
			isSet( item, ITEM_SETTINGS ) ||
			( item.innerBlocks ?? [] ).some(
				( nested ) =>
					isSet( nested, NESTED_LIST_SETTINGS ) ||
					holdsSettings( nested )
			)
	);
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
	format: 'text',
	read: ( block ) => String( block?.attributes?.content ?? '' ),
	loses: ( block ) =>
		losesOnAccept( String( block?.attributes?.content ?? '' ) ),
	validate: ( html ) => html !== '',
	write: ( clientId, html, { updateBlockAttributes } ) =>
		updateBlockAttributes( clientId, { content: html } ),
};

const listAdapter = {
	lists: true,
	format: 'list',
	read: ( block ) => ( block ? listToHtml( block ) : '' ),
	loses: ( block ) =>
		Boolean( block ) &&
		( losesOnAccept( listToHtml( block ), true ) ||
			holdsSettings( block ) ),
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
