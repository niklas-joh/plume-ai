/**
 * A change to the open post or page, asked for in the chat beside it.
 *
 * The chat only says that one is wanted. It is worked out and put in by the
 * page change store. Here is what is the chat's own: the part picked in the
 * editor, the answer under the message, the line round what changed and, on a
 * phone, the note over the post or page.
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
import sectionName from '../page/sectionName';
import { registerStore, STORE_NAME } from '../page/store';
import { KEPT_TAG } from '../page/storeName';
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
 * Whether a page is open, which names its sections and words things its own way.
 *
 * @param {Function} read The registry's `select`.
 * @return {boolean}
 */
export const isPageOpen = ( read ) =>
	'page' === read( 'core/editor' ).getCurrentPostType?.();

/**
 * The top-level block that holds the selection, which is what a change can be
 * limited to. On a page it is the one where the selection starts, so picking
 * several blocks counts too.
 *
 * @param {Function} read The registry's `select`.
 * @return {?Object} The block, or null with nothing picked.
 */
function pickedBlock( read ) {
	const blocks = read( 'core/block-editor' );
	const id = isPageOpen( read )
		? blocks?.getBlockSelectionStart()
		: blocks?.getSelectedBlockClientId();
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
	return top ? blocks.getBlock( top ) : null;
}

/**
 * The part of the post or page the person has picked. In a post, a block with
 * no words of its own, such as a picture or a synced pattern, is not offered. A
 * page offers every section, by name. Nothing is offered where a change is not
 * made in the editor.
 *
 * @return {?{id: string, words: string, label: (string|undefined), remove: Function}} Null when none is.
 */
export function usePickedPart() {
	// The words are read in here, so that typing does not redraw the chat.
	const picked = useSelect( ( read ) => {
		if ( ! window.plumeData?.changesPost ) {
			return null;
		}
		// A post or a page is changed in the editor, never a template around it.
		const type = read( 'core/editor' ).getCurrentPostType?.();
		const block = [ 'post', 'page' ].includes( type )
			? pickedBlock( read )
			: null;
		if ( ! block ) {
			return null;
		}
		const words = wordsOf( block );
		if ( ! isPageOpen( read ) ) {
			return words ? { id: block.clientId, words } : null;
		}
		const label = sprintf(
			/* translators: %s: name of a section of the page. */
			__( 'Section: %s', 'plume' ),
			sectionName( block ) ||
				block.attributes.metadata?.name ||
				read( 'core/blocks' ).getBlockType( block.name )?.title ||
				''
		);
		return { id: block.clientId, words: words || label, label };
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
	return { ...picked, remove: () => setRemoved( id ) };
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
	// WordPress hands the number to the script as text.
	const longest = Number( window.plumeData?.maxRequestLength ?? 2000 );
	// A post this long goes to the rewrite instead, so only a page gets here.
	if ( [ ...request ].length > longest ) {
		dispatch( STORE_NAME ).refuse(
			tag,
			sprintf(
				/* translators: %s: maximum number of characters, e.g. "2,000". */
				__(
					'Ask in fewer words: a change can be asked for in up to %s characters.',
					'plume'
				),
				longest.toLocaleString()
			)
		);
		return;
	}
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
				isPageOpen( select )
					? __(
							'The part you picked is no longer on the page, so nothing was changed.',
							'plume'
						)
					: __(
							'The part you picked is no longer in the post, so nothing was changed.',
							'plume'
						)
			);
			return;
		}
	}
	const before = select( STORE_NAME ).getState().creditStatus;
	await dispatch( STORE_NAME ).ask( postId, section, {
		request,
		history,
		tag,
	} );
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
 * Asks the last request again. On a page, one sent without a section takes the
 * one picked now, so that "select a section" can be acted on. One sent with a
 * section keeps it: a retry never changes more than was asked.
 */
function askAgain() {
	const blockId =
		lastAsked.blockId ??
		( isPageOpen( select ) ? pickedBlock( select )?.clientId : null );
	changePost( { ...lastAsked, blockId: blockId ?? null } );
}

