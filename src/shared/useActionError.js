import { useState } from '@wordpress/element';
import { isOutOfCreditsError } from './credits';
import { getErrorMessage } from './errors';

/**
 * What a screen shows when an action fails: the out-of-credits notice or a message.
 *
 * @return {{error: ?string, outOfCredits: boolean, setError: Function, handle: Function, clear: Function}}
 *         `handle( error, fallback )` classifies the error and routes to either
 *         `setOutOfCredits` or `setError`, `setError()` sets or removes the
 *         message alone, and `clear()` removes both.
 *
 * @example
 * const { error, outOfCredits, handle, clear } = useActionError();
 * clear();
 * try {
 *     await apiFetch( request );
 * } catch ( e ) {
 *     show( e, __( 'Generation failed.', 'plume' ) );
 * }
 */
export function useActionError() {
	const [ error, setError ] = useState( null );
	const [ outOfCredits, setOutOfCredits ] = useState( false );

	const handle = ( thrown, fallback ) => {
		if ( isOutOfCreditsError( thrown ) ) {
			setOutOfCredits( true );
		} else {
			setError( getErrorMessage( thrown, fallback ) );
		}
	};

	const clear = () => {
		setError( null );
		setOutOfCredits( false );
	};

	return { error, outOfCredits, setError, handle, clear };
}
