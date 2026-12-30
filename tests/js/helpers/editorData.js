/**
 * A small stand-in for `@wordpress/data` in the block editor, which is a webpack
 * external and not installed. It holds the parts of the editor's stores that
 * Plume's chat column and post guard use.
 *
 * Use it with `jest.mock( '@wordpress/data', () => require( './helpers/editorData' ),
 * { virtual: true } )`.
 */
const { useSyncExternalStore } = require( 'react' );

const listeners = new Set();
let version = 0;

const state = {};

function reset() {
	Object.assign( state, {
		postId: 12,
		title: 'Widgets',
		status: 'draft',
		typing: false,
		preferences: {},
		dirty: false,
		saving: false,
		saveable: false,
		metaBoxes: false,
		postType: 'post',
		blocks: [],
		change: { tag: null, result: null, controller: null },
		savingLocks: new Set(),
		autosavingLocks: new Set(),
		notices: new Map(),
		log: [],
	} );
}
reset();

function subscribe( listener ) {
	listeners.add( listener );
	return () => listeners.delete( listener );
}

/**
 * Changes the store and re-renders whatever reads it.
 *
 * @param {Object} changes Values to set.
 */
function setState( changes ) {
	Object.assign( state, changes );
	version++;
	listeners.forEach( ( listener ) => listener() );
}

const stores = {
	'core/editor': {
		selectors: {
			getCurrentPostId: () => state.postId,
			getCurrentPostType: () => state.postType,
			getCurrentPostAttribute: ( name ) =>
				name === 'status' ? state.status : undefined,
			isSavingPost: () => state.saving,
			isEditedPostDirty: () => state.dirty,
			isEditedPostSaveable: () => state.saveable,
			getEditedPostAttribute: ( name ) =>
				name === 'title' ? state.title : undefined,
		},
		actions: {
			lockPostSaving: ( name ) => {
				state.savingLocks.add( name );
				state.log.push( `lockSaving:${ name }` );
			},
			unlockPostSaving: ( name ) => {
				state.savingLocks.delete( name );
				state.log.push( `unlockSaving:${ name }` );
			},
			lockPostAutosaving: ( name ) => {
				state.autosavingLocks.add( name );
				state.log.push( `lockAutosaving:${ name }` );
			},
			unlockPostAutosaving: ( name ) => {
				state.autosavingLocks.delete( name );
				state.log.push( `unlockAutosaving:${ name }` );
			},
		},
	},
	'core/edit-post': {
		selectors: {
			hasMetaBoxes: () => state.metaBoxes,
		},
		actions: {},
	},
	'core/block-editor': {
		selectors: {
			isTyping: () => state.typing,
			getBlocks: () => state.blocks,
			getSelectedBlockClientId: () => null,
		},
		actions: {},
	},
	'core/interface': {
		selectors: { getActiveComplementaryArea: () => null },
		actions: {
			disableComplementaryArea: () => {
				state.log.push( 'closeSidebar' );
			},
		},
	},
	// The store of changes to the open page or post.
	'plume/page-change': {
		selectors: { getState: () => state.change },
		actions: {
			applyKept: ( postId, change ) => {
				state.log.push( `apply:${ postId }:${ change }` );
			},
			applyPlan: ( postId, plan ) => {
				state.log.push( `applyPlan:${ postId }:${ plan }` );
			},
		},
	},
	'core/preferences': {
		selectors: {
			get: ( scope, name ) => state.preferences[ `${ scope }/${ name }` ],
		},
		actions: {
			set: ( scope, name, value ) =>
				setState( {
					preferences: {
						...state.preferences,
						[ `${ scope }/${ name }` ]: value,
					},
				} ),
		},
	},
	'core/notices': {
		selectors: {},
		actions: {
			createInfoNotice: ( content ) => {
				state.log.push( `info:${ content }` );
			},
			createNotice: ( status, content, options = {} ) => {
				state.notices.set( options.id, {
					status,
					content,
					...options,
				} );
			},
			removeNotice: ( id ) => {
				state.notices.delete( id );
			},
		},
	},
};

// A store nothing has registered reads as nothing, as in WordPress.
const select = ( name ) => stores[ name ]?.selectors;
const dispatch = ( name ) => stores[ name ]?.actions;

function useSelect( callback ) {
	useSyncExternalStore( subscribe, () => version );
	return callback( select );
}

module.exports = {
	state,
	reset,
	setState,
	select,
	dispatch,
	useSelect,
	useDispatch: dispatch,
	useRegistry: () => ( { select, dispatch } ),
};
