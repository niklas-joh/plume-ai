import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import fetchAllPages from '../../../src/shared/fetchAllPages';
import { isUndatedDraft, MAX_PAGES, rangePath } from './dateMath';

/**
 * Posts of every status shown between two civil dates, read from core REST.
 *
 * Page 1 reveals how many pages exist, the rest are fetched together. A newer
 * range supersedes an older one, and the previous result stays in place while
 * the next loads.
 *
 * @param {string} first   First civil date shown (`YYYY-MM-DD`).
 * @param {string} last    Last civil date shown.
 * @param {Object} options Passed to rangePath() (`canEditOthers`, `userId`).
 * `applyUpdate( post )` puts a post the server just saved into the list: it replaces
 * the copy held, joins the list when its date falls inside the range, and leaves it
 * when it does not (moved to another month, or sent back to the drafts tray). No
 * refetch is needed after a move.
 *
 * @return {{posts: Object[], loading: boolean, error: ?Object, truncated: boolean, reload: Function, applyUpdate: Function}} Result.
 */
export function useCalendarPosts( first, last, options ) {
	const { canEditOthers, userId } = options;
	const [ state, setState ] = useState( {
		posts: [],
		loading: true,
		error: null,
		truncated: false,
	} );
	const [ attempt, setAttempt ] = useState( 0 );
	const latestToken = useRef( 0 );
	// applyUpdate is called after a write finishes, by which time the range may
	// have changed, so it reads the range now rather than the one it was made with.
	const range = useRef( { first, last } );
	range.current = { first, last };

	useEffect( () => {
		const token = ++latestToken.current;
		setState( ( s ) => ( { ...s, loading: true, error: null } ) );
		( async () => {
			try {
				const { items, totalPages } = await fetchAllPages(
					( page ) =>
						rangePath( first, last, {
							canEditOthers,
							userId,
							page,
						} ),
					{ maxPages: MAX_PAGES }
				);
				if ( token !== latestToken.current ) {
					return;
				}
				// The query is padded by a day; keep only what the grid shows.
				const posts = items.filter(
					( p ) =>
						p.date &&
						p.date.slice( 0, 10 ) >= first &&
						p.date.slice( 0, 10 ) <= last
				);
				setState( {
					posts,
					loading: false,
					error: null,
					truncated: totalPages > MAX_PAGES,
				} );
			} catch ( error ) {
				if ( token === latestToken.current ) {
					setState( {
						posts: [],
						loading: false,
						error,
						truncated: false,
					} );
				}
			}
		} )();
	}, [ first, last, canEditOthers, userId, attempt ] );

	const reload = useCallback( () => setAttempt( ( n ) => n + 1 ), [] );
	const applyUpdate = useCallback(
		( saved ) =>
			setState( ( s ) => {
				const day = saved.date?.slice( 0, 10 ) ?? '';
				const shown =
					day >= range.current.first &&
					day <= range.current.last &&
					! isUndatedDraft( saved );
				const others = s.posts.filter( ( p ) => p.id !== saved.id );
				return { ...s, posts: shown ? [ ...others, saved ] : others };
			} ),
		[]
	);
	return { ...state, reload, applyUpdate };
}
