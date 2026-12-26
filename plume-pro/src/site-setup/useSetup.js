import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { getErrorMessage } from '../../../src/shared/errors';

export const PATH = '/plume-pro/v1/site-setup';

// How often the state is asked for while something is being written elsewhere.
export const POLL_MS = 10000;

/**
 * Whether a request was given up on, so that the server may still be working.
 *
 * @param {Object} error As apiFetch throws it.
 * @return {boolean} True for a lost connection, a gateway page or a server error.
 */
const isLost = ( error ) =>
	[ 'fetch_error', 'invalid_json' ].includes( error?.code ) ||
	error?.data?.status >= 500;

/**
 * The set-up as the server has it. Every answer replaces it, also one that
 * refuses a change, and only one request of a kind runs at a time.
 *
 * @return {{state: ?Object, busy: Object, error: string, send: Function, refresh: Function, clearError: Function}} `send( kind, options )`
 *         resolves to `{ answer }`, `{ error }`, `{ lost: true }`, or null while one of that kind runs.
 */
export function useSetup() {
	const [ state, setState ] = useState( null );
	const [ busy, setBusy ] = useState( {} );
	const [ error, setError ] = useState( '' );
	const running = useRef( new Set() );

	// An answer to an older request must not undo a newer change.
	const take = useCallback( ( next, replace ) => {
		setState( ( now ) =>
			! replace && now && next.version < now.version ? now : next
		);
	}, [] );

	const send = useCallback(
		async ( kind, { method = 'POST', path = '', data, replace } = {} ) => {
			if ( running.current.has( kind ) ) {
				return null;
			}
			running.current.add( kind );
			setBusy( ( now ) => ( { ...now, [ kind ]: true } ) );
			setError( '' );
			try {
				const answer = await apiFetch( {
					path: PATH + path,
					method,
					data,
				} );
				take( answer, replace );
				return { answer };
			} catch ( thrown ) {
				if (
					isLost( thrown ) &&
					[ 'plan', 'write' ].includes( kind )
				) {
					return { lost: true };
				}
				if ( thrown?.data?.state ) {
					take( thrown.data.state );
				}
				// A page somebody else is writing shows as "still writing".
				if ( 'plume_setup_writing' !== thrown?.code ) {
					setError( getErrorMessage( thrown ) );
				}
				return { error: thrown };
			} finally {
				running.current.delete( kind );
				setBusy( ( now ) => ( { ...now, [ kind ]: false } ) );
			}
		},
		[ take ]
	);

	const refresh = useCallback( async () => {
		try {
			take( await apiFetch( { path: PATH } ) );
			return true;
		} catch ( thrown ) {
			if ( ! isLost( thrown ) ) {
				setError( getErrorMessage( thrown ) );
			}
			return false;
		}
	}, [ take ] );

	useEffect( () => {
		refresh();
	}, [ refresh ] );

	const clearError = useCallback( () => setError( '' ), [] );

	return { state, busy, error, send, refresh, clearError };
}
