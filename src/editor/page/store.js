/**
 * What the change box knows, kept in a store so that closing the sidebar loses
 * nothing.
 */
import apiFetch from '@wordpress/api-fetch';
import { parse, serialize } from '@wordpress/blocks';
import { createReduxStore, register } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import { isOutOfCreditsError } from '../../shared/credits';
import { applySections, pageRoot, readSections } from './applyChange';
import { STORE_NAME } from './storeName';

export { STORE_NAME };

/** Earlier requests sent along, so that "make it shorter" is understood. */
const HISTORY = 2;

const DEFAULT_STATE = {
	request: '',
	// The controller of the request on its way, if one is.
	controller: null,
	cancelled: false,
	error: null,
	// What a request that failed had already cost.
	spent: 0,
	outOfCredits: false,
	creditStatus: undefined,
	// What the last answer did.
	result: null,
	history: [],
	// Details to fill in that changes have brought since the editor opened.
	toCheck: [],
};

/**
 * Why a change could not be put into the page, for the person.
 *
 * @param {string} problem From applySections().
 * @return {string}
 */
function problemMessage( problem ) {
	if ( 'invalid' === problem ) {
		return __(
			'The editor could not read the change, so your page is as it was. Ask again, which uses credits.',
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
		case 'SET_REQUEST':
			return { ...state, request: action.request };
		case 'START':
			return {
				...state,
				controller: action.controller,
				cancelled: false,
				error: null,
				spent: 0,
				outOfCredits: false,
				result: null,
			};
		case 'CANCEL':
			return { ...state, controller: null, cancelled: true };
		case 'DONE':
			return {
				...state,
				controller: null,
				result: action.result,
				error: action.error,
				// A change that could not be applied stays in the box to ask again.
				request: action.error ? state.request : '',
				creditStatus: action.creditStatus ?? state.creditStatus,
				toCheck: [ ...state.toCheck, ...action.toCheck ],
				history: action.error
					? state.history
					: [ ...state.history, action.turn ].slice( -HISTORY ),
			};
		case 'FAIL':
			return {
				...state,
				controller: null,
				error: action.error,
				spent: action.spent,
				outOfCredits: action.outOfCredits,
				creditStatus: action.creditStatus ?? state.creditStatus,
			};
	}
	return state;
}

/**
 * Send the open page to the server and put what comes back into it.
 *
 * @param {Object}   thunk          The store's thunk arguments.
 * @param {Function} thunk.select   Selectors of this store.
 * @param {Function} thunk.dispatch Actions of this store.
 * @param {Object}   thunk.registry The data registry.
 * @param {number}   postId         Page open in the editor.
 * @param {string}   path           Route to send it to.
 * @param {Object}   data           What goes with the page.
 * @param {string}   asked          The person's words.
 * @return {Promise<void>}
 */
async function send(
	{ select, dispatch, registry },
	postId,
	path,
	data,
	asked
) {
	const blockEditor = registry.select( 'core/block-editor' );
	const editor = registry.select( 'core/editor' );
	const root = pageRoot( blockEditor );
	const sent = readSections( blockEditor.getBlocks( root ), serialize );
	const controller = new window.AbortController();
	dispatch( { type: 'START', controller } );

	let reply;
	try {
		reply = await apiFetch( {
			path,
			method: 'POST',
			signal: controller.signal,
			data: {
				sections: sent.sections,
				locked: sent.locked,
				title: editor.getEditedPostAttribute( 'title' ) ?? '',
				excerpt: editor.getEditedPostAttribute( 'excerpt' ) ?? '',
				...data,
			},
		} );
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
	if ( reply.sections ) {
		const stillHere =
			editor.getCurrentPostId() === postId &&
			pageRoot( blockEditor ) === root;
		const outcome = stillHere
			? applySections(
					sent,
					blockEditor.getBlocks( root ),
					reply.sections,
					{ parse, serialize }
				)
			: { problem: 'moved' };
		if ( outcome.blocks ) {
			registry
				.dispatch( 'core/block-editor' )
				.replaceInnerBlocks( root, outcome.blocks, false );
		} else {
			problem = outcome.problem;
		}
	}

	dispatch( {
		type: 'DONE',
		error: problem ? problemMessage( problem ) : null,
		creditStatus: reply.credit_status,
		toCheck: problem ? [] : ( reply.to_check ?? [] ),
		turn: { asked, answered: reply.answer.slice( 0, 2000 ) },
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
		},
	} );
}

export const actions = {
	setRequest: ( request ) => ( { type: 'SET_REQUEST', request } ),

	cancel:
		() =>
		( { select, dispatch } ) => {
			select.getState().controller?.abort();
			dispatch( { type: 'CANCEL' } );
		},

	/**
	 * Send what is in the box and put the answer into the page.
	 *
	 * @param {number}      postId  Page open in the editor.
	 * @param {number|null} section The only section to change, or null.
	 * @return {Function} Thunk.
	 */
	ask: ( postId, section ) => async ( thunk ) => {
		const { request, controller: busy, history } = thunk.select.getState();
		const asked = request.trim();
		if ( ! asked || busy ) {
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
			asked
		);
	},

	/**
	 * Apply a change chat has worked out. Where it cannot be, the person's words
	 * are left in the box to ask again here.
	 *
	 * @param {number} postId  Page open in the editor.
	 * @param {string} request What the person asked in chat.
	 * @param {string} change  The change kept by the server.
	 * @return {Function} Thunk.
	 */
	applyKept: ( postId, request, change ) => async ( thunk ) => {
		const { select, dispatch, registry } = thunk;
		if ( select.getState().controller ) {
			return;
		}
		dispatch( { type: 'SET_REQUEST', request } );
		if ( registry.select( 'core/editor' ).isEditedPostDirty() ) {
			dispatch( {
				type: 'FAIL',
				error: __(
					'This page has changes that are not saved, so nothing was changed. Save them, then ask again, which uses credits.',
					'plume'
				),
				spent: 0,
				outOfCredits: false,
			} );
			return;
		}
		await send(
			thunk,
			postId,
			`/plume/v1/page-changes/${ postId }/apply`,
			{ change },
			request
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

/**
 * Register the store. Called once, on a page that may be changed.
 *
 * @return {void}
 */
export function registerStore() {
	register( createReduxStore( STORE_NAME, { reducer, actions, selectors } ) );
}
