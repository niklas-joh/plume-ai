import { useEffect, useRef, useState } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';
import { askKey } from '../../shared/askKey';
import { PHONE_LAYOUT_QUERY } from '../../admin/utils/useMediaQuery';
import { pageRoot } from '../page/applyChange';
import { KEPT_TAG, STORE_NAME } from '../page/storeName';

/**
 * What chat on Plume's own screen left for this post or page: the person's
 * words, the change it worked out when there is one, and the chat it was in.
 *
 * @param {string} stored As kept in session storage.
 * @return {{request: string, change: (string|undefined), plan: (string|undefined), chat: (number|undefined)}}
 */
function readAsk( stored ) {
	try {
		const kept = JSON.parse( stored );
		if ( 'string' === typeof kept?.request ) {
			return kept;
		}
	} catch {
		// The words on their own.
	}
	return { request: stored };
}

/**
 * Picks up what was left on Plume's own screen. A change that was worked out
 * there is put in once. Words with no change, or whose change did not happen,
 * go in the message box, and nothing is sent.
 *
 * @example
 * const { words, chat, plan } = useKeptAsk( postId, { isReady: true, open } );
 *
 * @param {number}   postId          Post or page open in the editor.
 * @param {Object}   options
 * @param {boolean}  options.isReady Whether the chat can be opened.
 * @param {Function} options.open    Opens the chat.
 * @return {{words: ?{id: number, text: string}, chat: ?number, plan: ?string}} Words to put in the message box, the chat to open, and the waiting plan handed to the editor.
 */
export default function useKeptAsk( postId, { isReady, open } ) {
	const [ words, setWords ] = useState( null );
	const [ left, setLeft ] = useState( null );
	const hasRead = useRef( false );
	// The words of a change being applied, in case it does not happen.
	const applying = useRef( null );
	// A change can only be applied once the editor holds the post.
	const hasBlocks = useSelect( ( select ) => {
		const blockEditor = select( 'core/block-editor' );
		if ( blockEditor.getBlocks( pageRoot( blockEditor ) ).length > 0 ) {
			return true;
		}
		// An empty post never gets a block, so it is ready once the editor is.
		const editor = select( 'core/editor' );
		return Boolean(
			editor?.__unstableIsEditorReady?.() &&
			! editor.getEditedPostContent()
		);
	}, [] );
	// Null until a kept change has been tried.
	const outcome = useSelect( ( select ) => {
		const state = select( STORE_NAME )?.getState();
		if ( state?.tag !== KEPT_TAG || state.controller ) {
			return null;
		}
		if ( state.error || state.cancelled ) {
			return 'failed';
		}
		return state.result ? 'done' : null;
	}, [] );
	const { applyKept, applyPlan } = useDispatch( STORE_NAME ) ?? {};

	useEffect( () => {
		if ( ! isReady || ! hasBlocks || hasRead.current ) {
			return;
		}
		hasRead.current = true;
		let stored = null;
		try {
			stored = window.sessionStorage.getItem( askKey( postId ) );
			window.sessionStorage.removeItem( askKey( postId ) );
		} catch {
			// Storage is blocked: the person types it again.
		}
		if ( ! stored ) {
			return;
		}
		const { request, change, plan, chat } = readAsk( stored );
		setLeft( { postId, chat, plan } );
		if ( change || plan ) {
			applying.current = { postId, text: request };
			if ( plan ) {
				applyPlan( postId, plan );
			} else {
				applyKept( postId, change );
			}
			// On a phone the chat would cover the page that just changed.
			if ( window.matchMedia?.( PHONE_LAYOUT_QUERY ).matches ) {
				return;
			}
		} else {
			setWords( { id: 1, postId, text: request } );
		}
		open();
	}, [ isReady, hasBlocks, postId, applyKept, applyPlan, open ] );

	useEffect( () => {
		if ( ! outcome || ! applying.current ) {
			return;
		}
		// Settled once: a later try from the card never brings the words back.
		const { text } = applying.current;
		if ( 'failed' === outcome ) {
			if ( text ) {
				setWords( { id: 2, ...applying.current } );
			}
			open();
		}
		applying.current = null;
	}, [ outcome, open ] );

	const here = left?.postId === postId ? left : null;
	return {
		words: words?.postId === postId ? words : null,
		chat: here?.chat ?? null,
		plan: here?.plan ?? null,
	};
}
