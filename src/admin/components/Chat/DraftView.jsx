import { __ } from '@wordpress/i18n';
import DraftText from './DraftText';

const STATUS_LABELS = {
	draft: __( 'Draft', 'plume' ),
	publish: __( 'Published', 'plume' ),
	pending: __( 'Pending review', 'plume' ),
	future: __( 'Scheduled', 'plume' ),
};

/**
 * The whole post the assistant proposes, as it will read, for the review drawer.
 *
 * Shows the title and the full body rendered, or, while editing, a title field
 * and a body field big enough to work in. The publish settings sit below, so
 * they stay in view while reading.
 *
 * @param {Object}   props
 * @param {Object}   props.plan             Pending "create" plan from the REST response.
 * @param {string}   props.title            Title to show or edit.
 * @param {string}   props.content          Post body (Markdown) to show or edit.
 * @param {?string}  [props.savedContent]   The body as it would be saved, read in place of `content`.
 * @param {string}   props.status           Chosen publication status.
 * @param {string}   props.scheduledFor      Chosen publish date and time (`2026-12-24T09:30`), site time.
 * @param {boolean}  props.isEditing        Whether the title and body are editable.
 * @param {boolean}  props.canPublish       Whether the user may publish this post type.
 * @param {boolean}  props.canSchedule      Whether the user may schedule this post.
 * @param {Function} props.onTitleChange    Called with the new title.
 * @param {Function} props.onContentChange  Called with the new body.
 * @param {Function} props.onStatusChange   Called with the new status.
 * @param {Function} props.onScheduleChange Called with the new date and time.
 * @param {ReactNode} [props.extra]         Shown under the body, reading or editing, such as the extra fields saved with the post.
 * @return {ReactElement}
 */
export default function DraftView( {
	plan,
	title,
	content,
	savedContent = null,
	status,
	scheduledFor,
	isEditing,
	canPublish,
	canSchedule,
	onTitleChange,
	onContentChange,
	onStatusChange,
	onScheduleChange,
	extra = null,
} ) {
	const showsType = plan.post_type && plan.post_type !== 'post';

	return (
		<>
			<div className="plume-review-drawer__body plume-draft">
				{ isEditing ? (
					<>
						<label
							htmlFor="plume-draft-title"
							className="plume-draft__field"
						>
							<span>{ __( 'Title', 'plume' ) }</span>
							<input
								id="plume-draft-title"
								type="text"
								value={ title }
								onChange={ ( e ) =>
									onTitleChange( e.target.value )
								}
								className="plume-input"
							/>
						</label>
						<label
							htmlFor="plume-draft-content"
							className="plume-draft__field plume-draft__field--grow"
						>
							<span>{ __( 'Content', 'plume' ) }</span>
							<textarea
								id="plume-draft-content"
								value={ content }
								onChange={ ( e ) =>
									onContentChange( e.target.value )
								}
								className="plume-input plume-draft__textarea"
							/>
						</label>
					</>
				) : (
					<>
						<div className="plume-draft__meta">
							<span className="plume-plan-card__status-badge">
								{ STATUS_LABELS[ status ] || status }
							</span>
							{ showsType && (
								<span className="plume-plan-card__type-badge">
									{ plan.post_type }
								</span>
							) }
						</div>
						<DraftText
							title={ title }
							outline={ plan.outline }
							content={ content }
							savedContent={ savedContent }
						/>
					</>
				) }
				{ extra }
			</div>

			<div className="plume-draft__settings">
				<label
					htmlFor="plume-draft-status"
					className="plume-draft__field plume-draft__field--inline"
				>
					<span>{ __( 'Status', 'plume' ) }</span>
					<select
						id="plume-draft-status"
						value={ status }
						onChange={ ( e ) => onStatusChange( e.target.value ) }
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
				{ status === 'future' && (
					<label
						htmlFor="plume-draft-schedule"
						className="plume-draft__field plume-draft__field--inline"
					>
						<span>{ __( 'Publish on', 'plume' ) }</span>
						<input
							id="plume-draft-schedule"
							required
							type="datetime-local"
							value={ scheduledFor }
							onChange={ ( e ) =>
								onScheduleChange( e.target.value )
							}
							className="plume-input"
						/>
					</label>
				) }
			</div>
		</>
	);
}
