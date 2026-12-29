/**
 * A change to the open post, asked for in the chat beside it.
 *
 * The chat only says that one is wanted. It is worked out and put in by the
 * same store the page change box uses, so there is one way of changing what is
 * in the editor. Here is what is the chat's own: the part picked in the post,
 * the answer under the message, the line round what changed and, on a phone,
 * the note over the post.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { serialize } from '@wordpress/blocks';
import { dispatch, select, useSelect, useDispatch } from '@wordpress/data';
import { Button, Notice, Spinner } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { around, drawLines } from '../../admin/components/Chat/draftDocument';
import {
	useMediaQuery,
	PHONE_LAYOUT_QUERY,
} from '../../admin/utils/useMediaQuery';
import { OPEN_CHAT_EVENT } from '../../shared/openChat';
import scrollToEnd from '../../shared/scrollToEnd';
import { pageRoot } from '../page/applyChange';
import ChangeResult from '../page/ChangeResult';
import { registerStore, STORE_NAME } from '../page/store';
import '../page/page-change.css';

const NOTICE_ID = 'plume-post-changed';
/** As many words of the picked part as are kept with a message. */
const QUOTED = 200;

// What the last change was asked with, to ask it again.
let lastAsked = null;

/**
 * The words of a block, as a person reads them.
 *
 * @param {Object} block Block.
 * @return {string}
 */
function wordsOf( block ) {
	const { body } = new window.DOMParser().parseFromString(
		serialize( [ block ] ),
		'text/html'
	);
	return body.textContent.replace( /\s+/g, ' ' ).trim().slice( 0, QUOTED );
}

/**
 * The part of the post the person has picked: the top-level block that holds
 * the selection, which is what a change is limited to. A block with no words of
 * its own, such as a picture or a synced pattern, is not offered, and nor is
 * any where a change is not made in the post.
 *
 * @return {?{id: string, words: string, remove: Function}} Null when none is.
 */
export function usePickedPart() {
	// The words are read in here, so that typing does not redraw the chat.
	const picked = useSelect( ( read ) => {
		if ( ! window.plumeData?.changesPost ) {
			return null;
		}
		const blocks = read( 'core/block-editor' );
		const id = blocks?.getSelectedBlockClientId();
		if ( ! id ) {
			return null;
		}
		const root = pageRoot( blocks );
		const chain = [ ...blocks.getBlockParents( id ), id ];
		// Not the title of a template, or anything else around the post.
		if ( root && ! chain.includes( root ) ) {
			return null;
		}
		const top = chain[ root ? chain.indexOf( root ) + 1 : 0 ];
		// The selection can name a block that a change has just replaced.
		const block = top ? blocks.getBlock( top ) : null;
		const words = block ? wordsOf( block ) : '';
		return words ? { id: top, words } : null;
	}, [] );
	const [ removed, setRemoved ] = useState( null );
	const id = picked?.id ?? null;

	// Picking something else, or the same again later, offers it again.
	useEffect( () => {
		if ( id && id !== removed ) {
			setRemoved( null );
		}
	}, [ id, removed ] );

	if ( ! picked || id === removed ) {
		return null;
	}
	return { id, words: picked.words, remove: () => setRemoved( id ) };
}

/**
 * Whether a change is being worked out, so nothing else is asked meanwhile.
 *
 * @return {boolean}
 */
export function useIsChanging() {
	return useSelect(
		( read ) =>
			Boolean( read( STORE_NAME )?.getState().controller ?? false ),
		[]
	);
}

/**
 * Ask for a change to the open post, once.
 *
 * @param {Object}   asked
 * @param {number}   asked.postId  Post the message was about.
 * @param {string}   asked.request What the person typed.
 * @param {?string}  asked.blockId The part picked when it was sent, or null.
 * @param {Object[]} asked.history The chat's earlier exchanges.
 * @param {string}   asked.tag     The message that asked.
 * @param {Function} [asked.onCost] Told what it cost, also when asked again.
 * @return {Promise<void>}
 */
export async function changePost( asked ) {
	const { postId, request, blockId, history, tag } = asked;
	if ( select( 'core/editor' ).getCurrentPostId() !== postId ) {
		return;
	}
	registerStore();
	lastAsked = asked;
	let section = null;
	if ( blockId ) {
		const blocks = select( 'core/block-editor' );
		section = blocks
			.getBlocks( pageRoot( blocks ) )
			.findIndex( ( { clientId } ) => clientId === blockId );
		// Never widened to the whole post.
		if ( section < 0 ) {
			dispatch( STORE_NAME ).refuse(
				tag,
				__(
					'The part you picked is no longer in the post, so nothing was changed.',
					'plume'
				)
			);
			return;
		}
	}
	dispatch( STORE_NAME ).setRequest( request );
	const before = select( STORE_NAME ).getState().creditStatus;
	await dispatch( STORE_NAME ).ask( postId, section, { history, tag } );
	const state = select( STORE_NAME ).getState();
	asked.onCost?.( {
		credits: state.result?.credits ?? state.spent,
		// Left out when this answer says nothing of it: an older figure would
		// replace what the chat has just shown.
		...( before !== state.creditStatus && {
			credit_status: state.creditStatus,
		} ),
	} );
}

/**
 * Under the reply that asked: that the change is being made, what it did, or
 * why nothing changed.
 *
 * @example
 * <PostChangeCard card={ message.edit_card } isNewest />
 *
 * @param {Object}  props
 * @param {Object}  props.card       The reply's `edit_card`.
 * @param {string}  [props.card.run] The message that asked.
 * @param {boolean} [props.isNewest] The last message, with no reply on its way.
 * @return {?ReactElement}
 */
