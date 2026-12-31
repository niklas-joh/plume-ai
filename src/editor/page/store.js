/**
 * The change to the open post or page: asked for, on its way, and what came of
 * it. Kept in a store so that closing the chat loses nothing.
 */
import apiFetch from '@wordpress/api-fetch';
import { parse, serialize } from '@wordpress/blocks';
import { createReduxStore, register } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import { isOutOfCreditsError } from '../../shared/credits';
import {
	applySections,
	changedAddresses,
	pageRoot,
	readSections,
	savedSections,
} from './applyChange';
import { KEPT_TAG, STORE_NAME } from './storeName';

export { STORE_NAME };

const DEFAULT_STATE = {
	// The controller of the request on its way, if one is.
	controller: null,
	cancelled: false,
	error: null,
	// What a request that failed had already cost.
	spent: 0,
	outOfCredits: false,
	// A refusal that asking the same thing again cannot change.
	isFinal: false,
	creditStatus: undefined,
	// What the last answer did.
	result: null,
	// Details to fill in that changes have brought since the editor opened.
	toCheck: [],
	// Which message of the chat asked, so that only its card shows the answer.
	tag: null,
	// Kept changes the server has handed over, which it will not give again.
	used: [],
};

/**
 * Why a change could not be put into the page, for the person.
 *
 * @param {string}  problem From applySections().
 * @param {boolean} isPost  Whether it is a post that is open.
 * @return {string}
 */
function problemMessage( problem, isPost ) {
	if ( 'invalid' === problem ) {
		return isPost
			? __(
					'The editor could not read the change, so your post is as it was. Ask again, which uses credits.',
					'plume'
				)
			: __(
					'The editor could not read the change, so your page is as it was. Ask again, which uses credits.',
					'plume'
				);
	}
	if ( isPost ) {
		return __(
			'You edited that part of the post while Plume was working, so nothing was changed. Ask again, which uses credits.',
			'plume'
		);
	}
	return __(
		'You edited that part of the page while Plume was working, so nothing was changed. Ask again, which uses credits.',
		'plume'
	);
}

/**
 * @param {Object} state  Store state.
 * @param {Object} action Action.
 * @return {Object} The next state.
 */
export function reducer( state = DEFAULT_STATE, action ) {
	switch ( action.type ) {
		case 'START':
			return {
				...state,
				controller: action.controller,
				cancelled: false,
				error: null,
				spent: 0,
				outOfCredits: false,
				isFinal: false,
				result: null,
				tag: action.tag ?? null,
			};
		case 'USED':
			return { ...state, used: [ ...state.used, action.change ] };
		case 'CANCEL':
			return { ...state, controller: null, cancelled: true };
		case 'DONE':
			return {
				...state,
				controller: null,
				result: action.result,
				error: action.error,
				creditStatus: action.creditStatus ?? state.creditStatus,
				toCheck: [ ...state.toCheck, ...action.toCheck ],
			};
		case 'FAIL':
			return {
				...state,
				controller: null,
				// A stopped earlier request says nothing about this one.
				cancelled: false,
				error: action.error,
				spent: action.spent,
				outOfCredits: action.outOfCredits,
				isFinal: action.isFinal ?? false,
				creditStatus: action.creditStatus ?? state.creditStatus,
				tag: action.tag ?? state.tag,
				// A refusal made before anything was sent leaves no earlier answer under it.
				result: action.tag ? null : state.result,
			};
	}
	return state;
}

/**
 * Ask the server what to change and put what comes back into the open post or page.
 *
 * @param {Object}   thunk          The store's thunk arguments.
 * @param {Function} thunk.select   Selectors of this store.
 * @param {Function} thunk.dispatch Actions of this store.
 * @param {Object}   thunk.registry The data registry.
 * @param {number}   postId         Page open in the editor.
 * @param {string}   tag            The chat message that asked, or KEPT_TAG.
 * @param {Function} request        `( sent, signal )`, resolves to the server's reply.
 * @return {Promise<void>}
 */
