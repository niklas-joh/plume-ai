/**
 * What applying a plan would change, and save, as the server works it out.
 */
import { useState, useEffect, useCallback } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';

/**
 * Load the preview of a pending plan for the review drawer.
 *
 * An answer is stored with its plan id, so a revised plan is never shown with the preview
 * of the one it replaced.
 *
 * @param {Object} plan             Pending plan.
 * @param {string} plan.id          Plan ID.
 * @param {string} [plan.plan_type] 'update', otherwise a new post.
 * @return {{status: string, preview: (Object|null), error: (string|null), canRetry: boolean, retry: Function}} `status` is 'loading', 'ready' or 'error'; `error` is the server's message, when it sent one.
 */
export default function usePlanPreview( plan ) {
	const isCreate = plan.plan_type !== 'update';
	const [ result, setResult ] = useState( null );
	const [ attempt, setAttempt ] = useState( 0 );

	useEffect( () => {
		let isCurrent = true;
		const planId = plan.id;
		setResult( null );
		// What a new post saves does not depend on its status. Asking as a draft means a plan
		// that wanted to publish can still be reviewed where publishing is not allowed.
		const query = isCreate ? '?status=draft' : '';
		apiFetch( { path: `/plume/v1/plans/${ planId }/preview${ query }` } )
			.then( ( preview ) => {
				if ( isCurrent ) {
					setResult( { planId, status: 'ready', preview } );
				}
			} )
			.catch( ( err ) => {
				if ( ! isCurrent ) {
					return;
				}
				const httpStatus = err?.data?.status;
				setResult( {
					planId,
					status: 'error',
					error: err?.message ?? null,
					// A 4xx answer will not change on a second try.
					canRetry: ! ( httpStatus >= 400 && httpStatus < 500 ),
				} );
			} );
		return () => {
			isCurrent = false;
		};
	}, [ plan.id, isCreate, attempt ] );

	const retry = useCallback( () => setAttempt( ( n ) => n + 1 ), [] );

	const current = result?.planId === plan.id ? result : null;

	return {
		status: current?.status ?? 'loading',
		preview: current?.preview ?? null,
		error: current?.error ?? null,
		canRetry: current?.canRetry ?? false,
		retry,
	};
}
