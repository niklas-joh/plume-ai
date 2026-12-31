import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Loader2 } from 'lucide-react';
import MessageBubble from './MessageBubble';
import StreamingBubble from './StreamingBubble';
import StepList from './StepList';
import scrollToEnd from '../../../shared/scrollToEnd';

/** Pixels from the bottom edge within which the view is considered "at bottom". */
const BOTTOM_TOLERANCE_PX = 40;

// A turn can take up to a minute (several tool steps, each a provider call),
// so the waiting text changes as the wait grows. Times are from the start of
// the wait, in milliseconds. Purely time-based: used while no streamed run has
// reported its steps (the JSON path, and a stream before `run.open`).
const WAITING_STAGES = [
	{ after: 0, text: __( 'Thinking…', 'plume' ) },
	{ after: 8000, text: __( 'Still working on it…', 'plume' ) },
	{
		after: 25000,
		text: __(
			'Longer answers and post edits can take up to a minute.',
			'plume'
		),
	},
];

/**
 * A stable React key for a message: the stored row id, else the key its
 * builder gave it in the browser (see turnResult.js), else its position.
 *
 * @param {Object} msg Message.
 * @param {number} i   Position in the list.
 * @return {string} Key.
 */
function messageKey( msg, i ) {
	const id = Number( msg.id );
	if ( id > 0 ) {
		return `row-${ id }`;
	}
	return msg.localKey ?? `at-${ i }`;
}

/**
 * Text describing the current stage of a wait, updated as time passes.
 *
 * @param {boolean} isWaiting Whether a reply is on its way.
 * @return {string} The current stage's text, or an empty string when not waiting.
 */
function useWaitingText( isWaiting ) {
	const [ stage, setStage ] = useState( 0 );

	useEffect( () => {
		setStage( 0 );
		if ( ! isWaiting ) {
			return;
		}
		const timers = WAITING_STAGES.slice( 1 ).map( ( { after }, i ) =>
			setTimeout( () => setStage( i + 1 ), after )
		);
		return () => timers.forEach( clearTimeout );
	}, [ isWaiting ] );

	return isWaiting ? WAITING_STAGES[ stage ].text : '';
}

/**
 * Which reply shows the line about changing a detail everywhere: the newest one
 * whose change swapped an address, phone number or email, and none while a page
 * card, which has a line of its own, is in the chat.
 *
 * @param {Array} messages Messages in the chat.
 * @return {{index: number, url: string}} Position and link, or -1 and ''.
 */
function contactHintFor( messages ) {
	const none = { index: -1, url: '' };
	if ( messages.some( ( msg ) => msg.page_card ) ) {
		return none;
	}
	for ( let index = messages.length - 1; index >= 0; index-- ) {
		const msg = messages[ index ];
		const url =
			msg.edit_card?.pro_hint ||
			msg.post_actions?.find( ( action ) => action.pro_hint )?.pro_hint;
		if ( url && ! msg.isError && ! msg.unfinished ) {
			return { index, url };
		}
	}
	return none;
}

/**
 * Scrollable list of message bubbles with a waiting indicator.
 *
 * Auto-scrolls the list (and nothing around it) to the bottom whenever
 * `messages` or `isLoading` changes. Streamed text only scrolls the list
 * when the reader is already at the bottom, so scrolling up to read stays put.
 *
 * While a reply is on its way, the indicator says what is happening and
 * reassures the user as the wait grows. The text lives in one status region
 * that is always mounted (empty when idle): screen readers announce changes
 * to an existing live region, but often miss one inserted with its text.
 * A streamed run puts its step labels there instead of the timed text, and
 * `announcement` (for example "Reply ready") once it ends.
 *
 * A streamed run also lists its steps as they happen, above the waiting text.
 * The list sits beside the status region, never inside it, so each step is
 * announced once, from the region.
 *
 * @param {Object}  props
 * @param {Array}   props.messages   Array of message objects passed to MessageBubble.
 * @param {boolean} props.isLoading  When true, shows the waiting indicator at the bottom.
 * @param {?string} [props.stepLabel] Label of the running step once a stream has opened; null keeps the timed waiting text.
 * @param {string}  [props.streamingText] Reply text streamed so far, shown in a busy bubble.
 * @param {Array}   [props.steps]     Steps of the running turn (`useStreamingRun` `run.steps`).
 * @param {?string} [props.announcement] Said once in the status region when not waiting (a streamed run ended).
 * @param {?{kind: string, text: string}} [props.streamNote] Note shown under the conversation (`stopped` or `lost`).
 * @param {Function} [props.onRetry] Called with a failed message to send it again; offered on the newest message only.
 * @param {boolean} [props.retryDisabled] Disables that offer while another reply is on its way.
 * @param {Function} [props.onPlanDismiss] Called with the plan id when the user dismisses a plan card.
 * @param {Function} [props.onCost] Counts what a page card used after the reply.
 * @param {Object}   [props.followUp] Context for the newest reply's follow-ups (see followUpsForReply()).
 * @param {Function} [props.onPrompt] Fills the message box from a next step.
 * @param {Function} [props.onPostChanged] Called when an approval card saved a change.
 * @param {number}  [props.chatId]    The chat, for a card that links to it from the editor.
 * @return {ReactElement}
 */