async function putIn( { select, dispatch, registry }, postId, tag, request ) {
	const blockEditor = registry.select( 'core/block-editor' );
	const editor = registry.select( 'core/editor' );
	const root = pageRoot( blockEditor );
	const sent = readSections( blockEditor.getBlocks( root ), serialize );
	const title = editor.getEditedPostAttribute( 'title' ) ?? '';
	const controller = new window.AbortController();
	const isPost = 'post' === editor.getCurrentPostType?.();
	dispatch( { type: 'START', controller, tag } );

	let reply;
	try {
		reply = await request( sent, controller.signal );
	} catch ( error ) {
		// A cancelled request answers nobody.
		if ( select.getState().controller === controller ) {
			dispatch( {
				type: 'FAIL',
				error: error.message,
				spent: error.data?.credits ?? 0,
				outOfCredits: isOutOfCreditsError( {
					code: error.code,
					status: error.data?.status,
				} ),
				creditStatus: error.data?.credit_status,
			} );
		}
		return;
	}
	if ( select.getState().controller !== controller ) {
		return;
	}

	let problem = null;
	// The blocks the change wrote, for a line round them.
	let written = [];
	if ( reply.sections ) {
		const stillHere =
			editor.getCurrentPostId() === postId &&
			pageRoot( blockEditor ) === root;
		const blocks = stillHere ? blockEditor.getBlocks( root ) : [];
		let outcome = { problem: 'moved' };
		if ( stillHere ) {
			// A new title is never written over one typed meanwhile.
			outcome =
				undefined !== reply.title &&
				( editor.getEditedPostAttribute( 'title' ) ?? '' ) !== title
					? { problem: 'touched' }
					: applySections( sent, blocks, reply.sections, {
							parse,
							serialize,
						} );
		}
		if ( outcome.blocks ) {
			written = outcome.blocks
				.map( ( { clientId } ) => clientId )
				.filter( ( id ) => ! sent.ids.includes( id ) );
			const isRewritten =
				outcome.blocks.length !== blocks.length ||
				outcome.blocks.some( ( block, i ) => block !== blocks[ i ] );
			if ( isRewritten ) {
				registry
					.dispatch( 'core/block-editor' )
					.replaceInnerBlocks( root, outcome.blocks, false );
			}
			if ( undefined !== reply.title ) {
				// Cached, it joins the step above, so one Undo takes back both.
				registry
					.dispatch( 'core/editor' )
					.editPost(
						{ title: reply.title },
						isRewritten ? { isCached: true } : {}
					);
			}
		} else {
			problem = outcome.problem;
		}
	}

	dispatch( {
		type: 'DONE',
		error: problem
			? ( reply.notPut ?? problemMessage( problem, isPost ) )
			: null,
		creditStatus: reply.credit_status,
		toCheck: problem ? [] : ( reply.to_check ?? [] ),
		result: {
			// What it says it did would be untrue if nothing was applied.
			answer: problem ? '' : reply.answer,
			changes: problem ? [] : reply.changes,
			addresses: problem ? { added: [], removed: [] } : reply.addresses,
			credits: reply.credits ?? null,
			// The page as the change left it, to tell whether it has been edited since.
			after:
				reply.sections && ! problem
					? editor.getEditedPostContent()
					: null,
			written,
			titled: ! problem && undefined !== reply.title,
			fields: problem ? undefined : reply.fields,
		},
	} );
}

/**
 * Send the open page to the server with what was asked of it.
 *
 * @param {Object} thunk  The store's thunk arguments.
 * @param {number} postId Page open in the editor.
 * @param {string} path   Route to send it to.
 * @param {Object} data   What goes with the page.
 * @param {string} tag    The chat message that asked, or KEPT_TAG.
 * @return {Promise<void>}
 */
function send( thunk, postId, path, data, tag ) {
	const editor = thunk.registry.select( 'core/editor' );
	return putIn( thunk, postId, tag, ( sent, signal ) =>
		apiFetch( {
			path,
			method: 'POST',
			signal,
			data: {
				sections: sent.sections,
				locked: sent.locked,
				title: editor.getEditedPostAttribute( 'title' ) ?? '',
				excerpt: editor.getEditedPostAttribute( 'excerpt' ) ?? '',
				...data,
			},
		} )
	);
}

/**
 * A waiting change to a post, as the reply putIn() takes. The title goes in with
 * the text; the status and custom fields are left for the person to set.
 *
 * @param {Object} preview The plan's preview.
 * @param {Object} sent    What readSections() gave when it was asked for.
 * @return {Object}
 */
function planReply( preview, sent ) {
	const notPut = __(
		'The change could not be put into the editor, so your post is as it was. It is still waiting in the chat on Plume’s own screen.',
		'plume'
	);
	const saves = preview.saves ?? '';
	// Saving would refuse this too, rather than empty the post.
	if ( ! saves.trim() ) {
		throw new Error( notPut );
	}
	const changes = preview.changes ?? [];
	const skipped = preview.skipped ?? [];
	const rest = changes.filter( ( { field } ) => 'title' !== field );
	// The listed title is decoded for reading, so the post takes the one saving would store.
	const title =
		rest.length < changes.length ? preview.saves_title : undefined;
	const sections = savedSections( sent, saves, { parse, serialize } );
	// Only the status or a field changes, which the editor is not handed.
	if (
		undefined === title &&
		sections.length === sent.sections.length &&
		sections.every( ( { from }, i ) => from === i )
	) {
		throw new Error(
			__(
				'This change does not touch the text or the title, so there is nothing to put into the editor. It is still waiting in the chat on Plume’s own screen.',
				'plume'
			)
		);
	}
	return {
		sections,
		title,
		// Not the model's description of the plan, which may speak of publishing.
		answer: __( 'The change is in your post.', 'plume' ),
		changes: [],
		addresses: changedAddresses( sent.sections.join( '' ), saves ),
		fields:
			rest.length || skipped.length
				? {
						// The notes on a status speak of applying, which is not what happens here.
						changes: rest.map( ( field ) => ( {
							...field,
							visibility: '',
						} ) ),
						skipped,
					}
				: undefined,
		notPut,
	};
}

