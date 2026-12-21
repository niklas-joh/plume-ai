import {
	useState,
	useEffect,
	useRef,
	useMemo,
	useCallback,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	Plus,
	PanelLeftClose,
	PanelLeftOpen,
	MessagesSquare,
	SlidersHorizontal,
} from 'lucide-react';
import ConversationHistory from '../Sidebar/ConversationHistory';
import { consumePromptFromUrl } from './promptFromUrl';
import MessageList from './MessageList';
import Composer from './Composer';
import QuickActions from '../RightPanel/QuickActions';
import ModelSelector from '../RightPanel/ModelSelector';
import ReviewDrawer from './ReviewDrawer';
import apiFetch from '@wordpress/api-fetch';
import { LAUNCH_ACTIONS } from './actions';
import { buildLaunchSuggestions } from './chatStarters';
import {
	toAppliedPlanMessage,
	toAssistantMessage,
	toErrorMessage,
	toUserMessage,
} from './turnResult';
import { storageGet, storageSet } from '../../utils/storage';
import { useMediaQuery, PHONE_LAYOUT_QUERY } from '../../utils/useMediaQuery';
import { isOutOfCreditsError, useCreditStatus } from '../../../shared/credits';
import { useContentGaps } from '../../../shared/contentGaps';
import { getErrorMessage } from '../../../shared/errors';
import { buildFlowUrl, FLOW_SCREENS } from '../../../shared/flowLinks';
import { SURFACE_ADMIN_CHAT } from '../../../shared/surfaces';
import LowCreditsHint from '../../../shared/LowCreditsHint';
import PageHeader from '../../../shared/PageHeader';
import Screen from '../../../shared/Screen';
import {
	shouldStream,
	useStreamingRun,
} from '../../../shared/stream/useStreamingRun';

const NEW_CONVERSATION_TITLE = __( 'New conversation', 'plume' );
const REPLY_READY = __( 'Reply ready', 'plume' );
const STOPPED_NOTE = __( 'Stopped', 'plume' );
const LOST_NOTICE = __(
	'Connection lost. The reply will appear here when it finishes.',
	'plume'
);
const LOST_GAVE_UP = __(
	'The reply is not ready yet. Open this conversation again later to see it.',
	'plume'
);
const BUSY_ELSEWHERE = __( 'Plume is still working in another chat', 'plume' );

export const STORAGE_KEY_PROVIDER = 'plume-selected-provider';
export const STORAGE_KEY_MODEL = 'plume-selected-model';

// Site registration completing async (scheduled on the failed request's `shutdown`) usually
// finishes within a couple of seconds — one silent retry avoids surfacing a raw error for it.
// Keep in sync with the WP_Error codes raised in includes/Proxy/ProxyClient.php.
// 'site_unreachable' is deliberately NOT included: it means SiteRegistration has a permanent
// verification failure on record (e.g. localhost-only install, invalid TLS, a login wall, or a
// firewall/VPN/IP-allowlist block) that will never resolve by retrying, so it must surface
// immediately as an error bubble instead of being silently retried like a transient blip.
const REGISTRATION_RETRY_CODES = new Set( [ 'not_registered', 'auth_failed' ] );
const REGISTRATION_RETRY_DELAY_MS = 3000;

// Failures that sending the same message again cannot fix, so no "Try again"
// is offered: out of credits, a provider the site has no key for, and a
// managed service that does not serve the site's region (the message then
// points at an own key).
// Out-of-credits replies already show the credits notice instead of an error
// bubble; the code is listed too so a Retry can never appear for it.
const NOT_RETRYABLE_CODES = new Set( [
	'rate_limit_exceeded',
	'provider_key_missing',
	'region_unsupported',
] );

// After a lost connection the run keeps going on the server (it is never
// aborted by a drop), so the stored reply is fetched a few times.
const LOST_POLLS = 3;
const LOST_POLL_DELAY_MS = 5000;

const LAUNCH_SUGGESTIONS = [
	{
		...LAUNCH_ACTIONS[ 0 ],
		label: __( 'Summarise this post', 'plume' ),
	},
	{
		...LAUNCH_ACTIONS[ 1 ],
		label: __( 'Improve readability', 'plume' ),
	},
	{ ...LAUNCH_ACTIONS[ 2 ], label: __( 'Write a post', 'plume' ) },
];

/**
 * Root chat application: conversation list, message thread, and composer.
 *
 * Manages the full chat session including conversation CRUD, provider/model
 * selection, and the context-post attachment flow.
 *
 * @return {ReactElement}
 */
