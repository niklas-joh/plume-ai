import {
	useState,
	useEffect,
	useRef,
	useCallback,
	useMemo,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	X,
	GripVertical,
	Loader2,
	MessageSquare,
	ChevronDown,
	ChevronUp,
	FileText,
} from 'lucide-react';
import { Modal } from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { computeDiff } from '../../../shared/diff/computeDiff';
import { storageGet, storageSet } from '../../utils/storage';
import DiffView from './DiffView';
import DraftView from './DraftView';
import PlanChanges from './PlanChanges';
import usePlanPreview from './usePlanPreview';
import { buildRevisionMessage, ownDraftLabel } from './revisionMessage';
import executePlan from './executePlan';
import MarkdownContent from '../../../shared/MarkdownContent';
import { SURFACE_ADMIN_CHAT } from '../../../shared/surfaces';

const DRAWER_WIDTH_KEY = 'plume_drawer_width';
const MIN_WIDTH = 280;
const MAX_WIDTH = 680;
const DEFAULT_WIDTH = 460;

/**
 * Slide-in review drawer for AI-proposed post plans, new posts and updates.
 *
 * Before anything is applied it asks the server what the plan would change (see
 * usePlanPreview), so title, status and extra fields are listed too, and approval
 * stays off until that answer is in.
 *
 * For an update it shows a paragraph-level diff of the current post content vs the proposed
 * content, lets the user annotate specific passages, and supports requesting
 * a revision round-trip through the existing chat messages endpoint. The plan's
 * prose summary and the diff live in one scrolling view — the summary is a
 * collapsible section at the top of the diff.
 *
 * For a new post it shows the whole draft as it will read (see DraftView), with
 * the title, body and publish settings editable before it is created. Overall
 * feedback and a revision round-trip work the same way for both.
 *
 * State machine: reviewing (default) -> commenting -> loading -> reviewing (revised).
 *
 * In the block editor sidebar it opens as a modal (`isModal`), where closing it
 * keeps the plan and only Cancel discards it.
 *
 * @param {Object}   props
 * @param {Object}   props.plan               Pending plan object (`plan_type` is 'update' or 'create').
 * @param {string}   props.plan.id            Plan ID used for the execute endpoint.
 * @param {number}   [props.plan.post_id]     Post being updated (update plans).
 * @param {string}   [props.plan.changes]     Human-readable summary of proposed changes (update plans).
 * @param {string}   [props.plan.new_content] AI-proposed content string (update plans).
 * @param {string}   [props.plan.title]       Proposed title (create plans).
 * @param {string}   [props.plan.outline]     Short summary of the post (create plans).
 * @param {string}   [props.plan.content]     Full post body in Markdown (create plans).
 * @param {string}   [props.plan.post_status] Proposed publication status (create plans).
 * @param {string}   [props.plan.post_type]   Post type (create plans).
 * @param {Object}   [props.plan.meta_fields] Extra fields saved with the post.
 * @param {boolean}  [props.plan.can_always_allow] Whether the signed-in user may allow this kind of change without asking (administrators). Shows the Always allow button.
 * @param {number}   props.convId             Active conversation ID for the revision request.
 * @param {string}   props.selectedProvider   Provider slug the user selected in chat; forwarded so the revision uses the same model.
 * @param {string}   props.selectedModel      Model slug the user selected in chat; forwarded with the revision request.
 * @param {Function} props.onApply            Called with `{ changes, editUrl, postId, planType, postType, scheduledFor, allowedAlways, notSaved }` after a successful plan execution.
 * @param {Function} props.onClose            Called when the drawer is dismissed.
 * @param {Function} props.onMessagesRefresh  Called after a revision round-trip so ChatApp reloads history.
 * @param {boolean}  [props.isModal]          Show the review in a modal instead of the side drawer.
 * @param {Function} [props.onHide]           Modal only: called on Escape or the close button. The plan is kept.
 * @param {Function} [props.execute]          Applies the plan, `( plan, data )`; resolves with the server's answer.
 * @param {string}   [props.surface]          Screen reported with a revision request.
 * @param {Function} [props.onReply]          Called with the body of each revision reply.
 * @param {string}   [props.startDate]        Date and time a new post should start out scheduled for
 *                                            (`YYYY-MM-DDTHH:mm`), also after a revision. Ignored
 *                                            when the person may not publish.
 * @return {ReactElement}
 */
