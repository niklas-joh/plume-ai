import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { FileText, Pencil, X, Loader2 } from 'lucide-react';
import NextSteps from '../../../shared/NextSteps';
import { CHAT_ACTIONS, stepsForAction } from './chatPostActions';
import { SURFACE_ADMIN_CHAT } from '../../../shared/surfaces';
import { recordNextStepClick } from '../../../shared/telemetry';

const STATUS_LABELS = {
	draft: __( 'Draft', 'plume' ),
	publish: __( 'Published', 'plume' ),
	pending: __( 'Pending review', 'plume' ),
	future: __( 'Scheduled', 'plume' ),
};

/**
 * Inline approval card rendered below an AI message when the model proposes a post plan.
 *
 * Displays the plan title, outline (or changes for updates), and post status.
 * The user can create/update the post, edit the plan details before confirming, or dismiss.
 * Once done, the card offers the same next steps as a reply that changed a post
 * (see chatPostActions.js): the editor and, for posts and pages, the SEO screen.
 *
 * @param {Object}   props
 * @param {Object}   props.plan         Pending plan from the REST response.
 * @param {string}   props.plan.id        Plan identifier (used to call the execute endpoint).
 * @param {string}   props.plan.plan_type 'create' or 'update'.
 * @param {string}   [props.plan.title]       Post title (create plans).
 * @param {string}   [props.plan.outline]     Brief outline shown on the card (create plans).
 * @param {string}   [props.plan.content]     Full post body to create on approval (create plans).
 * @param {number}   [props.plan.post_id]     Source post ID (update plans).
 * @param {string}   [props.plan.changes]     Human-readable change summary shown on the card (update plans).
 * @param {string}   [props.plan.new_content] Full updated post content to apply (update plans).
 * @param {string}   [props.plan.new_title]   Updated post title, if changing (update plans).
 * @param {string}   [props.plan.post_status] Publication status. The user may also pick `future` (scheduled) on the card; the model never proposes it.
 * @param {string}   [props.plan.post_type]   Post type.
 * @param {boolean}  [props.plan.can_always_allow] Whether the signed-in user may change what the assistant does without asking (administrators). Shows the Always allow button.
 * @param {Function} props.onDismiss     Called when the user dismisses the card; the parent discards the plan on the server.
 * @return {ReactElement}
 *
 * @example
 * <PlanCard plan={ pending_plan } onDismiss={ () => clearPlan() } />
 */