/**
 * Puts a change chat kept on Plume's own screen into the open page.
 *
 * @example
 * await applyHere( 7, card.change );
 *
 * @param {number} postId Page open in the editor.
 * @param {string} change The change kept by the server.
 * @return {Promise<boolean>} Whether it went in. What happened shows above the box.
 */
export async function applyHere( postId, change ) {
	registerStore();
	// The store ignores a second change, leaving the first one's result.
	if ( select( STORE_NAME ).getState().controller ) {
		return false;
	}
	await dispatch( STORE_NAME ).applyKept( postId, change );
	// Only a change that reached the page leaves `after`, with no error.
	const { tag, error, result } = select( STORE_NAME ).getState();
	return KEPT_TAG === tag && ! error && Boolean( result?.after );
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
	const isPage = useSelect( isPageOpen, [] );
	const ref = useRef( null );
	// Only the newest change is shown: an earlier one can no longer be undone by itself.
	const isShown = Boolean( card.run && state?.tag === card.run );
	const isBusy = Boolean( state?.controller );

	// The card grows after the chat has scrolled to the reply, which would
	// leave Undo out of sight. So would a card drawn while the chat was closed.
	useEffect( () => {
		const element = ref.current;
		const list = element?.closest( '.plume-messages' );
		if ( ! list ) {
			return;
		}
		scrollToEnd( list );
		if ( ! window.ResizeObserver ) {
			return;
		}
		let height = element.offsetHeight;
		const observer = new window.ResizeObserver( () => {
			if ( ! height && element.offsetHeight ) {
				scrollToEnd( list );
			}
			height = element.offsetHeight;
		} );
		observer.observe( element );
		return () => observer.disconnect();
	}, [ isShown, isBusy ] );

	if ( ! isShown ) {
		return null;
	}
	if ( isBusy ) {
		return (
			<div className="plume-post-change" ref={ ref }>
				<p role="status">
					<Spinner />
					{ isPage
						? __( 'Changing your page…', 'plume' )
						: __( 'Changing your post…', 'plume' ) }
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
						<Button variant="secondary" onClick={ askAgain }>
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
 * What the note on a phone says about a change.
 *
 * @param {Object}  result The store's `result`.
 * @param {boolean} isPage Whether a page is open.
 * @return {string}
 */
function changedMessage( result, isPage ) {
	// A change kept by Plume's screen lists none, so what it wrote is counted.
	const count =
		result.changes.length ||
		result.written.length + ( result.titled ? 1 : 0 ) ||
		1;
	if ( ! isPage ) {
		return sprintf(
			/* translators: %d: number of changes. */
			_n(
				'Changed %d thing in your post.',
				'Changed %d things in your post.',
				count,
				'plume'
			),
			count
		);
	}
	if ( result.changes.some( ( { gone } ) => gone?.length ) ) {
		return sprintf(
			/* translators: %d: number of changes. */
			_n(
				'Changed %d thing and left some details out. Check them before you press Save.',
				'Changed %d things and left some details out. Check them before you press Save.',
				count,
				'plume'
			),
			count
		);
	}
	return sprintf(
		/* translators: %d: number of changes. */
		_n(
			'Changed %d thing. Press Save to make it live.',
			'Changed %d things. Press Save to make it live.',
			count,
			'plume'
		),
		count
	);
}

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
	const isPage = useSelect( isPageOpen, [] );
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
		// A change applied as the editor loads can come before the canvas has a body.
		if ( canvas().body ) {
			observer?.observe( canvas().body );
		}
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
		createNotice( 'success', changedMessage( result, isPage ), {
			id: NOTICE_ID,
			isDismissible: true,
			actions: [
				{ label: __( 'Undo', 'plume' ), onClick: () => undo() },
				{
					label: __( 'See what changed', 'plume' ),
					onClick: openChat,
				},
			],
		} );
	}, [
		stands,
		failure,
		isPhone,
		isPage,
		result,
		createNotice,
		removeNotice,
		undo,
	] );

	return null;
}
