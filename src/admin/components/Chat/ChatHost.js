/**
 * Where the chat is running: Plume's own screen, or beside a post in the editor.
 *
 * The chat is one set of components. What differs between the two places is asked
 * here, so no component has to look at the address or the page to find out. The
 * default is Plume's own screen, which therefore needs no provider.
 */
import { createContext, useContext } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import executePlan from './executePlan';
import { SURFACE_ADMIN_CHAT } from '../../../shared/surfaces';

const NO_GUARD = { isDirty: false, blockedReason: null };

/**
 * @typedef {Object} ChatHost
 * @property {string}   surface    Screen sent with each message, for usage statistics.
 * @property {string}   screen     Name an upgrade click is counted under.
 * @property {?Object}  post       The post or page open beside the chat, `{ id, title, type }`, or null.
 * @property {Function} execute    Applies a plan, `( plan, data )`.
 * @property {Function} noteReply  Told about every reply body.
 * @property {Function} isOpenPost Whether a post ID is the post open beside the chat.
 * @property {?Function} applyHere Puts a kept change into the open page, `( change )`;
 *                                 else null.
 * @property {Function} useIsUsed  Hook: whether a kept change has been applied here.
 * @property {Function} useGuard   Hook: what the open post's state means for a waiting plan.
 * @property {Function} usePickedPart Hook: the part picked in the editor, `{ id, words, label, remove }`, or null.
 * @property {Function} useIsChanging Hook: whether a change to the open post is being worked out.
 * @property {?Function} changePost  Asks for a change to the open post; else null.
 * @property {?Function} PostChangeCard Shows what came of it, under the reply that asked.
 * @property {?ReactElement} designControl The open page's design, for the message box.
 * @property {?ReactElement} aboveComposer What no message asked for: a change sent from
 *                                        Plume's screen, or what a change of design did.
 * @property {?Object}  startWords `{ id, text }` to put in the message box.
 * @property {?number}  startChat The chat to open instead of the post's latest.
 * @property {?number}  lastChat  The chat to open when the post has none of its own.
 * @property {?Function} peek     Set where only the message box shows of a chat not yet seen:
 *                                its last reply is shown above the box, and this opens it all.
 * @property {?string}  takenPlan A waiting plan handed to the editor, so not offered for review too.
 * @property {?boolean} isNarrow   True where the chat is always narrow; null lets the window decide.
 * @property {?Function} onClose   Closes the chat where it can be closed; else null.
 */

/** @type {ChatHost} */
export const OWN_SCREEN = {
	surface: SURFACE_ADMIN_CHAT,
	screen: 'chat',
	post: null,
	execute: executePlan,
	noteReply: () => {},
	isOpenPost: () => false,
	applyHere: null,
	useIsUsed: () => false,
	useGuard: () => NO_GUARD,
	usePickedPart: () => null,
	useIsChanging: () => false,
	changePost: null,
	PostChangeCard: null,
	designControl: null,
	aboveComposer: null,
	startWords: null,
	startChat: null,
	lastChat: null,
	peek: null,
	takenPlan: null,
	isNarrow: null,
	onClose: null,
};

export const ChatHostContext = createContext( OWN_SCREEN );

/**
 * @return {ChatHost} Where this chat is running.
 */
export const useChatHost = () => useContext( ChatHostContext );

/**
 * Says so when a change waiting beside a post is for a different one.
 *
 * @param {ChatHost} host Where the chat runs.
 * @param {?Object}  plan Pending plan.
 * @return {?string} The line, or null.
 */
export function otherPostNote( host, plan ) {
	if ( ! host.post || ! plan?.post_id || host.isOpenPost( plan.post_id ) ) {
		return null;
	}
	return sprintf(
		/* translators: %d: post ID. */
		__(
			'This change is for another post (ID %d), not the one you are editing.',
			'plume'
		),
		plan.post_id
	);
}
