/**
 * What applying a plan would change, and save, as the server works it out.
 */
import { useState, useEffect, useCallback } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';

/**
 * Load the preview of a pending plan for the review drawer.
 *
 * An answer is stored with its plan id and text, so a revised plan or an edited body is
 * never shown with the preview of what it replaced.
 *
 * @param {Object} plan             Pending plan.
 * @param {string} plan.id          Plan ID.
 * @param {string} [plan.plan_type] 'update', otherwise a new post.
 * @param {?string} [editedText]    Body of a new post as the person changed it.
 * @return {{status: string, preview: (Object|null), error: (string|null), httpStatus: (number|null), canRetry: boolean, retry: Function}} `status` is 'loading', 'ready' or 'error'; `error` is the server's message, when it sent one, and `httpStatus` the status it answered with.
 */
export default function usePlanPreview( plan, editedText = null ) {
	const isCreate = plan.plan_type !== 'update';
	const [ result, setResult ] = useState( null );
	const [ attempt, setAttempt ] = useState( 0 );
	const key = JSON.stringify( [ plan.id, editedText ] );

	useEffect( () => {
		let isCurrent = true;
		const planId = plan.id;
		setResult( null );
		// What a new post saves does not depend on its status. Asking as a draft means a plan
		// that wanted to publish can still be reviewed where publishing is not allowed.
		const query = isCreate ? '?status=draft' : '';
		const path = `/plume/v1/plans/${ planId }/preview`;
		apiFetch(
			editedText === null
				? { path: `${ path }${ query }` }
				: {
						path,
						method: 'POST',
						data: { status: 'draft', content: editedText },
					}
		)
			.then( ( preview ) => {
				if ( isCurrent ) {
					setResult( { key, status: 'ready', preview } );
				}
			} )
			.catch( ( err ) => {
				if ( ! isCurrent ) {
					return;
				}
				const httpStatus = err?.data?.status;
				setResult( {
					key,
					status: 'error',
					error: err?.message ?? null,
					httpStatus: httpStatus ?? null,
					// A 4xx answer will not change on a second try.
					canRetry: ! ( httpStatus >= 400 && httpStatus < 500 ),
				} );
			} );
		return () => {
			isCurrent = false;
		};
	}, [ plan.id, editedText, key, isCreate, attempt ] );

	const retry = useCallback( () => setAttempt( ( n ) => n + 1 ), [] );

	const current = result?.key === key ? result : null;

	return {
		status: current?.status ?? 'loading',
		preview: current?.preview ?? null,
		error: current?.error ?? null,
		httpStatus: current?.httpStatus ?? null,
		canRetry: current?.canRetry ?? false,
		retry,
	};
}
