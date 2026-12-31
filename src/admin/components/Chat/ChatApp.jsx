import {
	useState,
	useEffect,
	useRef,
	useMemo,
	useCallback,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, Notice, Spinner } from '@wordpress/components';
import { chatFromUrl, writeChatToUrl } from './chatAddress';
import { useChatHost } from './ChatHost';
import PlanReadyCard from './PlanReadyCard';
import HistoryPanel from './HistoryPanel';
import ChatHeader from './ChatHeader';
import MessageList from './MessageList';
import Composer from './Composer';
import ReviewDrawer from './ReviewDrawer';
import DraftPane from './DraftPane';
import ElementorPane from './ElementorPane';
import PageChangePane from './PageChangePane';
import ChangePane from './ChangePane';
import usePageChanges, {
	PageChangeContext,
	useReadOnReturn,
	waitingChange,
} from './usePageChange';
import DraftTabs, { TAB_IDS, useDraftTabs } from './DraftTabs';
import apiFetch from '@wordpress/api-fetch';
import { marked } from 'marked';
import HistoryModal from '../../home/HistoryModal';
import HomeLaunch from '../../home/HomeLaunch';
import DesignButton from '../Design/DesignButton';
import DesignerModal from '../Design/DesignerModal';
import PageDesignContext from '../Design/PageDesignContext';
import ServiceNotices from '../../home/ServiceNotices';
import { buildStarters } from '../../home/starters';
import { voiceLine } from '../../home/voiceLine';
import {
	toAppliedPlanMessage,
	toErrorMessage,
	toUserMessage,
} from './turnResult';
import { CHAT_ACTIONS } from './chatPostActions';
import sendChatMessage from './sendChatMessage';
import useComposerBox from './useComposerBox';
import useConversations from './useConversations';
import useOpenConversation from './useOpenConversation';
import useReplyStream from './useReplyStream';
import {
	isPostChange,
	isPostDraft,
	lastExchanges,
	newRequestId,
	withFailedSend,
} from './chatMessages';
import { useMediaQuery, PHONE_LAYOUT_QUERY } from '../../utils/useMediaQuery';
import { isOutOfCreditsError, useCreditStatus } from '../../../shared/credits';
import {
	getContentGapsState,
	useContentGaps,
} from '../../../shared/contentGaps';
import { getErrorMessage } from '../../../shared/errors';
import { toPlainText } from '../../../shared/toPlainText';
import { buildFlowUrl, FLOW_SCREENS } from '../../../shared/flowLinks';
import Screen from '../../../shared/Screen';

const BUSY_ELSEWHERE = __( 'Plume is still working in another chat', 'plume' );
const NOT_RECEIVED = __(
	'The connection dropped and no reply to this message was found.',
	'plume'
);

// What the empty chat beside a post or a page offers. Each only fills the box.
const POST_PROMPTS = [
	__( 'Make it shorter', 'plume' ),
	__( 'Check for mistakes', 'plume' ),
	__( 'Write the next part', 'plume' ),
];
const PAGE_PROMPTS = [
	__( 'Another layout', 'plume' ),
	__( 'Add a section below', 'plume' ),
	__( 'Rewrite the words', 'plume' ),
];

// Site registration may still be completing in the background, so these get one
// silent retry (see sendChatMessage).
// Keep in sync with the WP_Error codes raised in includes/Proxy/ProxyClient.php.
// 'site_unreachable' is deliberately NOT included: it means SiteRegistration has a permanent
// verification failure on record (e.g. localhost-only install, invalid TLS, a login wall, or a
// firewall/VPN/IP-allowlist block) that will never resolve by retrying, so it must surface
// immediately as an error bubble instead of being silently retried like a transient blip.
const REGISTRATION_RETRY_CODES = new Set( [ 'not_registered', 'auth_failed' ] );

// Failures after which the server may still be writing the reply: the request
// timed out or broke, or the server says it already has this message.
const UNKNOWN_OUTCOME_CODES = new Set( [
	'fetch_error',
	'offline_error',
	'invalid_json',
	'message_already_received',
] );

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
	'page_creation_off',
	'page_block_editor_off',
] );

/**
 * The chat screen: the home until there is a chat, then the chat.
 *
 * Manages the chat session: past chats, the message thread, sending, and the
 * post attached as context. The provider and model are the ones set in Settings.
 *
 * Beside a post (see ChatHost) that post is attached by itself, its last chat is
 * the one opened, and a change to it waits as a card until Review is pressed.
 *
 * On Plume's own screen whatever waits for review stands beside the chat, so
 * that the message box stays in reach.
 *
 * @return {ReactElement}
 */
