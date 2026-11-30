/**
 * Flatten DiffBlocks into a single list of paragraph rows so that every
 * paragraph — unchanged, removed, added, or an inline word-diff — is an
 * independently selectable, commentable unit rendered with uniform typography.
 * Change is conveyed only by the red (removed) / green (added) markers, not by
 * any per-block background or border.
 *
 * Inline rows also keep both sides (`before`/`after`) so consumers without
 * comments (InlineDiff) can give screen readers a plain before/after text,
 * since most screen readers do not announce `<del>`/`<ins>`.
 *
 * @param {Array} blocks computeDiff output.
 * @return {Array<{id: string, kind: 'unchanged'|'removed'|'added'|'inline', html: string, before?: string, after?: string}>} Rows in display order.
 */
export function toDiffRows( blocks ) {
	const rows = [];
	blocks.forEach( ( block ) => {
		block.unchanged.forEach( ( para, i ) => {
			rows.push( {
				id: `${ block.id }-u${ i }`,
				kind: 'unchanged',
				html: para,
			} );
		} );
		if ( block.inlineHtml ) {
			rows.push( {
				id: block.id,
				kind: 'inline',
				html: block.inlineHtml,
				before: block.removedText,
				after: block.addedText,
			} );
			return;
		}
		if ( block.removedText ) {
			rows.push( {
				id: `${ block.id }-r`,
				kind: 'removed',
				html: block.removedText,
			} );
		}
		if ( block.addedText ) {
			rows.push( { id: block.id, kind: 'added', html: block.addedText } );
		}
	} );
	return rows;
}