export function PostChangeCard( { card, isNewest = false } ) {
	const state = useSelect(
		( read ) => read( STORE_NAME )?.getState() ?? null,
		[]
	);
	const { cancel } = useDispatch( STORE_NAME ) ?? {};
	const ref = useRef( null );
	// Only the newest change is shown: an earlier one can no longer be undone by itself.
	const isShown = Boolean( card.run && state?.tag === card.run );
	const isBusy = Boolean( state?.controller );

	// The card grows after the chat has scrolled to the reply, which would
	// leave Undo out of sight.
	useEffect( () => {
		const list = ref.current?.closest( '.plume-messages' );
		if ( list ) {
			scrollToEnd( list );
		}
	}, [ isShown, isBusy ] );

	if ( ! isShown ) {
		return null;
	}
	if ( isBusy ) {
		return (
			<div className="plume-post-change" ref={ ref }>
				<p role="status">
					<Spinner />
					{ __( 'Changing your post…', 'plume' ) }
				</p>
				<Button variant="secondary" onClick={ () => cancel() }>
					{ __( 'Stop', 'plume' ) }
				</Button>
			</div>
		);
	}
	const problem = state.cancelled
		? __( 'Stopped. Nothing was changed.', 'plume' )
		: state.error;
	return (
		<div className="plume-post-change" ref={ ref }>
			{ problem ? (
				<>
					<Notice status="warning" isDismissible={ false }>
						{ problem }
					</Notice>
					{ /* Not once something else has been sent: the two would meet. */ }
					{ isNewest && ! state.outOfCredits && ! state.isFinal && (
						<Button
							variant="secondary"
							onClick={ () => changePost( lastAsked ) }
						>
							{ __( 'Try again', 'plume' ) }
						</Button>
					) }
				</>
			) : (
				state.result && <ChangeResult result={ state.result } />
			) }
		</div>
	);
}

/**
 * Where the post is drawn: the editor's frame, or the page itself.
 *
 * @return {Document}
 */
const canvas = () =>
	document.querySelector( 'iframe[name="editor-canvas"]' )?.contentDocument ??
	document;

/**
 * Draws one line round each run of blocks, over the post and never part of it.
 *
 * @param {string[]} ids Blocks to mark; none takes every line away.
 */
function mark( ids ) {
	const doc = canvas();
	const found = ids
		.map( ( id ) => doc.querySelector( `[data-block="${ id }"]` ) )
		.filter( Boolean );
	const runs = [];
	found.forEach( ( each, i ) => {
		if ( i && each.previousElementSibling === found[ i - 1 ] ) {
			runs[ runs.length - 1 ].push( each );
		} else {
			runs.push( [ each ] );
		}
	} );
	drawLines(
		doc,
		runs.map( ( run ) =>
			around( run.map( ( each ) => each.getBoundingClientRect() ) )
		)
	);
}

/**
 * Shows the chat, from a note over the post.
 *
 * @return {boolean} False when something took the event.
 */
const openChat = () =>
	window.dispatchEvent(
		new window.CustomEvent( OPEN_CHAT_EVENT, { cancelable: true } )
	);

/**
 * The line round what changed and, on a phone where the chat is out of sight,
 * a note with Undo. Both go once the post has moved on from the change. A
 * change the chat asked for that did not happen is noted there too.
 *
 * @return {null}
 */
export function PostChangeMarks() {
	const result = useSelect(
		( read ) => read( STORE_NAME )?.getState().result ?? null,
		[]
	);
	const after = result?.after ?? null;
	// Reading the content writes out the whole post, so only while there is a change to compare.
	const stands = useSelect(
		( read ) =>
			null !== after &&
			read( 'core/editor' ).getEditedPostContent() === after &&
			read( 'core/editor' ).isEditedPostDirty(),
		[ after ]
	);
	const failure = useSelect( ( read ) => {
		const state = read( STORE_NAME )?.getState();
		return state?.tag && ! state.controller ? state.error : null;
	}, [] );
	const isPhone = useMediaQuery( PHONE_LAYOUT_QUERY );
	const { undo } = useDispatch( 'core/editor' );
	const { createNotice, removeNotice } = useDispatch( 'core/notices' );

	useEffect( () => {
		if ( ! stands ) {
			return;
		}
		const view = canvas().defaultView;
		let frame = 0;
		const draw = () => {
			view.cancelAnimationFrame( frame );
			frame = view.requestAnimationFrame( () => mark( result.written ) );
		};
		draw();
		// Pictures arriving, panels opening and the window turning all move the blocks.
		const observer = view.ResizeObserver && new view.ResizeObserver( draw );
		observer?.observe( canvas().body );
		return () => {
			observer?.disconnect();
			view.cancelAnimationFrame( frame );
			mark( [] );
		};
	}, [ stands, result ] );

	useEffect( () => {
		if ( ! isPhone || ( ! stands && ! failure ) ) {
			removeNotice( NOTICE_ID );
			return;
		}
		if ( ! stands ) {
			createNotice( 'warning', failure, {
				id: NOTICE_ID,
				isDismissible: true,
				actions: [
					{ label: __( 'Open chat', 'plume' ), onClick: openChat },
				],
			} );
			return;
		}
		const count = result.changes.length;
		createNotice(
			'success',
			sprintf(
				/* translators: %d: number of changes. */
				_n(
					'Changed %d thing in your post.',
					'Changed %d things in your post.',
					count,
					'plume'
				),
				count
			),
			{
				id: NOTICE_ID,
				isDismissible: true,
				actions: [
					{ label: __( 'Undo', 'plume' ), onClick: () => undo() },
					{
						label: __( 'See what changed', 'plume' ),
						onClick: openChat,
					},
				],
			}
		);
	}, [ stands, failure, isPhone, result, createNotice, removeNotice, undo ] );

	return null;
}
