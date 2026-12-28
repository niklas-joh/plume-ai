/**
 * Client for GET /plume/v1/content-gaps: how many posts still need SEO fields
 * or a featured image, and which post to start with.
 *
 * One request per page load: every caller shares the same memoised promise. The pure helpers below let a caller render
 * its own markup from the result without the hook.
 */
import apiFetch from '@wordpress/api-fetch';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { toPostId } from './flowLinks';

/** REST path of the content gaps route. */
const CONTENT_GAPS_PATH = '/plume/v1/content-gaps';

/**
 * Every gap type the server reports. Mirrors ContentGaps::GAP_TYPES.
 */
const GAP_TYPES = Object.freeze( [
	'seo_fields',
	'meta_description',
	'seo_title',
	'featured_image',
] );

/**
 * Gap keys shown to users, in display order. The narrower keys (seo_title,
 * meta_description) are counted inside seo_fields, so they are not listed.
 *
 * @example
 * getContentGapsState( gaps, { keys: [ CONTENT_GAP_KEYS[ 0 ] ] } );
 */
export const CONTENT_GAP_KEYS = Object.freeze( [
	'seo_fields',
	'featured_image',
] );

/**
 * Gap key to FLOW_SCREENS value. Mirrors ContentGapsRestController::SCREENS,
 * and is only the fallback: the response's own `screen` field wins.
 *
 * @example
 * CONTENT_GAP_SCREENS.seo_fields; // 'seo'
 */
export const CONTENT_GAP_SCREENS = Object.freeze( {
	seo_fields: 'seo',
	meta_description: 'seo',
	seo_title: 'seo',
	featured_image: 'images',
} );

/** Memoised request for this page load, or null before the first call. */
let cachedRequest = null;

/**
 * Coerce a count to a non-negative integer.
 *
 * @param {unknown} value Raw count.
 * @return {number} The count, or 0 when it is not a usable number.
 */
function toCount( value ) {
	const number = Number( value );
	return Number.isFinite( number ) && number > 0 ? Math.floor( number ) : 0;
}

/**
 * Coerce a raw `first_post` into the client shape.
 *
 * @param {unknown} raw Raw first_post value.
 * @return {?{id:number, type:string, title:string, editUrl:string}} null unless the id is a positive integer.
 */
function toFirstPost( raw ) {
	if ( ! raw || typeof raw !== 'object' ) {
		return null;
	}
	const id = toPostId( raw.id );
	if ( ! id ) {
		return null;
	}
	return {
		id,
		type: typeof raw.type === 'string' ? raw.type : '',
		title: typeof raw.title === 'string' ? raw.title : '',
		editUrl: typeof raw.edit_url === 'string' ? raw.edit_url : '',
	};
}

/**
 * Fetch the content gaps once per page load.
 *
 * Concurrent and later callers share one promise. A rejected request is
 * evicted, so the next call retries; `force` refetches regardless.
 *
 * Uses a plain `path:` request: core's inline script for wp-api-fetch already
 * registers the root URL and `wp_rest` nonce middleware on every admin page.
 * Do not register middleware here, as bundles that import this module would
 * stack duplicates.
 *
 * @param {Object}  [options]
 * @param {boolean} [options.force] Ignore the memoised request and fetch again.
 * @return {Promise<?ContentGaps>} normaliseContentGaps() output (null for an unusable response).
 *                                 Rejects with the apiFetch error ({ code, message }) unchanged.
 *
 * @example
 * fetchContentGaps().then( ( gaps ) => getContentGapsState( gaps ) );
 */
export function fetchContentGaps( { force = false } = {} ) {
	if ( ! cachedRequest || force ) {
		const request = Promise.resolve(
			apiFetch( { path: CONTENT_GAPS_PATH } )
		).then( normaliseContentGaps );
		cachedRequest = request;
		request.catch( () => {
			if ( cachedRequest === request ) {
				cachedRequest = null;
			}
		} );
	}
	return cachedRequest;
}

/**
 * Test-only: forget the memoised request.
 *
 * @return {void}
 *
 * @example
 * beforeEach( () => resetContentGapsCache() );
 */
export function resetContentGapsCache() {
	cachedRequest = null;
}

