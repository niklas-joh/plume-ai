import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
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
 * An answer, which has to hold something: a plugin can end a request early.
 *
 * @param {?Object} answer As apiFetch resolves it.
 * @return {Object} It.
 */
const answered = ( answer ) => {
	if ( ! answer ) {
		throw {
			code: 'invalid_json',
			message: __(
				'Your site sent back nothing. Please try again.',
				'plume-pro'
			),
		};
	}
	return answer;
};

/**
 * What to say of a request that failed.
 *
 * @param {Object} thrown As apiFetch throws it.
 * @return {string} The server's words, or ours where it sent a page of its own.
 */
const said = ( thrown ) =>
	getErrorMessage(
		thrown,
		__(
			'Something went wrong on your site. Please try again.',
			'plume-pro'
		)
	);

const ask = async () => answered( await apiFetch( { path: PATH } ) );

/**
 * The set-up as the server has it. Every answer replaces it, also one that
 * refuses a change, and only one request of a kind runs at a time.
 *
 * A tick shows at once. While one save runs, the newest wish waits and is sent
 * after it, and every other request waits for the last of them.
 *
 * @return {{state: ?Object, busy: Object, error: string, send: Function, tick: Function, saving: Function, refresh: Function, clearError: Function}} `send( kind, options )`
 *         resolves to `{ answer }`, `{ error }`, `{ lost: true }`, or null while one of that kind runs.
 *         `tick( pages )` takes page name => ticked. `saving()` is null, or
 *         resolves to whether the ticks were kept.
 */
export function useSetup() {
	const [ state, setState ] = useState( null );
	const [ busy, setBusy ] = useState( {} );
	const [ error, setError ] = useState( '' );
	const [ wish, setWish ] = useState( {} );
	const running = useRef( new Set() );
	// Read by requests that wait, before React has drawn what arrived.
	const latest = useRef( null );
	const wishes = useRef( {} );
	const kept = useRef( null );

	// An answer to an older request must not undo a newer change. Another set-up
	// starts its versions again, so its ID tells it apart.
	const take = useCallback( ( next, replace ) => {
		const now = latest.current;
		if (
			replace ||
			! now ||
			next.id !== now.id ||
			next.version >= now.version
		) {
			latest.current = next;
			setState( next );
		}
	}, [] );

	const send = useCallback(
		async ( kind, { method = 'POST', path = '', data, replace } = {} ) => {
			if ( running.current.has( kind ) ) {
				return null;
			}
			running.current.add( kind );
			setBusy( ( now ) => ( { ...now, [ kind ]: true } ) );
			try {
				let body = data;
				if ( 'ticks' !== kind && kept.current ) {
					// The failed save has said why, and put the boxes back.
					if ( ! ( await kept.current ) ) {
						// Sentinel: setError already surfaced the message; .error.code is intentionally absent.
						return { error: {} };
					}
					if ( body?.version !== undefined ) {
						body = { ...body, version: latest.current.version };
					}
				}
				setError( '' );
				const answer = answered(
					await apiFetch( {
						path: PATH + path,
						method,
						data: body,
					} )
				);
				take( answer, replace );
				return { answer };
			} catch ( thrown ) {
				if (
					isLost( thrown ) &&
					[ 'plan', 'read', 'write' ].includes( kind )
				) {
					return { lost: true };
				}
				if ( thrown?.data?.state ) {
					take( thrown.data.state );
				}
				// A page somebody else is writing shows as "still writing".
				if ( 'plume_setup_writing' !== thrown?.code ) {
					setError( said( thrown ) );
				}
				// It may have changed things before it failed.
				if ( ! thrown?.data?.state && isLost( thrown ) ) {
					await ask().then( take, () => {} );
				}
				return { error: thrown };
			} finally {
				running.current.delete( kind );
				setBusy( ( now ) => ( { ...now, [ kind ]: false } ) );
			}
		},
		[ take ]
	);

	const save = useCallback( async () => {
		let saved = true;
		while ( saved && Object.keys( wishes.current ).length ) {
			const sent = wishes.current;
			const got = await send( 'ticks', {
				path: '/choices',
				data: { version: latest.current.version, pages: sent },
			} );
			saved = !! got.answer;
			// What was changed again since it was sent is still wanted.
			wishes.current = saved
				? Object.fromEntries(
						Object.entries( wishes.current ).filter(
							( [ name, ticked ] ) => sent[ name ] !== ticked
						)
					)
				: {};
			setWish( wishes.current );
		}
		kept.current = null;
		return saved;
	}, [ send ] );

	const tick = useCallback(
		( pages ) => {
			wishes.current = { ...wishes.current, ...pages };
			setWish( wishes.current );
			kept.current ??= save();
		},
		[ save ]
	);
	const saving = useCallback( () => kept.current, [] );

	// Leaving the admin screen would drop a tick that is still to be sent.
	useEffect( () => {
		const warn = ( event ) => kept.current && event.preventDefault();
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [] );

	const refresh = useCallback( async () => {
		try {
			take( await ask() );
			return true;
		} catch ( thrown ) {
			if ( ! isLost( thrown ) ) {
				setError( said( thrown ) );
			}
			return false;
		}
	}, [ take ] );

	useEffect( () => {
		refresh();
	}, [ refresh ] );

	const clearError = useCallback( () => setError( '' ), [] );

	const shown = useMemo(
		() =>
			Object.keys( wish ).length
				? {
						...state,
						pages: state.pages.map( ( page ) =>
							page.name in wish
								? { ...page, wanted: wish[ page.name ] }
								: page
						),
					}
				: state,
		[ state, wish ]
	);

	return {
		state: shown,
		busy,
		error,
		send,
		tick,
		saving,
		refresh,
		clearError,
	};
}
