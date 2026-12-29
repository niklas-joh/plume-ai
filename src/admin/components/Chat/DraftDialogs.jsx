import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, DateTimePicker, Modal } from '@wordpress/components';
import { getSettings } from '@wordpress/date';
import { pickerStart } from './draftChoices';

/**
 * The buttons of a dialog: go back, or go on.
 *
 * @param {Object}   props
 * @param {string}   props.back          Label of the button that closes.
 * @param {string}   props.confirm       Label of the button that goes on.
 * @param {Function} props.onBack        Called to close.
 * @param {Function} props.onConfirm     Called to go on.
 * @param {boolean}  props.isDestructive Whether going on removes something.
 * @return {ReactElement}
 */
function Choice( { back, confirm, onBack, onConfirm, isDestructive = false } ) {
	return (
		<div className="plume-draft-dialog__buttons">
			<Button variant="tertiary" onClick={ onBack }>
				{ back }
			</Button>
			<Button
				variant="primary"
				isDestructive={ isDestructive }
				onClick={ onConfirm }
			>
				{ confirm }
			</Button>
		</div>
	);
}

/**
 * The questions asked before a draft is published, scheduled or thrown away.
 *
 * @example
 * <DraftDialogs open="discard" onClose={ close } onPublish={ publish } onSchedule={ schedule } onDiscard={ discard } />
 *
 * @param {Object}   props
 * @param {?string}  props.open       'publish', 'schedule', 'discard' or null.
 * @param {string}   [props.date]     Date asked for, which the picker starts on.
 * @param {Function} props.onClose    Called to close without doing anything.
 * @param {Function} props.onPublish  Called to publish now.
 * @param {Function} props.onSchedule Called with `YYYY-MM-DDTHH:mm:ss` in the site's time zone.
 * @param {Function} props.onDiscard  Called to remove the draft.
 * @param {Object}   [props.discard]  `{title, keep}` wording, where something else is discarded.
 * @return {?ReactElement}
 */
export default function DraftDialogs( {
	open,
	date,
	onClose,
	onPublish,
	onSchedule,
	onDiscard,
	discard,
} ) {
	const [ picked, setPicked ] = useState( null );

	if ( open === 'publish' ) {
		return (
			<Modal
				title={ __( 'Publish this post now?', 'plume' ) }
				size="small"
				onRequestClose={ onClose }
			>
				<Choice
					back={ __( 'Cancel', 'plume' ) }
					confirm={ __( 'Publish', 'plume' ) }
					onBack={ onClose }
					onConfirm={ onPublish }
				/>
			</Modal>
		);
	}
	if ( open === 'discard' ) {
		return (
			<Modal
				title={ discard?.title ?? __( 'Discard this draft?', 'plume' ) }
				size="small"
				onRequestClose={ onClose }
			>
				<Choice
					back={ discard?.keep ?? __( 'Keep draft', 'plume' ) }
					confirm={ __( 'Discard', 'plume' ) }
					onBack={ onClose }
					onConfirm={ onDiscard }
					isDestructive
				/>
			</Modal>
		);
	}
	if ( open === 'schedule' ) {
		const current = picked ?? pickerStart( date );
		// A 12 hour clock where the site's own time format names am or pm.
		const is12Hour = /a(?!\\)/i.test(
			String( getSettings().formats.time ).replace( /\\./g, '' )
		);
		return (
			<Modal
				title={ __( 'Schedule post', 'plume' ) }
				onRequestClose={ onClose }
			>
				<DateTimePicker
					currentDate={ current }
					onChange={ setPicked }
					is12Hour={ is12Hour }
				/>
				<Choice
					back={ __( 'Cancel', 'plume' ) }
					confirm={ __( 'Schedule', 'plume' ) }
					onBack={ onClose }
					onConfirm={ () => onSchedule( current ) }
				/>
			</Modal>
		);
	}
	return null;
}
