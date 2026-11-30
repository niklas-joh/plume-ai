/**
 * Row kind values produced by toDiffRows and consumed by diff renderers.
 * Using these constants avoids silent typo mismatches across producer/consumer.
 *
 * Note: ROW_KINDS.INLINE rows render with the CSS modifier `--changed`, not
 * `--inline` — the name reflects the data model (word-level inline diff), not
 * the visual state.
 */
export const ROW_KINDS = {
	INLINE: 'inline',
	UNCHANGED: 'unchanged',
	REMOVED: 'removed',
	ADDED: 'added',
};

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
				kind: ROW_KINDS.UNCHANGED,
				html: para,
			} );
		} );
		if ( block.inlineHtml ) {
			rows.push( {
				id: block.id,
				kind: ROW_KINDS.INLINE,
				html: block.inlineHtml,
				before: block.removedText,
				after: block.addedText,
			} );
			return;
		}
		if ( block.removedText ) {
			rows.push( {
				id: `${ block.id }-r`,
				kind: ROW_KINDS.REMOVED,
				html: block.removedText,
			} );
		}
		if ( block.addedText ) {
			rows.push( {
				id: block.id,
				kind: ROW_KINDS.ADDED,
				html: block.addedText,
			} );
		}
	} );
	return rows;
}
