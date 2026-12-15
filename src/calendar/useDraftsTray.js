import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { isUndatedDraft, TRAY_MAX_PAGES, trayPath } from './dateMath';

/**
 * Drafts and pending posts that have no date, most recently edited first.
 *
 * Page 1 reveals how many pages exist; up to TRAY_MAX_PAGES are read, the rest
 * together. `capped` is true when more pages exist than were read, so the tray
 * cannot claim to show every undated draft.
 *
 * @param {Object}  options
 * @param {boolean} options.canEditOthers Whether the user may edit others' posts.
 * @param {number}  options.userId        Current user, used when they may not.
 * `applyUpdate( post )` puts a post the server just saved into the tray: it leaves when
 * it is no longer an undated draft (given a date, scheduled, published), and joins at
 * the top when it becomes one.
 *
 * @return {{drafts: Object[], loading: boolean, error: ?Object, capped: boolean, reload: Function, applyUpdate: Function}} Result.
 */
export function useDraftsTray( { canEditOthers, userId } ) {
	const [ state, setState ] = useState( {
		drafts: [],
		loading: true,
		error: null,
		capped: false,
	} );
	const [ attempt, setAttempt ] = useState( 0 );
	const latestToken = useRef( 0 );

	useEffect( () => {
		const token = ++latestToken.current;
		const request = ( page ) =>
			apiFetch( {
				path: trayPath( { canEditOthers, userId, page } ),
				parse: false,
			} );

		setState( ( s ) => ( { ...s, loading: true, error: null } ) );
		( async () => {
			try {
				const head = await request( 1 );
				const total =
					Number( head.headers.get( 'X-WP-TotalPages' ) ) || 1;
				const rest = await Promise.all(
					Array.from(
						{ length: Math.min( total, TRAY_MAX_PAGES ) - 1 },
						( _, i ) => request( i + 2 ).then( ( r ) => r.json() )
					)
				);
				const all = [ ...( await head.json() ), ...rest.flat() ];
				if ( token !== latestToken.current ) {
					return;
				}
				// Ordered by last edit, so a post edited between two page reads can
				// appear twice; keep the first.
				const seen = new Set();
				const drafts = all.filter( ( post ) => {
					if ( seen.has( post.id ) || ! isUndatedDraft( post ) ) {
						return false;
					}
					seen.add( post.id );
					return true;
				} );
				setState( {
					drafts,
					loading: false,
					error: null,
					capped: total > TRAY_MAX_PAGES,
				} );
			} catch ( thrown ) {
				// With `parse: false` apiFetch rejects with the raw response.
				const error =
					'function' === typeof thrown?.json
						? await thrown.json().catch( () => thrown )
						: thrown;
				if ( token === latestToken.current ) {
					setState( {
						drafts: [],
						loading: false,
						error,
						capped: false,
					} );
				}
			}
		} )();
	}, [ canEditOthers, userId, attempt ] );

	const reload = useCallback( () => setAttempt( ( n ) => n + 1 ), [] );
	const applyUpdate = useCallback(
		( saved ) =>
			setState( ( s ) => {
				const others = s.drafts.filter( ( d ) => d.id !== saved.id );
				if ( ! isUndatedDraft( saved ) ) {
					return { ...s, drafts: others };
				}
				return {
					...s,
					drafts: [ saved, ...others ].sort( ( a, b ) =>
						b.modified.localeCompare( a.modified )
					),
				};
			} ),
		[]
	);
	return { ...state, reload, applyUpdate };
}
