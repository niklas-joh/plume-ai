import {
	useState,
	useEffect,
	useRef,
	useMemo,
	useCallback,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { History, SquarePen } from 'lucide-react';
import { Button } from '@wordpress/components';
import { consumePromptFromUrl } from './promptFromUrl';
import { consumeStarterFromUrl } from './starterFromUrl';
import { chatFromUrl, writeChatToUrl } from './chatAddress';
import MessageList from './MessageList';
import Composer from './Composer';
import ReviewDrawer from './ReviewDrawer';
import apiFetch from '@wordpress/api-fetch';
import ChatOff from '../../home/ChatOff';
import CreditsBadge from '../../home/CreditsBadge';
import HistoryModal from '../../home/HistoryModal';
import HomeLaunch from '../../home/HomeLaunch';
import ServiceNotices from '../../home/ServiceNotices';
import { buildStarters } from '../../home/starters';
import { voiceLine } from '../../home/voiceLine';
import {
	toAppliedPlanMessage,
	toAssistantMessage,
	toErrorMessage,
	toUserMessage,
} from './turnResult';
import { useMediaQuery, PHONE_LAYOUT_QUERY } from '../../utils/useMediaQuery';
import { isOutOfCreditsError, useCreditStatus } from '../../../shared/credits';
import {
	getContentGapsState,
	useContentGaps,
} from '../../../shared/contentGaps';
import { getErrorMessage } from '../../../shared/errors';
import { buildFlowUrl, FLOW_SCREENS } from '../../../shared/flowLinks';
import { SURFACE_ADMIN_CHAT } from '../../../shared/surfaces';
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
	'post_type_not_allowed',
] );

// After a lost connection the run keeps going on the server (it is never
// aborted by a drop), so the stored reply is fetched a few times.
const LOST_POLLS = 3;
const LOST_POLL_DELAY_MS = 5000;

/**
 * The chat screen: the home until there is a chat, then the chat.
 *
 * @return {ReactElement}
 */
export default function ChatApp() {
	// Tested for truth, not for `false`: wp_localize_script sends false as ''.
	const { chatEnabled = true } = window.plumeData ?? {};
	return chatEnabled ? <Chat /> : <ChatOff />;
}

/**
 * Manages the chat session: past chats, the message thread, sending, and the
 * post attached as context. The provider and model are the ones set in Settings.
 *
 * @return {ReactElement}
 */
