import { __, _n, sprintf } from '@wordpress/i18n';
import { Loader2 } from 'lucide-react';

/**
 * The review's buttons: approve while reviewing, ask for a revision while commenting.
 *
 * @param {Object}   props
 * @param {string}   props.drawerState       'reviewing' or 'commenting'.
 * @param {boolean}  props.isCreate          Whether the plan creates a post.
 * @param {boolean}  props.isApplying        Whether the plan is being applied.
 * @param {boolean}  props.applyBlocked      Whether approval is off for now.
 * @param {boolean}  [props.canAlwaysAllow]  Whether to offer Always allow.
 * @param {Function} props.onApply           Called with whether to always allow this kind of change.
 * @param {boolean}  props.isEditing         Whether a new post's draft is being edited.
 * @param {Function} props.onToggleEditing   Called by the Edit button.
 * @param {Function} props.onCancel          Called by Cancel.
 * @param {boolean}  props.busy              Whether a request is in flight.
 * @param {Function} props.onRequestRevision Called by Request revision.
 * @param {boolean}  props.canRevise         Whether there is saved feedback to send.
 * @param {number}   props.savedCommentCount Number of saved comments.
 * @return {ReactElement}
 */
export default function ReviewFooter( {
	drawerState,
	isCreate,
	isApplying,
	applyBlocked,
	canAlwaysAllow,
	onApply,
	isEditing,
	onToggleEditing,
	onCancel,
	busy,
	onRequestRevision,
	canRevise,
	savedCommentCount,
} ) {
	const applyLabel = isCreate
		? __( 'Create post', 'plume' )
		: __( 'Apply update', 'plume' );

	const footerCommentCount = sprintf(
		/* translators: %d: number of saved comments */
		_n( '%d comment', '%d comments', savedCommentCount, 'plume' ),
		savedCommentCount
	);

	return (
		<div className="plume-review-drawer__footer">
			{ drawerState === 'reviewing' && (
				<>
					<button
						type="button"
						className="plume-btn plume-btn--primary"
						onClick={ () => onApply( false ) }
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
					{ canAlwaysAllow && (
						<button
							type="button"
							className="plume-btn plume-btn--ghost"
							onClick={ () => onApply( true ) }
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
							onClick={ onToggleEditing }
						>
							{ isEditing
								? __( 'Done editing', 'plume' )
								: __( 'Edit', 'plume' ) }
						</button>
					) }
					<button
						type="button"
						className="plume-btn plume-btn--ghost"
						onClick={ onCancel }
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
						onClick={ onRequestRevision }
						disabled={ ! canRevise }
					>
						{ __( 'Request revision', 'plume' ) }
					</button>
					<button
						type="button"
						className="plume-btn plume-btn--ghost"
						onClick={ onCancel }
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
	);
}
