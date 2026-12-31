/**
 * The chat beside the post or page, on both editors.
 *
 * It is Plume's own chat (see ChatApp) in a column left of the editor, next to
 * the WordPress menu. On a phone the message box sits under the post and is
 * pulled up to the whole chat. A page's design is kept here too, for its
 * settings and for the message box.
 */
import {
	createPortal,
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { registerPlugin } from '@wordpress/plugins';
import {
	PluginDocumentSettingPanel,
	PluginMoreMenuItem,
} from '@wordpress/editor';
import { dispatch, select, useSelect } from '@wordpress/data';
import { Button, Spinner } from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import ChatApp from '../../admin/components/Chat/ChatApp';
import { ChatHostContext } from '../../admin/components/Chat/ChatHost';
import {
	useMediaQuery,
	PHONE_LAYOUT_QUERY,
} from '../../admin/utils/useMediaQuery';
import {
	chatFromUrl,
	CONVERSATION_PARAM,
	OPEN_PARAM,
} from '../../admin/components/Chat/chatAddress';
import { noteChat, notedChat } from '../../shared/askKey';
import { OPEN_CHAT_EVENT } from '../../shared/openChat';
import PlumeLogo from '../../shared/PlumeLogo';
import { SURFACE_EDITOR_CHAT } from '../../shared/surfaces';
import useOpenPost, {
	execute,
	noteReply,
	isOpenPost,
} from '../hooks/useOpenPost';
import usePlacedNode from './usePlacedNode';
import useKeptAsk from './useKeptAsk';
import {
	applyHere,
	changePost,
	PostChangeCard,
	PostChangeMarks,
	useIsChanging,
	useIsUsed,
	usePickedPart,
} from './postChange';
import DesignPanel, { DesignControl, DesignStatus } from '../page/DesignPanel';
import useChangeDesign from '../page/useChangeDesign';
import { registerStore } from '../page/store';
import { KEPT_TAG, STORE_NAME } from '../page/storeName';
import '../../admin/admin.css';
import './editor-chat.css';

const COLUMN_ID = 'plume-chat-column';
// Below this width the post has no room for two side panels and the chat.
const WIDE_ENOUGH = 1440;
// Below this one it has none for the chat beside a new page's check.
const ROOM_FOR_PAGE_CHECK = 1100;
// px moved before a pointer-up counts as a drag, not a tap.
const DRAG_THRESHOLD = 24;

const preference = ( name ) =>
	select( 'core/preferences' ).get( 'plume', name );
const remember = ( name, value ) =>
	dispatch( 'core/preferences' ).set( 'plume', name, value );

/**
 * What Plume's own screen is given, read the first time the chat is wanted so
 * that opening a post never waits for it.
 *
 * @param {boolean} isWanted Whether the chat is about to be shown.
 * @return {{status: string, retry: Function}} `status` is 'loading', 'ready' or 'failed'.
 */
function useChatData( isWanted ) {
	const [ status, setStatus ] = useState( 'loading' );
	const [ attempt, setAttempt ] = useState( 0 );
	const askedRef = useRef( null );

	useEffect( () => {
		if ( ! isWanted || askedRef.current === attempt ) {
			return;
		}
		askedRef.current = attempt;
		setStatus( 'loading' );
		apiFetch( { path: '/plume/v1/chat-screen' } ).then(
			( data ) => {
				// What the editor was given itself wins.
				window.plumeData = { ...data, ...window.plumeData };
				setStatus( 'ready' );
			},
			() => setStatus( 'failed' )
		);
	}, [ isWanted, attempt ] );

	const retry = useCallback( () => setAttempt( ( n ) => n + 1 ), [] );
	return { status, retry };
}

/**
 * Keeps one side panel open at a time where the window is narrow: opening the
 * list view closes the settings, and the other way round.
 *
 * @param {boolean} isOpen Whether the chat column is open.
 */
function useRoomForThePost( isOpen ) {
	const { hasList, hasSettings } = useSelect( ( read ) => ( {
		hasList: Boolean( read( 'core/editor' ).isListViewOpened?.() ),
		hasSettings: Boolean(
			read( 'core/interface' ).getActiveComplementaryArea( 'core' )
		),
	} ) );
	const hadSettingsRef = useRef( hasSettings );

	useEffect( () => {
		const openedSettings = hasSettings && ! hadSettingsRef.current;
		hadSettingsRef.current = hasSettings;
		if (
			! isOpen ||
			! hasList ||
			! hasSettings ||
			window.innerWidth >= WIDE_ENOUGH
		) {
			return;
		}
		if ( openedSettings ) {
			dispatch( 'core/editor' ).setIsListViewOpened( false );
		} else {
			dispatch( 'core/interface' ).disableComplementaryArea( 'core' );
		}
	}, [ isOpen, hasList, hasSettings ] );
}

/**
 * Keeps the editor's undo keys out of the chat's text fields, so they undo
 * typing and never the post.
 *
 * @param {KeyboardEvent} event Key press inside the chat.
 */
function keepUndoInTheBox( event ) {
	if (
		( event.ctrlKey || event.metaKey ) &&
		[ 'z', 'y' ].includes( event.key.toLowerCase() ) &&
		event.target.matches( 'input, textarea' )
	) {
		event.stopPropagation();
	}
}

/**
 * The handle that pulls the chat up on a phone and puts it back down. A press
 * does it, and so does a drag.
 *
 * @param {Object}   props
 * @param {boolean}  props.isFull   Whether the whole chat is showing.
 * @param {Function} props.onChange Called with whether to show the whole chat.
 * @return {ReactElement} The handle.
 */
function Handle( { isFull, onChange } ) {
	const startRef = useRef( null );
	const draggedRef = useRef( false );

	return (
		<button
			type="button"
			className="plume-chat-handle"
			aria-expanded={ isFull }
			aria-controls={ COLUMN_ID }
			aria-label={ __( 'Whole chat', 'plume' ) }
			onPointerDown={ ( event ) => {
				startRef.current = event.clientY;
				draggedRef.current = false;
				event.currentTarget.setPointerCapture?.( event.pointerId );
			} }
			onPointerUp={ ( event ) => {
				const moved = event.clientY - ( startRef.current ?? 0 );
				startRef.current = null;
				if ( Math.abs( moved ) > DRAG_THRESHOLD ) {
					draggedRef.current = true;
					onChange( moved < 0 );
				}
			} }
			onClick={ () => {
				if ( ! draggedRef.current ) {
					onChange( ! isFull );
				}
				draggedRef.current = false;
			} }
		/>
	);
}

/**
 * The open page's design, where Plume made the page.
 *
 * @param {number} postId The open post or page.
 * @return {{panel: ?ReactElement, control: ?ReactElement, status: ?ReactElement}}
 *         For the page's settings, the message box and above it.
 */
function useDesign( postId ) {
	const { pageDesign } = window.plumeData ?? {};
	// What the editor opened with, not for one moved to since.
	const data = pageDesign?.postId === postId ? pageDesign : null;
	const change = useChangeDesign( data );
	const { current, unchanged, isDirty, canUndo } = change;

	// Kept from render to render, or the chat would be drawn again each time.
	const beside = useMemo(
		() =>
			data?.kept
				? {
						control: (
							<DesignControl data={ data } change={ change } />
						),
						status: <DesignStatus change={ change } />,
					}
				: {},
		// `change` is new each render; these are what it shows.
		[ data, current, unchanged, isDirty, canUndo ] // eslint-disable-line react-hooks/exhaustive-deps
	);

	return {
		control: beside.control ?? null,
		status: beside.status ?? null,
		panel: data && (
			<PluginDocumentSettingPanel
				name="plume-design"
				title={ __( 'Design', 'plume' ) }
			>
				<DesignPanel data={ data } change={ change } />
			</PluginDocumentSettingPanel>
		),
	};
}

/**
 * The column, the button that opens it and the menu entry.
 *
 * @param {Object} props
 * @param {number} props.postId The open post.
 * @return {ReactElement} The pieces, each put in its place.
 */
function ChatColumn( { postId } ) {
	const { chatReady, chatUrl } = window.plumeData ?? {};
	const {
		title,
		postType,
		openPreference,
		dockPreference,
		isDistractionFree,
		isTyping,
	} = useSelect( ( read ) => {
		const preferences = read( 'core/preferences' );
		return {
			title: read( 'core/editor' ).getEditedPostAttribute( 'title' ),
			postType: read( 'core/editor' ).getCurrentPostType?.(),
			openPreference: preferences.get( 'plume', 'chatOpen' ),
			dockPreference: preferences.get( 'plume', 'chatDocked' ),
			isDistractionFree: Boolean(
				preferences.get( 'core', 'distractionFree' )
			),
			isTyping: Boolean( read( 'core/block-editor' ).isTyping() ),
		};
	} );
	const isPhone = useMediaQuery( PHONE_LAYOUT_QUERY );
	const [ isFull, setIsFull ] = useState( false );

	// What the address that opened the editor asks of the chat, read at once
	// because the editor then rewrites it. A link with `plume_chat=1` or a page
	// opened from its card asks for the chat, and may name which one.
	const [ arrival ] = useState( () => {
		const query = new URLSearchParams( window.location.search );
		const linked = query.get( OPEN_PARAM ) === '1';
		const made = query.get( 'plume_page' ) === '1';
		return {
			postId,
			chat: chatFromUrl( CONVERSATION_PARAM ),
			asks: linked || made,
			// A page from a card also opens its check, so both need the room.
			hasRoom: ! made || window.innerWidth >= ROOM_FOR_PAGE_CHECK,
		};
	} );
	const [ isUnseen, setIsUnseen ] = useState( arrival.asks );
	useEffect( () => {
		if ( isFull ) {
			setIsUnseen( false );
		}
	}, [ isFull ] );

	// Coming from a chat shows the box for this visit, even where it was put
	// away, without changing that choice.
	const [ cameDocked, setCameDocked ] = useState( arrival.asks );
	// On a phone the message box is there from the start, once Plume is set up.
	const isDocked =
		isPhone &&
		( cameDocked || ( dockPreference ?? Boolean( chatReady ) ) === true );
	const isShown =
		! isDistractionFree &&
		( isPhone ? isDocked || isFull : openPreference === true );

	const { status, retry } = useChatData( isShown );
	const needsSetUp =
		status === 'ready' && Boolean( window.plumeData?.connection?.showCard );
	const hasChat = status === 'ready' && ! needsSetUp;
	const { node: columnNode } = usePlacedNode(
		'.interface-interface-skeleton',
		{ className: 'plume-chat-column' }
	);
	const header = usePlacedNode( '.editor-header__settings', {
		className: 'plume-chat-toggle',
		before: '.interface-pinned-items',
	} );
	// The site editor's preview has no header, and no room of its own for a chat.
	// The dock appears when its box can be typed in, never swapping under it.
	const isVisible =
		isShown && header.isPlaced && ( ! isPhone || isFull || hasChat );
	const isDock = isVisible && isPhone && ! isFull;
	const isFolded = isDock && isTyping;

	const toggleRef = useRef( null );
	// Counts the times the person asked for the chat, so each moves the focus once.
	const [ asks, setAsks ] = useState( 0 );
	const answeredAskRef = useRef( 0 );
	const awaitsBoxRef = useRef( false );

	const open = useCallback( () => {
		if ( ! document.querySelector( '.editor-header__settings' ) ) {
			window.location.assign( window.plumeData?.chatUrl );
			return;
		}
		setAsks( ( n ) => n + 1 );
		if ( window.matchMedia?.( PHONE_LAYOUT_QUERY ).matches ) {
			remember( 'chatDocked', true );
			setIsFull( true );
		} else {
			remember( 'chatOpen', true );
		}
	}, [] );

	const close = useCallback( () => {
		if ( window.matchMedia?.( PHONE_LAYOUT_QUERY ).matches ) {
			// Said once, the first time the box is put away.
			if ( preference( 'chatDocked' ) === undefined ) {
				dispatch( 'core/notices' ).createInfoNotice(
					__( 'Chat with Plume is in the ⋮ menu.', 'plume' ),
					{ type: 'snackbar' }
				);
			}
			remember( 'chatDocked', false );
			setCameDocked( false );
			setIsFull( false );
			return;
		}
		remember( 'chatOpen', false );
		toggleRef.current?.focus();
	}, [] );

	useEffect( () => {
		const onOpen = ( event ) => {
			event.preventDefault();
			open();
		};
		window.addEventListener( OPEN_CHAT_EVENT, onOpen );
		return () => window.removeEventListener( OPEN_CHAT_EVENT, onOpen );
	}, [ open ] );

	// A phone keeps the page in view: its message box is there already.
	const linkAsksRef = useRef( arrival.asks );
	useEffect( () => {
		if ( ! linkAsksRef.current || ! header.isPlaced ) {
			return;
		}
		linkAsksRef.current = false;
		if ( ! isPhone && arrival.hasRoom ) {
			open();
		}
	}, [ header.isPlaced, isPhone, open, arrival ] );

	useEffect( () => {
		columnNode.id = COLUMN_ID;
		columnNode.tabIndex = -1;
		columnNode.setAttribute( 'role', 'region' );
		columnNode.setAttribute( 'aria-label', __( 'Plume chat', 'plume' ) );
	}, [ columnNode ] );

	useEffect( () => {
		columnNode.hidden = ! isVisible;
		columnNode.classList.toggle( 'is-dock', isDock );
		columnNode.classList.toggle( 'is-folded', isFolded );
		// The editor makes room for the column, or for the docked box.
		const { classList } = document.body;
		classList.toggle( 'plume-chat-open', isVisible && ! isPhone );
		classList.toggle( 'plume-chat-docked', isDock );
		return () => {
			classList.remove( 'plume-chat-open', 'plume-chat-docked' );
		};
	}, [ columnNode, isVisible, isPhone, isDock, isFolded ] );

	// The docked box grows with its text, so the post's room follows its height.
	useEffect( () => {
		if ( ! isDock || ! window.ResizeObserver ) {
			return;
		}
		const observer = new window.ResizeObserver( () =>
			document.body.style.setProperty(
				'--plume-dock-height',
				`${ columnNode.offsetHeight }px`
			)
		);
		observer.observe( columnNode );
		return () => observer.disconnect();
	}, [ columnNode, isDock ] );

	// Asking for the chat moves the focus to the message box. Until the box is
	// there the column holds it, and a person who has moved on keeps their place.
	useEffect( () => {
		const isNewAsk = answeredAskRef.current !== asks;
		// Distraction free shows no chat: the ask is dropped, not saved for later.
		if ( isDistractionFree ) {
			answeredAskRef.current = asks;
		}
		if ( ! isVisible || ( ! isNewAsk && ! awaitsBoxRef.current ) ) {
			return;
		}
		answeredAskRef.current = asks;
		const { activeElement, body: page } = columnNode.ownerDocument;
		if (
			! isNewAsk &&
			activeElement !== page &&
			! columnNode.contains( activeElement )
		) {
			awaitsBoxRef.current = false;
			return;
		}
		const box = columnNode.querySelector( '.plume-composer__input' );
		awaitsBoxRef.current = ! box;
		( box ?? columnNode ).focus();
	}, [ asks, isVisible, hasChat, columnNode, isDistractionFree ] );

	useRoomForThePost( isVisible && ! isPhone );

	const kept = useKeptAsk( postId, {
		isReady: header.isPlaced,
		open,
	} );

	// An address or link that came or went has to be read, as do fields left to
	// set, so the chat that lists them opens. Otherwise a narrow screen makes room
	// for the page.
	const result = useSelect(
		( read ) => read( STORE_NAME )?.getState().result ?? null,
		[]
	);
	const isListSeen = isVisible && ! isDock;
	useEffect( () => {
		if ( ! result?.after ) {
			return;
		}
		const { added, removed } = result.addresses;
		if ( added.length || removed.length || result.fields ) {
			if ( ! isListSeen ) {
				open();
			}
		} else if ( isPhone ) {
			dispatch( 'core/interface' ).disableComplementaryArea( 'core' );
		}
	}, [ result ] ); // eslint-disable-line react-hooks/exhaustive-deps -- once for each change.

	const design = useDesign( postId );
	// A change sent from Plume's screen has no message here to show under.
	const hasKept = useSelect(
		( read ) => read( STORE_NAME )?.getState().tag === KEPT_TAG,
		[]
	);
	const aboveComposer = useMemo(
		() =>
			hasKept || design.status ? (
				<>
					{ hasKept && (
						<PostChangeCard
							card={ { run: KEPT_TAG } }
							isNewest={ false }
						/>
					) }
					{ design.status && (
						<div className="plume-page-design">
							{ design.status }
						</div>
					) }
				</>
			) : null,
		[ hasKept, design.status ]
	);

	const linkedChat = arrival.postId === postId ? arrival.chat : null;
	const startChat = kept.chat ?? linkedChat;
	// Read before this visit's chat is noted, so a reload finds it again.
	const lastChat = useMemo( () => notedChat( postId ), [ postId ] );
	useEffect( () => {
		if ( startChat ) {
			noteChat( postId, startChat );
		}
	}, [ postId, startChat ] );
	const showWhole = useCallback( () => setIsFull( true ), [] );
	// A change just made has its own card above the box.
	const peek = isDock && isUnseen && ! hasKept ? showWhole : null;

	const host = useMemo(
		() => ( {
			surface: SURFACE_EDITOR_CHAT,
			screen: 'editor',
			post: {
				id: postId,
				title: title || __( 'Untitled', 'plume' ),
				type: postType,
			},
			execute,
			noteReply,
			isOpenPost,
			useGuard: useOpenPost,
			usePickedPart,
			useIsChanging,
			changePost,
			PostChangeCard,
			applyHere: ( change ) => applyHere( postId, change ),
			useIsUsed,
			designControl: design.control,
			aboveComposer,
			startWords: kept.words,
			startChat,
			lastChat,
			peek,
			takenPlan: kept.plan,
			isNarrow: true,
			onClose: close,
		} ),
		[
			postId,
			title,
			postType,
			design.control,
			aboveComposer,
			kept.words,
			startChat,
			lastChat,
			peek,
			kept.plan,
			close,
		]
	);

	// Once opened the chat stays mounted, so typed words and a running reply
	// survive closing it.
	const [ isStarted, setIsStarted ] = useState( false );
	useEffect( () => {
		if ( hasChat && isShown ) {
			setIsStarted( true );
		}
	}, [ hasChat, isShown ] );

	let body = null;
	if ( isStarted || ( hasChat && isShown ) ) {
		body = (
			<ChatHostContext.Provider value={ host }>
				{ /* Another post in the same editor gets its own chat. */ }
				<ChatApp key={ postId } />
			</ChatHostContext.Provider>
		);
	} else if ( needsSetUp ) {
		body = (
			<div className="plume-chat-column__message">
				<Button variant="primary" href={ chatUrl }>
					{ __( 'Set up Plume', 'plume' ) }
				</Button>
				<Button variant="tertiary" onClick={ close }>
					{ __( 'Close', 'plume' ) }
				</Button>
			</div>
		);
	} else if ( status === 'failed' ) {
		body = (
			<div className="plume-chat-column__message" role="alert">
				<p>{ __( 'The chat could not be loaded.', 'plume' ) }</p>
				<Button variant="primary" onClick={ retry }>
					{ __( 'Try again', 'plume' ) }
				</Button>
				<Button variant="tertiary" onClick={ close }>
					{ __( 'Close', 'plume' ) }
				</Button>
			</div>
		);
	} else if ( isShown ) {
		body = (
			<div className="plume-chat-column__message">
				<Spinner />
			</div>
		);
	}

	const isOpen = isPhone ? isFull : openPreference === true;

	return (
		<>
			<PostChangeMarks />
			{ design.panel }
			{ createPortal(
				// eslint-disable-next-line jsx-a11y/no-static-element-interactions -- Only keeps keys and focus of the controls inside.
				<div
					className="plume-chat-column__inner"
					onKeyDown={ keepUndoInTheBox }
					// Writing in the docked box opens the whole chat.
					onFocus={ ( event ) => {
						if ( isDock && event.target.matches( 'textarea' ) ) {
							setIsFull( true );
						}
					} }
				>
					{ isPhone && (
						<Handle isFull={ isFull } onChange={ setIsFull } />
					) }
					{ body }
				</div>,
				columnNode
			) }
			{ header.isPlaced &&
				! isPhone &&
				! isDistractionFree &&
				createPortal(
					<Button
						ref={ toggleRef }
						size="compact"
						icon={
							<PlumeLogo
								mono
								className="plume-editor-sidebar__icon"
							/>
						}
						label={ __( 'Chat with Plume', 'plume' ) }
						isPressed={ isOpen }
						aria-expanded={ isOpen }
						aria-controls={ COLUMN_ID }
						onClick={ isOpen ? close : open }
					/>,
					header.node
				) }
			<PluginMoreMenuItem
				icon={
					<PlumeLogo mono className="plume-editor-sidebar__icon" />
				}
				onClick={ open }
			>
				{ __( 'Chat with Plume', 'plume' ) }
			</PluginMoreMenuItem>
		</>
	);
}

/**
 * Follows the open post. A template has no chat: its ID is text.
 *
 * @return {?ReactElement} The chat, or nothing.
 */
export default function EditorChat() {
	const postId = useSelect( ( read ) =>
		read( 'core/editor' ).getCurrentPostId()
	);
	return Number.isInteger( postId ) && postId > 0 ? (
		<ChatColumn postId={ postId } />
	) : null;
}

if ( window.plumeData?.chatColumn ) {
	// Before the chat is drawn, so what reads it listens from the start.
	registerStore();
	registerPlugin( 'plume-chat', { render: EditorChat } );
}
