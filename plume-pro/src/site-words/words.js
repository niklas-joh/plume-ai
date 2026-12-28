/* What the screen works out from the view, with nothing drawn. */

import { __ } from '@wordpress/i18n';

/**
 * The screen's title.
 *
 * @param {string} kind `address`, `phone` or `email`.
 * @return {string} Title.
 */
export const titleOf = ( kind ) =>
	( {
		address: __( 'We’ve moved', 'plume-pro' ),
		phone: __( 'New phone number', 'plume-pro' ),
		email: __( 'New email address', 'plume-pro' ),
	} )[ kind ] ?? __( 'Change across the site', 'plume-pro' );

/**
 * Whether a row is ticked: what the person chose, or what was proposed.
 *
 * @param {Object} row     A row of the view.
 * @param {Object} choices Place key => ticked, as the person chose.
 * @return {boolean} False for a row Plume cannot change.
 */
export const isTicked = ( row, choices ) =>
	row.tickable && ( choices[ row.key ] ?? 'change' === row.group );

/**
 * The new detail where space is short: an address by its first line.
 *
 * @param {string} kind `address`, `phone` or `email`.
 * @param {string} to   The new detail.
 * @return {string} Short form.
 */
export const shortOf = ( kind, to ) =>
	'address' === kind ? to.split( ',' )[ 0 ] : to;

/**
 * The new words of some rows, the longest first.
 *
 * @param {Object[]} rows Rows of the view.
 * @return {string[]} Each once.
 */
export const newWords = ( rows ) =>
	[
		...new Set(
			rows.flatMap( ( row ) =>
				row.parts
					.map( ( part ) => part.n ?? '' )
					.filter( ( words ) => words.length > 2 )
			)
		),
	].sort( ( a, b ) => b.length - a.length );

/**
 * Marks words where a framed page shows them. The words are only ever compared
 * and wrapped as text.
 *
 * @param {?Document} doc   The frame's document.
 * @param {string[]}  words Words to mark, the longest first.
 */
export function markWords( doc, words ) {
	if ( ! doc?.body || ! words.length ) {
		return;
	}
	const style = doc.createElement( 'style' );
	style.textContent =
		// The page's own white or gradient text cannot be read on the highlight.
		'mark.plume-new{background:#e1efe1!important;color:#14261a!important;-webkit-text-fill-color:#14261a!important;text-shadow:none!important;border-radius:3px;box-shadow:0 0 0 2px #e1efe1}';
	doc.body.appendChild( style );

	const walker = doc.createTreeWalker( doc.body, 4 /* Text nodes. */ );
	const nodes = [];
	while ( walker.nextNode() ) {
		if ( ! walker.currentNode.parentElement?.closest( 'script, style' ) ) {
			nodes.push( walker.currentNode );
		}
	}

	nodes.forEach( ( node ) => {
		let rest = node;
		while ( rest ) {
			const [ at, found ] = words.reduce(
				( best, word ) => {
					const index = rest.data.indexOf( word );
					return index >= 0 && ( best[ 0 ] < 0 || index < best[ 0 ] )
						? [ index, word ]
						: best;
				},
				[ -1, '' ]
			);
			if ( at < 0 ) {
				return;
			}
			const match = rest.splitText( at );
			const after =
				match.data.length > found.length
					? match.splitText( found.length )
					: null;
			const mark = doc.createElement( 'mark' );
			mark.className = 'plume-new';
			match.replaceWith( mark );
			mark.appendChild( match );
			rest = after;
		}
	} );
}

/**
 * The marked words the preview brings into view: the header and the menu carry
 * the same words on every page, so the first mark is often not the chosen place.
 *
 * @param {?Document} doc  Page, with its words marked.
 * @param {string}    spot `content` for a page's own words, `end` for its foot, else ''.
 * @return {?Element} The mark, or nothing.
 */
export function markAt( doc, spot ) {
	const marks = [ ...( doc?.querySelectorAll( 'mark.plume-new' ) ?? [] ) ];
	if ( 'end' === spot ) {
		return marks[ marks.length - 1 ] ?? null;
	}
	const own =
		'content' === spot &&
		marks.find( ( mark ) =>
			mark.closest( '.wp-block-post-content, .entry-content' )
		);
	return own || marks[ 0 ] || null;
}
