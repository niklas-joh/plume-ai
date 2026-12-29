import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { parse, serialize } from '@wordpress/blocks';
import { useRegistry, useSelect } from '@wordpress/data';
import { applySections, pageRoot, readSections } from './applyChange';
import sectionName from './sectionName';

/**
 * Which blocks the page is made of now.
 *
 * @param {Object} blockEditor The block editor's selectors.
 * @return {string[]} Their ids, in order.
 */
const pageIds = ( blockEditor ) =>
	blockEditor
		.getBlocks( pageRoot( blockEditor ) )
		.map( ( { clientId } ) => clientId );

/**
 * Gives the open page another design, and remembers each change made so that the
 * panel can name the design the page is in, also after an undo.
 *
 * Kept by the chat column, which stays mounted, so that closing the chat or the
 * settings loses nothing.
 *
 * @param {?Object} data `plumeData.pageDesign`, where the page can have one.
 * @return {Object} `current` (the change the page still shows, or undefined),
 *         `unchanged` (why the last choice changed nothing, or null), `isDirty`,
 *         `canUndo`, `apply( designId )` and `undo()`.
 */
export default function useChangeDesign( data ) {
	const registry = useRegistry();
	const [ changes, setChanges ] = useState( [] );
	const [ unchanged, setUnchanged ] = useState( null );

	const { current, stayed, isDirty, canUndo } = useSelect(
		( select ) => {
			if ( ! changes.length && ! unchanged ) {
				return {};
			}
			const blockEditor = select( 'core/block-editor' );
			const ids = pageIds( blockEditor );
			// The newest change still on the page, whatever has been added or moved
			// around it since. An undo takes its sections away again.
			const found = [ ...changes ]
				.reverse()
				.find( ( change ) =>
					change.added.some( ( id ) => ids.includes( id ) )
				);
			const editor = select( 'core/editor' );
			return {
				current: found,
				// Why the last choice changed nothing, while the page is as it was then.
				stayed: unchanged?.ids === ids.join() ? unchanged : null,
				isDirty: editor.isEditedPostDirty(),
				canUndo: found?.after === editor.getEditedPostContent(),
			};
		},
		[ changes, unchanged ]
	);

	/**
	 * Puts the page into a design. Nothing is saved.
	 *
	 * @param {string} designId The design.
	 * @return {Promise<void>} Rejects with a message for the person.
	 */
	async function apply( designId ) {
		const blockEditor = registry.select( 'core/block-editor' );
		const root = pageRoot( blockEditor );
		const before = blockEditor.getBlocks( root );
		const sent = readSections( before, serialize );
		setUnchanged( null );

		const reply = await apiFetch( {
			path: `/plume/v1/page-design/${ data.postId }`,
			method: 'POST',
			data: { design: designId, sections: sent.sections },
		} );
		const left = reply.left.map(
			( i ) =>
				sectionName( before[ i ] ) ||
				before[ i ].attributes.metadata?.name ||
				__( 'Untitled section', 'plume' )
		);
		if ( ! reply.sections ) {
			setUnchanged( {
				ids: pageIds( blockEditor ).join(),
				message: reply.message,
				left,
			} );
			return;
		}

		const held = blockEditor.getBlocks( root );
		const outcome = applySections( sent, held, reply.sections, {
			parse,
			serialize,
		} );
		if ( outcome.problem ) {
			throw new Error(
				'invalid' === outcome.problem
					? __(
							'The editor could not read the new design, so your page is as it was.',
							'plume'
						)
					: __(
							'The page was edited while its design was being changed, so nothing was changed. Try again.',
							'plume'
						)
			);
		}
		registry
			.dispatch( 'core/block-editor' )
			.replaceInnerBlocks( root, outcome.blocks, false );
		const change = {
			// The sections drawn anew, by which the page is known to show this change.
			added: outcome.blocks
				.filter( ( block ) => ! held.includes( block ) )
				.map( ( { clientId } ) => clientId ),
			after: registry.select( 'core/editor' ).getEditedPostContent(),
			design: reply.design,
			name: reply.name,
			swatch: reply.swatch,
			left,
		};
		setChanges( ( earlier ) => [ ...earlier, change ] );
	}

	return {
		current,
		unchanged: stayed,
		isDirty,
		canUndo,
		apply,
		undo: () => registry.dispatch( 'core/editor' ).undo(),
	};
}
