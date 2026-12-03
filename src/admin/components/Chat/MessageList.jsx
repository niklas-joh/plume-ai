import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Loader2 } from 'lucide-react';
import MessageBubble from './MessageBubble';
import StreamingBubble from './StreamingBubble';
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
 * @param {Object}  props
 * @param {Array}   props.messages   Array of message objects passed to MessageBubble.
 * @param {boolean} props.isLoading  When true, shows the waiting indicator at the bottom.
 * @param {?string} [props.stepLabel] Label of the running step once a stream has opened; null keeps the timed waiting text.
 * @param {string}  [props.streamingText] Reply text streamed so far, shown in a busy bubble.
 * @param {?string} [props.announcement] Said once in the status region when not waiting (a streamed run ended).
 * @param {?{kind: string, text: string}} [props.streamNote] Note shown under the conversation (`stopped` or `lost`).
 * @param {Function} [props.onRetry] Called with a failed message to send it again; offered on the newest message only.
 * @param {Function} [props.onPlanDismiss] Called with the plan id when the user dismisses a plan card.
 * @return {ReactElement}
 */
export default function MessageList( {
	messages,
	isLoading,
	stepLabel = null,
	streamingText = '',
	announcement = null,
	streamNote = null,
	onRetry,
	onPlanDismiss,
} ) {
	const listRef = useRef( null );
	const atBottomRef = useRef( true );
	const isStreamOpen = stepLabel !== null;
	const waitingText = useWaitingText( isLoading && ! isStreamOpen );
	const hasDraft = streamingText !== '';

	let statusText = waitingText;
	if ( isLoading && isStreamOpen ) {
		statusText = stepLabel || ( hasDraft ? '' : WAITING_STAGES[ 0 ].text );
	} else if ( ! isLoading && announcement ) {
		statusText = announcement;
	}

	useEffect( () => {
		scrollToEnd( listRef.current );
	}, [ messages, isLoading, streamNote ] );

	// Instant, not smooth: a smooth scroll per update lags behind the text and
	// would read as "not at the bottom" halfway through.
	useEffect( () => {
		const el = listRef.current;
		if ( el && hasDraft && atBottomRef.current ) {
			el.scrollTop = el.scrollHeight;
		}
	}, [ streamingText, hasDraft ] );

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
			{ messages.map( ( msg, i ) => (
				<MessageBubble
					key={ i }
					message={ msg }
					isLoading={ isLoading }
					onPlanDismiss={ onPlanDismiss }
					// Only the newest failure can be retried: retrying an older one
					// would answer a question out of order.
					onRetry={
						onRetry && msg.retry && i === messages.length - 1
							? () => onRetry( msg )
							: undefined
					}
				/>
			) ) }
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
				{ isLoading && ! hasDraft && (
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
					className="plume-waiting__text"
					role="status"
					aria-live="polite"
				>
					{ statusText }
				</span>
			</div>
		</div>
	);
}