export default function ChatApp() {
	// Text from the home screen's ask box: it fills the composer and is never sent.
	const [ initialPrompt ] = useState( consumePromptFromUrl );
	const [ conversations, setConversations ] = useState( [] );
	const [ activeConvId, setActiveConvId ] = useState( null );
	const [ messages, setMessages ] = useState( [] );
	// The send in progress, or null. `convId` is null while its chat is being
	// created. One send runs at a time.
	const [ running, setRunning ] = useState( null );
	const runningRef = useRef( false );
	// The open conversation, for code that resumes after a wait: a reply must
	// never be added to another chat than the one it answers.
	const activeConvRef = useRef( null );
	// Counts openings, so a send that started a new chat knows whether the
	// person has since gone elsewhere.
	const openCountRef = useRef( 0 );
	// Which conversation's messages are on screen, and which one failed to load.
	const [ loadedConvId, setLoadedConvId ] = useState( null );
	const [ loadErrorId, setLoadErrorId ] = useState( null );
	const [ selectedProvider, setSelectedProvider ] = useState( '' );
	const [ selectedModel, setSelectedModel ] = useState( '' );
	const [ providers, setProviders ] = useState( [] );
	const [ isSidebarCollapsed, setIsSidebarCollapsed ] = useState(
		() => storageGet( 'plume-sidebar-collapsed' ) === '1'
	);
	// On a phone both side panels are drawers over the conversation; this holds
	// the open one: 'conversations', 'tools' or null.
	const isPhone = useMediaQuery( PHONE_LAYOUT_QUERY );
	const [ openDrawer, setOpenDrawer ] = useState( null );
	const drawerToggleRef = useRef( null );
	const sidebarRef = useRef( null );
	const toolsRef = useRef( null );
	const mainRef = useRef( null );
	const [ attachedPost, setAttachedPost ] = useState( null );
	// Shares one cached request with the dashboard; an error just leaves the
	// generic chips in place, so status and error are not needed here.
	const { data: gapsData } = useContentGaps();
	const gapFirstPost = gapsData?.gaps?.seo_fields?.firstPost;
	// Same gate as the chat next-step links: no SEO flow URL means the SEO
	// module is off, or the post type is not one the SEO screen lists.
	const seoEnabled = Boolean(
		buildFlowUrl( FLOW_SCREENS.SEO, gapFirstPost?.id, {
			postType: gapFirstPost?.type,
		} )
	);
	const launchSuggestions = useMemo(
		() =>
			buildLaunchSuggestions( LAUNCH_SUGGESTIONS, gapsData, {
				seoEnabled,
				hasAttachedPost: !! attachedPost,
			} ),
		[ gapsData, seoEnabled, attachedPost ]
	);
	const [ pendingQuickAction, setPendingQuickAction ] = useState( null );
	const [ forcePickerOpen, setForcePickerOpen ] = useState( false );
	const [ deletingIds, setDeletingIds ] = useState( new Set() );
	const [ deleteErrors, setDeleteErrors ] = useState( {} );
	const [ drawerPlan, setDrawerPlan ] = useState( null );
	// A pending plan of SEO details restored from the server after a reload;
	// plans for a post, new or changed, go to the review drawer instead.
	const [ restoredPlan, setRestoredPlan ] = useState( null );
	const [ modelJustSaved, setModelJustSaved ] = useState( false );
	const savedFlashTimeoutRef = useRef( null );
	const skipLoadRef = useRef( false );
	// Tracks which conversation IDs have already had a title PATCH dispatched,
	// preventing a second send if the user types quickly before state settles.
	const titlePatchedConvsRef = useRef( new Set() );
	const {
		creditStatus,
		updateFrom: updateCreditStatus,
		clear: clearCreditStatus,
	} = useCreditStatus();
	const { run, start: startStream, stop: stopStream } = useStreamingRun();
	// A note under the conversation after a streamed turn: `stopped` or `lost`.
	// UI state only; it is not part of any message and is not stored.
	const [ streamNote, setStreamNote ] = useState( null );
	// Announced once in the status region when a streamed reply finishes.
	const [ announcement, setAnnouncement ] = useState( null );
	// Bumped on every send and on unmount; a lost-reply poll stops when it changes.
	const pollTokenRef = useRef( 0 );
	// A buffered site probes with one streamed request per page load.
	const probeUsedRef = useRef( false );
	useEffect( () => () => pollTokenRef.current++, [] );

	useEffect( () => {
		loadConversations();
		loadProviders();
		// Restore the last-open conversation so a page reload returns the user to
		// where they were — and lets the [activeConvId] effect below re-open the
		// review drawer from the server-side pending plan.
		const savedConv = storageGet( 'plume-active-conv' );
		if ( savedConv ) {
			openConversation( Number( savedConv ) );
		}
	}, [] );

	// Persist the active conversation for reload restoration.
	useEffect( () => {
		storageSet(
			'plume-active-conv',
			activeConvId ? String( activeConvId ) : ''
		);
	}, [ activeConvId ] );

	useEffect( () => {
		return () => clearTimeout( savedFlashTimeoutRef.current );
	}, [] );

	// Drawers exist only in the phone layout; leaving it (rotation, resize)
	// closes whichever was open.
	useEffect( () => {
		if ( ! isPhone ) {
			setOpenDrawer( null );
		}
	}, [ isPhone ] );

	// While a drawer is open: move focus into it, make the conversation behind
	// it inert (so Tab cannot leave the drawer and screen readers skip what is
	// covered), and close it on Escape. On close, focus returns to the button
	// that opened it. The drawers stay mounted for the desktop layout, which is
	// why this uses `inert` rather than a focus trap that acts on mount.
	useEffect( () => {
		if ( ! openDrawer ) {
			return;
		}
		const panel =
			openDrawer === 'conversations'
				? sidebarRef.current
				: toolsRef.current;
		const main = mainRef.current;
		const opener = drawerToggleRef.current;

		main?.setAttribute( 'inert', '' );
		panel
			?.querySelector(
				'button:not([disabled]), [href], select, input, textarea'
			)
			?.focus();

		function onKeyDown( event ) {
			if ( event.key === 'Escape' ) {
				setOpenDrawer( null );
			}
		}
		document.addEventListener( 'keydown', onKeyDown );

		return () => {
			document.removeEventListener( 'keydown', onKeyDown );
			main?.removeAttribute( 'inert' );
			opener?.focus();
		};
	}, [ openDrawer ] );

	function toggleDrawer( name, event ) {
		drawerToggleRef.current = event.currentTarget;
		setOpenDrawer( ( current ) => ( current === name ? null : name ) );
	}

	function openConversation( convId ) {
		activeConvRef.current = convId;
		openCountRef.current++;
		setActiveConvId( convId );
	}

	function selectConversation( convId ) {
		setOpenDrawer( null );
		if ( convId === activeConvRef.current ) {
			return;
		}
		// The previous chat's messages must not stay under this one's name.
		setMessages( [] );
		openConversation( convId );
	}

	useEffect( () => {
		setDrawerPlan( null );
		setRestoredPlan( null );
		if ( ! activeConvId ) {
			return;
		}
		// A chat this screen has just created has nothing to read back.
		if ( skipLoadRef.current ) {
			skipLoadRef.current = false;
			return;
		}
		loadMessages( activeConvId );
		loadPendingPlan( activeConvId );
	}, [ activeConvId ] );

	// Re-opens what the server still holds for review, so a reload or another
	// device finds it again. A reply that arrives for a chat no longer open is
	// ignored; it is read again when the person returns.
	async function loadPendingPlan( convId ) {
		try {
			const res = await apiFetch( {
				path: `/plume/v1/conversations/${ convId }/pending-plan`,
			} );
			const plan = res?.pending_plan ?? null;
			if ( ! plan || activeConvRef.current !== convId ) {
				return;
			}
			if ( opensInReviewDrawer( plan ) ) {
				setDrawerPlan( plan );
			} else {
				setRestoredPlan( plan );
			}
		} catch {
			// Nothing to restore.
		}
	}

	async function loadConversations() {
		try {
			const data = await apiFetch( {
				path: '/plume/v1/conversations',
			} );
			setConversations( data );
		} catch {
			// Conversations failed to load — list stays empty.
		}
	}

	async function loadProviders() {
		try {
			const data = await apiFetch( { path: '/plume/v1/providers' } );
			setProviders( data );
			if ( data.length === 0 ) {
				return;
			}

			// Prefer the last provider/model the user picked in this browser over the
			// plugin's configured default, but only if that provider still exists and
			// (for the model) is still offered by it — a stale/removed id falls back
			// to the provider's own default rather than being sent as-is.
			const storedProvider = storageGet( STORAGE_KEY_PROVIDER );
			const storedMatch = data.find( ( p ) => p.slug === storedProvider );
			if ( storedMatch ) {
				setSelectedProvider( storedMatch.slug );
				const storedModel = storageGet( STORAGE_KEY_MODEL );
				if ( storedModel && storedMatch.models?.[ storedModel ] ) {
					setSelectedModel( storedModel );
				}
				return;
			}

			const storedDefault = window.plumeData?.defaultProvider;
			const match = data.find( ( p ) => p.slug === storedDefault );
			setSelectedProvider( ( match ?? data[ 0 ] ).slug );
		} catch {
			// Provider list is best-effort — don't crash if unavailable.
		}
	}

	async function loadMessages( convId ) {
		setLoadErrorId( null );
		try {
			const data = await apiFetch( {
				path: `/plume/v1/conversations/${ convId }/messages`,
			} );
			if ( activeConvRef.current === convId ) {
				setMessages( data );
				setLoadedConvId( convId );
			}
		} catch {
			if ( activeConvRef.current === convId ) {
				setLoadErrorId( convId );
			}
		}
	}

	async function newConversation() {
		setOpenDrawer( null );
		const conv = await apiFetch( {
			path: '/plume/v1/conversations',
			method: 'POST',
			data: { title: NEW_CONVERSATION_TITLE },
		} );
		setConversations( ( prev ) => [ conv, ...prev ] );
		setMessages( [] );
		setLoadedConvId( conv.id );
		openConversation( conv.id );
	}

	function removeConversationFromState( convId ) {
		setConversations( ( prev ) => prev.filter( ( c ) => c.id !== convId ) );
		if ( activeConvRef.current === convId ) {
			openConversation( null );
			setMessages( [] );
		}
	}

	async function deleteConversation( convId ) {
		if ( deletingIds.has( convId ) ) {
			return;
		}
		setDeleteErrors( ( prev ) => {
			const next = { ...prev };
			delete next[ convId ];
			return next;
		} );
		setDeletingIds( ( prev ) => new Set( [ ...prev, convId ] ) );
		try {
			await apiFetch( {
				path: `/plume/v1/conversations/${ convId }`,
				method: 'DELETE',
			} );
			removeConversationFromState( convId );
		} catch ( e ) {
			if ( e?.data?.status === 404 ) {
				// Already gone on the server — remove from list.
				removeConversationFromState( convId );
			} else {
				// eslint-disable-next-line no-console
				console.error( 'Failed to delete conversation:', e );
				setDeleteErrors( ( prev ) => ( {
					...prev,
					[ convId ]: __(
						'Failed to delete. Please try again.',
						'plume'
					),
				} ) );
			}
		} finally {
			setDeletingIds( ( prev ) => {
				const next = new Set( prev );
				next.delete( convId );
				return next;
			} );
		}
	}

	/**
	 * Whether this send asks for a streamed reply.
	 *
	 * A buffered site sends no stream request, except one probe per page load
	 * once its verdict is old (see StreamingCapability::for_client()).
	 *
	 * @return {boolean} True to stream.
	 */
	function wantsStream() {
		const streaming = window.plumeData?.streaming;
		if ( ! shouldStream( streaming ) ) {
			return false;
		}
		if ( streaming.mode === 'buffered' ) {
			if ( probeUsedRef.current ) {
				return false;
			}
			probeUsedRef.current = true;
		}
		return true;
	}

	/**
	 * Posts a chat message, silently retrying once if the site's registration
	 * with the AI proxy is still completing in the background (see
	 * REGISTRATION_RETRY_CODES) rather than surfacing a raw error immediately.
	 *
	 * Streams the reply when the site allows it; both modes resolve to the same
	 * outcome, and every check before the run starts fails the same way.
	 *
	 * @param {number}  convId        Conversation ID to post the message to.
	 * @param {string}  content       Message text.
	 * @param {?number} contextPostId Post ID for context, if any.
	 * @param {boolean} stream        Whether to ask for a streamed reply.
	 * @param {number}  attempt       Internal retry counter; callers should omit this.
	 * @return {Promise<Object>} `{ status: 'done', body }`, or for a stream also
	 *                           `{ status: 'lost', userMessageId }` or `{ status: 'aborted' }`.
	 */
	async function sendChatMessage(
		convId,
		content,
		contextPostId,
		stream,
		attempt = 0
	) {
		const path = `/plume/v1/conversations/${ convId }/messages`;
		const data = {
			content,
			provider: selectedProvider,
			model: selectedModel || savedChatModel( selectedProvider ),
			context_post_id: contextPostId ?? attachedPost?.id ?? 0,
			surface: SURFACE_ADMIN_CHAT,
		};
		try {
			if ( stream ) {
				return await startStream( { path, data } );
			}
			const body = await apiFetch( { path, method: 'POST', data } );
			return { status: 'done', body };
		} catch ( err ) {
			if ( 0 === attempt && REGISTRATION_RETRY_CODES.has( err?.code ) ) {
				await new Promise( ( resolve ) =>
					setTimeout( resolve, REGISTRATION_RETRY_DELAY_MS )
				);
				return sendChatMessage(
					convId,
					content,
					contextPostId,
					stream,
					attempt + 1
				);
			}
			throw err;
		}
	}

	/**
	 * Sends a failed message again.
	 *
	 * The server removes the stored question when a turn fails, so the failed
	 * pair is taken off the screen and the message is simply sent again.
	 *
	 * @param {Object} failed Error message carrying `retry: { content, contextPostId }`.
	 */
	function retryMessage( failed ) {
		setMessages( ( prev ) => {
			const at = prev.indexOf( failed );
			if ( at < 0 ) {
				return prev;
			}
			const start = prev[ at - 1 ]?.role === 'user' ? at - 1 : at;
			return [ ...prev.slice( 0, start ), ...prev.slice( at + 1 ) ];
		} );
		sendMessage( failed.retry.content, failed.retry.contextPostId );
	}

	async function sendMessage( content, contextPostId = null ) {
		if ( runningRef.current ) {
			return;
		}
		runningRef.current = true;

		let convId = activeConvRef.current;
		const startedAt = openCountRef.current;
		// Track whether an inline conversation was just created so needsTitleUpdate is set correctly.
		let inlineCreated = false;
		// Whether this send's chat is still the one on screen.
		const isOpen = () =>
			convId
				? activeConvRef.current === convId
				: openCountRef.current === startedAt;

		// Stored rows before this send, for finding the reply after a lost
		// connection when the run id never arrived. Error bubbles are not stored.
		const storedBefore = messages.filter( ( m ) => ! m.isError ).length;
		setMessages( ( prev ) => [ ...prev, toUserMessage( content ) ] );
		setRunning( { convId } );
		setStreamNote( null );
		setAnnouncement( null );
		pollTokenRef.current++;
		// Resolved now so a retry uses the post that was attached when the
		// message was first sent, even if the attachment changed since.
		const resolvedContextPostId = contextPostId ?? attachedPost?.id ?? null;

		try {
			if ( ! convId ) {
				const conv = await apiFetch( {
					path: '/plume/v1/conversations',
					method: 'POST',
					data: { title: content.slice( 0, 60 ) },
				} );
				setConversations( ( prev ) => [ conv, ...prev ] );
				const stillHere = openCountRef.current === startedAt;
				convId = conv.id; // capture new ID — do NOT use activeConvId (stale closure)
				inlineCreated = true;
				setRunning( { convId } );
				if ( stillHere ) {
					skipLoadRef.current = true;
					setLoadedConvId( conv.id );
					openConversation( conv.id );
				}
			}

			// Capture whether this conversation still needs a title update.
			// Inline-created conversations always start with NEW_CONVERSATION_TITLE and need
			// a PATCH after the assistant replies. The ref guard prevents a second PATCH if
			// the user sends again before state settles.
			const needsTitleUpdate =
				! titlePatchedConvsRef.current.has( convId ) &&
				( inlineCreated ||
					conversations.find( ( c ) => c.id === convId )?.title ===
						NEW_CONVERSATION_TITLE );

			const stream = wantsStream();
			const outcome = await sendChatMessage(
				convId,
				content,
				resolvedContextPostId,
				stream
			);
			if ( outcome.status === 'lost' ) {
				if ( isOpen() ) {
					setStreamNote( {
						kind: 'lost',
						text: LOST_NOTICE,
						convId,
					} );
					setAnnouncement( LOST_NOTICE );
				}
				recoverLostReply( convId, outcome.userMessageId, storedBefore );
				return;
			}
			if ( outcome.status !== 'done' ) {
				return;
			}
			const res = outcome.body;
			finishTurn( res, convId );
			if ( stream && isOpen() ) {
				const stopped = res.status === 'stopped';
				setStreamNote(
					stopped
						? { kind: 'stopped', text: STOPPED_NOTE, convId }
						: null
				);
				setAnnouncement( stopped ? STOPPED_NOTE : REPLY_READY );
			}
			if ( needsTitleUpdate ) {
				updateTitle( convId, content );
			}
		} catch ( err ) {
			if ( isOutOfCreditsError( err ) ) {
				// The out-of-credits notice replaces the quieter hint.
				clearCreditStatus();
			}
			if ( ! isOpen() ) {
				return;
			}
			const errorText = getErrorMessage(
				err,
				__( 'Something went wrong. Please try again.', 'plume' )
			);
			setMessages( ( prev ) => [
				...prev,
				toErrorMessage( errorText, {
					// Rendered as the credits notice (with the ways forward)
					// instead of a bare red error line.
					outOfCredits: isOutOfCreditsError( err ),
					retry: NOT_RETRYABLE_CODES.has( err?.code )
						? null
						: { content, contextPostId: resolvedContextPostId },
				} ),
			] );
		} finally {
			runningRef.current = false;
			setRunning( null );
		}
	}

	// Names a new chat after its first message.
	function updateTitle( convId, content ) {
		const rawTitle = content.slice( 0, 60 );
		// Avoid cutting mid-word; fall back to hard slice if no word boundary found.
		const newTitle = rawTitle.replace( /\s+\S*$/, '' ) || rawTitle;
		if ( ! newTitle.trim() ) {
			return;
		}
		apiFetch( {
			path: `/plume/v1/conversations/${ convId }`,
			method: 'PATCH',
			data: { title: newTitle },
		} )
			.then( () => {
				titlePatchedConvsRef.current.add( convId );
				setConversations( ( prev ) =>
					prev.map( ( c ) =>
						c.id === convId ? { ...c, title: newTitle } : c
					)
				);
			} )
			.catch( ( err ) =>
				// eslint-disable-next-line no-console
				console.warn( '[plume] title update failed', err )
			);
	}

	/**
	 * Show a finished turn. The only place a reply body becomes a message, for
	 * the JSON reply and the streamed `done` alike.
	 *
	 * @param {Object} body   Reply body (the JSON response, or `done` without its stream fields).
	 * @param {number} convId Conversation the reply answers.
	 */
	function finishTurn( body, convId ) {
		updateCreditStatus( body );
		if ( activeConvRef.current !== convId ) {
			return;
		}
		const message = toAssistantMessage( body );
		setMessages( ( prev ) => {
			// Already read back from the server: the fuller message takes its place.
			const at = message.id
				? prev.findIndex( ( m ) => Number( m.id ) === message.id )
				: -1;
			return at < 0
				? [ ...prev, message ]
				: prev.map( ( m, i ) => ( i === at ? message : m ) );
		} );
		if ( opensInReviewDrawer( body.pending_plan ) ) {
			setDrawerPlan( body.pending_plan );
		}
	}

	/**
	 * Find the stored reply to this send in a list of stored rows.
	 *
	 * With the user message id from `run.open`, the reply is the first assistant
	 * row after it. Without it (Stop gave up before `run.open`), the list must
	 * have grown by the question and an answer, and end with the answer.
	 *
	 * @param {Array}   rows          Rows from GET …/messages.
	 * @param {?number} userMessageId Stored user message, or null.
	 * @param {number}  storedBefore  Stored rows before the send.
	 * @return {?Object} The reply row, or null.
	 */
	function findStoredReply( rows, userMessageId, storedBefore ) {
		if ( userMessageId ) {
			const asked = rows.findIndex(
				( row ) => Number( row.id ) === Number( userMessageId )
			);
			return asked === -1
				? null
				: ( rows
						.slice( asked + 1 )
						.find( ( row ) => row.role === 'assistant' ) ?? null );
		}
		const last = rows[ rows.length - 1 ];
		return rows.length >= storedBefore + 2 && last?.role === 'assistant'
			? last
			: null;
	}

	/**
	 * After a lost connection, poll the stored messages for the reply.
	 *
	 * @param {number}  convId        Conversation the message was sent to.
	 * @param {?number} userMessageId Stored user message, from `run.open`; null when it never arrived.
	 * @param {number}  storedBefore  Stored rows before the send.
	 */
	async function recoverLostReply( convId, userMessageId, storedBefore ) {
		const token = pollTokenRef.current;
		for ( let attempt = 0; attempt < LOST_POLLS; attempt++ ) {
			await new Promise( ( resolve ) =>
				setTimeout( resolve, LOST_POLL_DELAY_MS )
			);
			if ( token !== pollTokenRef.current ) {
				return;
			}
			let rows;
			try {
				rows = await apiFetch( {
					path: `/plume/v1/conversations/${ convId }/messages`,
				} );
			} catch {
				continue;
			}
			if ( token !== pollTokenRef.current || ! Array.isArray( rows ) ) {
				return;
			}
			const reply = findStoredReply( rows, userMessageId, storedBefore );
			if ( reply ) {
				finishTurn( reply, convId );
				setStreamNote( null );
				if ( activeConvRef.current === convId ) {
					setAnnouncement( REPLY_READY );
				}
				// The stored row carries no plan, so ask for one that waits for review.
				loadPendingPlan( convId );
				return;
			}
		}
		if ( token === pollTokenRef.current ) {
			setStreamNote( { kind: 'lost', text: LOST_GAVE_UP, convId } );
			if ( activeConvRef.current === convId ) {
				setAnnouncement( LOST_GAVE_UP );
			}
		}
	}

	const handleStop = useCallback( () => stopStream(), [ stopStream ] );
	// Stable, with the list below, so finished bubbles skip streaming updates.
	// Forget a restored plan once dismissed, or it would re-attach to the next reply.
	const handlePlanDismiss = useCallback(
		( planId ) =>
			setRestoredPlan( ( current ) =>
				current?.id === planId ? null : current
			),
		[]
	);
	const shownMessages = useMemo(
		() => withRestoredPlan( messages, restoredPlan ),
		[ messages, restoredPlan ]
	);
	// The send in progress is shown only in its own chat.
	const isLoading = !! running && running.convId === activeConvId;
	const busyElsewhere = !! running && ! isLoading;
	const isRunning = isLoading && run.phase !== 'idle';
	const note = streamNote?.convId === activeConvId ? streamNote : null;
	const loadFailed = !! loadErrorId && loadErrorId === activeConvId;
	// An existing chat shows the start view only once it has been read and is empty.
	const showLaunch =
		messages.length === 0 &&
		! isLoading &&
		( ! activeConvId || loadedConvId === activeConvId );
	const busyNote = busyElsewhere ? (
		<p className="plume-composer-note" role="status">
			{ BUSY_ELSEWHERE }
		</p>
	) : null;
	// Null until `run.open`: MessageList then keeps its timed waiting text.
	const stepLabel = run.phase === 'open' ? null : run.stepLabel;

	function handleAttach( post ) {
		setAttachedPost( post );
		setForcePickerOpen( false );
		if ( pendingQuickAction ) {
			const toSend = pendingQuickAction;
			setPendingQuickAction( null );
			sendMessage( toSend, post.id );
		}
	}

	function guardedQuickAction( prompt ) {
		setPendingQuickAction( prompt );
		setForcePickerOpen( true );
	}

	// Called by suggestion chips (prompt, requiresPost, post). A chip that
	// carries its own post attaches it and sends in one step.
	function handleQuickAction( prompt, requiresPost = false, post = null ) {
		if ( post ) {
			setAttachedPost( post );
			sendMessage( prompt, post.id );
			return;
		}
		if ( requiresPost && ! attachedPost ) {
			guardedQuickAction( prompt );
			return;
		}
		sendMessage( prompt );
	}

	// Called by QuickActions when a post-required action fires but no post is attached.
	function requestPostAttach( prompt ) {
		guardedQuickAction( prompt );
	}

	function handlePickerClose() {
		setForcePickerOpen( false );
		setPendingQuickAction( null );
	}

	// Briefly flashes a "Saved" hint next to the model selector so a persisted
	// choice (silent localStorage write) has some visible confirmation.
	function flashModelSaved() {
		setModelJustSaved( true );
		clearTimeout( savedFlashTimeoutRef.current );
		savedFlashTimeoutRef.current = setTimeout(
			() => setModelJustSaved( false ),
			1500
		);
	}

	// The choice is stored here, in the handlers, and not from an effect on the
	// state. An effect would run on mount with the empty initial state and wipe a
	// saved choice before loadProviders() reads it, and would also erase a saved
	// model the provider does not offer for now. Only the user changes what is stored.
	function handleProviderChange( provider ) {
		setSelectedProvider( provider );
		storageSet( STORAGE_KEY_PROVIDER, provider );
		flashModelSaved();
	}

	function handleModelChange( model ) {
		setSelectedModel( model );
		storageSet( STORAGE_KEY_MODEL, model );
		flashModelSaved();
	}

	// The stored collapse state is a desktop preference; on a phone the list is
	// a drawer and always shows in full.
	const isCollapsed = isSidebarCollapsed && ! isPhone;
	const shellClasses = [
		'plume-shell',
		isCollapsed && 'plume-shell--sidebar-collapsed',
		openDrawer === 'conversations' && 'plume-shell--show-conversations',
		openDrawer === 'tools' && 'plume-shell--show-tools',
	]
		.filter( Boolean )
		.join( ' ' );

	const toggleLabel = isSidebarCollapsed
		? __( 'Expand sidebar', 'plume' )
		: __( 'Collapse sidebar', 'plume' );

	return (
		<Screen
			layout="app"
			header={
				<PageHeader
					compact
					title={ __( 'Chat', 'plume' ) }
					description={ __(
						'Plan, draft and revise posts with AI.',
						'plume'
					) }
				/>
			}
		>
			<div className={ shellClasses }>
				<aside
					className="plume-sidebar"
					id="plume-conversations"
					ref={ sidebarRef }
					aria-label={ __( 'Conversations', 'plume' ) }
				>
					<div className="plume-sidebar__header">
						{ ! isCollapsed && (
							<span className="plume-sidebar__title">
								{ __( 'Conversations', 'plume' ) }
							</span>
						) }
						{ ! isCollapsed && (
							<button
								className="plume-btn plume-btn--ghost plume-btn--icon"
								onClick={ newConversation }
								title={ NEW_CONVERSATION_TITLE }
								aria-label={ NEW_CONVERSATION_TITLE }
								type="button"
							>
								<Plus size={ 14 } strokeWidth={ 1.5 } />
							</button>
						) }
						<button
							className="plume-btn plume-btn--ghost plume-btn--icon plume-sidebar__toggle"
							onClick={ () =>
								setIsSidebarCollapsed( ( prev ) => {
									const next = ! prev;
									storageSet(
										'plume-sidebar-collapsed',
										next ? '1' : '0'
									);
									return next;
								} )
							}
							title={ toggleLabel }
							aria-label={ toggleLabel }
							aria-expanded={ ! isSidebarCollapsed }
							type="button"
						>
							{ isSidebarCollapsed ? (
								<PanelLeftOpen
									size={ 14 }
									strokeWidth={ 1.5 }
								/>
							) : (
								<PanelLeftClose
									size={ 14 }
									strokeWidth={ 1.5 }
								/>
							) }
						</button>
					</div>
					<ConversationHistory
						conversations={ conversations }
						activeId={ activeConvId }
						onSelect={ selectConversation }
						onDelete={ deleteConversation }
						deletingIds={ deletingIds }
						deleteErrors={ deleteErrors }
					/>
				</aside>

				<main className="plume-main" ref={ mainRef }>
					{ isPhone && (
						<div className="plume-mobile-bar">
							<button
								type="button"
								className="plume-btn plume-btn--ghost plume-btn--icon"
								aria-label={ __( 'Conversations', 'plume' ) }
								aria-controls="plume-conversations"
								aria-expanded={ openDrawer === 'conversations' }
								onClick={ ( e ) =>
									toggleDrawer( 'conversations', e )
								}
							>
								<MessagesSquare
									size={ 18 }
									strokeWidth={ 1.5 }
								/>
							</button>
							<span className="plume-mobile-bar__title">
								{ conversations.find(
									( c ) => c.id === activeConvId
								)?.title || NEW_CONVERSATION_TITLE }
							</span>
							<button
								type="button"
								className="plume-btn plume-btn--ghost plume-btn--icon"
								aria-label={ __(
									'Model and quick actions',
									'plume'
								) }
								aria-controls="plume-tools"
								aria-expanded={ openDrawer === 'tools' }
								onClick={ ( e ) => toggleDrawer( 'tools', e ) }
							>
								<SlidersHorizontal
									size={ 18 }
									strokeWidth={ 1.5 }
								/>
							</button>
						</div>
					) }
					{ loadFailed && (
						<div className="plume-load-error" role="alert">
							<p>
								{ __(
									'This conversation could not be loaded.',
									'plume'
								) }
							</p>
							<button
								type="button"
								className="plume-btn plume-btn--primary"
								onClick={ () => {
									loadMessages( activeConvId );
									loadPendingPlan( activeConvId );
								} }
							>
								{ __( 'Try again', 'plume' ) }
							</button>
						</div>
					) }
					{ ! loadFailed && showLaunch && (
						<CenteredLaunch
							suggestions={ launchSuggestions }
							onSend={ handleQuickAction }
							isLoading={ isLoading }
							disabled={ busyElsewhere }
							attachedPost={ attachedPost }
							onAttach={ handleAttach }
							onDetach={ () => setAttachedPost( null ) }
							forcePickerOpen={ forcePickerOpen }
							onPickerClose={ handlePickerClose }
							initialPrompt={ initialPrompt }
							hint={
								<>
									{ busyNote }
									<LowCreditsHint
										status={ creditStatus }
										screen="chat"
									/>
								</>
							}
						/>
					) }
					{ ! loadFailed && ! showLaunch && (
						<>
							<MessageList
								messages={ shownMessages }
								isLoading={ isLoading }
								stepLabel={ isRunning ? stepLabel : null }
								streamingText={ isRunning ? run.text : '' }
								steps={ isRunning ? run.steps : [] }
								announcement={ announcement }
								streamNote={ note }
								onRetry={ retryMessage }
								onPlanDismiss={ handlePlanDismiss }
							/>
							{ busyNote }
							<LowCreditsHint
								status={ creditStatus }
								screen="chat"
							/>
							<Composer
								onSend={ sendMessage }
								disabled={ busyElsewhere }
								isLoading={ isLoading }
								isRunning={ isRunning }
								onStop={ handleStop }
								attachedPost={ attachedPost }
								onAttach={ handleAttach }
								onDetach={ () => setAttachedPost( null ) }
								forcePickerOpen={ forcePickerOpen }
								onPickerClose={ handlePickerClose }
							/>
						</>
					) }
				</main>

				<aside
					className="plume-right-panel"
					id="plume-tools"
					ref={ toolsRef }
					aria-label={ __( 'Model and quick actions', 'plume' ) }
				>
					<ModelSelector
						providers={ providers }
						selectedProvider={ selectedProvider }
						selectedModel={ selectedModel }
						onProviderChange={ handleProviderChange }
						onModelChange={ handleModelChange }
						justSaved={ modelJustSaved }
					/>
					<QuickActions
						onAction={ ( prompt ) => {
							setOpenDrawer( null );
							sendMessage( prompt );
						} }
						attachedPost={ attachedPost }
						onRequestAttach={ ( prompt ) => {
							// The post picker opens in the composer, behind the drawer.
							setOpenDrawer( null );
							requestPostAttach( prompt );
						} }
					/>
				</aside>

				{ openDrawer && (
					// Tapping the dimmed conversation closes the drawer; keyboard users
					// have Escape, so the backdrop itself is not focusable.
					// eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-static-element-interactions
					<div
						className="plume-drawer-backdrop"
						onClick={ () => setOpenDrawer( null ) }
					/>
				) }

				{ drawerPlan && (
					<ReviewDrawer
						// A different plan, from a new reply or another conversation,
						// must start from its own draft, not the one on screen.
						key={ drawerPlan.id }
						plan={ drawerPlan }
						convId={ activeConvId }
						selectedProvider={ selectedProvider }
						selectedModel={ selectedModel }
						onApply={ ( applied ) => {
							setDrawerPlan( null );
							setMessages( ( prev ) => [
								...prev,
								toAppliedPlanMessage( applied ),
							] );
						} }
						onClose={ () => setDrawerPlan( null ) }
						onMessagesRefresh={ () => loadMessages( activeConvId ) }
					/>
				) }
			</div>
		</Screen>
	);
}

