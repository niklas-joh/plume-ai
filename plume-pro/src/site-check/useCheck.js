import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import { getErrorMessage } from '../../../src/shared/errors';

export const PATH = '/plume-pro/v1/site-check';

// How often a running check is asked how far it is.
const POLL_MS = 3000;

/**
 * An answer, which has to hold something: a plugin can end a request early.
 *
 * @param {?Object} answer As apiFetch resolves it.
 * @return {Object} It.
 */
const answered = ( answer ) => {
	if ( ! answer?.status ) {
		throw new Error();
	}
	return answer;
};

const reason = ( thrown ) =>
	getErrorMessage(
		thrown,
		__(
			'Something went wrong on your site. Please try again.',
			'plume-pro'
		)
	);

/**
 * The check as the server has it. A first visit starts one, and a running one is
 * asked about until it ends. The check itself runs on the site, so closing the
 * screen changes nothing.
 *
 * @return {Object} `view`, `busy`, `error`, `send( kind, data )`, which resolves to
 *                  the answer or null, `write( id, again )`, which resolves to
 *                  `{ text }` or `{ error }`, `check( address )` and `clearError`.
 */
export function useCheck() {
	const [ view, setView ] = useState( null );
	const [ busy, setBusy ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const running = useRef( false );
	const started = useRef( false );

	const refresh = useCallback( async () => {
		try {
			const answer = answered( await apiFetch( { path: PATH } ) );
			setView( answer );
			return answer;
		} catch ( thrown ) {
			setError( reason( thrown ) );
			return null;
		}
	}, [] );

	const send = useCallback(
		async ( kind, data = {} ) => {
			if ( running.current ) {
				return null;
			}
			running.current = true;
			setBusy( kind );
			setError( '' );
			try {
				const answer = answered(
					await apiFetch( {
						path: `${ PATH }/${ kind }`,
						method: 'POST',
						data,
					} )
				);
				setView( answer );
				return answer;
			} catch ( thrown ) {
				await refresh();
				setError( reason( thrown ) );
				return null;
			} finally {
				running.current = false;
				setBusy( '' );
			}
		},
		[ refresh ]
	);

	useEffect( () => {
		refresh().then( ( answer ) => {
			if (
				'none' === answer?.status &&
				! answer.blocked &&
				! started.current
			) {
				started.current = true;
				send( 'start' );
			}
		} );
	}, [ refresh, send ] );

	const polling = 'running' === view?.status;
	useEffect( () => {
		if ( ! polling ) {
			return undefined;
		}
		const timer = window.setInterval( refresh, POLL_MS );
		return () => window.clearInterval( timer );
	}, [ polling, refresh ] );

	const write = useCallback( async ( id, again ) => {
		try {
			const { text } = await apiFetch( {
				path: `${ PATH }/write`,
				method: 'POST',
				data: { id, again },
			} );
			return text ? { text } : { error: reason() };
		} catch ( thrown ) {
			return { error: reason( thrown ), code: thrown?.code };
		}
	}, [] );

	const check = useCallback( async ( address ) => {
		try {
			return await apiFetch( {
				path: `${ PATH }/address`,
				method: 'POST',
				data: { address },
			} );
		} catch ( thrown ) {
			return { error: reason( thrown ) };
		}
	}, [] );

	const clearError = useCallback( () => setError( '' ), [] );

	return { view, busy, error, send, write, check, clearError };
}
