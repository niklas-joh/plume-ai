import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';

const BASE = '/plume-pro/v1/activity/runs';
const SCHEDULE = '/plume-pro/v1/activity/schedule';

/** Runs a page holds. The route allows no more. */
export const PER_PAGE = 20;

/**
 * Milliseconds between refreshes of Running now. Closer to core's own cadence than the 5 seconds a
 * live view would want, because the list changes slowly and every refresh is a request.
 */
export const POLL_MS = 15000;

const EMPTY = {
	items: [],
	total: 0,
	page: 1,
	queueAvailable: true,
	schedule: null,
	loading: true,
	loadingMore: false,
	error: null,
	refreshFailed: false,
};

/**
 * One tab of Activity: its runs, paging, Stop, the weekly plan's buttons on Upcoming, and for Running now a
 * quiet refresh.
 *
 * Nothing runs while `active` is false, so a tab that is not on screen sends no request and keeps no
 * timer, whether or not the tab panel unmounts it. Refreshing is a chain of timeouts, never an interval:
 * the next one is armed only after the last request settles, so requests cannot overlap. While the
 * browser tab is hidden no request is sent, and one is sent at once when it is shown again. A response
 * that lands after the tab was left is dropped. A refresh that fails keeps the rows and sets
 * `refreshFailed`; it never announces anything.
 *
 * @param {string}  view   upcoming, running or history.
 * @param {boolean} active Whether the tab is the one on screen.
 * @return {{items: Object[], total: number, page: number, queueAvailable: boolean, schedule: ?Object, scheduling: string, act: Function, loading: boolean, loadingMore: boolean, error: ?Object, refreshFailed: boolean, busy: Object, reload: Function, loadMore: Function, stop: Function}} State and controls.
 */
export function useRuns( view, active = true ) {
	const [ state, setState ] = useState( EMPTY );
	const [ busy, setBusy ] = useState( {} );
	const [ scheduling, setScheduling ] = useState( '' );
	const acting = useRef( false );
	// Bumped whenever the tab is left, so an answer for the old one is ignored.
	const epoch = useRef( 0 );
	const latest = useRef( state );
	latest.current = state;
	const stopping = useRef( new Set() );
	// Runs stopped here, hidden from any answer that was read before the stop reached the server.
	const gone = useRef( new Set() );

	const fetchPage = useCallback(
		( page ) =>
			apiFetch( {
				path: `${ BASE }?view=${ view }&page=${ page }&per_page=${ PER_PAGE }`,
			} ),
		[ view ]
	);

	const load = useCallback(
		async ( { silent = false } = {} ) => {
			const mine = epoch.current;
			if ( ! silent ) {
				setState( ( previous ) => ( {
					...previous,
					loading: true,
					error: null,
				} ) );
			}
			try {
				const body = await fetchPage( 1 );
				if ( mine !== epoch.current ) {
					return;
				}
				const items = Array.isArray( body?.items ) ? body.items : [];
				setState( {
					items: items.filter(
						( run ) => ! gone.current.has( run.id )
					),
					total: Number( body?.total ?? 0 ),
					page: 1,
					queueAvailable: false !== body?.queueAvailable,
					schedule: body?.schedule ?? null,
					loading: false,
					loadingMore: false,
					error: null,
					refreshFailed: false,
				} );
			} catch ( error ) {
				if ( mine !== epoch.current ) {
					return;
				}
				setState( ( previous ) =>
					silent
						? { ...previous, refreshFailed: true }
						: { ...previous, loading: false, error }
				);
			}
		},
		[ fetchPage ]
	);

	useEffect( () => {
		if ( ! active ) {
			return undefined;
		}
		load();
		return () => {
			epoch.current += 1;
		};
	}, [ active, load ] );

	useEffect( () => {
		if ( ! active || 'running' !== view ) {
			return undefined;
		}
		let timer = null;
		let ended = false;
		let pending = false;

		const arm = () => {
			timer = setTimeout( tick, POLL_MS );
		};
		async function tick() {
			timer = null;
			// A hidden tab asks for nothing. The visibility listener starts it again.
			if ( ended || pending || document.hidden ) {
				return;
			}
			pending = true;
			await load( { silent: true } );
			pending = false;
			if ( ! ended ) {
				arm();
			}
		}
		const onVisible = () => {
			if ( document.hidden || ended || pending ) {
				return;
			}
			clearTimeout( timer );
			tick();
		};

		document.addEventListener( 'visibilitychange', onVisible );
		arm();
		return () => {
			ended = true;
			clearTimeout( timer );
			document.removeEventListener( 'visibilitychange', onVisible );
		};
	}, [ active, view, load ] );

	const loadMore = useCallback( async () => {
		const mine = epoch.current;
		const next = latest.current.page + 1;
		setState( ( previous ) => ( { ...previous, loadingMore: true } ) );
		try {
			const body = await fetchPage( next );
			if ( mine !== epoch.current ) {
				return;
			}
			const more = Array.isArray( body?.items ) ? body.items : [];
			setState( ( previous ) => {
				const known = new Set(
					previous.items.map( ( run ) => run.id )
				);
				return {
					...previous,
					items: [
						...previous.items,
						...more.filter(
							( run ) =>
								! known.has( run.id ) &&
								! gone.current.has( run.id )
						),
					],
					total: Number( body?.total ?? previous.total ),
					page: next,
					loadingMore: false,
				};
			} );
		} catch ( error ) {
			if ( mine !== epoch.current ) {
				return;
			}
			setState( ( previous ) => ( {
				...previous,
				loadingMore: false,
				error,
			} ) );
		}
	}, [ fetchPage ] );

	// One stop at a time per run, so a double click cannot send a second request. The server decides
	// who may stop what; this only asks and shows what came back.
	const stop = useCallback( async ( id ) => {
		if ( stopping.current.has( id ) ) {
			return null;
		}
		stopping.current.add( id );
		setBusy( ( previous ) => ( { ...previous, [ id ]: true } ) );
		try {
			const body = await apiFetch( {
				path: `${ BASE }/${ id }/stop`,
				method: 'POST',
			} );
			gone.current.add( id );
			setState( ( previous ) => ( {
				...previous,
				items: previous.items.filter( ( run ) => run.id !== id ),
				total: Math.max( 0, previous.total - 1 ),
			} ) );
			return body;
		} finally {
			stopping.current.delete( id );
			setBusy( ( previous ) => {
				const next = { ...previous };
				delete next[ id ];
				return next;
			} );
		}
	}, [] );

	// One button of the weekly plan at a time. The server answers with the plan as it now stands.
	const act = useCallback( async ( action ) => {
		if ( acting.current ) {
			return null;
		}
		acting.current = true;
		setScheduling( action );
		try {
			const body = await apiFetch( {
				path: SCHEDULE,
				method: 'POST',
				data: { action },
			} );
			setState( ( previous ) => ( {
				...previous,
				schedule: body?.schedule ?? null,
			} ) );
			return body;
		} finally {
			acting.current = false;
			setScheduling( '' );
		}
	}, [] );

	// Not passed straight to onClick: a click event is not an options object.
	const reload = useCallback(
		( silent = false ) => load( { silent: true === silent } ),
		[ load ]
	);

	return { ...state, busy, scheduling, reload, loadMore, stop, act };
}
