import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import { getErrorMessage } from '../../../src/shared/errors';

export const PATH = '/plume-pro/v1/site-words';

// How often the view is asked for while another tab is checking sentences.
const POLL_MS = 4000;

// More requests than any change needs, so that a fault cannot loop for ever.
const MOST = 100;

/**
 * The next request of a job that takes several, or null when it is over.
 */
export const NEXT = {
	judge: ( view, before ) =>
		'review' === view.step &&
		view.unjudged > 0 &&
		view.unjudged !== before?.unjudged &&
		! view.stopped &&
		! view.judging
			? { version: view.version }
			: null,
	change: ( view ) =>
		'changing' === view.step && ! view.record?.back
			? { version: view.version, ticks: [] }
			: null,
	'put-back': ( view ) =>
		view.record?.back && view.record.unfinished
			? { id: view.record.id }
			: null,
};

/**
 * An answer, which has to hold something: a plugin can end a request early.
 *
 * @param {?Object} answer As apiFetch resolves it.
 * @return {Object} It.
 */
const answered = ( answer ) => {
	if ( ! answer?.step ) {
		throw new Error();
	}
	return answer;
};

/**
 * The change as the server has it. Every answer replaces it, and one request
 * runs at a time.
 *
 * @return {{view: ?Object, busy: string, error: string, send: Function, clearError: Function}} `send( kind, data )`
 *         posts to the route of that name, again for as long as the job goes on,
 *         and resolves to whether it went through.
 */
export function useWords() {
	const [ view, setView ] = useState( null );
	const [ busy, setBusy ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const running = useRef( false );

	const refresh = useCallback( async () => {
		try {
			setView( answered( await apiFetch( { path: PATH } ) ) );
		} catch ( thrown ) {
			setError(
				getErrorMessage(
					thrown,
					__(
						'Your site could not be reached. Please reload this page.',
						'plume-pro'
					)
				)
			);
		}
	}, [] );

	useEffect( () => {
		refresh();
	}, [ refresh ] );

	const send = useCallback(
		async ( kind, data = {} ) => {
			if ( running.current ) {
				return false;
			}
			running.current = true;
			setBusy( kind );
			setError( '' );
			try {
				let body = data;
				let before = null;
				for ( let turn = 0; body && turn < MOST; turn++ ) {
					const answer = answered(
						await apiFetch( {
							path: `${ PATH }/${ kind }`,
							method: 'POST',
							data: body,
						} )
					);
					setView( answer );
					body = NEXT[ kind ]?.( answer, before ) ?? null;
					before = answer;
				}
				return true;
			} catch ( thrown ) {
				// The refresh first: it keeps the message below on screen.
				await refresh();
				setError(
					getErrorMessage(
						thrown,
						__(
							'Something went wrong on your site. Please try again.',
							'plume-pro'
						)
					)
				);
				return false;
			} finally {
				running.current = false;
				setBusy( '' );
			}
		},
		[ refresh ]
	);

	// Leaving would stop a change half way. It can be carried on, but say so first.
	useEffect( () => {
		const warn = ( event ) =>
			[ 'change', 'put-back' ].includes( busy ) && event.preventDefault();
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ busy ] );

	const elsewhere = !! view?.judging && ! busy;
	useEffect( () => {
		if ( ! elsewhere ) {
			return undefined;
		}
		const timer = window.setInterval( refresh, POLL_MS );
		return () => window.clearInterval( timer );
	}, [ elsewhere, refresh ] );

	const clearError = useCallback( () => setError( '' ), [] );

	return { view, busy, error, send, clearError };
}
