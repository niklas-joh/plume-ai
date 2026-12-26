import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';

const BASE = '/plume-pro/v1/inbox/proposals';

/**
 * Take back an approval: the post Plume made goes to the Trash and the change waits for review again.
 *
 * @param {number} id Proposal id.
 * @return {Promise<Object>} The server's answer.
 */
export function undoProposal( id ) {
	return apiFetch( { path: `${ BASE }/${ id }/undo`, method: 'POST' } );
}

/**
 * The proposals waiting for a decision, and the ways to decide them.
 *
 * One decision runs at a time per proposal, so a double click cannot send a second request. Every
 * decision is made on the server as the person using the screen; this hook only asks and shows what came back.
 *
 * With `enabled` false nothing is requested, so a screen that only sometimes shows proposals makes no call.
 *
 * @param {Object}  [options]
 * @param {boolean} [options.enabled] Whether to load the list. Default true.
 * @return {{items: Object[], total: number, loading: boolean, error: ?Object, busy: Object, reload: Function, approve: Function, reject: Function, reschedule: Function, bulk: Function, detail: Function}} State and controls.
 */
export function useInbox( { enabled = true } = {} ) {
	const [ state, setState ] = useState( {
		items: [],
		total: 0,
		loading: enabled,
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
		if ( enabled ) {
			reload();
		}
	}, [ enabled, reload ] );

	const decide = useCallback( async ( id, action, data ) => {
		if ( running.current.has( id ) ) {
			return null;
		}
		running.current.add( id );
		setBusy( ( previous ) => ( { ...previous, [ id ]: true } ) );
		try {
			const body = await apiFetch( {
				path: `${ BASE }/${ id }/${ action }`,
				method: 'POST',
				...( data ? { data } : {} ),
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

	// `scheduledFor` is the date the person was shown for a scheduled post: the server refuses to
	// approve if it has changed since, so nobody approves a date they did not see.
	const approve = useCallback(
		( id, scheduledFor ) =>
			decide(
				id,
				'approve',
				scheduledFor ? { scheduledFor } : undefined
			),
		[ decide ]
	);
	const reject = useCallback( ( id ) => decide( id, 'reject' ), [ decide ] );

	// Moves the date of a scheduled post. The server answers with the proposal as it now stands.
	const reschedule = useCallback( async ( id, scheduledFor ) => {
		const body = await apiFetch( {
			path: `${ BASE }/${ id }/reschedule`,
			method: 'POST',
			data: { scheduledFor },
		} );
		if ( body?.item ) {
			setState( ( previous ) => ( {
				...previous,
				items: previous.items.map( ( item ) =>
					item.id === id ? body.item : item
				),
			} ) );
		}
		return body?.item ?? null;
	}, [] );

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

	return {
		...state,
		busy,
		reload,
		approve,
		reject,
		reschedule,
		bulk,
		detail,
	};
}
