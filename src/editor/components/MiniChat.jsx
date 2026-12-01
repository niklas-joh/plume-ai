import { useState, useRef, useEffect } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import { Send, Loader2 } from 'lucide-react';
import apiFetch from '@wordpress/api-fetch';
import {
	toAssistantMessage,
	toErrorMessage,
} from '../../admin/components/Chat/turnResult';
import MarkdownContent from '../../shared/MarkdownContent';
import OutOfCreditsNotice from '../../shared/OutOfCreditsNotice';
import { getErrorMessage } from '../../shared/errors';
import { isOutOfCreditsError, useCreditStatus } from '../../shared/credits';
import LowCreditsHint from '../../shared/LowCreditsHint';
import { DEFAULT_WEBSITE_URL } from '../../shared/constants';
import { SURFACE_EDITOR_CHAT } from '../../shared/surfaces';
import scrollToEnd from '../../shared/scrollToEnd';

/**
 * Turns stored message rows into sidebar bubbles.
 *
 * The server rows also carry model, token and post-action fields the sidebar
 * does not show, and only user and assistant turns belong in the thread.
 *
 * @param {Array} rows Rows from `GET /conversations/{id}/messages`.
 * @return {Array<{role: string, content: string}>} The thread to render.
 */
function toThread( rows ) {
	return ( Array.isArray( rows ) ? rows : [] )
		.filter(
			( row ) =>
				( row.role === 'user' || row.role === 'assistant' ) &&
				typeof row.content === 'string'
		)
		.map( ( { role, content } ) => ( { role, content } ) );
}

/**
 * Compact chat interface embedded in the Block Editor plugin sidebar.
 *
 * On mount it resumes the post's latest conversation, so closing the sidebar,
 * reloading or coming back to the post shows the same thread. A post without
 * one gets a conversation lazily on the first message, linked via `post_id`.
 * While the history loads the composer is held, so a message cannot start a
 * second conversation.
 *
 * A failed request is shown in the thread (or as the out-of-credits notice),
 * so the author is never left looking at their own message with no answer.
 *
 * @param {Object}      props
 * @param {number|null} props.postId  Current post ID from `core/editor`; passed as `post_id` when creating a conversation and as `context_post_id` on every message to enable post-aware AI responses.
 * @return {ReactElement}
 */
