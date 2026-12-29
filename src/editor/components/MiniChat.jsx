import { useState, useRef, useEffect, Fragment } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import { Send, Loader2 } from 'lucide-react';
import apiFetch from '@wordpress/api-fetch';
import {
	toAppliedPlanMessage,
	toAssistantMessage,
	toErrorMessage,
} from '../../admin/components/Chat/turnResult';
import ReviewDrawer from '../../admin/components/Chat/ReviewDrawer';
import SeoPlanCard from '../../admin/components/Chat/SeoPlanCard';
import EditPageCard from '../../admin/components/Chat/EditPageCard';
import LinkCard from '../../admin/components/Chat/LinkCard';
import PageCard from '../../admin/components/Chat/PageCard';
import ChatNextSteps from '../../admin/components/Chat/ChatNextSteps';
import {
	parseRevisionMessage,
	ownDraftLabel,
} from '../../admin/components/Chat/revisionMessage';
import useOpenPost, {
	execute,
	noteReply,
	isOpenPost,
} from '../hooks/useOpenPost';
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
		.map(
			( {
				role,
				content,
				page_card: card,
				edit_card: edit,
				link_card: link,
			} ) => ( {
				role,
				content,
				...( card ? { page_card: card } : {} ),
				...( edit ? { edit_card: edit } : {} ),
				...( link ? { link_card: link } : {} ),
			} )
		);
}

/**
 * The plan this conversation is waiting on, if any. A failure reads as none.
 *
 * @param {number} conversationId Conversation ID.
 * @return {Promise<?Object>} The pending plan.
 */
function fetchPendingPlan( conversationId ) {
	return apiFetch( {
		path: `/plume/v1/conversations/${ conversationId }/pending-plan`,
	} )
		.then( ( res ) => res?.pending_plan ?? null )
		.catch( () => null );
}

/**
 * A stored revision request, cut down to what was asked: the sidebar has no
 * room for the feedback layout, or for the draft sent along with it.
 *
 * @param {Object}   revision          From parseRevisionMessage().
 * @param {Object[]} revision.comments Comments on passages.
 * @param {?string}  revision.note     Overall note.
 * @return {ReactElement} Bubble content.
 */
