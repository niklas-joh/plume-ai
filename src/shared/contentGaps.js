/**
 * Client for GET /plume/v1/content-gaps: how many posts still need SEO fields
 * or a featured image, and which post to start with.
 *
 * One request per page load: every caller (the dashboard briefing, onboarding)
 * shares the same memoised promise. The pure helpers below let a caller render
 * its own markup from the result without the hook.
 */
import apiFetch from '@wordpress/api-fetch';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { buildFlowUrl, toPostId } from './flowLinks';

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
 * mapContentGapItems( gaps, flowUrls, { keys: [ CONTENT_GAP_KEYS[ 0 ] ] } );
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

/**
 * Visible label and Start-link accessible name for each displayable key.
 * Keys without an entry here get no item from mapContentGapItems().
 */
const ITEM_COPY = {
	seo_fields: {
		label: ( count ) =>
			sprintf(
				/* translators: %s: number of posts, e.g. "14". */
				_n(
					'%s post needs SEO fields',
					'%s posts need SEO fields',
					count,
					'plume'
				),
				count.toLocaleString()
			),
		action: ( title ) =>
			title
				? sprintf(
						/* translators: %s: post title. */
						__(
							'Start writing SEO fields, beginning with “%s”',
							'plume'
						),
						title
					)
				: __( 'Start writing SEO fields', 'plume' ),
	},
	featured_image: {
		label: ( count ) =>
			sprintf(
				/* translators: %s: number of posts, e.g. "14". */
				_n(
					'%s post has no featured image',
					'%s posts have no featured image',
					count,
					'plume'
				),
				count.toLocaleString()
			),
		action: ( title ) =>
			title
				? sprintf(
						/* translators: %s: post title. */
						__(
							'Start adding featured images, beginning with “%s”',
							'plume'
						),
						title
					)
				: __( 'Start adding featured images', 'plume' ),
	},
};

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
 * Map the gaps to action items, one per key in `keys` with a count above 0.
 *
 * The href opens the gap's first post on its screen, or the plain screen list
 * when there is no linkable first post (none, or a type the lists do not show).
 * Items with no usable href, zero-count keys and keys without copy are
 * dropped, so the result can be shorter than getContentGapsState() implies:
 * a caller that gets `[]` for state 'has_gaps' must not claim all is clear.
 *
 * @param {?ContentGaps} gaps               normaliseContentGaps() output.
 * @param {Object}       flowUrls           `{ seo, images }` from plumeDashboard/plumeData; '' means unavailable.
 * @param {Object}       [options]
 * @param {string[]}     [options.keys]     Keys to map, in display order. Defaults to CONTENT_GAP_KEYS.
 * @return {Array<ContentGapItem>} Items in `keys` order.
 *
 * @typedef {Object} ContentGapItem
 * @property {string}  key         Gap key, e.g. 'seo_fields'.
 * @property {number}  count       Posts with the gap.
 * @property {string}  screen      'seo' or 'images'.
 * @property {string}  label       e.g. "14 posts need SEO fields".
 * @property {string}  actionLabel Accessible name for the Start link; begins with "Start".
 * @property {string}  href        Where Start goes.
 * @property {?number} postId      Post the href opens, or null for the list.
 *
 * @example
 * mapContentGapItems( gaps, window.plumeDashboard.flowUrls, { keys: [ 'seo_fields' ] } );
 * // [ { key: 'seo_fields', count: 14, href: '…page=plume-seo&post=12', postId: 12, … } ]
 */
export function mapContentGapItems(
	gaps,
	flowUrls,
	{ keys = CONTENT_GAP_KEYS } = {}
) {
	if ( ! gaps?.gaps ) {
		return [];
	}

	const items = [];
	keys.forEach( ( key ) => {
		const gap = gaps.gaps[ key ];
		const copy = ITEM_COPY[ key ];
		if ( ! gap || ! copy || gap.count <= 0 ) {
			return;
		}
		const screen = gap.screen || CONTENT_GAP_SCREENS[ key ];

		let href = null;
		let postId = null;
		if ( gap.firstPost ) {
			href = buildFlowUrl( screen, gap.firstPost.id, {
				postType: gap.firstPost.type,
				flowUrls: flowUrls ?? {},
			} );
			postId = href ? gap.firstPost.id : null;
		}
		if ( ! href ) {
			href = flowUrls?.[ screen ] || null;
		}
		if ( ! href ) {
			return;
		}

		items.push( {
			key,
			count: gap.count,
			screen,
			label: copy.label( gap.count ),
			actionLabel: copy.action( postId ? gap.firstPost.title : '' ),
			href,
			postId,
		} );
	} );
	return items;
}

/**
 * Overall state of the gaps.
 *
 * 'has_gaps' only says a count is above 0; whether a link exists for it is
 * mapContentGapItems()'s concern. Callers must handle 'has_gaps' with no items
 * (the dashboard briefing renders nothing then) rather than show 'all_clear'.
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
 * @return {{ status: 'loading'|'ready'|'error', data: ?ContentGaps, error: ?Object, retry: () => void }}
 *         retry() goes back to 'loading' and calls fetchContentGaps( { force: true } ).
 *
 * @example
 * const { status, data, retry } = useContentGaps();
 */
export function useContentGaps() {
	const [ state, setState ] = useState( {
		status: 'loading',
		data: null,
		error: null,
	} );
	const [ attempt, setAttempt ] = useState( 0 );

	useEffect( () => {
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
	}, [ attempt ] );

	const retry = useCallback( () => {
		setState( { status: 'loading', data: null, error: null } );
		setAttempt( ( n ) => n + 1 );
	}, [] );

	return { ...state, retry };
}
