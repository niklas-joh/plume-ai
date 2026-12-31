import {
	useState,
	useEffect,
	useRef,
	useMemo,
	useCallback,
} from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { noteOpenChat, writeChatToUrl } from './chatAddress';
import { toAssistantMessage } from './turnResult';
import {
	isMissingChat,
	opensInReviewDrawer,
	withFailedSend,
	withRestoredPlan,
} from './chatMessages';

/**
 * The conversation on screen: which one is open, its messages and the plan that
 * waits for review in it.
 *
 * @param {Function} onMissing Called with the ID of a chat that could not be read
 *                             because it is gone or not the person's own.
 * @param {Object}   [options]
 * @param {boolean}  [options.remember] Keep the open chat in the address.
 * @return {Object} The open conversation's state and the ways to change it.
 */
export default function useOpenConversation(
	onMissing,
	{ remember = true } = {}
) {
	const [ activeConvId, setActiveConvId ] = useState( null );
	const [ messages, setMessages ] = useState( [] );
	// The open conversation, for code that resumes after a wait: a reply must
	// never be added to another chat than the one it answers.
	const activeConvRef = useRef( null );
	// Counts openings, so a send that started a new chat knows whether the
	// person has since gone elsewhere.
	const openCountRef = useRef( 0 );
	// Which conversation's messages are on screen, and which one failed to load.
	const [ loadedConvId, setLoadedConvId ] = useState( null );
	const [ loadErrorId, setLoadErrorId ] = useState( null );
	// The date a link gave the draft its starter produced, `{ planId, date }`.
	const [ planDate, setPlanDate ] = useState( null );
	const [ drawerPlan, setDrawerPlan ] = useState( null );
	// A pending plan of SEO details restored from the server after a reload;
	// plans for a post, new or changed, go to the review drawer instead.
	const [ restoredPlan, setRestoredPlan ] = useState( null );
	// Read by `showReply`, which a send may call long after the render it came from.
	const restoredRef = useRef( null );
	restoredRef.current = restoredPlan;
	const skipLoadRef = useRef( false );
	// Failed sends, as the question and error bubbles, by conversation ID (null
	// when the chat could not be created). The server removes a failed question,
	// so this is all that can show it when the chat is opened again.
	const failedSendsRef = useRef( new Map() );

	function openConversation( convId ) {
		activeConvRef.current = convId;
		openCountRef.current++;
		setActiveConvId( convId );
		noteOpenChat( convId );
		if ( remember ) {
			writeChatToUrl( convId );
		}
	}

	/**
	 * Opens a chat this screen has just created, which has nothing to read back.
	 *
	 * @param {number} convId Conversation ID.
	 */
	function openCreated( convId ) {
		skipLoadRef.current = true;
		setLoadedConvId( convId );
		openConversation( convId );
	}

	/**
	 * Leaves the messages on screen behind before another chat is opened.
	 */
	function unload() {
		// The previous chat's messages must not stay under this one's name.
		setMessages( [] );
		// Not read yet, so the home must not stand in for it while it loads.
		setLoadedConvId( null );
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
	}, [ activeConvId ] ); // eslint-disable-line react-hooks/exhaustive-deps

	// Keep the date a link asked for with the new post drafted for it.
	function datePlan( plan, date ) {
		if ( date && 'create' === plan?.plan_type ) {
			setPlanDate( { planId: plan.id, date } );
		}
	}

	// Re-opens what the server still holds for review, so a reload or another
	// device finds it again. A reply that arrives for a chat no longer open is
	// ignored; it is read again when the person returns. Answers with the plan it
	// opened, never the one the caller says is gone.
	async function loadPendingPlan( convId, date = '', goneId = null ) {
		try {
			const res = await apiFetch( {
				path: `/plume/v1/conversations/${ convId }/pending-plan`,
			} );
			const plan = res?.pending_plan ?? null;
			if (
				! plan ||
				plan.id === goneId ||
				activeConvRef.current !== convId
			) {
				return;
			}
			datePlan( plan, date );
			if ( opensInReviewDrawer( plan ) ) {
				setDrawerPlan( plan );
			} else {
				setRestoredPlan( plan );
			}
			return plan;
		} catch {
			// Nothing to restore.
		}
	}

	async function loadMessages( convId ) {
		setLoadErrorId( null );
		try {
			const data = await apiFetch( {
				path: `/plume/v1/conversations/${ convId }/messages`,
			} );
			if ( activeConvRef.current === convId ) {
				setMessages(
					withFailedSend( data, failedSendsRef.current.get( convId ) )
				);
				setLoadedConvId( convId );
			}
		} catch ( e ) {
			if ( activeConvRef.current !== convId ) {
				return;
			}
			if ( isMissingChat( e ) ) {
				onMissing( convId );
			} else {
				setLoadErrorId( convId );
			}
		}
	}

	/**
	 * Reads some of the open chat's cards again, for what may have been done with
	 * them in another tab. A read that fails changes nothing.
	 *
	 * @param {number}   convId  Conversation ID.
	 * @param {Function} isStale Whether a reply's `edit_card` may have changed.
	 */
	async function refreshCards( convId, isStale ) {
		try {
			const data = await apiFetch( {
				path: `/plume/v1/conversations/${ convId }/messages`,
			} );
			// Message IDs are one series for all chats, so another chat on screen
			// by now is left as it is.
			const read = new Map(
				data.map( ( m ) => [ Number( m.id ), m.edit_card ] )
			);
			setMessages( ( prev ) =>
				prev.map( ( m ) => {
					const card = read.get( Number( m.id ) );
					return card && m.edit_card && isStale( m.edit_card )
						? { ...m, edit_card: card }
						: m;
				} )
			);
		} catch {
			// What is on screen stays.
		}
	}

	/**
	 * Adds a finished reply to the chat it answers, if that chat is on screen.
	 *
	 * @param {Object} body   Reply body (the JSON response, or `done` without its stream fields).
	 * @param {number} convId Conversation the reply answers.
	 */
	function showReply( body, convId ) {
		if ( activeConvRef.current !== convId ) {
			return;
		}
		const message = toAssistantMessage( body );
		// A restored plan stays with the reply it is shown under: moved to the
		// new one, it would be on screen twice.
		const waiting = restoredRef.current;
		restoredRef.current = null;
		setRestoredPlan( null );
		setMessages( ( prev ) => {
			const shown = withRestoredPlan( prev, waiting );
			// Already read back from the server: the fuller message takes its place.
			const at = message.id
				? shown.findIndex( ( m ) => Number( m.id ) === message.id )
				: -1;
			return at < 0
				? [ ...shown, message ]
				: shown.map( ( m, i ) =>
						i === at
							? {
									...message,
									pending_plan:
										message.pending_plan ?? m.pending_plan,
								}
							: m
					);
		} );
		if ( opensInReviewDrawer( body.pending_plan ) ) {
			setDrawerPlan( body.pending_plan );
		}
	}

	// Stable, with the list below, so finished bubbles skip streaming updates.
	// Forget a restored plan once dismissed, or the next reply would keep it.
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

	return {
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
	};
}
