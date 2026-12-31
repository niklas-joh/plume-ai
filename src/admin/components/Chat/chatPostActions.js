/**
 * Next steps Chat offers under a reply (contract C3, #1119).
 *
 * Deterministic: no model call, no credits, the same on every route. The server
 * says what happened and what each post lacks (`post_actions` on a reply, see
 * ChatPostActions.php and PostState.php); this table says what to offer next.
 *
 * | Situation                        | Steps, at most three                               |
 * | -------------------------------- | -------------------------------------------------- |
 * | Post created or updated          | Open in editor, See what changed (an update whose  |
 * |                                  | revisions are kept), then what the post lacks: SEO |
 * |                                  | fields, featured image, links to other posts       |
 * | SEO fields saved                 | Review SEO fields, Open in editor, image or links  |
 * | One post read, nothing changed   | What it lacks, or else Make it easier to read,     |
 * | (newest reply only)              | then Open in editor                                |
 * | SEO fields saved (newest reply)  | SEO details for the next post without them         |
 * | Plain answer (newest reply only) | Turn it into a post, SEO details for the next post |
 * | A card or review is waiting      | Nothing: that is the next step                     |
 * | The reply stopped short          | No follow-ups                                      |
 *
 * A link opens a screen. A step with a `prompt` only fills the message box, so
 * nothing is sent, and nothing is charged, until the person presses Send.
 */
import { __, sprintf } from '@wordpress/i18n';
import { editorLink } from './chatAddress';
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
	POST_READ: 'post_read',
} );

/** Most steps shown in one group. */
const MAX_STEPS = 3;

/** Shortest plain answer, in characters, that is offered as a post. */
export const DRAFTABLE_LENGTH = 400;

/**
 * A step that puts words in the message box, with the post they are about.
 *
 * `track` is the value reported with a click; `key` only has to be unique in
 * its group.
 *
 * @param {string}  key    Step key.
 * @param {string}  label  Button label.
 * @param {string}  text   Words for the box.
 * @param {?Object} [post] Post to attach, `{ id, title, type, edit_link }`.
 * @return {Object} Step.
 */
function promptStep( key, label, text, post = null ) {
	return {
		key,
		track: 'chat',
		label,
		prompt: { text, ...( post ? { post } : {} ) },
	};
}

/**
 * Status line for one completed action. A draft is said to be one, as the step
 * that would follow, publishing, is never offered.
 *
 * @param {Object} item             One post action.
 * @param {string} item.action      One of CHAT_ACTIONS.
 * @param {string} item.title       Post title as plain text.
 * @param {string} item.post_status Post status.
 * @return {string} Status line, or '' when there is nothing to say.
 */
function statusLine( { action, title, post_status: status } ) {
	const isDraft = 'draft' === status;
	switch ( action ) {
		case CHAT_ACTIONS.SEO_APPLIED:
			return title
				? sprintf(
						/* translators: %s: post title. */
						__( 'SEO fields saved for ‘%s’.', 'plume' ),
						title
					)
				: __( 'SEO fields saved.', 'plume' );
		case CHAT_ACTIONS.POST_CREATED:
			return isDraft
				? __( 'Draft created.', 'plume' )
				: __( 'Post created.', 'plume' );
		case CHAT_ACTIONS.POST_UPDATED:
			return isDraft
				? __( 'Draft updated.', 'plume' )
				: __( 'Post updated.', 'plume' );
		case CHAT_ACTIONS.POST_READ:
			if ( ! title ) {
				return '';
			}
			if ( isDraft ) {
				return sprintf(
					/* translators: %s: post title. */
					__( '‘%s’ is still a draft.', 'plume' ),
					title
				);
			}
			return sprintf(
				/* translators: %s: post title. */
				__( 'Next for ‘%s’:', 'plume' ),
				title
			);
		default:
			return '';
	}
}

/**
 * Status line and steps for one action on one post.
 *
 * Links open in a new tab so the conversation stays open. A link that is
 * unavailable (no `flowUrls`, a module switched off, a post type the screen
 * does not list, no editor link) is left out.
 *
 * @param {Object}   action               One post action.
 * @param {string}   action.action        One of CHAT_ACTIONS.
 * @param {number}   action.post_id       The post.
 * @param {string}   [action.post_type]   Post type; defaults to 'post'.
 * @param {string}   [action.title]       Post title as plain text.
 * @param {string}   [action.edit_url]    Block editor URL from the server; '' without `edit_post`.
 * @param {string}   [action.changes_url] Where the server shows what an update changed, if it still can.
 * @param {string}   [action.post_status] Post status.
 * @param {string[]} [action.needs]       What the post lacks: 'seo', 'image', 'links'.
 * @param {boolean}  [action.rewritable]  Whether chat can rewrite the body.
 * @return {{message: string, steps: Array}} `steps` is empty for an unknown action or post.
 */
