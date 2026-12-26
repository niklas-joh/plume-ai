import { __, _n, sprintf } from '@wordpress/i18n';
import { X } from 'lucide-react';

/**
 * Top of the review: the title, a line about the current state and the close button.
 *
 * @param {Object}   props
 * @param {string}   props.title             Drawer title. The modal shows its own, so it is left out there.
 * @param {boolean}  props.isModal           Whether the review is shown in a modal.
 * @param {boolean}  props.isCreate          Whether the plan creates a post.
 * @param {number}   props.revision          How many times the plan has been revised.
 * @param {string}   props.drawerState       'reviewing', 'commenting' or 'loading'.
 * @param {string}   props.previewStatus     Status from usePlanPreview.
 * @param {number}   props.changeCount       Number of proposed changes.
 * @param {number}   props.savedCommentCount Number of saved comments.
 * @param {Object}   props.closeButtonRef    Ref for the close button, which takes focus on opening.
 * @param {Function} props.onClose           Called by the close button.
 * @param {boolean}  props.busy              Whether a request is in flight.
 * @return {ReactElement}
 */
export default function ReviewHeader( {
	title,
	isModal,
	isCreate,
	revision,
	drawerState,
	previewStatus,
	changeCount,
	savedCommentCount,
	closeButtonRef,
	onClose,
	busy,
} ) {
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

	return (
		<div
			className={ `plume-review-drawer__header${
				revision > 0 ? ' plume-review-drawer__header--revised' : ''
			}` }
		>
			<div className="plume-review-drawer__header-text">
				{ /* The modal carries the title itself. */ }
				{ ( ! isModal || revision > 0 ) && (
					<p className="plume-review-drawer__title">
						{ ! isModal && title }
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
					onClick={ onClose }
					disabled={ busy }
					aria-label={ __( 'Close drawer', 'plume' ) }
				>
					<X size={ 14 } />
				</button>
			) }
		</div>
	);
}
