import { useState, useEffect, useRef, useCallback } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import {
	shouldStream,
	useStreamingRun,
} from '../../../shared/stream/useStreamingRun';
import { findStoredSend } from './chatMessages';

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
// aborted by a drop), so the stored reply is fetched until it is there. Writing
// a post can take two minutes.
const LOST_POLLS = 24;
const LOST_POLL_DELAY_MS = 5000;
// Reads in a row without the question before it counts as not received.
const LOST_MISSES = 3;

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
	 * @param {string}   lost.requestId     Id the message was sent with.
	 * @param {Function} lost.onReply       Shows the stored reply once it is found.
	 * @param {Function} lost.onReplyShown  Runs after that, to ask for a plan that waits.
	 * @param {Function} lost.onNotReceived Offers the message again: the server
	 *                                      does not have it, or could not be asked.
	 */
	async function recoverLostReply( {
		convId,
		requestId,
		onReply,
		onReplyShown,
		onNotReceived,
	} ) {
		const token = pollTokenRef.current;
		let questionFound = false;
		let consecutiveMisses = 0;
		for (
			let attempt = 0;
			attempt < LOST_POLLS && consecutiveMisses < LOST_MISSES;
			attempt++
		) {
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
			const { asked, reply } = findStoredSend( rows, requestId );
			if ( reply ) {
				onReply( reply );
				setStreamNote( null );
				if ( activeConvRef.current === convId ) {
					setAnnouncement( REPLY_READY );
				}
				onReplyShown();
				return;
			}
			questionFound = asked;
			consecutiveMisses = asked ? 0 : consecutiveMisses + 1;
		}
		if ( token !== pollTokenRef.current ) {
			return;
		}
		if ( ! questionFound ) {
			setStreamNote( null );
			setAnnouncement( null );
			onNotReceived();
			return;
		}
		// Still being written, so sending it again is not offered.
		setStreamNote( { kind: 'lost', text: LOST_GAVE_UP, convId } );
		if ( activeConvRef.current === convId ) {
			setAnnouncement( LOST_GAVE_UP );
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
