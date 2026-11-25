/**
 * Next steps Chat offers after it changed a post (contract C3, #1119).
 *
 * Deterministic: no model call, no credits. The server says what happened
 * (`post_actions` on a reply, see ChatPostActions.php); this table says what
 * to offer next.
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	buildFlowUrl,
	FLOW_SCREENS,
	toPostId,
} from '../../../shared/flowLinks';

/** Action names, matching ChatPostActions::ACTIONS. */
export const CHAT_ACTIONS = Object.freeze( {
	SEO_APPLIED: 'seo_applied',
	POST_CREATED: 'post_created',
	POST_UPDATED: 'post_updated',
} );

/**
 * Status line and steps for one completed action.
 *
 * Steps open in a new tab so the conversation stays open. A step whose link is
 * unavailable (no `flowUrls`, a post type the SEO screen does not list, no
 * editor link) gets `href: null`, which NextSteps drops.
 *
 * @param {Object} action             One post action.
 * @param {string} action.action      One of CHAT_ACTIONS.
 * @param {number} action.post_id     Post that changed.
 * @param {string} [action.post_type] Post type; defaults to 'post'.
 * @param {string} [action.title]     Post title as plain text.
 * @param {string} [action.edit_url]  Block editor URL from the server; '' without `edit_post`.
 * @return {{message: string, steps: Array}} `steps` is empty for an unknown action or post.
 */
export function stepsForAction( action ) {
	const postId = toPostId( action?.post_id );
	if ( ! postId ) {
		return { message: '', steps: [] };
	}
	const postType = action.post_type || 'post';

	const openEditor = {
		key: 'open_editor',
		label: __( 'Open in editor', 'plume' ),
		href: action.edit_url || null,
		newTab: true,
	};
	const seoHref = buildFlowUrl( FLOW_SCREENS.SEO, postId, { postType } );

	switch ( action.action ) {
		case CHAT_ACTIONS.SEO_APPLIED:
			return {
				message: action.title
					? sprintf(
							/* translators: %s: post title. */
							__( 'SEO fields saved for ‘%s’.', 'plume' ),
							action.title
						)
					: __( 'SEO fields saved.', 'plume' ),
				steps: [
					{
						key: 'seo',
						label: __( 'Review SEO fields', 'plume' ),
						href: seoHref,
						newTab: true,
					},
					openEditor,
				],
			};
		case CHAT_ACTIONS.POST_CREATED:
		case CHAT_ACTIONS.POST_UPDATED:
			return {
				message:
					action.action === CHAT_ACTIONS.POST_CREATED
						? __( 'Post created.', 'plume' )
						: __( 'Post updated.', 'plume' ),
				steps: [
					openEditor,
					{
						key: 'seo',
						label: __( 'Write SEO fields', 'plume' ),
						href: seoHref,
						newTab: true,
					},
				],
			};
		default:
			return { message: '', steps: [] };
	}
}