function Chat() {
	// The starter a link chose. Read before the prompt, which it overrides.
	const [ linked ] = useState( () =>
		consumeStarterFromUrl( Boolean( window.plumeData?.canDraftPosts ) )
	);
	// Text handed over in the address: it fills the box and is never sent.
	const [ initialPrompt, setInitialPrompt ] =
		useState( consumePromptFromUrl );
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
	const {
		defaultProvider: provider = '',
		chatModel: model = '',
		connection = {},
		links = {},
		isPaid = false,
		settingsUrl = '',
		voice,
		canDraftPosts,
		draftCredits,
	} = window.plumeData ?? {};
	// Tested for truth: wp_localize_script sends true as '1' and false as ''.
	const canDraft = Boolean( canDraftPosts );
	const isPhone = useMediaQuery( PHONE_LAYOUT_QUERY );
	const [ historyOpen, setHistoryOpen ] = useState( false );
	const historyButtonRef = useRef( null );
	const historyWasOpenRef = useRef( false );
	// Credits left of the month's allowance; null when chat spends none.
	const [ credits, setCredits ] = useState(
		() => window.plumeData?.credits ?? null
	);
	const [ attachedPost, setAttachedPost ] = useState( null );
	// An error just leaves the plain starters in place.
	const { data: gapsData } = useContentGaps();
	const gapFirstPost = gapsData?.gaps?.seo_fields?.firstPost;
	// Same gate as the chat next-step links: no SEO flow URL means the SEO
	// module is off, or the post type is not one the SEO screen lists.
	const seoEnabled = Boolean(
		buildFlowUrl( FLOW_SCREENS.SEO, gapFirstPost?.id, {
			postType: gapFirstPost?.type,
		} )
	);
	const starters = useMemo(
		() => buildStarters( gapsData, { seoEnabled, canDraft } ),
		[ gapsData, seoEnabled, canDraft ]
	);
	const hasNoPosts = getContentGapsState( gapsData ) === 'no_posts';
	// Words a starter put in the box, and the ones waiting for a post first.
	const [ fill, setFill ] = useState( null );
	// The starter the next message is sent with, `{ name, date }`, or null for
	// ordinary chat. A date comes only from a link.
	const [ starter, setStarter ] = useState( null );
	// The date a link gave the draft its starter produced, `{ planId, date }`.
	const [ planDate, setPlanDate ] = useState( null );
	const [ pendingFill, setPendingFill ] = useState( null );
	const fillCountRef = useRef( 0 );
	const [ forcePickerOpen, setForcePickerOpen ] = useState( false );
	const [ deletingIds, setDeletingIds ] = useState( new Set() );
	const [ deleteErrors, setDeleteErrors ] = useState( {} );
	const [ drawerPlan, setDrawerPlan ] = useState( null );
	// A pending plan of SEO details restored from the server after a reload;
	// plans for a post, new or changed, go to the review drawer instead.
	const [ restoredPlan, setRestoredPlan ] = useState( null );
	const skipLoadRef = useRef( false );
	// Tracks which conversation IDs have already had a title PATCH dispatched,
	// preventing a second send if the user types quickly before state settles.
	const titlePatchedConvsRef = useRef( new Set() );
	// Failed sends, as the question and error bubbles, by conversation ID (null
	// when the chat could not be created). The server removes a failed question,
	// so this is all that can show it when the chat is opened again.
	const failedSendsRef = useRef( new Map() );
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
		// The address names the chat to return to; the effect on activeConvId
		// then reads it and any review that waits.
		const named = chatFromUrl();
		if ( named ) {
			openConversation( named );
		} else {
			writeChatToUrl( null );
		}
		if ( linked ) {
			const row = buildStarters( null )[ 0 ].rows.find(
				( { id } ) => 'topic' === id
			);
			chooseStarter( { ...row, date: linked.date } );
		}
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	// The dialog returns focus to whatever opened it. "All chats" goes away with
	// the last chat, so History takes the focus then.
	useEffect( () => {
		const button = historyButtonRef.current;
		if ( historyWasOpenRef.current && ! historyOpen && button ) {
			const { activeElement, body } = button.ownerDocument;
			if ( activeElement === body ) {
				button.focus();
			}
		}
		historyWasOpenRef.current = historyOpen;
	}, [ historyOpen ] );

	function openConversation( convId ) {
		activeConvRef.current = convId;
		openCountRef.current++;
		setActiveConvId( convId );
		writeChatToUrl( convId );
	}

	// What was put in the box belongs to the view it was put in.
	function clearBox() {
		setInitialPrompt( '' );
		setFill( null );
		setPendingFill( null );
		setForcePickerOpen( false );
		setStarter( null );
	}

	function selectConversation( convId ) {
		setHistoryOpen( false );
		if ( convId === activeConvRef.current ) {
			return;
		}
		// The previous chat's messages must not stay under this one's name.
		setMessages( [] );
		// Not read yet, so the home must not stand in for it while it loads.
		setLoadedConvId( null );
		clearBox();
		openConversation( convId );
	}

	// A new chat is created by its first message, so this only goes home.
	function goHome() {
		clearBox();
		setAttachedPost( null );
		setMessages( failedSendsRef.current.get( null ) ?? [] );
		setStreamNote( null );
		openConversation( null );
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
	// Keep the date a link asked for with the new post drafted for it.
	function datePlan( plan, date ) {
		if ( date && 'create' === plan?.plan_type ) {
			setPlanDate( { planId: plan.id, date } );
		}
	}

	async function loadPendingPlan( convId, date = '' ) {
		try {
			const res = await apiFetch( {
				path: `/plume/v1/conversations/${ convId }/pending-plan`,
			} );
			const plan = res?.pending_plan ?? null;
			if ( ! plan || activeConvRef.current !== convId ) {
				return;
			}
			datePlan( plan, date );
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

	async function loadMessages( convId ) {
		setLoadErrorId( null );
		try {
			const data = await apiFetch( {
				path: `/plume/v1/conversations/${ convId }/messages`,
			} );
			if ( activeConvRef.current === convId ) {
				setMessages( withFailedSend( data, convId ) );
				setLoadedConvId( convId );
			}
		} catch ( e ) {
			if ( activeConvRef.current !== convId ) {
				return;
			}
			if ( isMissingChat( e ) ) {
				removeConversationFromState( convId );
			} else {
				setLoadErrorId( convId );
			}
		}
	}

	/**
	 * Adds a chat's failed send under its stored messages.
	 *
	 * @param {Array}  stored Rows from the server.
	 * @param {number} convId Conversation ID.
	 * @return {Array} The messages to show.
	 */
	function withFailedSend( stored, convId ) {
		const failed = failedSendsRef.current.get( convId );
		if ( ! failed ) {
			return stored;
		}
		const [ asked, error ] = failed;
		const last = stored[ stored.length - 1 ];
		// Read before the server removed the question: it is already there.
		return last?.role === 'user' && last.content === asked.content
			? [ ...stored, error ]
			: [ ...stored, asked, error ];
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
	 * @param {?Object} draft         The starter the message was sent with.
	 * @param {number}  attempt       Internal retry counter; callers should omit this.
	 * @return {Promise<Object>} `{ status: 'done', body }`, or for a stream also
	 *                           `{ status: 'lost', userMessageId }` or `{ status: 'aborted' }`.
	 */
	async function sendChatMessage(
		convId,
		content,
		contextPostId,
		stream,
		draft,
		attempt = 0
	) {
		const path = `/plume/v1/conversations/${ convId }/messages`;
		const data = {
			content,
			provider,
			model,
			context_post_id: contextPostId ?? attachedPost?.id ?? 0,
			surface: SURFACE_ADMIN_CHAT,
			...( draft && { starter: draft.name } ),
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
					draft,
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
	 * @param {Object} failed Error message carrying `retry: { content, contextPostId, starter }`.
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
		sendMessage(
			failed.retry.content,
			failed.retry.contextPostId,
			failed.retry.starter
		);
	}

	async function sendMessage( content, contextPostId = null, draft = null ) {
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
		const asked = toUserMessage( content );
		failedSendsRef.current.delete( convId );
		clearBox();
		setMessages( ( prev ) => [ ...prev, asked ] );
		setRunning( { convId, opened: startedAt } );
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
				setRunning( { convId, opened: startedAt } );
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
				stream,
				draft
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
				recoverLostReply(
					convId,
					outcome.userMessageId,
					storedBefore,
					draft?.date
				);
				return;
			}
			if ( outcome.status !== 'done' ) {
				return;
			}
			const res = outcome.body;
			datePlan( res.pending_plan, draft?.date );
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
				setCredits( ( now ) => now && { ...now, left: 0 } );
			}
			const errorText = getErrorMessage(
				err,
				__( 'Something went wrong. Please try again.', 'plume' )
			);
			const error = toErrorMessage( errorText, {
				// Rendered as the credits notice (with the ways forward)
				// instead of a bare red error line.
				outOfCredits: isOutOfCreditsError( err ),
				retry: NOT_RETRYABLE_CODES.has( err?.code )
					? null
					: {
							content,
							contextPostId: resolvedContextPostId,
							starter: draft,
						},
			} );
			// Kept whether or not the chat is on screen, for when it is opened.
			failedSendsRef.current.set( convId, [ asked, error ] );
			if ( isOpen() ) {
				setMessages( ( prev ) => [ ...prev, error ] );
			}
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
		const spent = Number( body.credits ) || 0;
		if ( spent > 0 ) {
			setCredits(
				( now ) =>
					now && { ...now, left: Math.max( 0, now.left - spent ) }
			);
		}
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
	 * @param {string}  [date]        Date a link gave the draft that was asked for.
	 */
	async function recoverLostReply(
		convId,
		userMessageId,
		storedBefore,
		date
	) {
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
				loadPendingPlan( convId, date );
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
	// The send in progress is shown only in its own chat. One that is still
	// creating its chat belongs to the home it was sent from.
	const isLoading =
		!! running &&
		( running.convId
			? running.convId === activeConvId
			: running.opened === openCountRef.current );
	const busyElsewhere = !! running && ! isLoading;
	const isRunning = isLoading && run.phase !== 'idle';
	const note = streamNote?.convId === activeConvId ? streamNote : null;
	const loadFailed = !! loadErrorId && loadErrorId === activeConvId;
	// An existing chat shows the home only once it has been read and is empty.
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
	const outOfCredits = !! credits && credits.left <= 0;
	// Not for a zero balance: the figure is cached, so the service decides. A starter
	// is still sent when Plume's service cannot reach the site, because a provider
	// connected in WordPress can write it and only the server knows whether one will.
	const cannotSend =
		busyElsewhere || ( Boolean( connection.problem ) && ! starter );

	function fillBox( text ) {
		fillCountRef.current++;
		setFill( { text, id: fillCountRef.current } );
	}

	function handleAttach( post ) {
		setAttachedPost( post );
		// A new post has no source post.
		setStarter( null );
		setForcePickerOpen( false );
		if ( pendingFill ) {
			fillBox( pendingFill );
			setPendingFill( null );
		}
	}

	// A starter fills the box and never sends. One that is about a post asks
	// for the post first.
	function chooseStarter( row ) {
		setStarter(
			row.starter ? { name: row.starter, date: row.date ?? '' } : null
		);
		if ( row.starter ) {
			setAttachedPost( null );
		}
		if ( row.post ) {
			setAttachedPost( row.post );
		} else if ( row.needsPost && ! attachedPost ) {
			setPendingFill( row.text );
			setForcePickerOpen( true );
			return;
		}
		fillBox( row.text );
	}

	function handlePickerClose() {
		setForcePickerOpen( false );
		setPendingFill( null );
	}

	const composerProps = {
		// The pill's starter goes with what is typed, never with a resend.
		onSend: ( text ) => sendMessage( text, null, starter ),
		draftsPost: Boolean( starter ),
		onRemoveDraft: () => setStarter( null ),
		// Only Plume credits have a price to state.
		draftCredits: connection.usesPlume ? Number( draftCredits ) : null,
		isLoading,
		disabled: cannotSend,
		attachedPost,
		onAttach: handleAttach,
		onDetach: () => setAttachedPost( null ),
		forcePickerOpen,
		onPickerClose: handlePickerClose,
		fill,
		hasNoPosts,
	};
	const notices = (
		<>
			{ busyNote }
			<ServiceNotices
				connection={ connection }
				// A failed send already shows the notice in the thread.
				outOfCredits={
					outOfCredits && ! messages.some( ( m ) => m.outOfCredits )
				}
				creditStatus={ creditStatus }
			/>
		</>
	);
	const voiceText = voiceLine( voice );

	const header = (
		<header className="plume-home-header">
			{ /* Product name, deliberately not translated. */ }
			<h1 className="plume-home-header__title">Plume</h1>
			<div className="plume-home-header__actions">
				<CreditsBadge
					credits={ credits }
					isPaid={ isPaid }
					usageUrl={ links.usage }
					compact={ isPhone }
				/>
				<Button
					ref={ historyButtonRef }
					className="plume-home-action"
					onClick={ () => setHistoryOpen( true ) }
					label={ __( 'History', 'plume' ) }
					aria-haspopup="dialog"
				>
					{ isPhone ? (
						<History size={ 20 } strokeWidth={ 1.5 } />
					) : (
						__( 'History', 'plume' )
					) }
				</Button>
				<Button
					className="plume-home-action"
					onClick={ goHome }
					label={ __( 'New chat', 'plume' ) }
				>
					{ isPhone ? (
						<SquarePen size={ 20 } strokeWidth={ 1.5 } />
					) : (
						__( 'New chat', 'plume' )
					) }
				</Button>
			</div>
		</header>
	);

	let view = null;
	if ( loadFailed ) {
		view = (
			<div className="plume-load-error" role="alert">
				<p>
					{ __( 'This conversation could not be loaded.', 'plume' ) }
				</p>
				<Button
					variant="primary"
					onClick={ () => {
						loadMessages( activeConvId );
						loadPendingPlan( activeConvId );
					} }
				>
					{ __( 'Try again', 'plume' ) }
				</Button>
			</div>
		);
	} else if ( showLaunch ) {
		view = (
			<HomeLaunch
				askBox={
					<>
						{ notices }
						<Composer
							{ ...composerProps }
							initialValue={ initialPrompt }
							// Keeps a phone's keyboard off the home until asked.
							focusOnMount={ Boolean( initialPrompt ) }
							placeholder={ __(
								'Describe a task, for example: refresh my post about caring for linen',
								'plume'
							) }
						/>
					</>
				}
				lists={ starters }
				startOpen={ hasNoPosts }
				onStarter={ chooseStarter }
				conversations={ conversations }
				onOpenChat={ selectConversation }
				onShowHistory={ () => setHistoryOpen( true ) }
				links={ links }
				showOwnKeyLine={ connection.usesPlume && connection.hasOwnKey }
				settingsUrl={ settingsUrl }
			/>
		);
	} else {
		view = (
			<div className="plume-chat__thread">
				{ voiceText && (
					<p className="plume-chat__voice">{ voiceText }</p>
				) }
				<MessageList
					messages={ shownMessages }
					isLoading={ isLoading }
					stepLabel={ isRunning ? stepLabel : null }
					streamingText={ isRunning ? run.text : '' }
					steps={ isRunning ? run.steps : [] }
					announcement={ announcement }
					streamNote={ note }
					onRetry={ retryMessage }
					retryDisabled={ busyElsewhere }
					onPlanDismiss={ handlePlanDismiss }
				/>
				<div className="plume-chat__notices">{ notices }</div>
				<Composer
					{ ...composerProps }
					isRunning={ isRunning }
					onStop={ handleStop }
				/>
			</div>
		);
	}

	return (
		<Screen layout="app" className="plume-chat-screen" header={ header }>
			{ /* Anchor for the review drawer. */ }
			<div className="plume-chat">
				{ view }

				{ historyOpen && (
					<HistoryModal
						conversations={ conversations }
						activeId={ activeConvId }
						onSelect={ selectConversation }
						onDelete={ deleteConversation }
						deletingIds={ deletingIds }
						deleteErrors={ deleteErrors }
						onClose={ () => setHistoryOpen( false ) }
					/>
				) }

				{ drawerPlan && (
					<ReviewDrawer
						// A different plan, from a new reply or another conversation,
						// must start from its own draft, not the one on screen.
						key={ drawerPlan.id }
						plan={ drawerPlan }
						startDate={
							planDate?.planId === drawerPlan.id
								? planDate.date
								: ''
						}
						convId={ activeConvId }
						selectedProvider={ provider }
						selectedModel={ model }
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
 * Whether a chat that could not be read is gone or not the person's own.
 *
 * The messages route answers that with a message and no error code; WordPress
 * and network errors always carry a code.
 *
 * @param {Object} error apiFetch rejection.
 * @return {boolean} True when there is no chat to show.
 */
function isMissingChat( error ) {
	if ( error?.data?.status === 404 ) {
		return true;
	}
	return (
		!! error &&
		! ( error instanceof Error ) &&
		! error.code &&
		typeof error.message === 'string'
	);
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