/**
 * The model chosen in Settings for chat, when it belongs to the provider asked.
 *
 * @param {string} provider Provider the message is sent to; '' for the default.
 * @return {string} Model id, or '' for the provider's default.
 */
function savedChatModel( provider ) {
	const { chatModel = '', defaultProvider = '' } = window.plumeData ?? {};
	return ! provider || provider === defaultProvider ? chatModel : '';
}

/**
 * Whether a pending plan is reviewed in the side drawer.
 *
 * Every plan for a post is, new or changed, so the whole post can be read.
 * A plan of SEO details is short and stays as a card in the conversation.
 *
 * @param {Object|null|undefined} plan Pending plan from the REST response.
 * @return {boolean} True for a post plan.
 */
function opensInReviewDrawer( plan ) {
	return !! plan && plan.plan_type !== 'seo';
}

/**
 * Attach a restored pending plan to the conversation's latest reply.
 *
 * Messages loaded from the server carry no plan, so after a reload the
 * "New post" card would vanish although the plan is still waiting for
 * approval. It is shown under the latest assistant message, unless a message
 * already carries it (the plan arrived in this page session).
 *
 * @param {Array}       messages Conversation messages.
 * @param {Object|null} plan     Pending plan restored from the server.
 * @return {Array} The messages, with the plan attached where needed.
 */
