/**
 * Keeps the post that is open in the editor in step with changes Plume makes to it.
 *
 * WordPress sends the editor's whole content on save, so after a change on the
 * server the open editor must reload before it saves again, and a change must
 * not land on top of work that is not saved yet.
 */
import { useSelect, select, dispatch } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import { addFilter } from '@wordpress/hooks';
import executePlan from '../../admin/components/Chat/executePlan';
import { CHAT_ACTIONS } from '../../admin/components/Chat/chatPostActions';
import { leaveFor } from '../navigation';

// Each approval locks under its own name (this prefix and a number), so that
// unlocking after a refused one cannot release the lock of another, or of an
// update that already happened.
const APPLY_LOCK = 'plume-apply';
const STALE_LOCK = 'plume-stale';

// For the life of the page: no component state could be trusted to remember it.
let outcomeUnknown = false;
let requests = 0;
// The locks Plume holds on the open post.
const held = new Set();
// Those whose request the server has not answered yet.
const waiting = new Set();

const unsavedMessage = () =>
	__(
		'You have changes that are not saved yet. Save the post first, so nothing you wrote is lost.',
		'plume'
	);
const unknownMessage = () =>
	__(
		'We could not confirm the change. Reload before you save or preview.',
		'plume'
	);
const applyingMessage = () =>
	__(
		'Plume is applying a change. Wait for it to finish before you save or preview.',
		'plume'
	);
const staleMessage = () =>
	__(
		'Plume updated this post. Reload before you save or preview, or your next save will undo the update. Copy anything you have not saved first.',
		'plume'
	);

/**
 * Whether the editor holds work that is not saved.
 *
 * @param {Object} editor `core/editor` selectors.
 * @return {boolean} True while saving or with unsaved work.
 */
function hasUnsavedWork( editor ) {
	if ( editor.isSavingPost() ) {
		return true;
	}
	// A new post has edits of its own before the person writes anything.
	return editor.getCurrentPostAttribute( 'status' ) === 'auto-draft'
		? editor.isEditedPostSaveable()
		: editor.isEditedPostDirty();
}

/**
 * Whether this is the post open in the editor.
 *
 * @param {number|string|undefined} postId Post a plan or action is about.
 * @return {boolean} True for the open post.
 */
function isOpenPost( postId ) {
	const openId = Number( select( 'core/editor' ).getCurrentPostId() );
	return openId > 0 && Number( postId ) === openId;
}

function lock( name ) {
	held.add( name );
	dispatch( 'core/editor' ).lockPostSaving( name );
	dispatch( 'core/editor' ).lockPostAutosaving( name );
}

function unlock( name ) {
	held.delete( name );
	dispatch( 'core/editor' ).unlockPostSaving( name );
	dispatch( 'core/editor' ).unlockPostAutosaving( name );
}

// With meta boxes on screen, Preview saves without looking at the locks, so
// the save itself is refused too while Plume holds one. The editor shows the
// message and sends neither the post nor the meta boxes.
addFilter( 'editor.preSavePost', 'plume/hold-save', ( edits ) => {
	if ( held.size === 0 ) {
		return edits;
	}
	if ( outcomeUnknown ) {
		throw new Error( unknownMessage() );
	}
	// Nothing has changed yet while every lock is still waiting for an answer.
	const applying = [ ...held ].every( ( name ) => waiting.has( name ) );
	throw new Error( applying ? applyingMessage() : staleMessage() );
} );

function showNotice( id, message, actions ) {
	dispatch( 'core/notices' ).createNotice( 'warning', message, {
		id,
		isDismissible: false,
		actions,
	} );
}

/**
 * The notice button that reloads the editor.
 *
 * @param {string} [url] Where to go; this page again when absent.
 * @return {{label: string, onClick: Function}} A notice action.
 */
const reloadAction = ( url ) => ( {
	label: __( 'Reload', 'plume' ),
	onClick: () => leaveFor( url ),
} );

/**
 * Applies a plan from the editor. The only way the sidebar applies one.
 *
 * For a plan that changes the open post: refuses while there is unsaved work,
 * locks saving for the request, unlocks on a refusal (4xx) or when nothing was
 * saved, stays locked when the outcome is unknown, and reloads the editor on
 * success unless there is something left out to read first.
 *
 * @param {Object} plan   Pending plan.
 * @param {Object} [data] Edits and choices to apply with it.
 * @return {Promise<Object>} The server's answer.
 */