/**
 * Coerce a raw response into a safe shape. Never throws.
 *
 * Counts are non-negative integers, every gap type is present, and
 * `firstPost` is null unless its id is a positive integer.
 *
 * @param {unknown} raw Response body from GET /plume/v1/content-gaps.
 * @return {?ContentGaps} null when raw is not an object with a `gaps` object.
 *
 * @typedef {Object} ContentGaps
 * @property {'site'|'own'} scope      'own' when the counts cover only the posts the user can edit.
 * @property {number}       total      Posts included in the counts.
 * @property {Object<string,{count:number, screen:string, firstPost:?{id:number,type:string,title:string,editUrl:string}}>} gaps Every gap type, keyed by gap key.
 * @property {string}       computedAt ISO-8601, or ''.
 *
 * @example
 * normaliseContentGaps( { total: 3, gaps: { seo_fields: { count: 2 } } } ).gaps.featured_image.count; // 0
 */
export function normaliseContentGaps( raw ) {
	if (
		! raw ||
		typeof raw !== 'object' ||
		! raw.gaps ||
		typeof raw.gaps !== 'object'
	) {
		return null;
	}

	const gaps = {};
	GAP_TYPES.forEach( ( key ) => {
		const gap =
			raw.gaps[ key ] && typeof raw.gaps[ key ] === 'object'
				? raw.gaps[ key ]
				: {};
		gaps[ key ] = {
			count: toCount( gap.count ),
			screen:
				typeof gap.screen === 'string' && gap.screen
					? gap.screen
					: CONTENT_GAP_SCREENS[ key ],
			firstPost: toFirstPost( gap.first_post ),
		};
	} );

	return {
		scope: raw.scope === 'own' ? 'own' : 'site',
		total: toCount( raw.total ),
		gaps,
		computedAt: typeof raw.computed_at === 'string' ? raw.computed_at : '',
	};
}

/**
 * Overall state of the gaps.
 *
 * 'has_gaps' only says a count is above 0, not that a screen to fix it can be
 * opened.
 *
 * @param {?ContentGaps} gaps           normaliseContentGaps() output.
 * @param {Object}       [options]
 * @param {string[]}     [options.keys] Keys that count. Defaults to CONTENT_GAP_KEYS.
 * @return {'no_posts'|'all_clear'|'has_gaps'|null} null when gaps is null.
 *
 * @example
 * getContentGapsState( gaps, { keys: [ 'seo_fields' ] } ); // 'has_gaps'
 */
export function getContentGapsState( gaps, { keys = CONTENT_GAP_KEYS } = {} ) {
	if ( ! gaps?.gaps ) {
		return null;
	}
	if ( gaps.total === 0 ) {
		return 'no_posts';
	}
	return keys.some( ( key ) => gaps.gaps[ key ]?.count > 0 )
		? 'has_gaps'
		: 'all_clear';
}

/** Error used when the response could not be read. */
const INVALID_RESPONSE = Object.freeze( {
	code: 'plume_invalid_content_gaps',
	message: '',
} );

/**
 * React hook over fetchContentGaps(). Fetches on mount and ignores results
 * that arrive after unmount. An unusable response counts as an error.
 *
 * @param {Object}  [options]
 * @param {boolean} [options.enabled] False asks for nothing and stays 'loading'.
 * @return {{ status: 'loading'|'ready'|'error', data: ?ContentGaps, error: ?Object, retry: () => void }}
 *         retry() goes back to 'loading' and calls fetchContentGaps( { force: true } ).
 *
 * @example
 * const { status, data, retry } = useContentGaps();
 */
export function useContentGaps( { enabled = true } = {} ) {
	const [ state, setState ] = useState( {
		status: 'loading',
		data: null,
		error: null,
	} );
	const [ attempt, setAttempt ] = useState( 0 );

	useEffect( () => {
		if ( ! enabled ) {
			return;
		}
		let active = true;
		fetchContentGaps( { force: attempt > 0 } ).then(
			( data ) => {
				if ( ! active ) {
					return;
				}
				setState(
					data
						? { status: 'ready', data, error: null }
						: {
								status: 'error',
								data: null,
								error: INVALID_RESPONSE,
							}
				);
			},
			( error ) => {
				if ( active ) {
					setState( {
						status: 'error',
						data: null,
						error: error ?? INVALID_RESPONSE,
					} );
				}
			}
		);
		return () => {
			active = false;
		};
	}, [ attempt, enabled ] );

	const retry = useCallback( () => {
		setState( { status: 'loading', data: null, error: null } );
		setAttempt( ( n ) => n + 1 );
	}, [] );

	return { ...state, retry };
}
