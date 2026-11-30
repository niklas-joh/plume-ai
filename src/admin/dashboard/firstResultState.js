/**
 * Decides what the last onboarding screen shows: one quick win on the user's
 * own posts, or a fallback when there is none to offer.
 *
 * Pure, so every branch is unit-testable without React. Built only from the
 * shared content-gaps helpers, which this module does not redefine.
 */
import {
	getContentGapsState,
	mapContentGapItems,
} from '../../shared/contentGaps';

/**
 * Gap keys onboarding may offer. SEO only: image generation is not part of the
 * first run yet.
 */
export const FIRST_RESULT_KEYS = Object.freeze( [ 'seo_fields' ] );

/**
 * Pick the first-result state from the content-gaps hook and the setup choice.
 *
 * A gap is offered only when it opens one specific post: a link to the whole
 * list is not a result on the user's own content, so it falls back to
 * `no_gaps` with `allClear: false` (which must not claim all posts are fine).
 *
 * @param {?{status: string, data: ?Object}} hook                   useContentGaps() result.
 * @param {Object}                           context
 * @param {string}                           context.connection     `'plugin'` or `'own_key'`.
 * @param {?Object}                          context.creditStatus   `{ percent_used }`, or null for no limit.
 * @param {Object}                           context.flowUrls       `{ seo, images }` screen URLs.
 * @return {FirstResult} What to render.
 *
 * @typedef {Object} FirstResult
 * @property {'loading'|'seo'|'no_gaps'|'no_posts'|'unavailable'} kind State to render.
 * @property {boolean} outOfCredits True on the Plugin API route once this month's credits are used.
 * @property {number}  [count]      `seo`: posts missing SEO fields.
 * @property {number}  [postId]     `seo`: post the link opens.
 * @property {string}  [title]      `seo`: that post's title, plain text (may be '').
 * @property {string}  [href]       `seo`: deep link to the SEO screen for that post.
 * @property {boolean} [allClear]   `no_gaps`: true only when every counted post has SEO fields.
 * @property {number}  [total]      `no_gaps`: posts counted.
 *
 * @example
 * pickFirstResult( useContentGaps(), { connection: 'plugin', creditStatus, flowUrls } );
 * // { kind: 'seo', count: 14, postId: 12, title: 'Spring menu', href: '…&post=12', outOfCredits: false }
 */
export function pickFirstResult(
	hook,
	{ connection, creditStatus, flowUrls }
) {
	const outOfCredits =
		connection === 'plugin' && Number( creditStatus?.percent_used ) >= 100;

	if ( hook?.status === 'loading' ) {
		return { kind: 'loading', outOfCredits };
	}

	const data = hook?.status === 'ready' ? hook.data : null;
	const state = getContentGapsState( data, { keys: FIRST_RESULT_KEYS } );
	if ( ! state ) {
		return { kind: 'unavailable', outOfCredits };
	}
	if ( state === 'no_posts' ) {
		return { kind: 'no_posts', outOfCredits };
	}

	if ( state === 'has_gaps' ) {
		const item = mapContentGapItems( data, flowUrls, {
			keys: FIRST_RESULT_KEYS,
		} ).find( ( candidate ) => candidate.postId );
		if ( item ) {
			return {
				kind: 'seo',
				count: item.count,
				postId: item.postId,
				title: data.gaps[ item.key ].firstPost?.title ?? '',
				href: item.href,
				outOfCredits,
			};
		}
	}

	return {
		kind: 'no_gaps',
		allClear: state === 'all_clear',
		total: data.total,
		outOfCredits,
	};
}
