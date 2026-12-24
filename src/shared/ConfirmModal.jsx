import { Button, Modal } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import './confirm-modal.css';

/**
 * A question to answer before something is replaced or removed.
 *
 * Closing the dialog, by Escape or its close button, counts as Cancel.
 *
 * @param {Object}   props
 * @param {string}   props.title           The question.
 * @param {string}   props.children        What happens if the person goes on.
 * @param {string}   props.confirmLabel    Label of the button that goes on.
 * @param {Function} props.onConfirm       Called when the person goes on.
 * @param {Function} props.onCancel        Called when the person backs out.
 * @param {boolean}  [props.isDestructive] Whether going on removes something.
 * @return {ReactElement}
 *
 * @example
 * <ConfirmModal
 *     title={ __( 'Write new suggestions?', 'plume' ) }
 *     confirmLabel={ __( 'Write new', 'plume' ) }
 *     onConfirm={ generate }
 *     onCancel={ () => setAsking( false ) }
 * >
 *     { __( 'Plume writes all four fields again.', 'plume' ) }
 * </ConfirmModal>
 */
export default function ConfirmModal( {
	title,
	children,
	confirmLabel,
	onConfirm,
	onCancel,
	isDestructive = false,
} ) {
	return (
		<Modal
			size="small"
			title={ title }
			onRequestClose={ onCancel }
			className="plume-confirm-modal"
		>
			<p>{ children }</p>
			<div className="plume-modal-actions">
				<Button variant="tertiary" onClick={ onCancel }>
					{ __( 'Cancel', 'plume' ) }
				</Button>
				<Button
					variant="primary"
					isDestructive={ isDestructive }
					onClick={ onConfirm }
				>
					{ confirmLabel }
				</Button>
			</div>
		</Modal>
	);
}
