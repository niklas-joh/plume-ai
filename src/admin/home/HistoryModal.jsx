import { Modal } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import ConversationHistory from '../components/Sidebar/ConversationHistory';

/**
 * Past chats, over the screen.
 *
 * @param {Object}   props         Passed to ConversationHistory, plus `onClose`.
 * @param {Function} props.onClose Called when the dialog is closed.
 * @return {ReactElement} The dialog.
 *
 * @example
 * <HistoryModal conversations={ list } activeId={ null } onSelect={ open } onDelete={ remove } onClose={ close } />
 */
export default function HistoryModal( { onClose, ...history } ) {
	return (
		<Modal
			title={ __( 'History', 'plume' ) }
			onRequestClose={ onClose }
			className="plume-history"
		>
			<ConversationHistory { ...history } />
		</Modal>
	);
}
