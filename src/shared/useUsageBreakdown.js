import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';
import { USAGE_ROUTE } from './constants';

let cachedRequest = null;

/**
 * One `/plume/v1/usage` request per page load, shared by every caller.
 *
 * Built from `Promise.resolve()` so a stubbed `apiFetch` that returns
 * `undefined` still settles to null instead of throwing. Every failure
 * (403 for users without `manage_options`, network, old Worker) becomes null:
 * the callers then show nothing rather than an error.
 *
 * @return {Promise<Object|null>} The `breakdown`, or null.
 */
function loadBreakdown() {
	if ( ! cachedRequest ) {
		cachedRequest = Promise.resolve()
			.then( () => apiFetch( { path: USAGE_ROUTE } ) )
			.then( ( response ) => response?.breakdown ?? null )
			.catch( () => null );
	}
	return cachedRequest;
}

/**
 * Forget the cached request, so the next caller fetches again. For tests.
 *
 * @return {void}
 */
export function resetUsageBreakdownCache() {
	cachedRequest = null;
}

/**
 * The site-wide per-feature usage breakdown, for screens that do not already
 * fetch `/plume/v1/usage` themselves.
 *
 * The route needs `manage_options`, so callers pass `enabled` from a value
 * PHP already gates on that capability (e.g. a non-empty `settingsUrl`, or the
 * localised `usage` object). Nothing is requested while `enabled` is false.
 *
 * @param {boolean} [enabled] Whether to fetch; defaults to true.
 * @return {{breakdown: Object|null}} The breakdown; null while loading, when disabled or when unavailable.
 *
 * @example
 * const { breakdown } = useUsageBreakdown( Boolean( settingsUrl ) );
 * const line = formatProducedLine( breakdown );
 */
export default function useUsageBreakdown( enabled = true ) {
	const [ breakdown, setBreakdown ] = useState( null );

	useEffect( () => {
		if ( ! enabled ) {
			setBreakdown( null );
			return undefined;
		}
		let active = true;
		loadBreakdown().then( ( result ) => {
			if ( active ) {
				setBreakdown( result );
			}
		} );
		return () => {
			active = false;
		};
	}, [ enabled ] );

	return { breakdown };
}
