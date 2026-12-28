import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { POLL_MS } from './useSetup';

/**
 * The names asked for that writing still has to do. A page that failed waits
 * until the person asks again.
 *
 * @param {Object}   state The set-up.
 * @param {string[]} again Failed pages asked for once more.
 * @return {string[]} Names not written yet.
 */
const pending = ( state, again ) =>
	state.asked.filter( ( name ) =>
		state.pages.some(
			( page ) =>
				page.name === name &&
				page.wanted &&
				'written' !== page.state &&
				( 'failed' !== page.state || again.includes( name ) )
		)
	);

/**
 * Has the pages asked for written one after the other, and keeps the state up to
 * date while something is written or published elsewhere. A page is never asked for again by
 * itself: a lost request shows as "still writing".
 *
 * @param {?Object}  state   The set-up.
 * @param {Function} send    From useSetup().
 * @param {Function} refresh From useSetup().
 * @return {{current: string, halt: ?Object, queue: string[], write: Function, resume: Function, recover: Function}}
 *         `queue` is what is still to write, `write( name, again, hash )` writes one page, `resume( names )` forgets what was
 *         tried and queues the pages asked for, `recover()` follows a lost request.
 */
export function useWriting( state, send, refresh ) {
	const [ current, setCurrent ] = useState( '' );
	const [ halt, setHalt ] = useState( null );
	const [ lost, setLost ] = useState( false );
	const tried = useRef( new Set() );
	const [ again, setAgain ] = useState( [] );
	const due = state?.asked && state.can?.write ? pending( state, again ) : [];
	// All that is asked for has been tried here and nothing is at work, as after a
	// request the server turned away. Nothing is shown as being written then, and
	// the state is still asked for, in case the server writes it later.
	const stalled =
		due.length > 0 &&
		! current &&
		! state.writing.length &&
		due.every( ( name ) => tried.current.has( name ) );
	const queue = stalled ? [] : due;

	// Another set-up's pages share these names.
	useEffect( () => {
		tried.current.clear();
		setHalt( null );
		setAgain( [] );
	}, [ state?.id ] );

	// A request was given up on while the server may still be at work.
	const recover = useCallback(
		async () => setLost( ! ( await refresh() ) ),
		[ refresh ]
	);

	const write = useCallback(
		async ( name, rewrite = false, hash = '' ) => {
			tried.current.add( name );
			setAgain( ( names ) => names.filter( ( one ) => one !== name ) );
			setCurrent( name );
			setHalt( null );
			const got = await send( 'write', {
				path: `/pages/${ name }`,
				data: rewrite ? { again: true, ...( hash && { hash } ) } : {},
			} );
			if ( got?.lost ) {
				await recover();
			} else if (
				got?.answer?.refusal &&
				// What is about one page is said on its row, and the rest goes on.
				! got.answer.pages?.find( ( page ) => page.name === name )
					?.problem
			) {
				setHalt( got.answer.refusal );
			}
			setCurrent( '' );
		},
		[ send, recover ]
	);

	const resume = useCallback( ( asked = [] ) => {
		tried.current.clear();
		setHalt( null );
		setAgain( asked );
	}, [] );

	useEffect( () => {
		if (
			! state?.mine ||
			current ||
			halt ||
			lost ||
			state.writing.length
		) {
			return;
		}
		const next = queue.find( ( name ) => ! tried.current.has( name ) );
		if ( next ) {
			write( next );
		}
	} );

	const waiting =
		lost ||
		stalled ||
		state?.planning ||
		state?.publishing ||
		( state?.writing?.length > 0 && ! current );

	useEffect( () => {
		if ( ! waiting ) {
			return undefined;
		}
		const timer = window.setInterval( async () => {
			if ( await refresh() ) {
				setLost( false );
			}
		}, POLL_MS );
		return () => window.clearInterval( timer );
	}, [ waiting, refresh ] );

	return { current, halt, queue, write, resume, recover };
}
