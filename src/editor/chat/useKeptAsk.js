import { useEffect, useRef, useState } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';
import { askKey } from '../../shared/askKey';
import { PHONE_LAYOUT_QUERY } from '../../admin/utils/useMediaQuery';
import { pageRoot } from '../page/applyChange';
import { KEPT_TAG, STORE_NAME } from '../page/storeName';

/**
 * What chat on Plume's own screen left for this page: the person's words, and
 * the change it worked out when there is one.
 *
 * @param {string} stored As kept in session storage.
 * @return {{request: string, change: (string|undefined)}}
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
 * Picks up what was asked on Plume's own screen. A change that was worked out
 * there is applied once. Words with no change, or whose change did not happen,
 * go in the message box, and nothing is sent.
 *
 * @example
 * const startWords = useKeptAsk( postId, { isReady: true, open } );
 *
 * @param {number}   postId          Page open in the editor.
 * @param {Object}   options
 * @param {boolean}  options.isReady Whether the chat can be opened.
 * @param {Function} options.open    Opens the chat.
 * @return {?{id: number, text: string}} Words to put in the message box.
 */
export default function useKeptAsk( postId, { isReady, open } ) {
	const [ words, setWords ] = useState( null );
	const hasRead = useRef( false );
	// The words of a change being applied, in case it does not happen.
	const applying = useRef( null );
	// A change can only be applied once the editor holds the page.
	const hasBlocks = useSelect( ( select ) => {
		const blockEditor = select( 'core/block-editor' );
		return blockEditor.getBlocks( pageRoot( blockEditor ) ).length > 0;
	}, [] );
	const didNotHappen = useSelect( ( select ) => {
		const state = select( STORE_NAME )?.getState();
		return (
			state?.tag === KEPT_TAG &&
			! state.controller &&
			Boolean( state.error || state.cancelled )
		);
	}, [] );
	const { applyKept } = useDispatch( STORE_NAME ) ?? {};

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
		const { request, change } = readAsk( stored );
		if ( change ) {
			applying.current = { postId, text: request };
			applyKept( postId, change );
			// On a phone the chat would cover the page that just changed.
			if ( window.matchMedia?.( PHONE_LAYOUT_QUERY ).matches ) {
				return;
			}
		} else {
			setWords( { id: 1, postId, text: request } );
		}
		open();
	}, [ isReady, hasBlocks, postId, applyKept, open ] );

	useEffect( () => {
		if ( didNotHappen && applying.current ) {
			setWords( { id: 2, ...applying.current } );
			applying.current = null;
			open();
		}
	}, [ didNotHappen, open ] );

	return words?.postId === postId ? words : null;
}
