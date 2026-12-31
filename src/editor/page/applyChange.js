/**
 * Puts a worked-out change into the open page, or says why it cannot.
 *
 * Kept free of `@wordpress/*` imports so that it can be tested on its own: the
 * caller passes in `parse` and `serialize` from `@wordpress/blocks`.
 */

/**
 * The block that holds the page: the post content block when the editor shows
 * the template around it, else the top level.
 *
 * @param {Object} blockEditor Selectors of `core/block-editor`.
 * @return {string} Its client ID, or '' for the top level.
 */
export function pageRoot( blockEditor ) {
	const found = ( blockEditor.getBlocksByName?.( 'core/post-content' ) ?? [] )
		// Not the one a list of posts repeats for each post.
		.find(
			( id ) =>
				! blockEditor.getBlockParentsByBlockName( id, 'core/query' )
					.length
		);
	return found ?? '';
}

/**
 * Whether the editor could not read a block, or one inside it.
 *
 * @param {Object} block Block.
 * @return {boolean}
 */
function isBroken( block ) {
	return false === block.isValid || block.innerBlocks.some( isBroken );
}

/**
 * The page as it is now, one entry per section.
 *
 * @param {Object[]} blocks    The page's top-level blocks.
 * @param {Function} serialize From `@wordpress/blocks`.
 * @return {{ids: string[], sections: string[], locked: number[]}} Each section's
 *         block ID and markup, and the sections the editor could not read.
 */
export function readSections( blocks, serialize ) {
	return {
		ids: blocks.map( ( { clientId } ) => clientId ),
		sections: blocks.map( ( block ) => serialize( [ block ] ) ),
		locked: blocks.flatMap( ( block, i ) =>
			isBroken( block ) ? [ i ] : []
		),
	};
}

/**
 * The page's new list of blocks.
 *
 * Sections nobody changed are the same objects as before, so anything typed in
 * them since the request was sent is kept, and so is the selection.
 *
 * @param {Object}   sent            What readSections() gave when the request went out.
 * @param {Object[]} blocks          The page's top-level blocks now.
 * @param {Object[]} reply           The server's `sections`: `{from, markup}` in the new order,
 *                                   `from` null for a new one.
 * @param {Object}   tools
 * @param {Function} tools.parse     From `@wordpress/blocks`.
 * @param {Function} tools.serialize From `@wordpress/blocks`.
 * @return {{blocks: Object[]}|{problem: 'moved'|'touched'|'invalid'}}
 *         'moved': sections were added, removed or re-ordered meanwhile.
 *         'touched': a section the change would replace or remove was edited.
 *         'invalid': the editor cannot read the new markup.
 */
export function applySections( sent, blocks, reply, { parse, serialize } ) {
	if (
		blocks.length !== sent.ids.length ||
		blocks.some( ( { clientId }, i ) => clientId !== sent.ids[ i ] )
	) {
		return { problem: 'moved' };
	}

	// A new section comes from nowhere on the page, so its `from` is null.
	const changed = reply
		.filter( ( { from, markup } ) => null !== from && null !== markup )
		.map( ( { from } ) => from );
	const removed = sent.ids
		.map( ( id, i ) => i )
		.filter( ( i ) => ! reply.some( ( { from } ) => from === i ) );
	if (
		[ ...changed, ...removed ].some(
			( i ) => serialize( [ blocks[ i ] ] ) !== sent.sections[ i ]
		)
	) {
		return { problem: 'touched' };
	}

	const next = [];
	for ( const { from, markup } of reply ) {
		if ( null === markup ) {
			next.push( blocks[ from ] );
			continue;
		}
		const parsed = parse( markup );
		if ( 1 !== parsed.length || isBroken( parsed[ 0 ] ) ) {
			return { problem: 'invalid' };
		}
		next.push( parsed[ 0 ] );
	}

	return { blocks: next };
}

/**
 * A post as a waiting change would save it, in the shape applySections() takes.
 * A part the post already holds is kept as it is.
 *
 * @param {Object}   sent            What readSections() gave when it was asked for.
 * @param {string}   saves           The post as it would be saved.
 * @param {Object}   tools
 * @param {Function} tools.parse     From `@wordpress/blocks`.
 * @param {Function} tools.serialize From `@wordpress/blocks`.
 * @return {{from: ?number, markup: ?string}[]} One entry per part, in the new order.
 */
export function savedSections( sent, saves, { parse, serialize } ) {
	const unused = [ ...sent.sections ];
	return parse( saves ).map( ( block ) => {
		const markup = serialize( [ block ] );
		const from = unused.indexOf( markup );
		if ( from < 0 ) {
			return { from: null, markup };
		}
		unused[ from ] = null; // prevent the same section from matching twice
		return { from, markup: null };
	} );
}

/**
 * @param {Element} element One element of a body.
 * @return {string[]} Every address it links to or loads.
 */
const addressesOf = ( element ) =>
	[
		element.getAttribute( 'href' ),
		element.getAttribute( 'src' ),
		element.getAttribute( 'poster' ),
		...( element.getAttribute( 'srcset' )?.split( ',' ) ?? [] ).map(
			( one ) => one.trim().split( /\s+/ )[ 0 ]
		),
		...Array.from(
			( element.getAttribute( 'style' ) ?? '' ).matchAll(
				/url\(\s*['"]?([^'")]+)/g
			),
			( match ) => match[ 1 ]
		),
	].filter( Boolean );

/**
 * Every link and media address that came or went between two bodies.
 *
 * @param {string} before The post as it was.
 * @param {string} after  The post as it will be.
 * @return {{added: string[], removed: string[]}}
 */
export function changedAddresses( before, after ) {
	const read = ( html ) =>
		new Set(
			[
				...new window.DOMParser()
					.parseFromString( html, 'text/html' )
					.querySelectorAll( '*' ),
			].flatMap( addressesOf )
		);
	const was = read( before );
	const will = read( after );
	return {
		added: [ ...will ].filter( ( address ) => ! was.has( address ) ),
		removed: [ ...was ].filter( ( address ) => ! will.has( address ) ),
	};
}
