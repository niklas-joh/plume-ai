import { useCallback, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';
import { Modal, Notice } from '@wordpress/components';
import { getErrorMessage } from '../../../src/shared/errors';
import { isSafeHref } from '../../../src/shared/safeHref';
import ReviewPanel from '../inbox/ReviewPanel';

/**
 * The review panel from Activity, in a dialog, for one proposed post.
 *
 * Approve, Approve and edit and Reject call the same inbox routes the Activity screen uses, so the
 * server checks everything again as the person deciding. Nothing about a decision is kept here.
 *
 * @param {Object}   props
 * @param {number}   props.id       Proposal id.
 * @param {Object}   props.inbox    State and controls from `useInbox()`.
 * @param {Function} props.onClose  Called when the dialog is closed without a decision.
 * @param {Function} props.onDecided Called after a decision, with `approved` or `rejected`.
 * @return {ReactElement} The dialog.
 */
export default function ProposalDialog( { id, inbox, onClose, onDecided } ) {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	// The date the panel showed. Approving sends it back, so a date moved since is not approved unseen.
	const shownDate = useRef( '' );
	const load = useCallback(
		async ( proposalId ) => {
			const item = await inbox.detail( proposalId );
			shownDate.current = item?.scheduledFor ?? '';
			return item;
		},
		[ inbox.detail ] // eslint-disable-line react-hooks/exhaustive-deps
	);

	const decide = useCallback(
		async ( action, thenEdit = false ) => {
			setBusy( true );
			setError( null );
			try {
				const body =
					'approve' === action
						? await inbox.approve( id, shownDate.current )
						: await inbox.reject( id );
				if ( null === body ) {
					return;
				}
				if ( thenEdit && isSafeHref( body.editUrl ) ) {
					window.location.assign( body.editUrl );
					return;
				}
				speak(
					'approve' === action
						? __( 'Approved. The post is scheduled.', 'plume-pro' )
						: __( 'Rejected. Nothing was changed.', 'plume-pro' )
				);
				onDecided( 'approve' === action ? 'approved' : 'rejected' );
			} catch ( thrown ) {
				setError( thrown );
				inbox.reload();
			} finally {
				setBusy( false );
			}
		},
		[ inbox, id, onDecided ]
	);

	return (
		<Modal
			title={ __( 'Proposed post', 'plume-pro' ) }
			onRequestClose={ onClose }
			className="plume-calendar__dialog"
		>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ getErrorMessage(
						error,
						__( 'Could not decide that change.', 'plume-pro' )
					) }
				</Notice>
			) }
			<ReviewPanel
				id={ id }
				load={ load }
				busy={ busy }
				onApprove={ () => decide( 'approve' ) }
				onApproveEdit={ () => decide( 'approve', true ) }
				onReject={ () => decide( 'reject' ) }
				onClose={ onClose }
			/>
		</Modal>
	);
}