export default function ReviewDrawer( {
	plan,
	convId,
	selectedProvider,
	selectedModel,
	onApply,
	onClose,
	onMessagesRefresh,
	isModal = false,
	onHide,
	execute = executePlan,
	surface = SURFACE_ADMIN_CHAT,
	onReply,
	startDate = '',
} ) {
	const [ drawerState, setDrawerState ] = useState( 'reviewing' );
	const [ currentPlan, setCurrentPlan ] = useState( plan );
	const [ comments, setComments ] = useState( [] );
	const [ generalNote, setGeneralNote ] = useState( '' );
	const [ unsavedBlockIds, setUnsavedBlockIds ] = useState( new Set() );
	const [ aiSummary, setAiSummary ] = useState( '' );
	const [ revision, setRevision ] = useState( 0 );
	const [ error, setError ] = useState( null );
	const [ aiResponseOpen, setAiResponseOpen ] = useState( true );
	const [ summaryOpen, setSummaryOpen ] = useState( true );
	const [ drawerWidth, setDrawerWidth ] = useState(
		() => parseInt( storageGet( DRAWER_WIDTH_KEY ), 10 ) || DEFAULT_WIDTH
	);

	// A new post is reviewed as a whole draft; an update as a diff.
	const isCreate = currentPlan.plan_type !== 'update';

	// A Contributor holds edit_posts but not publish_posts, so the server would
	// reject a publish they were allowed to pick here. Offer only what they can do.
	const canPublish =
		window.plumeData?.publishCaps?.[ currentPlan.post_type ?? 'post' ] !==
		false;
	const [ draftTitle, setDraftTitle ] = useState( plan.title ?? '' );
	const [ draftContent, setDraftContent ] = useState(
		plan.content ?? plan.outline ?? ''
	);
	const startAt = canPublish ? startDate : '';
	const startStatus = startAt ? 'future' : currentPlan.post_status || 'draft';
	const [ draftStatus, setDraftStatus ] = useState( startStatus );
	// A schedule is only ever applied by the signed-in user's button, in the site's
	// time zone (2026-12-24T09:30). The server checks the time and the permission.
	const [ scheduledFor, setScheduledFor ] = useState( startAt );
	const [ isEditingDraft, setIsEditingDraft ] = useState( false );
	const [ isApplying, setIsApplying ] = useState( false );
	const scheduling = isCreate && draftStatus === 'future';

	const {
		status: previewStatus,
		preview,
		error: previewError,
		canRetry,
		retry,
	} = usePlanPreview( currentPlan );
	// Nothing is approved before the person has been shown what it would change.
	const previewBlocked =
		previewStatus === 'loading' || previewStatus === 'error';
	const diffBlocks = useMemo(
		() =>
			preview?.post
				? computeDiff(
						preview.post.content,
						currentPlan.new_content ?? ''
					)
				: [],
		[ preview, currentPlan ]
	);

	const closeButtonRef = useRef( null );
	const drawerRef = useRef( null );
	const resizingRef = useRef( false );
	const resizeStartXRef = useRef( 0 );
	const resizeStartWidthRef = useRef( 0 );
	const commentIdRef = useRef( 0 );

	// A revised plan replaces the draft the person was looking at.
	useEffect( () => {
		setDraftTitle( currentPlan.title ?? '' );
		setDraftContent( currentPlan.content ?? currentPlan.outline ?? '' );
		setDraftStatus( startStatus );
		setScheduledFor( startAt );
		setIsEditingDraft( false );
	}, [ currentPlan.id ] ); // eslint-disable-line react-hooks/exhaustive-deps

	// Focus close button on mount for accessibility.
	useEffect( () => {
		closeButtonRef.current?.focus();
	}, [] );

	// Transition state based on comments and feedback.
	// drawerState is intentionally excluded — we only want to react to content changes.
	useEffect( () => {
		if ( drawerState === 'loading' ) {
			return;
		}
		const hasSavedComments = comments.some( ( c ) => c.saved );
		const hasFeedback = generalNote.trim().length > 0;
		if ( hasSavedComments || hasFeedback ) {
			setDrawerState( 'commenting' );
		} else {
			setDrawerState( 'reviewing' );
		}
	}, [ comments, generalNote ] ); // eslint-disable-line react-hooks/exhaustive-deps

	// -----------------------------------------------------------------------
	// Resize handle
	// -----------------------------------------------------------------------

	// Pointer events (not mouse-only) so the grip also drags on touch/pen; the
	// handle sets `touch-action: none` so a drag resizes instead of scrolling.
	function handleResizePointerDown( e ) {
		e.preventDefault();
		resizingRef.current = true;
		resizeStartXRef.current = e.clientX;
		resizeStartWidthRef.current = drawerWidth;
		e.currentTarget.setPointerCapture?.( e.pointerId );

		const target = e.currentTarget;

		function onPointerMove( moveEvent ) {
			if ( ! resizingRef.current ) {
				return;
			}
			const delta = resizeStartXRef.current - moveEvent.clientX;
			const newWidth = Math.min(
				MAX_WIDTH,
				Math.max( MIN_WIDTH, resizeStartWidthRef.current + delta )
			);
			setDrawerWidth( newWidth );
		}

		function onPointerUp( upEvent ) {
			resizingRef.current = false;
			target.releasePointerCapture?.( upEvent.pointerId );
			target.removeEventListener( 'pointermove', onPointerMove );
			target.removeEventListener( 'pointerup', onPointerUp );
			target.removeEventListener( 'pointercancel', onPointerUp );
			setDrawerWidth( ( w ) => {
				storageSet( DRAWER_WIDTH_KEY, String( w ) );
				return w;
			} );
		}

		// With pointer capture, subsequent move/up events fire on the handle.
		target.addEventListener( 'pointermove', onPointerMove );
		target.addEventListener( 'pointerup', onPointerUp );
		target.addEventListener( 'pointercancel', onPointerUp );
	}

	function handleResizeKeyDown( e ) {
		if ( e.key === 'ArrowLeft' ) {
			const next = Math.min( MAX_WIDTH, drawerWidth + 20 );
			setDrawerWidth( next );
			storageSet( DRAWER_WIDTH_KEY, String( next ) );
		}
		if ( e.key === 'ArrowRight' ) {
			const next = Math.max( MIN_WIDTH, drawerWidth - 20 );
			setDrawerWidth( next );
			storageSet( DRAWER_WIDTH_KEY, String( next ) );
		}
	}

	// -----------------------------------------------------------------------
	// Comment management
	// -----------------------------------------------------------------------

	const handleAddComment = useCallback( () => {
		// DiffView calls this after a selection — CommentThread handles the UI.
		// Ensure the state transition happens so the footer updates.
		setDrawerState( ( prev ) =>
			prev === 'reviewing' ? 'commenting' : prev
		);
	}, [] );

	const handleSaveComment = useCallback(
		( diffBlockId, selectedText, text ) => {
			setComments( ( prev ) => [
				...prev,
				{
					id: `c-${ ++commentIdRef.current }`,
					diffBlockId,
					selectedText,
					text,
					saved: true,
				},
			] );
		},
		[]
	);

	const handleDeleteComment = useCallback( ( commentId ) => {
		setComments( ( prev ) => prev.filter( ( c ) => c.id !== commentId ) );
	}, [] );

	const handleUnsavedChange = useCallback( ( diffBlockId, hasDirty ) => {
		setUnsavedBlockIds( ( prev ) => {
			const next = new Set( prev );
			if ( hasDirty ) {
				next.add( diffBlockId );
			} else {
				next.delete( diffBlockId );
			}
			return next;
		} );
	}, [] );

	// -----------------------------------------------------------------------
	// Cancel logic
	// -----------------------------------------------------------------------

	// Best-effort dismissal of a superseded plan's transient — the plan is
	// still executable via its own 1-hour TTL, so a failure here just leaves
	// it to expire naturally rather than blocking or erroring the UI.
	function dismissPlan( planId ) {
		apiFetch( {
			path: `/plume/v1/plans/${ planId }`,
			method: 'DELETE',
		} ).catch( () => {} );
	}

	function handleClose() {
		if ( busy ) {
			return;
		}
		const hasSavedComments = comments.some( ( c ) => c.saved );
		const isDirty =
			hasSavedComments || generalNote.trim().length > 0 || draftEdited;
		if ( isDirty ) {
			// Native confirm is intentional for this destructive discard guard;
			// the drawer has no modal layer of its own.
			if (
				// eslint-disable-next-line no-alert
				! window.confirm(
					__( 'Discard your changes and cancel?', 'plume' )
				)
			) {
				return;
			}
		}
		dismissPlan( currentPlan.id );
		onClose();
	}

	// Modal only. The plan and its card stay; what was typed here does not.
	function handleHide() {
		if ( busy ) {
			return;
		}
		const hasWork =
			comments.some( ( c ) => c.saved ) ||
			unsavedBlockIds.size > 0 ||
			generalNote.trim().length > 0 ||
			draftEdited ||
			!! scheduledFor ||
			draftStatus !== ( currentPlan.post_status || 'draft' );
		if (
			hasWork &&
			// eslint-disable-next-line no-alert
			! window.confirm(
				__(
					'Close the review? Your comments and edits will be lost.',
					'plume'
				)
			)
		) {
			return;
		}
		onHide?.();
	}

	// -----------------------------------------------------------------------
	// Apply logic
	// -----------------------------------------------------------------------

	/**
	 * Approve the plan, and optionally switch this kind of change to approve all.
	 *
	 * @param {boolean} alwaysAllow Also let the assistant make this kind of change without asking.
	 */
	async function handleApply( alwaysAllow = false ) {
		if ( previewBlocked ) {
			return;
		}
		setError( null );
		setIsApplying( true );
		const data = {
			...( isCreate && {
				title: draftTitle,
				content: draftContent,
				status: draftStatus,
				post_date: scheduling ? scheduledFor : undefined,
			} ),
			...( alwaysAllow && { always_allow: true } ),
		};
		try {
			const res = await execute( currentPlan, data );
			// onApply unmounts the drawer (ChatApp clears drawerPlan), so no
			// explicit onClose() is needed here.
			onApply( {
				changes: isCreate
					? ( currentPlan.outline ?? draftTitle )
					: currentPlan.changes,
				editUrl: res.edit_url,
				postId: res.post_id,
				planType: isCreate ? 'create' : 'update',
				postType:
					preview?.post?.type ?? currentPlan.post_type ?? 'post',
				scheduledFor: res.status === 'future' ? scheduledFor : '',
				// Only say so when the server confirms it changed the list.
				allowedAlways: alwaysAllow && !! res.permissions,
				notSaved: res.not_saved ?? '',
			} );
		} catch ( err ) {
			setError(
				err?.message ??
					__( 'Something went wrong. Please try again.', 'plume' )
			);
			setIsApplying( false );
		}
	}

	// -----------------------------------------------------------------------
	// Request revision
	// -----------------------------------------------------------------------

	async function handleRequestRevision() {
		if ( unsavedBlockIds.size > 0 ) {
			// CommentThread handles the inline warning via its own state.
			return;
		}

		const savedComments = comments.filter( ( c ) => c.saved );
		if ( savedComments.length === 0 && ! generalNote.trim() ) {
			return;
		}

		setDrawerState( 'loading' );
		setError( null );

		let message = buildRevisionMessage( savedComments, generalNote );
		if ( isCreate && draftEdited ) {
			// The assistant has not seen the person's own edits, so send them.
			message += `\n\n${ ownDraftLabel() }\n\n# ${ draftTitle }\n\n${ draftContent }`;
		}

		try {
			const res = await apiFetch( {
				path: `/plume/v1/conversations/${ convId }/messages`,
				method: 'POST',
				data: {
					content: message,
					provider: selectedProvider,
					model: selectedModel,
					context_post_id: currentPlan.post_id ?? 0,
					surface,
				},
			} );
			onReply?.( res );

			if (
				! res.pending_plan ||
				( res.pending_plan.plan_type ?? 'create' ) !==
					( currentPlan.plan_type ?? 'create' )
			) {
				throw new Error(
					__(
						'No revised plan was returned. Please try again.',
						'plume'
					)
				);
			}

			// The AI returned a new plan id — the previous one is superseded
			// and would otherwise remain executable until its transient expires.
			dismissPlan( currentPlan.id );

			setCurrentPlan( res.pending_plan );
			setComments( [] );
			setGeneralNote( '' );
			setUnsavedBlockIds( new Set() );
			setAiSummary( res.content ?? '' );
			setRevision( ( r ) => r + 1 );
			setAiResponseOpen( true );
			setDrawerState( 'reviewing' );
			onMessagesRefresh();
		} catch ( err ) {
			setError(
				err?.message ??
					__(
						'Something went wrong. Your comments are saved — try again.',
						'plume'
					)
			);
			setDrawerState( 'commenting' );
		}
	}

	// -----------------------------------------------------------------------
	// Derived values
	// -----------------------------------------------------------------------

	const changeCount =
		diffBlocks.filter( ( b ) => b.removedText || b.addedText ).length +
		( preview?.changes.length ?? 0 );
	const savedCommentCount = comments.filter( ( c ) => c.saved ).length;
	const applyLabel = isCreate
		? __( 'Create post', 'plume' )
		: __( 'Apply update', 'plume' );
	// A schedule needs a date, a double click must not approve twice, and the
	// preview must be on screen.
	const applyBlocked =
		isApplying || previewBlocked || ( scheduling && ! scheduledFor );
	// Cancelling while a request is in flight could discard a plan that is
	// being applied, or the revised plan on its way.
	const busy = isApplying || drawerState === 'loading';
	const draftEdited =
		isCreate &&
		( draftTitle !== ( currentPlan.title ?? '' ) ||
			draftContent !==
				( currentPlan.content ?? currentPlan.outline ?? '' ) );
	const canRevise =
		( savedCommentCount > 0 || generalNote.trim().length > 0 ) &&
		unsavedBlockIds.size === 0;

	const reviewingSubtitle = sprintf(
		/* translators: %d: number of proposed changes */
		_n(
			'%d change — drag to select text and comment',
			'%d changes — drag to select text and comment',
			changeCount,
			'plume'
		),
		changeCount
	);

	function getUpdateSubtitle() {
		if ( previewStatus === 'loading' ) {
			return __( 'Loading the current version…', 'plume' );
		}
		if ( previewStatus === 'error' ) {
			return __( 'Nothing can be applied yet', 'plume' );
		}
		if ( changeCount === 0 ) {
			return __(
				'No text changes found. Read the summary before you apply.',
				'plume'
			);
		}
		return reviewingSubtitle;
	}

	const previewIndicator =
		previewStatus === 'error' ? (
			<div className="plume-review-drawer__error" role="alert">
				<span>
					{ previewError ||
						__(
							'The current version could not be loaded, so nothing can be applied.',
							'plume'
						) }
				</span>
				{ canRetry && (
					<button
						type="button"
						className="plume-btn plume-btn--ghost plume-btn--xs"
						onClick={ retry }
					>
						{ __( 'Try again', 'plume' ) }
					</button>
				) }
			</div>
		) : (
			previewStatus === 'loading' && (
				<div
					className="plume-review-drawer__loading"
					role="status"
					aria-live="polite"
				>
					<Loader2 size={ 20 } className="plume-spin" />
				</div>
			)
		);

	const planChanges = preview && (
		<PlanChanges
			heading={
				isCreate
					? __( 'Also saved with this post', 'plume' )
					: __( 'Also changing', 'plume' )
			}
			changes={ preview.changes }
			skipped={ preview.skipped }
			showCurrent={ ! isCreate }
		/>
	);

	const commentingSubtitle = sprintf(
		/* translators: %d: number of saved comments */
		_n(
			'%d comment — not yet submitted',
			'%d comments — not yet submitted',
			savedCommentCount,
			'plume'
		),
		savedCommentCount
	);

	function getDrawerTitle() {
		return isCreate
			? __( 'Review New Post', 'plume' )
			: __( 'Review Update', 'plume' );
	}

	const footerCommentCount = sprintf(
		/* translators: %d: number of saved comments */
		_n( '%d comment', '%d comments', savedCommentCount, 'plume' ),
		savedCommentCount
	);

	// -----------------------------------------------------------------------
	// Render
	// -----------------------------------------------------------------------

	const review = (
		<>
			{ /* Header */ }
			<div
				className={ `plume-review-drawer__header${
					revision > 0 ? ' plume-review-drawer__header--revised' : ''
				}` }
			>
				<div className="plume-review-drawer__header-text">
					{ /* The modal carries the title itself. */ }
					{ ( ! isModal || revision > 0 ) && (
						<p className="plume-review-drawer__title">
							{ ! isModal && getDrawerTitle() }
							{ revision > 0 && (
								<span className="plume-review-drawer__revised-badge">
									{ __( 'Revised', 'plume' ) }
								</span>
							) }
						</p>
					) }
					{ drawerState === 'reviewing' && (
						<p className="plume-review-drawer__subtitle">
							{ isCreate
								? __(
										'Read the whole post, change it if you like, then create it',
										'plume'
									)
								: getUpdateSubtitle() }
						</p>
					) }
					{ drawerState === 'commenting' && (
						<p className="plume-review-drawer__subtitle plume-review-drawer__subtitle--warning">
							{ commentingSubtitle }
						</p>
					) }
				</div>
				{ ! isModal && (
					<button
						ref={ closeButtonRef }
						type="button"
						className="plume-review-drawer__close"
						onClick={ handleClose }
						disabled={ busy }
						aria-label={ __( 'Close drawer', 'plume' ) }
					>
						<X size={ 14 } />
					</button>
				) }
			</div>

			{ /* Error banner */ }
			{ error && (
				<div className="plume-review-drawer__error" role="alert">
					<span>{ error }</span>
					{ drawerState === 'commenting' && (
						<button
							type="button"
							className="plume-btn plume-btn--ghost plume-btn--xs"
							onClick={ () => setError( null ) }
						>
							{ __( 'Dismiss', 'plume' ) }
						</button>
					) }
				</div>
			) }

			{ /* AI response strip — shown after a revision round-trip, in whichever state the drawer is in */ }
			{ drawerState !== 'loading' && aiSummary && (
				<div
					className={ `plume-review-drawer__ai-strip${
						aiResponseOpen
							? ''
							: ' plume-review-drawer__ai-strip--collapsed'
					}` }
				>
					<div
						className="plume-review-drawer__ai-strip-header"
						onClick={ () => setAiResponseOpen( ( v ) => ! v ) }
						role="button"
						tabIndex={ 0 }
						onKeyDown={ ( e ) => {
							if ( e.key === 'Enter' || e.key === ' ' ) {
								e.preventDefault();
								setAiResponseOpen( ( v ) => ! v );
							}
						} }
						aria-expanded={ aiResponseOpen }
					>
						<MessageSquare size={ 12 } />
						<span style={ { flex: 1 } }>
							{ __( 'AI response', 'plume' ) }
						</span>
						{ aiResponseOpen ? (
							<ChevronUp size={ 12 } />
						) : (
							<ChevronDown size={ 12 } />
						) }
					</div>
					{ aiResponseOpen && (
						<div className="plume-review-drawer__ai-strip-body">
							{ aiSummary }
						</div>
					) }
				</div>
			) }

			{ /* Loading interstitial */ }
			{ drawerState === 'loading' && (
				<div
					className="plume-review-drawer__loading"
					role="status"
					aria-live="polite"
				>
					<Loader2 size={ 24 } className="plume-spin" />
					<span>{ __( 'AI is revising…', 'plume' ) }</span>
				</div>
			) }

			{ /* Diff view (with the plan summary as a collapsible header inside
			   the same scroll region) — hidden only while a revision loads. */ }
			{ drawerState !== 'loading' && (
				<>
					{ /* Scrollable diff body */ }
					{ isCreate ? (
						<DraftView
							plan={ currentPlan }
							title={ draftTitle }
							content={ draftContent }
							status={ draftStatus }
							scheduledFor={ scheduledFor }
							isEditing={ isEditingDraft }
							canPublish={ canPublish }
							canSchedule={ canPublish }
							onTitleChange={ setDraftTitle }
							onContentChange={ setDraftContent }
							onStatusChange={ setDraftStatus }
							onScheduleChange={ setScheduledFor }
							extra={ planChanges || previewIndicator }
						/>
					) : (
						<div className="plume-review-drawer__body">
							{ previewStatus !== 'ready' ? (
								previewIndicator
							) : (
								<DiffView
									blocks={ diffBlocks }
									comments={ comments }
									onAddComment={ handleAddComment }
									onSaveComment={ handleSaveComment }
									onDeleteComment={ handleDeleteComment }
									onUnsavedChange={ handleUnsavedChange }
									drawerState={ drawerState }
									header={
										<>
											{ /* First, so an offline warning is the first thing read. */ }
											{ planChanges }
											{ currentPlan.changes ? (
												<div
													className={ `plume-review-drawer__summary${
														summaryOpen
															? ''
															: ' plume-review-drawer__summary--collapsed'
													}` }
												>
													<div
														className="plume-review-drawer__summary-header"
														onClick={ () =>
															setSummaryOpen(
																( v ) => ! v
															)
														}
														role="button"
														tabIndex={ 0 }
														onKeyDown={ ( e ) => {
															if (
																e.key ===
																	'Enter' ||
																e.key === ' '
															) {
																e.preventDefault();
																setSummaryOpen(
																	( v ) => ! v
																);
															}
														} }
														aria-expanded={
															summaryOpen
														}
													>
														<FileText size={ 12 } />
														<span
															style={ {
																flex: 1,
															} }
														>
															{ __(
																'Summary of changes',
																'plume'
															) }
														</span>
														{ summaryOpen ? (
															<ChevronUp
																size={ 12 }
															/>
														) : (
															<ChevronDown
																size={ 12 }
															/>
														) }
													</div>
													{ summaryOpen && (
														<MarkdownContent
															content={
																currentPlan.changes
															}
															className="plume-plan-summary"
														/>
													) }
												</div>
											) : null }
										</>
									}
								/>
							) }
						</div>
					) }

					{ /* General feedback — available from reviewing too, so users can
					   request a revision without first highlighting specific text */ }
					{ ( drawerState === 'reviewing' ||
						drawerState === 'commenting' ) && (
						<div className="plume-review-drawer__feedback">
							<label htmlFor={ `plume-feedback-${ revision }` }>
								{ __( 'Overall feedback', 'plume' ) }
							</label>
							<textarea
								id={ `plume-feedback-${ revision }` }
								value={ generalNote }
								onChange={ ( e ) =>
									setGeneralNote( e.target.value )
								}
								placeholder={ __(
									'Any overall notes for the AI…',
									'plume'
								) }
							/>
						</div>
					) }

					{ /* Footer */ }
					<div className="plume-review-drawer__footer">
						{ drawerState === 'reviewing' && (
							<>
								<button
									type="button"
									className="plume-btn plume-btn--primary"
									onClick={ () => handleApply( false ) }
									disabled={ applyBlocked }
								>
									{ isApplying && (
										<Loader2
											size={ 12 }
											strokeWidth={ 1.5 }
											className="plume-spinner"
											aria-hidden="true"
										/>
									) }
									{ applyLabel }
								</button>
								{ currentPlan.can_always_allow && (
									<button
										type="button"
										className="plume-btn plume-btn--ghost"
										onClick={ () => handleApply( true ) }
										disabled={ applyBlocked }
										title={ __(
											'Approve this and let the assistant make this kind of change without asking from now on.',
											'plume'
										) }
									>
										{ __( 'Always allow', 'plume' ) }
									</button>
								) }
								{ isCreate && (
									<button
										type="button"
										className="plume-btn plume-btn--ghost"
										onClick={ () =>
											setIsEditingDraft( ( v ) => ! v )
										}
									>
										{ isEditingDraft
											? __( 'Done editing', 'plume' )
											: __( 'Edit', 'plume' ) }
									</button>
								) }
								<button
									type="button"
									className="plume-btn plume-btn--ghost"
									onClick={ handleClose }
									disabled={ busy }
								>
									{ __( 'Cancel', 'plume' ) }
								</button>
							</>
						) }

						{ drawerState === 'commenting' && (
							<>
								<button
									type="button"
									className="plume-btn plume-btn--primary"
									onClick={ handleRequestRevision }
									disabled={ ! canRevise }
								>
									{ __( 'Request revision', 'plume' ) }
								</button>
								<button
									type="button"
									className="plume-btn plume-btn--ghost"
									onClick={ handleClose }
									disabled={ busy }
								>
									{ __( 'Cancel', 'plume' ) }
								</button>
								<span className="plume-review-drawer__footer-count">
									{ footerCommentCount }
								</span>
							</>
						) }
					</div>
				</>
			) }
		</>
	);

	if ( isModal ) {
		return (
			<Modal
				title={ getDrawerTitle() }
				size="large"
				shouldCloseOnClickOutside={ false }
				// Without these the modal would fade out and back while busy.
				shouldCloseOnEsc={ ! busy }
				isDismissible={ ! busy }
				// The sidebar class brings the design tokens into the portal.
				className="plume-editor-sidebar plume-review-modal"
				onRequestClose={ handleHide }
			>
				<div className="plume-review-drawer">{ review }</div>
			</Modal>
		);
	}

	return (
		<div
			ref={ drawerRef }
			className="plume-review-drawer"
			style={ { width: drawerWidth } }
			role="complementary"
			aria-label={
				isCreate
					? __( 'Review New Post Drawer', 'plume' )
					: __( 'Review Update Drawer', 'plume' )
			}
		>
			{ /* Resize handle: a focusable separator follows the WAI-ARIA window
			   splitter pattern, which is keyboard-operable via onKeyDown. */ }
			{ /* eslint-disable-next-line jsx-a11y/no-noninteractive-element-interactions */ }
			<div
				className="plume-review-drawer__resize"
				onPointerDown={ handleResizePointerDown }
				onKeyDown={ handleResizeKeyDown }
				role="separator"
				aria-orientation="vertical"
				aria-valuenow={ drawerWidth }
				aria-valuemin={ MIN_WIDTH }
				aria-valuemax={ MAX_WIDTH }
				tabIndex={ 0 }
				title={ __( 'Drag to resize', 'plume' ) }
			>
				<GripVertical size={ 12 } />
			</div>

			{ review }
		</div>
	);
}
