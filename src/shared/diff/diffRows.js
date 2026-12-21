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
	MARKUP: 'markup',
};

/**
 * Flatten DiffBlocks into a single list of paragraph rows so that every
 * paragraph — unchanged, removed, added, or an inline word-diff — is an
 * independently selectable, commentable unit rendered with uniform typography.
 * Change is conveyed only by the red (removed) / green (added) markers, not by
 * any per-block background or border.
 *
 * A markup row is a block whose words are unchanged but whose links, images or
 * formatting are not: it shows the new version. `details` lists what the words
 * do not show, and is set only when there is something to list.
 *
 * Inline rows also keep both sides (`before`/`after`) so consumers without
 * comments (InlineDiff) can give screen readers a plain before/after text,
 * since most screen readers do not announce `<del>`/`<ins>`.
 *
 * @param {Array} blocks computeDiff output.
 * @return {Array<{id: string, kind: 'unchanged'|'removed'|'added'|'inline'|'markup', html: string, before?: string, after?: string, details?: Array<Object>}>} Rows in display order.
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
		const notes = block.details?.length ? { details: block.details } : {};
		if ( block.sameText ) {
			rows.push( {
				id: block.id,
				kind: ROW_KINDS.MARKUP,
				html: block.addedText,
				...notes,
			} );
			return;
		}
		if ( block.inlineHtml ) {
			rows.push( {
				id: block.id,
				kind: ROW_KINDS.INLINE,
				html: block.inlineHtml,
				before: block.removedText,
				after: block.addedText,
				...notes,
			} );
			return;
		}
		if ( block.removedText ) {
			rows.push( {
				id: `${ block.id }-r`,
				kind: ROW_KINDS.REMOVED,
				html: block.removedText,
				// With a replacement the notes go on the added row instead.
				...( block.addedText ? {} : notes ),
			} );
		}
		if ( block.addedText ) {
			rows.push( {
				id: block.id,
				kind: ROW_KINDS.ADDED,
				html: block.addedText,
				...notes,
			} );
		}
	} );
	return rows;
}
