/**
 * What applying a plan would change, as the server works it out.
 */
import { useState, useEffect, useCallback } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';

/**
 * Load the preview of a pending plan for the review drawer.
 *
 * A plan for a new post with no extra fields needs none, and no request is made. An
 * answer is stored with its plan id, so a revised plan is never shown with the preview
 * of the one it replaced.
 *
 * @param {Object} plan               Pending plan.
 * @param {string} plan.id            Plan ID.
 * @param {string} [plan.plan_type]   'update', otherwise a new post.
 * @param {Object} [plan.meta_fields] Extra fields saved with the post.
 * @return {{status: string, preview: (Object|null), error: (string|null), canRetry: boolean, retry: Function}} `status` is 'idle', 'loading', 'ready' or 'error'; `error` is the server's message, when it sent one.
 */
export default function usePlanPreview( plan ) {
	const isCreate = plan.plan_type !== 'update';
	const shouldFetch =
		! isCreate || Object.keys( plan.meta_fields ?? {} ).length > 0;
	const [ result, setResult ] = useState( null );
	const [ attempt, setAttempt ] = useState( 0 );

	useEffect( () => {
		if ( ! shouldFetch ) {
			return undefined;
		}
		let isCurrent = true;
		const planId = plan.id;
		setResult( null );
		// The extra fields do not depend on the status. Asking as a draft means a plan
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
	}, [ plan.id, shouldFetch, isCreate, attempt ] );

	const retry = useCallback( () => setAttempt( ( n ) => n + 1 ), [] );

	const current = result?.planId === plan.id ? result : null;
	const pending = shouldFetch ? 'loading' : 'idle';

	return {
		status: shouldFetch && current ? current.status : pending,
		preview: ( shouldFetch && current?.preview ) || null,
		error: current?.error ?? null,
		canRetry: current?.canRetry ?? false,
		retry,
	};
}
