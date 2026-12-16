import { useCallback, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';

const BASE = '/plume/v1/weekly-briefing';

/**
 * The weekly briefing switch and its "Run it now" button.
 *
 * One request runs at a time, so a double click cannot send a second one. Every rule is decided on the
 * server, and this hook shows what came back: the new state, or the server's own sentence on a refusal.
 *
 * @param {?Object} initial State from the page, or null for someone who may not change the switch.
 * Both actions resolve to true when the server accepted the request and false when it refused it or one was already running.
 *
 * @return {{state: ?Object, busy: boolean, error: string, started: boolean, setEnabled: Function, runNow: Function}} State and controls.
 */
export function useWeeklyBriefing( initial ) {
	const [ state, setState ] = useState( initial );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ started, setStarted ] = useState( false );
	const running = useRef( false );

	const send = useCallback( async ( path, data, onDone ) => {
		if ( running.current ) {
			return false;
		}
		running.current = true;
		setBusy( true );
		setError( '' );
		try {
			const body = await apiFetch( { path, method: 'POST', data } );
			setState( body );
			onDone?.();
			return true;
		} catch ( failure ) {
			setError( failure?.message || failure?.error || '' );
			return false;
		} finally {
			running.current = false;
			setBusy( false );
		}
	}, [] );

	const setEnabled = useCallback(
		( enabled ) => {
			setStarted( false );
			return send( BASE, { enabled } );
		},
		[ send ]
	);

	const runNow = useCallback(
		() => send( `${ BASE }/run`, undefined, () => setStarted( true ) ),
		[ send ]
	);

	return { state, busy, error, started, setEnabled, runNow };
}