export function stepsForAction( action ) {
	const postId = toPostId( action?.post_id );
	if (
		! postId ||
		! Object.values( CHAT_ACTIONS ).includes( action.action )
	) {
		return { message: '', steps: [] };
	}
	const postType = action.post_type || 'post';
	const needs = Array.isArray( action.needs ) ? action.needs : [];
	const post = {
		id: postId,
		title: action.title || '',
		type: postType,
		edit_link: action.edit_url || '',
	};
	const link = ( key, label, href ) => ( {
		key,
		label,
		href: href || null,
		newTab: true,
	} );
	const screen = ( name ) => buildFlowUrl( name, postId, { postType } );

	const openEditor = link(
		'open_editor',
		__( 'Open in editor', 'plume' ),
		editorLink( action.edit_url )
	);
	const lacking = {
		seo: () =>
			link(
				'seo',
				__( 'Write SEO fields', 'plume' ),
				screen( FLOW_SCREENS.SEO )
			),
		image: () =>
			link(
				'images',
				__( 'Add a featured image', 'plume' ),
				screen( FLOW_SCREENS.IMAGES )
			),
		links: () =>
			promptStep(
				'links',
				__( 'Add links to other posts', 'plume' ),
				__(
					'Add links in this post to other relevant posts on this site.',
					'plume'
				),
				post
			),
	};
	// Filtered before any limit, so a link that cannot show takes no place.
	const usable = ( steps ) =>
		steps.filter( ( step ) => step.href || step.prompt );
	const gaps = ( skip = '' ) =>
		usable(
			needs
				.filter( ( need ) => need !== skip && lacking[ need ] )
				.map( ( need ) => lacking[ need ]() )
		);

	let steps;
	if ( CHAT_ACTIONS.SEO_APPLIED === action.action ) {
		steps = [
			link(
				'seo',
				__( 'Review SEO fields', 'plume' ),
				screen( FLOW_SCREENS.SEO )
			),
			openEditor,
			...gaps( 'seo' ),
		];
	} else if ( CHAT_ACTIONS.POST_READ === action.action ) {
		let offers = gaps();
		if ( ! offers.length && action.rewritable && 'post' === postType ) {
			offers = [
				promptStep(
					'readability',
					__( 'Make it easier to read', 'plume' ),
					__( 'Make this post easier to read.', 'plume' ),
					post
				),
			];
		}
		steps = [ ...offers.slice( 0, MAX_STEPS - 1 ), openEditor ];
	} else if ( CHAT_ACTIONS.POST_UPDATED === action.action ) {
		const seeChanges = {
			...link(
				'changes',
				__( 'See what changed', 'plume' ),
				action.changes_url
			),
			track: 'generic',
		};
		steps = [ openEditor, seeChanges, ...gaps() ];
	} else {
		steps = [ openEditor, ...gaps() ];
	}

	return {
		message: statusLine( action ),
		steps: usable( steps ).slice( 0, MAX_STEPS ),
	};
}

/**
 * Follow-ups for the newest reply that are not about a post it changed.
 *
 * A plain answer is one that used no tool, with no post attached to the box.
 *
 * @param {Object}  message                  The newest message.
 * @param {Object}  [context]
 * @param {boolean} [context.canDraft]       Whether the person may have a post drafted.
 * @param {boolean} [context.isPostAttached] Whether a post is attached to the box.
 * @param {?Object} [context.nextSeoPost]    Post without SEO details, `{ id, title, type, edit_link }`.
 * @return {Array} Steps, empty when nothing fits.
 */
export function followUpsForReply(
	message,
	{ canDraft = false, isPostAttached = false, nextSeoPost = null } = {}
) {
	if (
		message?.role !== 'assistant' ||
		message.isError ||
		message.unfinished ||
		message.outOfCredits ||
		message.pending_plan ||
		message.page_card ||
		message.edit_card ||
		message.link_card
	) {
		return [];
	}
	const actions = message.post_actions ?? [];
	const isPlain =
		! actions.length && ! message.steps?.length && ! isPostAttached;
	const savedSeo = actions.some(
		( item ) => CHAT_ACTIONS.SEO_APPLIED === item.action
	);
	const steps = [];

	if (
		isPlain &&
		canDraft &&
		( message.content?.length ?? 0 ) >= DRAFTABLE_LENGTH
	) {
		steps.push(
			promptStep(
				'draft',
				__( 'Turn this into a post', 'plume' ),
				__( 'Turn your last answer into a draft post.', 'plume' )
			)
		);
	}
	if (
		( isPlain || savedSeo ) &&
		nextSeoPost &&
		! actions.some(
			( item ) => toPostId( item.post_id ) === nextSeoPost.id
		)
	) {
		steps.push(
			promptStep(
				'next_seo',
				sprintf(
					/* translators: %s: post title. */
					__( 'Write SEO details for ‘%s’', 'plume' ),
					nextSeoPost.title
				),
				__(
					'Write an SEO title and meta description for this post.',
					'plume'
				),
				nextSeoPost
			)
		);
	}
	return steps;
}