export default function PlanCard( { plan, onDismiss } ) {
	const isUpdate = plan.plan_type === 'update';

	// A Contributor holds edit_posts but not publish_posts, so the server would
	// reject a publish they were allowed to pick here. Offer only what they can do.
	const canPublish =
		window.plumeData?.publishCaps?.[ plan.post_type ?? 'post' ] !== false;

	// Scheduling is for new posts. An update usually targets a live post, which
	// the server will not take offline until a later date.
	const canSchedule = canPublish && ! isUpdate;

	const [ isEditing, setIsEditing ] = useState( false );
	const [ editTitle, setEditTitle ] = useState(
		isUpdate ? ( plan.new_title ?? '' ) : ( plan.title ?? '' )
	);
	const [ editContent, setEditContent ] = useState(
		isUpdate
			? ( plan.new_content ?? '' )
			: ( plan.content ?? plan.outline ?? '' )
	);
	const [ editStatus, setEditStatus ] = useState(
		plan.post_status || 'draft'
	);

	// A schedule is only ever chosen here, by the signed-in user, in the site's
	// time zone (2026-12-24T09:30). The server checks the time and the permission.
	const [ scheduleAt, setScheduleAt ] = useState( '' );
	const scheduling = editStatus === 'future';

	const [ isExecuting, setIsExecuting ] = useState( false );
	const [ editUrl, setEditUrl ] = useState( null );
	const [ postId, setPostId ] = useState( null );
	const [ resultStatus, setResultStatus ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ allowedAlways, setAllowedAlways ] = useState( false );

	/**
	 * Approve the plan, and optionally switch this kind of change to approve all.
	 *
	 * @param {boolean} alwaysAllow Also let the assistant make this kind of change without asking.
	 */
	async function handleConfirm( alwaysAllow = false ) {
		setIsExecuting( true );
		setError( null );
		try {
			const body = isUpdate
				? {
						new_content: editContent,
						new_title: editTitle !== '' ? editTitle : undefined,
						status: editStatus,
						post_date: scheduling ? scheduleAt : undefined,
						always_allow: alwaysAllow ? true : undefined,
					}
				: {
						title: editTitle,
						content: editContent,
						status: editStatus,
						post_date: scheduling ? scheduleAt : undefined,
						always_allow: alwaysAllow ? true : undefined,
					};

			const result = await apiFetch( {
				path: `/plume/v1/plans/${ plan.id }/execute`,
				method: 'POST',
				data: body,
			} );
			setEditUrl( result.edit_url );
			setPostId( result.post_id );
			setResultStatus( result.status ?? null );
			// Only say so when the server confirms it changed the list.
			setAllowedAlways( alwaysAllow && !! result.permissions );
		} catch ( err ) {
			setError(
				err?.message ??
					__( 'Something went wrong. Please try again.', 'plume' )
			);
		} finally {
			setIsExecuting( false );
		}
	}

	const confirmLabel = isUpdate
		? __( 'Apply update', 'plume' )
		: __( 'Create post', 'plume' );

	if ( editUrl ) {
		// Single source for the status line and steps, so the "Post created/updated."
		// copy cannot drift from chatPostActions.js.
		// CHAT_ACTIONS values double as next_step_click triggers.
		const doneAction = isUpdate
			? CHAT_ACTIONS.POST_UPDATED
			: CHAT_ACTIONS.POST_CREATED;
		const done = stepsForAction( {
			action: doneAction,
			post_id: postId,
			post_type: plan.post_type ?? 'post',
			edit_url: editUrl,
		} );
		return (
			<div className="plume-plan-card plume-plan-card--done">
				<span className="plume-plan-card__done-text">
					{ resultStatus === 'future'
						? sprintf(
								/* translators: %s: the date and time the post will be published, in the site's time zone. */
								__( 'Post scheduled for %s.', 'plume' ),
								scheduleAt.replace( 'T', ' ' )
							)
						: done.message }
				</span>
				{ allowedAlways && (
					<span className="plume-plan-card__done-text">
						{ __(
							'From now on the assistant makes this kind of change without asking. You can change that in Settings.',
							'plume'
						) }
					</span>
				) }
				{ /* A direct child with --inline, for the done-state layout in
				next-steps.css. The status line is the span above, so no message. */ }
				<NextSteps
					className="plume-next-steps--inline"
					buttonClassName="plume-btn plume-btn--ghost plume-btn--sm"
					steps={ done.steps }
					onStepClick={ ( step ) =>
						recordNextStepClick(
							SURFACE_ADMIN_CHAT,
							step.key,
							doneAction
						)
					}
				/>
			</div>
		);
	}

	return (
		<div className="plume-plan-card">
			<div className="plume-plan-card__header">
				<FileText size={ 13 } strokeWidth={ 1.5 } />
				<span className="plume-plan-card__label">
					{ isUpdate
						? __( 'Proposed update', 'plume' )
						: __( 'New post', 'plume' ) }
				</span>
				{ ! isUpdate && plan.post_type && plan.post_type !== 'post' && (
					<span className="plume-plan-card__type-badge">
						{ plan.post_type }
					</span>
				) }
				<button
					className="plume-btn plume-btn--ghost plume-btn--icon plume-plan-card__dismiss"
					onClick={ onDismiss }
					aria-label={ __( 'Dismiss plan', 'plume' ) }
					type="button"
				>
					<X size={ 12 } strokeWidth={ 1.5 } />
				</button>
			</div>

			<div className="plume-plan-card__body">
				{ isEditing ? (
					<>
						<label
							htmlFor="plume-plan-edit-title"
							className="plume-plan-card__field"
						>
							<span>{ __( 'Title', 'plume' ) }</span>
							<input
								id="plume-plan-edit-title"
								type="text"
								value={ editTitle }
								onChange={ ( e ) =>
									setEditTitle( e.target.value )
								}
								className="plume-input"
							/>
						</label>
						<label
							htmlFor="plume-plan-edit-outline"
							className="plume-plan-card__field"
						>
							<span>
								{ isUpdate
									? __( 'Updated content', 'plume' )
									: __( 'Content', 'plume' ) }
							</span>
							<textarea
								id="plume-plan-edit-outline"
								value={ editContent }
								onChange={ ( e ) =>
									setEditContent( e.target.value )
								}
								rows={ 3 }
								className="plume-input"
							/>
						</label>
						<label
							htmlFor="plume-plan-edit-status"
							className="plume-plan-card__field plume-plan-card__field--inline"
						>
							<span>{ __( 'Status', 'plume' ) }</span>
							<select
								id="plume-plan-edit-status"
								value={ editStatus }
								onChange={ ( e ) =>
									setEditStatus( e.target.value )
								}
								className="plume-input"
							>
								<option value="draft">
									{ __( 'Draft', 'plume' ) }
								</option>
								{ canPublish && (
									<option value="publish">
										{ __( 'Published', 'plume' ) }
									</option>
								) }
								{ canSchedule && (
									<option value="future">
										{ __( 'Scheduled', 'plume' ) }
									</option>
								) }
								<option value="pending">
									{ __( 'Pending review', 'plume' ) }
								</option>
							</select>
						</label>
						{ scheduling && (
							<label
								htmlFor="plume-plan-edit-schedule"
								className="plume-plan-card__field plume-plan-card__field--inline"
							>
								<span>{ __( 'Publish on', 'plume' ) }</span>
								<input
									id="plume-plan-edit-schedule"
									type="datetime-local"
									value={ scheduleAt }
									onChange={ ( e ) =>
										setScheduleAt( e.target.value )
									}
									className="plume-input"
								/>
							</label>
						) }
					</>
				) : (
					<>
						{ ! isUpdate && (
							<p className="plume-plan-card__title">
								{ plan.title }
							</p>
						) }
						{ isUpdate && plan.changes && (
							<p className="plume-plan-card__outline">
								{ plan.changes }
							</p>
						) }
						{ ! isUpdate && plan.outline && (
							<p className="plume-plan-card__outline">
								{ plan.outline }
							</p>
						) }
						{ plan.post_status && (
							<span className="plume-plan-card__status-badge">
								{ STATUS_LABELS[ plan.post_status ] ||
									plan.post_status }
							</span>
						) }
					</>
				) }
			</div>

			{ error && <p className="plume-plan-card__error">{ error }</p> }

			<div className="plume-plan-card__actions">
				<button
					className="plume-btn plume-btn--primary plume-btn--sm"
					onClick={ () => handleConfirm( false ) }
					disabled={ isExecuting || ( scheduling && ! scheduleAt ) }
					type="button"
				>
					{ isExecuting ? (
						<Loader2
							size={ 12 }
							strokeWidth={ 1.5 }
							className="plume-spinner"
						/>
					) : (
						confirmLabel
					) }
				</button>
				{ plan.can_always_allow && (
					<button
						className="plume-btn plume-btn--ghost plume-btn--sm"
						onClick={ () => handleConfirm( true ) }
						disabled={
							isExecuting || ( scheduling && ! scheduleAt )
						}
						title={ __(
							'Approve this and let the assistant make this kind of change without asking from now on.',
							'plume'
						) }
						type="button"
					>
						{ __( 'Always allow', 'plume' ) }
					</button>
				) }
				{ canSchedule && ! scheduling && (
					<button
						className="plume-btn plume-btn--ghost plume-btn--sm"
						onClick={ () => {
							setEditStatus( 'future' );
							setIsEditing( true );
						} }
						type="button"
					>
						{ __( 'Schedule', 'plume' ) }
					</button>
				) }
				<button
					className="plume-btn plume-btn--ghost plume-btn--sm"
					onClick={ () => {
						if ( isEditing && scheduling ) {
							// Closing the editor drops an unfinished schedule.
							setEditStatus( plan.post_status || 'draft' );
						}
						setIsEditing( ( v ) => ! v );
					} }
					type="button"
				>
					<Pencil size={ 12 } strokeWidth={ 1.5 } />
					{ isEditing
						? __( 'Cancel edit', 'plume' )
						: __( 'Edit', 'plume' ) }
				</button>
			</div>
		</div>
	);
}
