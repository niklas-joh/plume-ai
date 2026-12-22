import { useState, useEffect, useRef, useCallback } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import {
	shouldStream,
	useStreamingRun,
} from '../../../shared/stream/useStreamingRun';
import { findStoredReply } from './chatMessages';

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

// After a lost connection the run keeps going on the server (it is never
// aborted by a drop), so the stored reply is fetched a few times.
const LOST_POLLS = 3;
const LOST_POLL_DELAY_MS = 5000;

/**
 * The streamed side of a send: whether to stream, the run on screen, the note
 * and announcement under it, and fetching a reply after a lost connection.
 *
 * @param {Object} activeConvRef Ref holding the conversation on screen.
 * @return {Object} The stream's state and the ways to drive it.
 */
export default function useReplyStream( activeConvRef ) {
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

	const handleStop = useCallback( () => stopStream(), [ stopStream ] );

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

	// Clears what the last reply left, and stops waiting for a lost one.
	function resetForSend() {
		setStreamNote( null );
		setAnnouncement( null );
		pollTokenRef.current++;
	}

	/**
	 * Drop the note alone: a reply still being looked for keeps being looked for.
	 */
	function clearStreamNote() {
		setStreamNote( null );
	}

	/**
	 * Say how a streamed reply that is on screen ended.
	 *
	 * @param {boolean} stopped Whether the person stopped it.
	 * @param {number}  convId  Conversation it answers.
	 */
	function noteFinished( stopped, convId ) {
		setStreamNote(
			stopped ? { kind: 'stopped', text: STOPPED_NOTE, convId } : null
		);
		setAnnouncement( stopped ? STOPPED_NOTE : REPLY_READY );
	}

	/**
	 * Say that the connection dropped, if its chat is on screen.
	 *
	 * @param {number} convId Conversation the message was sent to.
	 */
	function noteLost( convId ) {
		setStreamNote( { kind: 'lost', text: LOST_NOTICE, convId } );
		setAnnouncement( LOST_NOTICE );
	}

	/**
	 * After a lost connection, poll the stored messages for the reply.
	 *
	 * @param {Object}   lost
	 * @param {number}   lost.convId        Conversation the message was sent to.
	 * @param {?number}  lost.userMessageId Stored user message, from `run.open`; null when it never arrived.
	 * @param {number}   lost.storedBefore  Stored rows before the send.
	 * @param {Function} lost.onReply       Shows the stored reply once it is found.
	 * @param {Function} lost.onReplyShown  Runs after that, to ask for a plan that waits.
	 */
	async function recoverLostReply( {
		convId,
		userMessageId,
		storedBefore,
		onReply,
		onReplyShown,
	} ) {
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
				onReply( reply );
				setStreamNote( null );
				if ( activeConvRef.current === convId ) {
					setAnnouncement( REPLY_READY );
				}
				onReplyShown();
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

	return {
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
	};
}