function withRestoredPlan( messages, plan ) {
	if ( ! plan || messages.some( ( m ) => m.pending_plan?.id === plan.id ) ) {
		return messages;
	}
	for ( let i = messages.length - 1; i >= 0; i-- ) {
		if ( messages[ i ].role === 'assistant' && ! messages[ i ].isError ) {
			const next = [ ...messages ];
			next[ i ] = { ...messages[ i ], pending_plan: plan };
			return next;
		}
	}
	return messages;
}

/**
 * Centred launch view shown before any message has been sent.
 *
 * Vertically centres a heading, three suggestion chips, and the full composer
 * in the main column. Clicking a chip auto-submits that prompt.
 *
 * @param {Object}      props
 * @param {Array}       props.suggestions      Array of {label, prompt, requiresPost, post?} objects.
 * @param {Function}    props.onSend           Forwarded to chip clicks: called with (prompt, requiresPost, post).
 * @param {boolean}     props.isLoading        Forwarded to Composer.
 * @param {boolean}     [props.disabled]       Another chat is running: nothing can be sent.
 * @param {Object|null} props.attachedPost     Forwarded to Composer.
 * @param {Function}    props.onAttach         Forwarded to Composer.
 * @param {Function}    props.onDetach         Forwarded to Composer.
 * @param {boolean}     props.forcePickerOpen  Forwarded to Composer to open the context picker externally.
 * @param {Function}    props.onPickerClose    Forwarded to Composer; called when the picker is dismissed.
 * @param {string}      [props.initialPrompt]  Text to put in the composer, from the home screen's ask box.
 * @param {ReactNode}   [props.hint]           Shown directly above the composer (the low-credits hint).
 * @return {ReactElement}
 */
