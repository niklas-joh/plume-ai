/**
 * URL helpers for the "next step" links that hand a post from one Plume screen
 * to another (Generator, Chat, SEO, Images).
 *
 * Screen base URLs come from PHP (`AdminMenu::flow_urls()`, localised as
 * `plumeData.flowUrls`, and as `plumeDashboard.flowUrls` on the dashboard), so
 * page slugs are not repeated here.
 */

/** Query arg that carries the post id into the SEO and Images screens. */
export const FLOW_POST_PARAM = 'post';

/** Screen keys, matching AdminMenu::flow_urls(). */
export const FLOW_SCREENS = Object.freeze( { SEO: 'seo', IMAGES: 'images' } );

/** Post types the SEO/Images lists show (PostListTable fetches posts and pages only). */
export const FLOW_POST_TYPES = Object.freeze( [ 'post', 'page' ] );

/**
 * Normalise a post id from a number or a string of digits.
 *
 * Strict on purpose: `parseInt( '12abc' )` would quietly deep-link to post 12.
 *
 * @param {number|string|null|undefined} value Candidate id.
 * @return {number} Positive integer id, or 0 when the value is not one.
 */
export function toPostId( value ) {
	if ( typeof value === 'number' ) {
		return Number.isInteger( value ) && value > 0 ? value : 0;
	}
	if ( typeof value === 'string' && /^\d+$/.test( value ) ) {
		const id = Number( value );
		return id > 0 ? id : 0;
	}
	return 0;
}

/**
 * URL of a Plume screen opened on one post.
 *
 * `plumeData` is read at call time because bundles differ in what they
 * localise: a bundle without `flowUrls` simply gets no links. Returns `null`
 * rather than `''` so callers can drop unavailable steps with one truthiness
 * check.
 *
 * @param {string}        screen             One of FLOW_SCREENS.
 * @param {number|string} postId             Post id (number or digit string).
 * @param {Object}        [options]
 * @param {string}        [options.postType] Post type, when known; types the lists do not show get no link.
 * @param {Object}        [options.flowUrls] Screen URL map to use instead of `window.plumeData.flowUrls`.
 * @return {?string} Screen URL with the post arg, or null when the link must not render.
 */
export function buildFlowUrl( screen, postId, { postType, flowUrls } = {} ) {
	const base = ( flowUrls ?? window.plumeData?.flowUrls )?.[ screen ];
	const id = toPostId( postId );
	if ( ! base || ! id ) {
		return null;
	}
	if ( postType !== undefined && ! FLOW_POST_TYPES.includes( postType ) ) {
		return null;
	}
	const url = new URL( base, window.location.href );
	url.searchParams.set( FLOW_POST_PARAM, String( id ) );
	return url.toString();
}

/**
 * Block editor URL for a post.
 *
 * @param {number|string} postId Post id (number or digit string).
 * @return {?string} Editor URL, or null for an invalid id.
 */
export function buildEditUrl( postId ) {
	const id = toPostId( postId );
	if ( ! id ) {
		return null;
	}
	const adminUrl = window.plumeData?.adminUrl ?? '/wp-admin/';
	return `${ adminUrl }post.php?post=${ id }&action=edit`;
}

/**
 * Post id a deep link asks the current screen to open.
 *
 * @param {string} [search] Query string; defaults to the current location's.
 * @return {number} Post id, or 0 when the link carries none (or an invalid one).
 */
export function getPostIdFromLocation( search = window.location.search ) {
	return toPostId( new URLSearchParams( search ).get( FLOW_POST_PARAM ) );
}