export const actions = {
	cancel:
		() =>
		( { select, dispatch } ) => {
			select.getState().controller?.abort();
			dispatch( { type: 'CANCEL' } );
		},

	/**
	 * Say that a change asked for from chat cannot be sent.
	 *
	 * @param {string} tag   The message that asked.
	 * @param {string} error Why.
	 * @return {Object} Action.
	 */
	refuse: ( tag, error ) => ( {
		type: 'FAIL',
		tag,
		error,
		spent: 0,
		outOfCredits: false,
		isFinal: true,
	} ),

	/**
	 * Send the open post or page with what was asked, and put the answer into it.
	 *
	 * @param {number}      postId          Post or page open in the editor.
	 * @param {number|null} section         The only section to change, or null.
	 * @param {Object}      asked
	 * @param {string}      asked.request   What the person typed.
	 * @param {Object[]}    [asked.history] The chat's earlier exchanges.
	 * @param {string}      asked.tag       The message that asked.
	 * @return {Function} Thunk.
	 */
	ask:
		( postId, section, { request, history = [], tag } ) =>
		async ( thunk ) => {
			const asked = request.trim();
			if ( ! asked || thunk.select.getState().controller ) {
				return;
			}
			await send(
				thunk,
				postId,
				`/plume/v1/page-changes/${ postId }`,
				{
					request: asked,
					...( null === section ? {} : { section } ),
					history,
				},
				tag
			);
		},

	/**
	 * Apply a change chat has worked out on Plume's own screen.
	 *
	 * @param {number} postId Page open in the editor.
	 * @param {string} change The change kept by the server.
	 * @return {Function} Thunk.
	 */
	applyKept: ( postId, change ) => async ( thunk ) => {
		const { select, dispatch, registry } = thunk;
		if ( select.getState().controller ) {
			return;
		}
		if ( registry.select( 'core/editor' ).isEditedPostDirty() ) {
			dispatch(
				actions.refuse(
					KEPT_TAG,
					__(
						'This page has changes that are not saved, so nothing was changed. Save them, then press Apply it.',
						'plume'
					)
				)
			);
			return;
		}
		await send(
			thunk,
			postId,
			`/plume/v1/page-changes/${ postId }/apply`,
			{ change },
			KEPT_TAG
		);
		// Only an answer from the server leaves a result.
		if ( select.getState().result ) {
			dispatch( { type: 'USED', change } );
		}
	},

	/**
	 * Put a waiting change to the open post into the editor without saving it
	 * (WordPress may autosave a draft). Nothing is removed on the server.
	 *
	 * @param {number} postId Post open in the editor.
	 * @param {string} plan   The waiting plan.
	 * @return {Function} Thunk.
	 */
	applyPlan: ( postId, plan ) => async ( thunk ) => {
		const { select, dispatch, registry } = thunk;
		if ( select.getState().controller ) {
			return;
		}
		if ( registry.select( 'core/editor' ).isEditedPostDirty() ) {
			dispatch(
				actions.refuse(
					KEPT_TAG,
					__(
						'This post has changes that are not saved, so the change was not put in. It is still waiting in the chat on Plume’s own screen.',
						'plume'
					)
				)
			);
			return;
		}
		await putIn( thunk, postId, KEPT_TAG, async ( sent, signal ) =>
			planReply(
				await apiFetch( {
					path: `/plume/v1/plans/${ encodeURIComponent( plan ) }/preview`,
					// The post as it is now is kept as a revision first.
					method: 'POST',
					data: { keep: true },
					signal,
				} ),
				sent
			)
		);
	},

	/**
	 * Put a saved earlier version into the editor, as one step to undo.
	 *
	 * @param {string} content The page as it was.
	 * @return {Function} Thunk.
	 */
	putBack:
		( content ) =>
		( { registry } ) => {
			registry
				.dispatch( 'core/block-editor' )
				.replaceInnerBlocks(
					pageRoot( registry.select( 'core/block-editor' ) ),
					parse( content ),
					false
				);
		},
};

export const selectors = {
	getState: ( state ) => state,
};

let isRegistered = false;

/**
 * Register the store, once: on a page that may be changed, or for the chat
 * beside a post the first time it asks for a change.
 *
 * @return {void}
 */
export function registerStore() {
	if ( isRegistered ) {
		return;
	}
	isRegistered = true;
	register( createReduxStore( STORE_NAME, { reducer, actions, selectors } ) );
}
