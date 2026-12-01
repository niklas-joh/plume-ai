/**
 * Pure builder for the launch-screen suggestion chips.
 */
import { __, sprintf } from '@wordpress/i18n';
import { SEO_FIELDS_STARTER } from './actions';

/**
 * Suggestion chips for the launch screen, with the first post-requiring chip
 * swapped for a site-aware one when a post still lacks SEO fields.
 *
 * Falls back to `base` (same array) whenever any condition is unmet, so a
 * failed or empty content-gaps request never changes the generic chips.
 *
 * @param {Array}       base                      Generic chips: { id, label, prompt, requiresPost }.
 * @param {?Object}     gapsData                  useContentGaps() `data`, or null.
 * @param {Object}      options
 * @param {boolean}     options.seoEnabled        Whether the SEO flow is available on this site.
 * @param {boolean}     options.hasAttachedPost   Whether a post is already attached to the composer.
 * @return {Array} Chips to render; `base` itself when nothing is replaced.
 *
 * @example
 * buildLaunchSuggestions( LAUNCH_SUGGESTIONS, gapsData, { seoEnabled: true, hasAttachedPost: false } );
 */
export function buildLaunchSuggestions(
	base,
	gapsData,
	{ seoEnabled, hasAttachedPost }
) {
	const gap = gapsData?.gaps?.seo_fields;
	const firstPost = gap?.firstPost;
	if (
		! seoEnabled ||
		hasAttachedPost ||
		! ( gap?.count > 0 ) ||
		! firstPost?.title
	) {
		return base;
	}

	const index = base.findIndex( ( s ) => s.requiresPost );
	if ( index === -1 ) {
		return base;
	}

	const chip = {
		id: 'gap-seo',
		label: sprintf(
			/* translators: %s: post title. */
			__( 'Write SEO fields for “%s”', 'plume' ),
			firstPost.title
		),
		prompt: SEO_FIELDS_STARTER,
		requiresPost: true,
		// Same shape as a post chosen in the context picker (Composer reads edit_link).
		post: {
			id: firstPost.id,
			title: firstPost.title,
			edit_link: firstPost.editUrl,
			type: firstPost.type,
		},
	};
	return base.map( ( s, i ) => ( i === index ? chip : s ) );
}