function CenteredLaunch( {
	suggestions,
	onSend,
	isLoading,
	disabled = false,
	attachedPost,
	onAttach,
	onDetach,
	forcePickerOpen,
	onPickerClose,
	initialPrompt = '',
	hint = null,
} ) {
	return (
		<div className="plume-launch">
			<div className="plume-launch__inner">
				<p className="plume-launch__title">
					{ __( 'How can I help you today?', 'plume' ) }
				</p>
				<div className="plume-launch__suggestions">
					{ suggestions.map( ( s ) => (
						<button
							key={ s.id }
							className={
								s.post
									? 'plume-suggestion-chip plume-suggestion-chip--gap'
									: 'plume-suggestion-chip'
							}
							type="button"
							// The gap chip truncates long titles, so keep the full label reachable.
							title={ s.post ? s.label : null }
							disabled={ disabled }
							onClick={ () =>
								onSend( s.prompt, s.requiresPost, s.post )
							}
						>
							{ s.label }
						</button>
					) ) }
				</div>
				{ hint }
				<Composer
					onSend={ onSend }
					disabled={ disabled }
					isLoading={ isLoading }
					attachedPost={ attachedPost }
					onAttach={ onAttach }
					onDetach={ onDetach }
					forcePickerOpen={ forcePickerOpen }
					onPickerClose={ onPickerClose }
					initialValue={ initialPrompt }
					borderless
				/>
			</div>
		</div>
	);
}
