import { useCallback, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';

/**
 * Ideas for the empty days, asked for on request.
 *
 * Nothing is stored: the ideas live in this state until the screen is left. One request runs
 * at a time, so a second press while one is running is ignored (the server also refuses a
 * double call, because each call can cost credits). Skipping an idea removes it from the list
 * only.
 *
 * @return {{ideas: Object[], loading: boolean, error: ?Object, asked: boolean, request: Function, skip: Function, close: Function}} Controls.
 */
export function useSuggestions() {
	const [ state, setState ] = useState( {
		ideas: [],
		loading: false,
		error: null,
		asked: false,
	} );
	const running = useRef( false );

	const request = useCallback( async () => {
		if ( running.current ) {
			return;
		}
		running.current = true;
		setState( { ideas: [], loading: true, error: null, asked: true } );
		try {
			const body = await apiFetch( {
				path: '/plume/v1/calendar/suggestions',
				method: 'POST',
			} );
			setState( {
				ideas: Array.isArray( body?.suggestions )
					? body.suggestions
					: [],
				loading: false,
				error: null,
				asked: true,
			} );
		} catch ( error ) {
			setState( { ideas: [], loading: false, error, asked: true } );
		} finally {
			running.current = false;
		}
	}, [] );

	const skip = useCallback(
		( date ) =>
			setState( ( s ) => ( {
				...s,
				ideas: s.ideas.filter( ( idea ) => idea.date !== date ),
			} ) ),
		[]
	);

	const close = useCallback(
		() =>
			setState( {
				ideas: [],
				loading: false,
				error: null,
				asked: false,
			} ),
		[]
	);

	return { ...state, request, skip, close };
}
