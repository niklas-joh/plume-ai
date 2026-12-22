import apiFetch from '@wordpress/api-fetch';

/**
 * Asks the server to apply a pending plan.
 *
 * The block editor passes its own `execute` to the review components instead,
 * which guards the open post around this request.
 *
 * @param {Object} plan    Pending plan.
 * @param {string} plan.id Plan ID.
 * @param {Object} [data]  Edits and choices to apply with it.
 * @return {Promise<Object>} The server's answer (`post_id`, `edit_url`, `status`).
 */
export default function executePlan( plan, data = {} ) {
	return apiFetch( {
		path: `/plume/v1/plans/${ plan.id }/execute`,
		method: 'POST',
		...( Object.keys( data ).length > 0 && { data } ),
	} );
}