async function execute( plan, data = {} ) {
	if ( outcomeUnknown ) {
		throw new Error( unknownMessage() );
	}
	if ( ! isOpenPost( plan.post_id ) ) {
		return executePlan( plan, data );
	}

	const editor = select( 'core/editor' );
	if ( hasUnsavedWork( editor ) ) {
		throw new Error( unsavedMessage() );
	}

	const body = { ...data };
	// Left as an auto-draft, the post would be cleared away by WordPress.
	if (
		plan.plan_type !== 'seo' &&
		! plan.post_status &&
		! body.status &&
		editor.getCurrentPostAttribute( 'status' ) === 'auto-draft'
	) {
		body.status = 'draft';
	}

	requests++;
	const lockName = `${ APPLY_LOCK }-${ requests }`;
	lock( lockName );
	waiting.add( lockName );
	let response;
	try {
		response = await executePlan( plan, body );
	} catch ( error ) {
		const status = error?.data?.status;
		if ( status >= 400 && status < 500 ) {
			unlock( lockName );
			throw error;
		}
		outcomeUnknown = true;
		showNotice( APPLY_LOCK, unknownMessage(), [ reloadAction() ] );
		throw new Error( unknownMessage() );
	} finally {
		waiting.delete( lockName );
	}

	const skipped = Object.values( response?.skipped ?? {} );
	// SEO details where every field was refused changed nothing.
	if (
		response?.updated?.length === 0 &&
		! skipped.includes( 'save_failed' )
	) {
		unlock( lockName );
		return response;
	}

	// Says why saving is locked while the person is still on the page.
	showNotice(
		APPLY_LOCK,
		response?.not_saved
			? `${ response.not_saved } ${ staleMessage() }`
			: staleMessage(),
		[ reloadAction( response?.edit_url ) ]
	);
	// A reload would drop unsaved input in classic meta boxes without asking,
	// and the lines saying what was left out. The person then presses Reload.
	if (
		! response?.not_saved &&
		skipped.length === 0 &&
		! select( 'core/edit-post' )?.hasMetaBoxes?.()
	) {
		leaveFor( response?.edit_url );
	}
	return response;
}

/**
 * Locks saving when a chat reply says the open post was already updated, which
 * happens when the site lets Plume make that change without asking.
 *
 * @param {Object} reply Reply body from POST /conversations/{id}/messages.
 */
function noteReply( reply ) {
	const actions = Array.isArray( reply?.post_actions )
		? reply.post_actions
		: [];
	const update = actions.find(
		( item ) =>
			( item.action === CHAT_ACTIONS.POST_UPDATED ||
				item.action === CHAT_ACTIONS.SEO_APPLIED ) &&
			isOpenPost( item.post_id )
	);
	if ( ! update ) {
		return;
	}

	lock( STALE_LOCK );
	showNotice( STALE_LOCK, staleMessage(), [
		reloadAction( update.edit_url ),
		{
			label: __( 'Keep my version', 'plume' ),
			onClick: () => {
				if ( outcomeUnknown ) {
					return;
				}
				unlock( STALE_LOCK );
				dispatch( 'core/notices' ).removeNotice( STALE_LOCK );
			},
		},
	] );
}

/**
 * What the open post's state means for a waiting plan.
 *
 * @param {?Object} plan Pending plan, or null.
 * @return {{isDirty: boolean, blockedReason: ?string}} `isDirty` while the editor holds unsaved work; `blockedReason` is the text to show while that stops the plan being approved.
 */
export default function useOpenPost( plan ) {
	const { isDirty, isTarget } = useSelect(
		( read ) => {
			const editor = read( 'core/editor' );
			return {
				isDirty: hasUnsavedWork( editor ),
				isTarget:
					Number( plan?.post_id ) ===
					Number( editor.getCurrentPostId() ),
			};
		},
		[ plan?.post_id ]
	);

	return {
		isDirty,
		blockedReason: isDirty && isTarget ? unsavedMessage() : null,
	};
}

export { execute, noteReply, isOpenPost };
