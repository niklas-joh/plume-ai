import { useCallback, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import { isAheadEnough } from './dateMath';
import { buildPatch, undoPatch, undoRecord, undoTooLate } from './moves';

const FIELDS = 'id,title,status,date,date_gmt,modified,link';

/** Actions that leave a post scheduled, so the five minute rule applies. */
const NEEDS_LEAD = [ 'reschedule', 'schedule' ];

/**
 * Write a post through the core posts route.
 *
 * @param {number} id   Post id.
 * @param {Object} data Fields to change.
 * @return {Promise<Object>} The saved post.
 */
const write = ( id, data ) =>
	apiFetch( {
		path: `/wp/v2/posts/${ id }?context=edit&_fields=${ FIELDS }`,
		method: 'POST',
		data,
	} );

/**
 * Writes for the calendar: move, reschedule, send back to drafts, publish now, undo.
 *
 * Every write is one request to core's own posts route, so WordPress's `edit_post`
 * and `publish_posts` checks stay the authority. Nothing is changed on screen
 * before the server answers, so there is nothing to roll back: the answer
 * replaces the post through `applyUpdate`. One write runs at a time; a second
 * request while one is running is ignored.
 *
 * `result` holds the latest success, with an undo record unless the action cannot
 * be undone (publishing). It is replaced by every newer action, so Undo only ever
 * means the last one.
 *
 * @param {Object}   options
 * @param {number}   options.minLeadMinutes Minimum minutes ahead for a scheduled post (from the server).
 * @param {Function} options.applyUpdate    `( post ) => void`, puts the saved post into the lists.
 * @return {{busy: boolean, result: ?Object, error: ?Object, run: Function, undo: Function, clearResult: Function, clearError: Function}} Controls.
 */
export function usePostMoves( { minLeadMinutes, applyUpdate } ) {
	const [ busy, setBusy ] = useState( false );
	const [ result, setResult ] = useState( null );
	const [ error, setError ] = useState( null );
	const running = useRef( false );

	const guarded = useCallback( async ( task ) => {
		if ( running.current ) {
			return;
		}
		running.current = true;
		setBusy( true );
		setError( null );
		try {
			await task();
		} catch ( thrown ) {
			setError( thrown );
		} finally {
			running.current = false;
			setBusy( false );
		}
	}, [] );

	const run = useCallback(
		( post, action, local = '' ) =>
			guarded( async () => {
				// The clock is read at the press, not at render, so an open page
				// cannot offer a time that has passed.
				if (
					NEEDS_LEAD.includes( action ) &&
					! isAheadEnough( local, Date.now(), minLeadMinutes )
				) {
					throw new Error(
						__(
							'Choose a date and time a few minutes in the future.',
							'plume-pro'
						)
					);
				}
				const saved = await write(
					post.id,
					buildPatch( action, local )
				);
				applyUpdate( saved );
				setResult( {
					action,
					post: saved,
					record:
						'publishNow' === action
							? null
							: undoRecord( post, saved ),
				} );
			} ),
		[ guarded, minLeadMinutes, applyUpdate ]
	);

	const undo = useCallback(
		() =>
			guarded( async () => {
				const record = result?.record;
				if ( ! record ) {
					return;
				}
				if ( undoTooLate( record, Date.now(), minLeadMinutes ) ) {
					setResult( null );
					throw new Error(
						__(
							'That time has passed, so the post stays as it is now.',
							'plume-pro'
						)
					);
				}
				const saved = await write( record.id, undoPatch( record ) );
				applyUpdate( saved );
				setResult( { action: 'undo', post: saved, record: null } );
			} ),
		[ guarded, result, minLeadMinutes, applyUpdate ]
	);

	return {
		busy,
		result,
		error,
		run,
		undo,
		clearResult: useCallback( () => setResult( null ), [] ),
		clearError: useCallback( () => setError( null ), [] ),
	};
}