export default function MiniChat( { postId } ) {
	const [ messages, setMessages ] = useState( [] );
	const [ input, setInput ] = useState( '' );
	const [ isLoading, setIsLoading ] = useState( false );
	const [ convId, setConvId ] = useState( null );
	const [ isRestoring, setIsRestoring ] = useState( !! postId );
	const [ restoreError, setRestoreError ] = useState( false );
	const listRef = useRef( null );
	// Shared staleness guard: set to false on unmount so both the mount path and retry bail out.
	const activeRestoreRef = useRef( false );
	const {
		creditStatus,
		updateFrom: updateCreditStatus,
		clear: clearCreditStatus,
	} = useCreditStatus();

	useEffect( () => {
		scrollToEnd( listRef.current );
	}, [ messages ] );

	/**
	 * Loads the post's latest conversation into the thread.
	 *
	 * @param {Function} isActive Returns false once this load is stale.
	 */
	async function restore( isActive ) {
		if ( ! postId ) {
			setIsRestoring( false );
			return;
		}
		try {
			const list = await apiFetch( {
				path: `/plume/v1/conversations?post_id=${ Number( postId ) }`,
			} );
			const latest = Array.isArray( list ) ? list[ 0 ] : null;
			if ( ! latest ) {
				if ( ! isActive() ) {
					return;
				}
				setConvId( null );
				setMessages( [] );
				return;
			}
			const rows = await apiFetch( {
				path: `/plume/v1/conversations/${ latest.id }/messages`,
			} );
			if ( ! isActive() ) {
				return;
			}
			setConvId( latest.id );
			setMessages( toThread( rows ) );
		} catch {
			if ( isActive() ) {
				setRestoreError( true );
			}
		} finally {
			if ( isActive() ) {
				setIsRestoring( false );
			}
		}
	}

	useEffect( () => {
		let isActive = true;
		restore( () => isActive );
		return () => {
			isActive = false;
			activeRestoreRef.current = false;
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps -- restore() reads only postId.
	}, [ postId ] );

	function retry() {
		setRestoreError( false );
		setIsRestoring( true );
		activeRestoreRef.current = true;
		restore( () => activeRestoreRef.current );
	}

	async function send() {
		if ( ! input.trim() || isLoading || isRestoring ) {
			return;
		}
		const text = input.trim();
		setInput( '' );
		setMessages( ( prev ) => [ ...prev, { role: 'user', content: text } ] );
		setIsLoading( true );

		try {
			// Create conversation on first message.
			let cid = convId;
			if ( ! cid ) {
				const conv = await apiFetch( {
					path: '/plume/v1/conversations',
					method: 'POST',
					data: { title: text.slice( 0, 60 ), post_id: postId },
				} );
				cid = conv.id;
				setConvId( cid ); // capture new ID — stale closure fix
				setRestoreError( false ); // The author has started a new thread.
			}
			const res = await apiFetch( {
				path: `/plume/v1/conversations/${ cid }/messages`,
				method: 'POST',
				data: {
					content: text,
					context_post_id: postId ?? 0,
					surface: SURFACE_EDITOR_CHAT,
				},
			} );
			setMessages( ( prev ) => [ ...prev, toAssistantMessage( res ) ] );
			updateCreditStatus( res );
		} catch ( e ) {
			if ( isOutOfCreditsError( e ) ) {
				// The out-of-credits notice replaces the quieter hint.
				clearCreditStatus();
			}
			setMessages( ( prev ) => [
				...prev,
				toErrorMessage(
					getErrorMessage(
						e,
						__( 'Something went wrong. Please try again.', 'plume' )
					),
					{ outOfCredits: isOutOfCreditsError( e ) }
				),
			] );
		} finally {
			setIsLoading( false );
		}
	}

	function renderMessage( m, i ) {
		if ( m.outOfCredits ) {
			const { websiteUrl = DEFAULT_WEBSITE_URL, settingsUrl = '' } =
				window.plumeData ?? {};
			return (
				<OutOfCreditsNotice
					key={ i }
					websiteUrl={ websiteUrl }
					screen="editor"
					settingsUrl={ settingsUrl }
				/>
			);
		}
		if ( m.isError ) {
			return (
				<div
					key={ i }
					role="alert"
					className="plume-editor-mini-chat__bubble plume-editor-mini-chat__bubble--ai plume-editor-mini-chat__bubble--error"
				>
					{ m.content }
				</div>
			);
		}
		return (
			<div
				key={ i }
				className={ `plume-editor-mini-chat__bubble plume-editor-mini-chat__bubble--${
					m.role === 'user' ? 'user' : 'ai'
				}` }
			>
				{ m.role === 'assistant' ? (
					<MarkdownContent content={ m.content } />
				) : (
					m.content
				) }
			</div>
		);
	}

	return (
		<div className="plume-editor-mini-chat">
			<div
				className="plume-editor-mini-chat__messages"
				ref={ listRef }
				aria-busy={ isRestoring }
			>
				{ isRestoring && (
					<p className="plume-editor-mini-chat__empty" role="status">
						{ __( 'Loading your earlier chat…', 'plume' ) }
					</p>
				) }
				{ restoreError && (
					<div
						role="alert"
						className="plume-editor-mini-chat__bubble plume-editor-mini-chat__bubble--ai plume-editor-mini-chat__bubble--error"
					>
						<p>
							{ __(
								'Couldn’t load your earlier chat for this post.',
								'plume'
							) }
						</p>
						<Button
							variant="secondary"
							size="compact"
							onClick={ retry }
						>
							{ __( 'Try again', 'plume' ) }
						</Button>
					</div>
				) }
				{ ! isRestoring && ! restoreError && messages.length === 0 && (
					<p className="plume-editor-mini-chat__empty">
						{ __( 'Ask anything about this post…', 'plume' ) }
					</p>
				) }
				{ messages.map( renderMessage ) }
				{ isLoading && (
					<div className="plume-editor-mini-chat__bubble plume-editor-mini-chat__bubble--ai">
						<Loader2 size={ 14 } className="plume-spin" />
					</div>
				) }
			</div>
			<LowCreditsHint status={ creditStatus } screen="editor" />
			<div className="plume-editor-mini-chat__composer">
				<input
					className="plume-editor-mini-chat__input"
					value={ input }
					onChange={ ( e ) => setInput( e.target.value ) }
					onKeyDown={ ( e ) =>
						e.key === 'Enter' &&
						! e.shiftKey &&
						( e.preventDefault(), send() )
					}
					placeholder={ __( 'Ask AI…', 'plume' ) }
					aria-label={ __( 'Message to the AI', 'plume' ) }
					disabled={ isLoading || isRestoring }
				/>
				<button
					type="button"
					className="plume-editor-mini-chat__send"
					onClick={ send }
					disabled={ isLoading || isRestoring || ! input.trim() }
					aria-label={ __( 'Send', 'plume' ) }
				>
					{ isLoading ? (
						<Loader2 size={ 14 } className="plume-spin" />
					) : (
						<Send size={ 14 } />
					) }
				</button>
			</div>
		</div>
	);
}
