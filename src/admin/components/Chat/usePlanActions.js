/**
 * What the buttons of a pane beside the chat share: saving, discarding and saying why not.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';

/**
 * The state of the buttons of one waiting plan.
 *
 * @param {Object}   plan   Waiting plan.
 * @param {string}   plan.id Plan ID.
 * @param {Function} onGone Called when the plan is no longer kept.
 * @return {{isSaving: boolean, error: ?string, setError: Function, dialog: ?string, setDialog: Function, run: Function, discard: Function}}
 *         `run( task, done, failed )` calls `done` with the answer of `task`, or `failed` with its error.
 */
export default function usePlanActions( plan, onGone ) {
	const [ isSaving, setIsSaving ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ dialog, setDialog ] = useState( null );

	// The plan on screen now, for answers that arrive after it was replaced.
	const planId = useRef( plan.id );
	useEffect( () => {
		planId.current = plan.id;
		setError( null );
		setDialog( null );
		// A newer version starts with its buttons free, whatever the last one was doing.
		setIsSaving( false );
	}, [ plan.id ] );

	async function run( task, done, failed ) {
		setDialog( null );
		setError( null );
		setIsSaving( true );
		try {
			done( await task() );
		} catch ( err ) {
			// Nothing about a version that was replaced belongs on the newer one.
			if ( planId.current !== plan.id ) {
				return;
			}
			if ( err?.data?.status === 404 ) {
				onGone();
				return;
			}
			setError(
				err?.message ??
					__( 'Something went wrong. Please try again.', 'plume' )
			);
			setIsSaving( false );
			failed?.( err );
		}
	}

	function discard( onDiscarded ) {
		return run(
			() =>
				apiFetch( {
					path: `/plume/v1/plans/${ plan.id }`,
					method: 'DELETE',
				} ),
			() => onDiscarded()
		);
	}

	return { isSaving, error, setError, dialog, setDialog, run, discard };
}
