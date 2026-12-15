import { useCallback, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { normalisePrefs } from './homeMoves';

/** User meta that holds the preferences; registered in HomePrefs::register_meta(). */
export const HOME_PREFS_META_KEY = 'plume_home_prefs';

/**
 * The person's home screen preferences, saved as they change.
 *
 * Starts from what the server localised. Each change updates the screen at once and
 * is saved through core's `users/me` route, with `keepalive` so a click that also
 * leaves the page still saves. A failed save is silent: the change then lasts until
 * the page is reloaded.
 *
 * @param {Object} initial Preferences localised by PHP.
 * @return {[Object, Function]} The preferences and `update( change )`, where `change` is a function
 *                              from the current preferences to the new ones.
 *
 * @example
 * const [ prefs, update ] = useHomePrefs( home.prefs );
 * update( ( current ) => ( { ...current, setupHidden: true } ) );
 */
export default function useHomePrefs( initial ) {
	const [ prefs, setPrefs ] = useState( () => normalisePrefs( initial ) );
	const latest = useRef( prefs );

	const update = useCallback( ( change ) => {
		const next = normalisePrefs( change( latest.current ) );
		latest.current = next;
		setPrefs( next );
		try {
			const request = apiFetch( {
				path: '/wp/v2/users/me',
				method: 'POST',
				data: { meta: { [ HOME_PREFS_META_KEY ]: next } },
				keepalive: true,
			} );
			if ( request && typeof request.catch === 'function' ) {
				request.catch( () => {} );
			}
		} catch {
			// Preferences are a convenience and must never break the screen.
		}
	}, [] );

	return [ prefs, update ];
}