export default function MessageList( {
	messages,
	isLoading,
	stepLabel = null,
	streamingText = '',
	steps = [],
	announcement = null,
	streamNote = null,
	onRetry,
	retryDisabled = false,
	onPlanDismiss,
	onCost,
	followUp,
	onPrompt,
	onPostChanged,
	chatId,
} ) {
	const listRef = useRef( null );
	const atBottomRef = useRef( true );
	const isStreamOpen = stepLabel !== null;
	const waitingText = useWaitingText( isLoading && ! isStreamOpen );
	const hasDraft = streamingText !== '';
	const liveSteps = isLoading ? steps : [];
	const hasSteps = liveSteps.length > 0;
	const stepRunning = liveSteps.some( ( s ) => s.status === 'running' );

	let statusText = waitingText;
	if ( isLoading && isStreamOpen ) {
		statusText = stepLabel || ( hasDraft ? '' : WAITING_STAGES[ 0 ].text );
	} else if ( ! isLoading && announcement ) {
		statusText = announcement;
	}

	const contactHint = contactHintFor( messages );

	useEffect( () => {
		scrollToEnd( listRef.current );
	}, [ messages, isLoading, streamNote ] );

	// The next post's step arrives after the reply, once the site has been
	// counted again, so bring it into view unless the reader has scrolled away.
	const nextPostId = followUp?.nextSeoPost?.id;
	useEffect( () => {
		if ( nextPostId && atBottomRef.current ) {
			scrollToEnd( listRef.current );
		}
	}, [ nextPostId ] );

	// Instant, not smooth: a smooth scroll per update lags behind the text and
	// would read as "not at the bottom" halfway through.
	useEffect( () => {
		const el = listRef.current;
		if (
			el &&
			( hasDraft || liveSteps.length > 0 ) &&
			atBottomRef.current
		) {
			el.scrollTop = el.scrollHeight;
		}
	}, [ streamingText, hasDraft, liveSteps.length ] );

	function trackBottom() {
		const el = listRef.current;
		if ( el ) {
			atBottomRef.current =
				el.scrollHeight - el.scrollTop - el.clientHeight <
				BOTTOM_TOLERANCE_PX;
		}
	}

	return (
		<div
			className="plume-messages"
			ref={ listRef }
			onScroll={ trackBottom }
		>
			{ messages.map( ( msg, i ) => {
				// Only the newest failure can be retried: retrying an older one
				// would answer a question out of order.
				const isNewest = ! isLoading && i === messages.length - 1;
				const canRetry =
					!! onRetry && !! msg.retry && i === messages.length - 1;
				return (
					<MessageBubble
						key={ messageKey( msg, i ) }
						message={ msg }
						// Only the bubble offering Retry needs it, so the rest stay memoised.
						isLoading={ canRetry && ( isLoading || retryDisabled ) }
						onPlanDismiss={ onPlanDismiss }
						onCost={ onCost }
						onRetry={ canRetry ? () => onRetry( msg ) : undefined }
						isNewest={ isNewest }
						followUp={ isNewest ? followUp : undefined }
						onPrompt={ onPrompt }
						onPostChanged={ onPostChanged }
						chatId={ chatId }
						contactHint={
							i === contactHint.index ? contactHint.url : ''
						}
					/>
				);
			} ) }
			{ hasSteps && (
				<div className="plume-bubble plume-bubble--ai">
					<StepList live steps={ liveSteps } />
				</div>
			) }
			{ hasDraft && <StreamingBubble text={ streamingText } /> }
			{ streamNote && (
				<p
					className={ `plume-stream-note plume-stream-note--${ streamNote.kind }` }
				>
					{ streamNote.text }
				</p>
			) }
			<div
				className={ `plume-bubble plume-bubble--ai plume-waiting${
					isLoading ? '' : ' is-idle'
				}` }
			>
				{ /* A running step shows its own spinner; between steps this one shows the model is still working. */ }
				{ isLoading && ! hasDraft && ! stepRunning && (
					<div className="plume-bubble__content">
						<Loader2
							size={ 14 }
							strokeWidth={ 1.5 }
							className="plume-spinner"
							aria-hidden="true"
						/>
					</div>
				) }
				<span
					// The step list shows the same words, so they are only read out here.
					className={ `plume-waiting__text${
						hasSteps ? ' screen-reader-text' : ''
					}` }
					role="status"
					aria-live="polite"
				>
					{ statusText }
				</span>
			</div>
		</div>
	);
}