function renderRevision( { comments, note } ) {
	const asked = [ ...comments.map( ( c ) => c.text ), note ]
		.filter( Boolean )
		.map( ( text ) => text.split( `\n\n${ ownDraftLabel() }` )[ 0 ] );
	return (
		<>
			<strong>{ __( 'Revision requested', 'plume' ) }</strong>
			{ asked.map( ( text, i ) => (
				<span key={ i } className="plume-editor-mini-chat__revision">
					{ text }
				</span>
			) ) }
		</>
	);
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
 * A change the assistant proposes waits as a card at the end of the thread:
 * SEO details are approved on the card, a new or changed post is reviewed in a
 * modal. Applying to the open post goes through the guard in useOpenPost.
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
	const [ plan, setPlan ] = useState( null );
	const [ isReviewing, setIsReviewing ] = useState( false );
	const listRef = useRef( null );
	const inputRef = useRef( null );
	const reviewRef = useRef( null );
	const wasReviewingRef = useRef( false );
	// The SEO card stays to report what it saved, until the next message.
	const appliedPlanIdRef = useRef( null );
	const { isDirty, blockedReason } = useOpenPost( plan );
	// Shared staleness guard: set to false on unmount so both the mount path and retry bail out.
	const activeRestoreRef = useRef( false );
	const {
		creditStatus,
		updateFrom: updateCreditStatus,
		clear: clearCreditStatus,
	} = useCreditStatus();

	useEffect( () => {
		scrollToEnd( listRef.current );
	}, [ messages, plan ] );

	// Back to the Review button, or to the message box once the card is gone.
	useEffect( () => {
		if ( wasReviewingRef.current && ! isReviewing ) {
			const review = reviewRef.current;
			( review && ! review.disabled
				? review
				: inputRef.current
			)?.focus();
		}
		wasReviewingRef.current = isReviewing;
	}, [ isReviewing ] );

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
				setPlan( null );
				return;
			}
			const [ rows, pending ] = await Promise.all( [
				apiFetch( {
					path: `/plume/v1/conversations/${ latest.id }/messages`,
				} ),
				fetchPendingPlan( latest.id ),
			] );
			if ( ! isActive() ) {
				return;
			}
			setConvId( latest.id );
			setMessages( toThread( rows ) );
			setPlan( pending );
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
		if ( plan && plan.id === appliedPlanIdRef.current ) {
			setPlan( null );
		}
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
			noteReply( res );
			setMessages( ( prev ) => [ ...prev, toAssistantMessage( res ) ] );
			updateCreditStatus( res );
			if ( res.pending_plan ) {
				setPlan( res.pending_plan );
			}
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

	async function refreshThread() {
		const rows = await apiFetch( {
			path: `/plume/v1/conversations/${ convId }/messages`,
		} ).catch( () => null );
		if ( rows ) {
			setMessages( toThread( rows ) );
		}
	}

	async function applySeoPlan( target, data ) {
		const response = await execute( target, data );
		appliedPlanIdRef.current = target.id;
		return response;
	}

	function dismissSeoPlan() {
		const { id } = plan;
		setPlan( null );
		// Best effort: without it the plan returns on reload until it expires.
		apiFetch( {
			path: `/plume/v1/plans/${ id }`,
			method: 'DELETE',
		} ).catch( () => {} );
	}

	function closeReview() {
		setIsReviewing( false );
		setPlan( null );
	}

	function handleApplied( applied ) {
		closeReview();
		// The open post reloads instead, so there is nothing to link to.
		if ( ! isOpenPost( applied.postId ) ) {
			setMessages( ( prev ) => [
				...prev,
				{ ...toAppliedPlanMessage( applied ), showNextSteps: true },
			] );
		}
	}

	function handleRevisionReply( res ) {
		// Taken from the reply at once, so the card never holds the plan the
		// review is about to dismiss. The review refuses another kind of plan.
		const next = res.pending_plan;
		if ( next ) {
			setPlan( ( prev ) =>
				prev &&
				// Prevent an SEO reply from replacing a post-update plan mid-review.
				( next.plan_type ?? 'create' ) ===
					( prev.plan_type ?? 'create' )
					? next
					: prev
			);
		}
		noteReply( res );
		updateCreditStatus( res );
	}

	const planTitle =
		plan?.plan_type === 'update'
			? __( 'An update is ready to review', 'plume' )
			: __( 'A new post is ready to review', 'plume' );
	const isPostPlan = !! plan && plan.plan_type !== 'seo';
	// In a post's own sidebar a change reads as a change to that post.
	const otherPostNote =
		plan?.post_id && ! isOpenPost( plan.post_id )
			? sprintf(
					/* translators: %d: post ID. */
					__(
						'This change is for another post (ID %d), not the one you are editing.',
						'plume'
					),
					plan.post_id
				)
			: null;

	function renderPlan() {
		if ( ! plan ) {
			return null;
		}
		if ( ! isPostPlan ) {
			return (
				<SeoPlanCard
					key={ plan.id }
					plan={ plan }
					onDismiss={ dismissSeoPlan }
					execute={ applySeoPlan }
					surface={ SURFACE_EDITOR_CHAT }
					blockedReason={ blockedReason }
					note={ otherPostNote }
				/>
			);
		}
		return (
			<div className="plume-plan-card">
				<div className="plume-plan-card__body">
					<p className="plume-plan-card__title">{ planTitle }</p>
					{ otherPostNote && (
						<p className="plume-plan-card__note">
							{ otherPostNote }
						</p>
					) }
					{ blockedReason && (
						<p
							id="plume-plan-blocked"
							className="plume-plan-card__note"
						>
							{ blockedReason }
						</p>
					) }
				</div>
				<div className="plume-plan-card__actions">
					<Button
						ref={ reviewRef }
						variant="primary"
						onClick={ () => setIsReviewing( true ) }
						// A reply on its way may bring a newer plan.
						disabled={ isLoading || !! blockedReason }
						aria-describedby={
							blockedReason ? 'plume-plan-blocked' : undefined
						}
					>
						{ __( 'Review', 'plume' ) }
					</Button>
				</div>
			</div>
		);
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
		const revision =
			m.role === 'user' ? parseRevisionMessage( m.content ) : null;
		return (
			<Fragment key={ i }>
				<div
					className={ `plume-editor-mini-chat__bubble plume-editor-mini-chat__bubble--${
						m.role === 'user' ? 'user' : 'ai'
					}` }
				>
					{ m.role === 'assistant' && ! m.link_card ? (
						<MarkdownContent content={ m.content } />
					) : (
						( revision && renderRevision( revision ) ) ||
						( m.link_card ? (
							<p className="plume-bubble__plain">{ m.content }</p>
						) : (
							m.content
						) )
					) }
				</div>
				{ m.page_card && <PageCard card={ m.page_card } inEditor /> }
				{ m.edit_card && (
					<EditPageCard card={ m.edit_card } chatId={ convId } />
				) }
				{ m.link_card && <LinkCard card={ m.link_card } /> }
				{ m.showNextSteps && (
					<ChatNextSteps
						actions={ m.post_actions }
						surface={ SURFACE_EDITOR_CHAT }
					/>
				) }
			</Fragment>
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
				{ renderPlan() }
			</div>
			<LowCreditsHint status={ creditStatus } screen="editor" />
			<div className="plume-editor-mini-chat__composer">
				<input
					ref={ inputRef }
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
			{ isDirty && (
				<p className="plume-editor-mini-chat__hint">
					{ __(
						'Plume reads the last saved version of this post.',
						'plume'
					) }
				</p>
			) }
			{ /* Always mounted, so a card that arrives is announced. */ }
			<p className="screen-reader-text" role="status">
				{ isPostPlan ? planTitle : '' }
			</p>
			{ isReviewing && isPostPlan && (
				<ReviewDrawer
					isModal
					plan={ plan }
					convId={ convId }
					execute={ execute }
					surface={ SURFACE_EDITOR_CHAT }
					onReply={ handleRevisionReply }
					onApply={ handleApplied }
					onClose={ closeReview }
					onHide={ () => setIsReviewing( false ) }
					onMessagesRefresh={ refreshThread }
				/>
			) }
		</div>
	);
}
