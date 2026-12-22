import { useState, useRef, useCallback } from '@wordpress/element';

/**
 * The passage comments on a proposed update, saved and still being typed.
 *
 * @param {Function} setDrawerState Moves the drawer between its states.
 * @return {Object} The comments and the handlers DiffView takes.
 */
export default function useReviewComments( setDrawerState ) {
	const [ comments, setComments ] = useState( [] );
	const [ unsavedBlockIds, setUnsavedBlockIds ] = useState( new Set() );
	const commentIdRef = useRef( 0 );

	const handleAddComment = useCallback( () => {
		// DiffView calls this after a selection — CommentThread handles the UI.
		// Ensure the state transition happens so the footer updates.
		setDrawerState( ( prev ) =>
			prev === 'reviewing' ? 'commenting' : prev
		);
	}, [ setDrawerState ] );

	const handleSaveComment = useCallback(
		( diffBlockId, selectedText, text ) => {
			setComments( ( prev ) => [
				...prev,
				{
					id: `c-${ ++commentIdRef.current }`,
					diffBlockId,
					selectedText,
					text,
					saved: true,
				},
			] );
		},
		[]
	);

	const handleDeleteComment = useCallback( ( commentId ) => {
		setComments( ( prev ) => prev.filter( ( c ) => c.id !== commentId ) );
	}, [] );

	const handleUnsavedChange = useCallback( ( diffBlockId, hasDirty ) => {
		setUnsavedBlockIds( ( prev ) => {
			const next = new Set( prev );
			if ( hasDirty ) {
				next.add( diffBlockId );
			} else {
				next.delete( diffBlockId );
			}
			return next;
		} );
	}, [] );

	/**
	 * Drops every comment, for a plan that has been revised.
	 */
	function clearComments() {
		setComments( [] );
		setUnsavedBlockIds( new Set() );
	}

	return {
		comments,
		unsavedBlockIds,
		handleAddComment,
		handleSaveComment,
		handleDeleteComment,
		handleUnsavedChange,
		clearComments,
	};
}