export default function ChatApp() {
	const host = useChatHost();
	// The post the chat stands beside; null on Plume's own screen.
	const { post: openPost } = host;
	const inEditor = Boolean( openPost );
	const isPage = 'page' === openPost?.type;
	const postId = openPost?.id ?? 0;
	// The send in progress, or null. `convId` is null while its chat is being
	// created. One send runs at a time.
	const [ running, setRunning ] = useState( null );
	const runningRef = useRef( false );
	const {
		defaultProvider: provider = '',
		chatModel: model = '',
		connection = {},
		links = {},
		isPaid = false,
		settingsUrl = '',
		voice,
		canDraftPosts,
		canWriteSeo: seoWritable,
		canMakePage,
		draftCredits,
	} = window.plumeData ?? {};
	// Tested for truth: wp_localize_script sends true as '1' and false as ''.
	const canDraft = Boolean( canDraftPosts );
	const canWriteSeo = Boolean( seoWritable );
	const canWritePage = Boolean( canMakePage );
	const isPhone = useMediaQuery( PHONE_LAYOUT_QUERY );
	// Beside a post the chat is as narrow as on a phone.
	const isNarrow = host.isNarrow ?? isPhone;
	const [ historyOpen, setHistoryOpen ] = useState( false );
	// The design of the next page; null where the person cannot choose one.
	const [ pageDesign, setPageDesign ] = useState(
		// In the editor that key is the open page's design, not the next one's.
		() => ( inEditor ? null : ( window.plumeData?.pageDesign ?? null ) )
	);
	const [ designerOpen, setDesignerOpen ] = useState( false );
	const designUsed = useCallback(
		( current, { name, swatch } ) =>
			setPageDesign( ( before ) => before && { current, name, swatch } ),
		[]
	);
	const historyButtonRef = useRef( null );
	const historyWasOpenRef = useRef( false );
	// Credits left of the month's allowance; null when chat spends none.
	const [ credits, setCredits ] = useState(
		() => window.plumeData?.credits ?? null
	);
	const {
		linked,
		initialPrompt,
		fill,
		fillBox,
		starter,
		setStarter,
		attachedPost,
		setAttachedPost,
		forcePickerOpen,
		clearBox,
		handleAttach,
		chooseStarter,
		handlePickerClose,
	} = useComposerBox( { fromUrl: ! inEditor, post: openPost } );
	// The pill's title follows the title field.
	const shownPost =
		inEditor && attachedPost?.id === postId ? openPost : attachedPost;
	// An error just leaves the plain starters in place.
	const { data: gapsData, retry: refreshGaps } = useContentGaps( {
		enabled: ! inEditor,
	} );
	const gapFirstPost = gapsData?.gaps?.seo_fields?.firstPost;
	// Same gate as the chat next-step links: no SEO flow URL means the SEO
	// module is off, or the post type is not one the SEO screen lists.
	const seoEnabled = Boolean(
		buildFlowUrl( FLOW_SCREENS.SEO, gapFirstPost?.id, {
			postType: gapFirstPost?.type,
		} )
	);
	const starters = useMemo(
		() =>
			buildStarters( gapsData, {
				seoEnabled,
				canDraft,
				canMakePage: canWritePage,
				added: links.starters,
			} ),
		[ gapsData, seoEnabled, canDraft, canWritePage, links.starters ]
	);
	const hasNoPosts = getContentGapsState( gapsData ) === 'no_posts';
	// The newest reply's follow-ups: what they are worked out from, and the box
	// they fill. Both stay the same between renders, so bubbles stay memoised.
	const isPostAttached = Boolean( attachedPost );
	const followUp = useMemo( () => {
		// Not offered where chat may not write them: it would cost and save nothing.
		const post = seoEnabled && canWriteSeo ? gapFirstPost : null;
		return {
			canDraft,
			isPostAttached,
			nextSeoPost: post
				? {
						id: post.id,
						title: post.title,
						type: post.type,
						edit_link: post.editUrl,
					}
				: null,
		};
	}, [ canDraft, isPostAttached, seoEnabled, canWriteSeo, gapFirstPost ] );
	const chooseStarterRef = useRef( chooseStarter );
	chooseStarterRef.current = chooseStarter;
	const fillPrompt = useCallback(
		( prompt ) => chooseStarterRef.current( prompt ),
		[]
	);
	const {
		creditStatus,
		updateFrom: updateCreditStatus,
		clear: clearCreditStatus,
	} = useCreditStatus();
	// A send found no usable provider connected in WordPress.
	const [ providerGone, setProviderGone ] = useState( false );
	const {
		activeConvId,
		activeConvRef,
		openCountRef,
		failedSendsRef,
		messages,
		setMessages,
		shownMessages,
		loadedConvId,
		loadErrorId,
		drawerPlan,
		setDrawerPlan,
		planDate,
		openConversation,
		openCreated,
		unload,
		loadMessages,
		refreshCards,
		loadPendingPlan,
		datePlan,
		showReply,
		handlePlanDismiss,
	} = useOpenConversation( ( convId ) => removeConversation( convId ), {
		remember: ! inEditor,
	} );
	const {
		run,
		startStream,
		handleStop,
		streamNote,
		clearStreamNote,
		announcement,
		wantsStream,
		resetForSend,
		noteFinished,
		noteLost,
		recoverLostReply,
	} = useReplyStream( activeConvRef );
	const {
		conversations,
		loadConversations,
		addConversation,
		removeConversation,
		deleteConversation,
		deletingIds,
		deleteErrors,
		needsTitle,
		updateTitle,
	} = useConversations( ( convId ) => {
		if ( activeConvRef.current === convId ) {
			openConversation( null );
			setMessages( [] );
		}
	}, postId );
	// Whether the post's last chat is still being looked for.
	const [ restore, setRestore ] = useState( inEditor ? 'loading' : 'done' );
	const [ isReviewing, setIsReviewing ] = useState( false );
	const { isDirty, blockedReason } = host.useGuard( drawerPlan );
	const picked = host.usePickedPart();
	const isChanging = host.useIsChanging();

	// Whatever waits for review sits beside the chat: a new post or a change to
	// one as the theme draws it, and everything else as the review drawer.
	const drawn = ! inEditor && window.plumeData?.draftView;
	const besidePlan = drawn && isPostDraft( drawerPlan ) ? drawerPlan : null;
	const besideChange =
		drawn && isPostChange( drawerPlan ) ? drawerPlan : null;
	const besideReview =
		! inEditor && ! besidePlan && ! besideChange ? drawerPlan : null;
	// A change to a page is seen there too, while it waits.
	const pageChangeOf = usePageChanges();
	const besidePage =
		inEditor || drawerPlan
			? null
			: waitingChange( shownMessages, pageChangeOf );
	const beside =
		( inEditor ? null : drawerPlan?.id ) ?? besidePage?.card.change ?? null;
	// What the review drawer holds that a new message could replace.
	const [ review, setReview ] = useState( null );
	const draftTabs = useDraftTabs( beside, isPhone );
	const hasTabs = Boolean( beside ) && isPhone;
	// Says which kind of plan stopped being kept, while it was on screen.
	const [ gone, setGone ] = useState( '' );
	const chatRef = useRef( null );
	const focusBoxRef = useRef( false );

	useEffect( () => {
		setGone( '' );
	}, [ activeConvId ] );

	// Or the next plan would open over the post by itself.
	useEffect( () => {
		if ( ! drawerPlan ) {
			setIsReviewing( false );
		}
	}, [ drawerPlan ] );

	// Moving the chat aside for a draft stops a scroll in progress, so the last
	// message is shown again.
	const hasDraftBeside = Boolean( beside );
	useEffect( () => {
		const list = chatRef.current?.querySelector( '.plume-messages' );
		if ( hasDraftBeside && list ) {
			list.scrollTop = list.scrollHeight;
		}
	}, [ hasDraftBeside ] );

	// The draft's buttons or the History panel went with it, so the message box
	// takes the focus once the chat is showing again.
	useEffect( () => {
		if ( ! beside && ! historyOpen && focusBoxRef.current ) {
			focusBoxRef.current = false;
			chatRef.current?.querySelector( '.plume-composer__input' )?.focus();
		}
	}, [ beside, historyOpen ] );

	/**
	 * Take a draft off the screen once it is saved, removed or gone. A newer
	 * version that has arrived meanwhile stays.
	 *
	 * @param {string} planId Plan that is finished with.
	 */
	function closeDraft( planId ) {
		focusBoxRef.current = true;
		// A warning about an earlier version is finished with too.
		setGone( '' );
		setDrawerPlan( ( current ) =>
			current?.id === planId ? null : current
		);
	}

	function showApplied( applied ) {
		setMessages( ( prev ) => [ ...prev, toAppliedPlanMessage( applied ) ] );
		refreshGaps();
	}

	// Beside a post History covers the chat, and a hidden box cannot be focused.
	function focusBox() {
		if ( historyOpen ) {
			focusBoxRef.current = true;
			return;
		}
		chatRef.current?.querySelector( '.plume-composer__input' )?.focus();
	}

	/**
	 * Opens the chat last used about the post, if there is one. Leaves alone
	 * whatever the person has opened meanwhile.
	 */
	async function openPostChat() {
		setRestore( 'loading' );
		const started = openCountRef.current;
		const about = await loadConversations();
		if ( openCountRef.current !== started ) {
			return;
		}
		const last = about && ( about[ 0 ]?.id ?? host.lastChat );
		if ( last ) {
			openConversation( last );
		}
		setRestore( about ? 'done' : 'failed' );
	}

	useEffect( () => {
		if ( inEditor ) {
			openPostChat();
			return;
		}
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

	// Words left for the page on Plume's own screen wait in the box, unsent.
	const { startWords } = host;
	useEffect( () => {
		if ( startWords ) {
			fillBox( startWords.text );
		}
	}, [ startWords?.id ] ); // eslint-disable-line react-hooks/exhaustive-deps

	// The editor was opened from a chat on Plume's own screen, so that one is shown.
	// The box is not focused: on a phone that would open the chat over the page.
	const { startChat } = host;
	useEffect( () => {
		if ( startChat && startChat !== activeConvRef.current ) {
			setRestore( 'done' );
			unload();
			openConversation( startChat );
		}
	}, [ startChat ] ); // eslint-disable-line react-hooks/exhaustive-deps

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

	function selectConversation( convId ) {
		setHistoryOpen( false );
		setRestore( 'done' );
		if ( inEditor ) {
			focusBox();
		}
		if ( convId === activeConvRef.current ) {
			return;
		}
		unload();
		clearBox();
		openConversation( convId );
	}

	// A new chat is created by its first message, so this only goes home.
	function goHome() {
		clearBox();
		setAttachedPost( openPost );
		setRestore( 'done' );
		if ( inEditor ) {
			setHistoryOpen( false );
			focusBox();
		}
		setMessages( failedSendsRef.current.get( null ) ?? [] );
		clearStreamNote();
		openConversation( null );
	}

	/**
	 * Sends a failed message again.
	 *
	 * The server removes the stored question when a turn fails, so the failed
	 * pair is taken off the screen and the message is simply sent again.
	 *
	 * @param {Object} failed Error message carrying `retry: { content, contextPostId, starter, requestId, part }`.
	 */
	function retryMessage( failed ) {
		if ( ! mayReplaceReview() ) {
			return;
		}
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
			failed.retry.starter,
			failed.retry.requestId,
			failed.retry.part
		);
	}

	// A reply can bring a new version, which starts the review again.
	function mayReplaceReview() {
		return (
			! review?.hasWork ||
			// eslint-disable-next-line no-alert
			window.confirm(
				__(
					'If the reply brings a new version, your comments and edits here are lost. Send anyway?',
					'plume'
				)
			)
		);
	}

	// Shows a failed send that was found out later, maybe after a reload of
	// its chat, under the chat's messages.
	function showFailedSend( convId, failed ) {
		const [ asked, error ] = failed;
		failedSendsRef.current.set( convId, failed );
		if ( activeConvRef.current === convId ) {
			setMessages( ( prev ) =>
				prev.includes( asked )
					? [ ...prev, error ]
					: withFailedSend( prev, failed )
			);
		}
	}

	async function sendMessage(
		content,
		contextPostId = null,
		draft = null,
		requestId = newRequestId(),
		pickedPart = picked
	) {
		// A change still being made would drop the next one.
		if ( runningRef.current || isChanging ) {
			return;
		}
		runningRef.current = true;
		setGone( '' );
		setRestore( 'done' );

		let convId = activeConvRef.current;
		const startedAt = openCountRef.current;
		// Track whether an inline conversation was just created so needsTitleUpdate is set correctly.
		let inlineCreated = false;
		// Whether this send's chat is still the one on screen.
		const isOpen = () =>
			convId
				? activeConvRef.current === convId
				: openCountRef.current === startedAt;

		// Whether the message itself has gone out.
		let sent = false;
		// Resolved now so a retry uses the post that was attached when the
		// message was first sent, even if the attachment changed since.
		const resolvedContextPostId = contextPostId ?? attachedPost?.id ?? null;
		// Only the post beside the chat has a part to pick.
		const part =
			inEditor && resolvedContextPostId === postId ? pickedPart : null;
		const asked = toUserMessage( content, part?.words );
		failedSendsRef.current.delete( convId );
		clearBox();
		setMessages( ( prev ) => [ ...prev, asked ] );
		setRunning( { convId, opened: startedAt } );
		resetForSend();
		setProviderGone( false );
		const retry = {
			content,
			contextPostId: resolvedContextPostId,
			starter: draft,
			requestId,
			part,
		};

		// For a send whose outcome is not known: wait for the stored reply.
		const awaitReply = () => {
			if ( isOpen() ) {
				noteLost( convId );
			}
			recoverLostReply( {
				convId,
				requestId,
				onReply: ( reply ) => finishTurn( reply, convId ),
				// The stored row carries no plan, so ask for one that waits for review.
				onReplyShown: () => loadPendingPlan( convId, draft?.date ),
				onNotReceived: () =>
					showFailedSend( convId, [
						asked,
						toErrorMessage( NOT_RECEIVED, { retry } ),
					] ),
			} );
		};

		try {
			if ( ! convId ) {
				// A chat begun beside a post is that post's from the start.
				const about = inEditor ? ( resolvedContextPostId ?? 0 ) : 0;
				const conv = await apiFetch( {
					path: '/plume/v1/conversations',
					method: 'POST',
					data: {
						title: content.slice( 0, 60 ),
						...( about && { post_id: about } ),
					},
				} );
				addConversation( about ? { ...conv, post_id: about } : conv );
				const stillHere = openCountRef.current === startedAt;
				convId = conv.id; // capture new ID — do NOT use activeConvId (stale closure)
				inlineCreated = true;
				setRunning( { convId, opened: startedAt } );
				if ( stillHere ) {
					openCreated( conv.id );
				}
			}

			// Asked before the reply, and acted on once it is in.
			const needsTitleUpdate = needsTitle( convId, inlineCreated );

			const stream = wantsStream();
			sent = true;
			const outcome = await sendChatMessage( {
				path: `/plume/v1/conversations/${ convId }/messages`,
				data: {
					content,
					provider,
					model,
					context_post_id:
						resolvedContextPostId ?? attachedPost?.id ?? 0,
					surface: host.surface,
					...( inEditor && { open_post_id: postId } ),
					request_id: requestId,
					...( draft && { starter: draft.name } ),
					...( draft?.date && { schedule_at: draft.date } ),
					...( part && { quote: part.words } ),
				},
				stream,
				startStream,
				retryCodes: REGISTRATION_RETRY_CODES,
			} );
			if ( outcome.status === 'lost' ) {
				awaitReply();
				return;
			}
			if ( outcome.status !== 'done' ) {
				return;
			}
			const res = outcome.body;
			datePlan( res.pending_plan, draft?.date );
			// Asked for by this answer alone: a reply read back or shown
			// again never changes the post a second time.
			const inPost =
				res.edit_card?.post &&
				'stopped' !== res.status &&
				host.changePost;
			if ( inPost ) {
				res.edit_card = { ...res.edit_card, run: requestId };
			}
			finishTurn( res, convId );
			if ( inPost ) {
				host.changePost( {
					onCost: noteChangeCost,
					postId: res.edit_card.id,
					request: content,
					blockId: part?.id ?? null,
					// The exchanges before this one, as this render has them.
					history: lastExchanges( messages ),
					tag: requestId,
				} );
			}
			if ( stream && isOpen() ) {
				noteFinished( res.status === 'stopped', convId );
			}
			if ( needsTitleUpdate ) {
				updateTitle( convId, content );
			}
		} catch ( err ) {
			if ( sent && UNKNOWN_OUTCOME_CODES.has( err?.code ) ) {
				awaitReply();
				return;
			}
			if (
				connection.usesConnected &&
				'ai_client_unavailable' === err?.code &&
				isOpen()
			) {
				// Nothing was stored: the question goes back in the box, and
				// the notice above it says what to do.
				setProviderGone( true );
				setMessages( ( prev ) => prev.filter( ( m ) => m !== asked ) );
				fillBox( content );
				setStarter( draft );
				return;
			}
			// A limit at the person's own provider is not Plume credits.
			const outOfPlumeCredits =
				! connection.usesConnected && isOutOfCreditsError( err );
			if ( outOfPlumeCredits ) {
				// The out-of-credits notice replaces the quieter hint.
				clearCreditStatus();
				setCredits( ( now ) => now && { ...now, left: 0 } );
			}
			const errorText = getErrorMessage(
				err,
				__( 'Something went wrong. Please try again.', 'plume' )
			);
			// A fatal error on the site can leave the question stored, so it goes
			// out again as a new message. The first run has ended by then.
			const again =
				'internal_server_error' === err?.code
					? { ...retry, requestId: undefined }
					: retry;
			const error = toErrorMessage( errorText, {
				// Rendered as the credits notice (with the ways forward)
				// instead of a bare red error line.
				outOfCredits: outOfPlumeCredits,
				retry: NOT_RETRYABLE_CODES.has( err?.code ) ? null : again,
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

	/**
	 * Count what a change to the open post cost, which its own request says.
	 *
	 * @param {{credits: number, credit_status?: ?Object}} cost From changePost().
	 */
	function noteChangeCost( cost ) {
		updateCreditStatus( cost );
		if ( cost.credits > 0 ) {
			setCredits(
				( now ) =>
					now && {
						...now,
						left: Math.max( 0, now.left - cost.credits ),
					}
			);
		}
	}

	/**
	 * Show a finished turn. The only place a reply body becomes a message, for
	 * the JSON reply and the streamed `done` alike.
	 *
	 * @param {Object} body   Reply body (the JSON response, or `done` without its stream fields).
	 * @param {number} convId Conversation the reply answers.
	 */
	function finishTurn( body, convId ) {
		host.noteReply( body );
		updateCreditStatus( body );
		const spent = Number( body.credits ) || 0;
		if ( spent > 0 ) {
			setCredits(
				( now ) =>
					now && { ...now, left: Math.max( 0, now.left - spent ) }
			);
		}
		showReply( body, convId );
		// A saved change can change which post lacks SEO details.
		if (
			body.post_actions?.some(
				( item ) => CHAT_ACTIONS.POST_READ !== item.action
			)
		) {
			refreshGaps();
		}
	}

	/**
	 * A revision asked for in the review opened beside a post. The card takes
	 * the new plan at once, so it never holds the one the review dismisses.
	 *
	 * @param {Object} body Reply body.
	 */
	function handleRevisionReply( body ) {
		const next = body.pending_plan;
		if ( next ) {
			setDrawerPlan( ( current ) =>
				current &&
				( next.plan_type ?? 'create' ) ===
					( current.plan_type ?? 'create' )
					? next
					: current
			);
		}
		host.noteReply( body );
		updateCreditStatus( body );
	}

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

	useReadOnReturn(
		!! besidePage && ! besidePage.card.elementor,
		pageChangeOf,
		refreshCards,
		activeConvId
	);
	const outOfCredits = !! credits && credits.left <= 0;
	// Not for a zero balance: the figure is cached, so the service decides.
	const cannotSend =
		busyElsewhere ||
		isChanging ||
		Boolean( review?.isRevising ) ||
		restore === 'loading' ||
		Boolean( connection.problem );

	const composerProps = {
		// The pill's starter goes with what is typed, never with a resend.
		// False keeps the words in the box.
		onSend: ( text ) => {
			if ( ! mayReplaceReview() ) {
				return false;
			}
			sendMessage( text, null, starter );
		},
		draftsPost: Boolean( starter ),
		onRemoveDraft: () => setStarter( null ),
		// Only Plume credits have a price to state.
		draftCredits: connection.usesPlume ? Number( draftCredits ) : null,
		isLoading,
		disabled: cannotSend,
		picked: shownPost?.id === postId ? picked : null,
		attachedPost: shownPost,
		onAttach: handleAttach,
		onDetach: () => setAttachedPost( null ),
		forcePickerOpen,
		onPickerClose: handlePickerClose,
		fill,
		hasNoPosts,
		// In the editor the design is the open page's, which the editor holds.
		designControl: inEditor
			? host.designControl
			: pageDesign && (
					<DesignButton
						name={ pageDesign.name }
						swatch={ pageDesign.swatch }
						onClick={ () => setDesignerOpen( true ) }
					/>
				),
	};
	// The newest reply in plain words, for where only the message box shows.
	const reply = host.peek
		? shownMessages.findLast(
				( message ) => 'assistant' === message.role && message.content
			)?.content
		: '';
	const lastReply = reply ? toPlainText( marked.parse( reply ) ).trim() : '';

	const notices = (
		<>
			{ busyNote }
			<ServiceNotices
				connection={ connection }
				providerGone={ providerGone }
				// A failed send already shows the notice in the thread.
				outOfCredits={
					outOfCredits && ! messages.some( ( m ) => m.outOfCredits )
				}
				creditStatus={ creditStatus }
			/>
			{ gone && (
				<Notice status="warning" onRemove={ () => setGone( '' ) }>
					{ 'newer' === gone &&
						__(
							'This was changed in the meantime. Check the new version.',
							'plume'
						) }
					{ 'update' === gone &&
						__( 'This change is no longer available.', 'plume' ) }
					{ 'create' === gone &&
						__( 'This draft is no longer available.', 'plume' ) }
				</Notice>
			) }
		</>
	);
	const voiceText = voiceLine( voice );

	const header = (
		<ChatHeader
			credits={ credits }
			isPaid={ isPaid }
			usageUrl={ links.usage }
			isCompact={ isNarrow }
			historyButtonRef={ historyButtonRef }
			historyIsOpen={ inEditor ? historyOpen : undefined }
			onShowHistory={ () => {
				// Beside a post the button also closes the list, and what was
				// said on Plume's own screen meanwhile is read again.
				if ( inEditor && ! historyOpen ) {
					loadConversations();
				}
				setHistoryOpen( ! ( inEditor && historyOpen ) );
			} }
			onNewChat={ goHome }
			onClose={ host.onClose }
		/>
	);

	const thread = (
		// Beside a post there is no room for an Elementor page, so its card
		// links to Plume's screen.
		<PageChangeContext.Provider
			value={
				inEditor ? null : { of: pageChangeOf, beside: besidePage?.card }
			}
		>
			<PageDesignContext.Provider value={ designUsed }>
				<MessageList
					messages={ shownMessages }
					chatId={ activeConvId }
					isLoading={ isLoading }
					stepLabel={ isRunning ? stepLabel : null }
					streamingText={ isRunning ? run.text : '' }
					steps={ isRunning ? run.steps : [] }
					announcement={ announcement }
					streamNote={ note }
					onRetry={ retryMessage }
					retryDisabled={ busyElsewhere }
					onPlanDismiss={ handlePlanDismiss }
					followUp={ followUp }
					onPrompt={ fillPrompt }
					onPostChanged={ refreshGaps }
				/>
			</PageDesignContext.Provider>
		</PageChangeContext.Provider>
	);
	// What stands where the messages do, beside a post.
	let postThread = thread;
	if ( restore === 'loading' ) {
		postThread = (
			<div className="plume-chat__restoring">
				<Spinner />
				<span className="screen-reader-text" role="status">
					{ __( 'Loading your earlier chat…', 'plume' ) }
				</span>
			</div>
		);
	} else if ( restore === 'failed' ) {
		postThread = (
			<div className="plume-chat__restoring" role="alert">
				<p>
					{ isPage
						? __(
								'Couldn’t load your earlier chat for this page.',
								'plume'
							)
						: __(
								'Couldn’t load your earlier chat for this post.',
								'plume'
							) }
				</p>
				<Button variant="secondary" onClick={ openPostChat }>
					{ __( 'Try again', 'plume' ) }
				</Button>
			</div>
		);
	} else if ( showLaunch ) {
		postThread = (
			<div className="plume-chat__empty">
				<div className="plume-chat__chips">
					{ ( isPage ? PAGE_PROMPTS : POST_PROMPTS ).map(
						( text ) => (
							<Button
								key={ text }
								className="plume-home-chip"
								onClick={ () => chooseStarter( { text } ) }
							>
								{ text }
							</Button>
						)
					) }
				</div>
			</div>
		);
	}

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
	} else if ( showLaunch && ! inEditor ) {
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
				{ voiceText && ! inEditor && (
					<p className="plume-chat__voice">{ voiceText }</p>
				) }
				{ inEditor ? postThread : thread }
				<div className="plume-chat__notices">
					{ host.peek && lastReply && (
						<button
							type="button"
							className="plume-chat__peek"
							onClick={ host.peek }
						>
							{ lastReply }
						</button>
					) }
					{ notices }
					{ inEditor && (
						<PlanReadyCard
							plan={
								drawerPlan?.id === host.takenPlan
									? null
									: drawerPlan
							}
							isReviewing={ isReviewing }
							isBusy={ isLoading }
							blockedReason={ blockedReason }
							onReview={ () => setIsReviewing( true ) }
							onLeave={ focusBox }
						/>
					) }
					{ inEditor && isDirty && (
						<p className="plume-composer-note">
							{ isPage
								? __(
										'Plume reads the last saved version of this page.',
										'plume'
									)
								: __(
										'Plume reads the last saved version of this post.',
										'plume'
									) }
						</p>
					) }
					{ host.aboveComposer && (
						<div className="plume-chat__above">
							{ host.aboveComposer }
						</div>
					) }
				</div>
				<Composer
					{ ...composerProps }
					// Beside a post the editor moves the focus, not the box.
					{ ...( inEditor && {
						focusOnMount: false,
						placeholder: isPage
							? __(
									'Ask about this page, or say what to change…',
									'plume'
								)
							: __(
									'Ask about this post, or say what to change…',
									'plume'
								),
					} ) }
					isRunning={ isRunning }
					onStop={ handleStop }
				/>
			</div>
		);
	}

	/**
	 * A pane saved its plan. The person may have opened another chat meanwhile.
	 *
	 * @param {string} planId  Plan the pane held.
	 * @param {Object} applied What toAppliedPlanMessage() takes.
	 */
	function paneSaved( planId, applied ) {
		if ( activeConvRef.current === activeConvId ) {
			closeDraft( planId );
			showApplied( applied );
		}
	}

	/**
	 * The server no longer keeps what a pane holds. Another app may have put a
	 * newer version in its place, so that is opened instead.
	 *
	 * @param {Object} plan Plan the pane held.
	 */
	async function paneGone( plan ) {
		closeDraft( plan.id );
		setGone( plan.plan_type ?? 'create' );
		if ( await loadPendingPlan( activeConvId, '', plan.id ) ) {
			setGone( 'newer' );
			// A message sent meanwhile is not on the server's list yet.
			if ( ! runningRef.current ) {
				loadMessages( activeConvId );
			}
		}
	}

	const reviewDrawer = drawerPlan && ( besideReview || isReviewing ) && (
		<ReviewDrawer
			// A different plan, from a new reply or another conversation,
			// must start from its own draft, not the one on screen.
			// Beside a post a revision must not restart the open review.
			key={ inEditor ? 'post' : drawerPlan.id }
			{ ...( inEditor
				? {
						isModal: true,
						execute: host.execute,
						surface: host.surface,
						onReply: handleRevisionReply,
						onHide: () => setIsReviewing( false ),
					}
				: { isBusy: isLoading, onWork: setReview } ) }
			plan={ drawerPlan }
			startDate={
				planDate?.planId === drawerPlan.id ? planDate.date : ''
			}
			convId={ activeConvId }
			selectedProvider={ provider }
			selectedModel={ model }
			onApply={ ( applied ) => {
				focusBoxRef.current = ! inEditor;
				setDrawerPlan( null );
				// The open post reloads instead, so there is nothing to link to.
				if ( ! host.isOpenPost( applied.postId ) ) {
					showApplied( applied );
				}
			} }
			onClose={ () => {
				focusBoxRef.current = ! inEditor;
				setDrawerPlan( null );
			} }
			onMessagesRefresh={ () => loadMessages( activeConvId ) }
		/>
	);

	// On a phone the chat and what waits beside it are tab panels, and one is
	// hidden.
	const panel = ( name, className ) =>
		hasTabs
			? {
					className:
						draftTabs.tab === name
							? className
							: `${ className } is-hidden`,
					id: TAB_IDS[ name ].panel,
					role: 'tabpanel',
					'aria-labelledby': TAB_IDS[ name ].tab,
				}
			: { className };

	let tabLabel;
	if ( besidePage?.card.elementor ) {
		tabLabel = __( 'Page', 'plume' );
	} else if ( besidePage || 'update' === drawerPlan?.plan_type ) {
		tabLabel = __( 'Changes', 'plume' );
	}

	const History = inEditor ? HistoryPanel : HistoryModal;
	const PagePane = besidePage?.card.elementor
		? ElementorPane
		: PageChangePane;

	return (
		<Screen
			layout={ inEditor ? 'panel' : 'app' }
			className="plume-chat-screen"
			header={ header }
		>
			<div
				ref={ chatRef }
				className={
					beside ? 'plume-chat plume-chat--draft' : 'plume-chat'
				}
			>
				{ hasTabs && (
					<DraftTabs
						tab={ draftTabs.tab }
						unseen={ draftTabs.unseen }
						onSelect={ draftTabs.select }
						label={ tabLabel }
					/>
				) }
				{ /* Always here, so a draft never rebuilds the chat beside it. */ }
				<div
					{ ...panel( 'chat', 'plume-chat__main' ) }
					hidden={ inEditor && historyOpen }
				>
					{ view }
				</div>
				{ beside && (
					<div { ...panel( 'draft', 'plume-chat__draft' ) }>
						{ besidePlan && (
							<DraftPane
								key={ activeConvId }
								plan={ besidePlan }
								isBusy={ isLoading }
								isPhone={ isPhone }
								onSaved={ ( applied ) =>
									paneSaved( besidePlan.id, applied )
								}
								onDiscarded={ () =>
									closeDraft( besidePlan.id )
								}
								onGone={ () => paneGone( besidePlan ) }
							/>
						) }
						{ besideChange && (
							<ChangePane
								key={ activeConvId }
								plan={ besideChange }
								isBusy={ isLoading }
								isPhone={ isPhone }
								onApplied={ ( applied ) =>
									paneSaved( besideChange.id, applied )
								}
								onDiscarded={ () =>
									closeDraft( besideChange.id )
								}
								onGone={ () => paneGone( besideChange ) }
							/>
						) }
						{ besideReview && reviewDrawer }
						{ besidePage && (
							<PagePane
								key={ beside }
								page={ besidePage }
								isBusy={ isLoading }
								isPhone={ isPhone }
								onDone={ () => {
									focusBoxRef.current = true;
									refreshGaps();
								} }
							/>
						) }
					</div>
				) }

				{ historyOpen && (
					<History
						openPostId={ inEditor ? postId : undefined }
						conversations={ conversations }
						activeId={ activeConvId }
						onSelect={ selectConversation }
						onDelete={ deleteConversation }
						deletingIds={ deletingIds }
						deleteErrors={ deleteErrors }
						onClose={ () => setHistoryOpen( false ) }
					/>
				) }

				{ designerOpen && (
					<DesignerModal
						selected={ pageDesign?.current }
						onUsed={ designUsed }
						onChanged={ designUsed }
						onClose={ () => setDesignerOpen( false ) }
					/>
				) }

				{ inEditor && reviewDrawer }
			</div>
		</Screen>
	);
}
