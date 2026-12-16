import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';

const BASE = '/plume/v1/inbox/proposals';

/**
 * The proposals waiting for a decision, and the ways to decide them.
 *
 * One decision runs at a time per proposal, so a double click cannot send a second request. Every
 * decision is made on the server as the person using the screen; this hook only asks and shows what came back.
 *
 * @return {{items: Object[], total: number, loading: boolean, error: ?Object, busy: Object, reload: Function, approve: Function, reject: Function, bulk: Function, detail: Function}} State and controls.
 */
export function useInbox() {
	const [ state, setState ] = useState( {
		items: [],
		total: 0,
		loading: true,
		error: null,
	} );
	const [ busy, setBusy ] = useState( {} );
	const running = useRef( new Set() );

	const reload = useCallback( async () => {
		try {
			const body = await apiFetch( {
				path: `${ BASE }?status=waiting&per_page=50`,
			} );
			setState( {
				items: Array.isArray( body?.items ) ? body.items : [],
				total: Number( body?.total ?? 0 ),
				loading: false,
				error: null,
			} );
		} catch ( error ) {
			setState( ( previous ) => ( {
				...previous,
				loading: false,
				error,
			} ) );
		}
	}, [] );

	useEffect( () => {
		reload();
	}, [ reload ] );

	const decide = useCallback( async ( id, action ) => {
		if ( running.current.has( id ) ) {
			return null;
		}
		running.current.add( id );
		setBusy( ( previous ) => ( { ...previous, [ id ]: true } ) );
		try {
			const body = await apiFetch( {
				path: `${ BASE }/${ id }/${ action }`,
				method: 'POST',
			} );
			setState( ( previous ) => ( {
				...previous,
				items: previous.items.filter( ( item ) => item.id !== id ),
				total: Math.max( 0, previous.total - 1 ),
			} ) );
			return body;
		} finally {
			running.current.delete( id );
			setBusy( ( previous ) => {
				const next = { ...previous };
				delete next[ id ];
				return next;
			} );
		}
	}, [] );

	const approve = useCallback(
		( id ) => decide( id, 'approve' ),
		[ decide ]
	);
	const reject = useCallback( ( id ) => decide( id, 'reject' ), [ decide ] );

	const bulk = useCallback(
		async ( action, ids ) => {
			const body = await apiFetch( {
				path: `${ BASE }/bulk`,
				method: 'POST',
				data: { action, ids },
			} );
			await reload();
			return Array.isArray( body?.results ) ? body.results : [];
		},
		[ reload ]
	);

	const detail = useCallback( async ( id ) => {
		const body = await apiFetch( { path: `${ BASE }/${ id }` } );
		return body?.item ?? null;
	}, [] );

	return { ...state, busy, reload, approve, reject, bulk, detail };
}
