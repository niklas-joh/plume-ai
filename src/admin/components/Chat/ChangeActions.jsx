import { __ } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import { Eye, Pencil, Trash2 } from 'lucide-react';

/**
 * The buttons under a change shown beside the chat. On a phone all but Apply are
 * icons.
 *
 * @example
 * <ChangeActions isPhone={ false } held={ false } locked={ false } isSaving={ false } previewUrl={ url } editUrl={ editUrl } applyLabel="Apply update" onDiscard={ ask } onApply={ apply } />
 *
 * @param {Object}   props
 * @param {boolean}  props.isPhone      Whether the window is the size of a phone's.
 * @param {boolean}  props.held         Nothing may be discarded now.
 * @param {boolean}  props.locked       Nothing may be applied now.
 * @param {boolean}  props.isSaving     The change is being saved.
 * @param {string}   [props.previewUrl] The changed page in the theme, when it can be shown.
 * @param {string}   [props.editUrl]    The editor's address.
 * @param {Object}   [props.editProps]  Anything else the link to the editor takes.
 * @param {string}   props.applyLabel   What Apply says.
 * @param {Function} props.onDiscard    Called to ask about discarding.
 * @param {Function} props.onApply      Called to apply.
 * @return {ReactElement}
 */
export default function ChangeActions( {
	isPhone,
	held,
	locked,
	isSaving,
	previewUrl,
	editUrl,
	editProps,
	applyLabel,
	onDiscard,
	onApply,
} ) {
	// An icon with its words as the label on a phone, the words elsewhere.
	const said = ( Icon, words ) => ( {
		icon: isPhone ? <Icon size={ 20 } /> : undefined,
		label: isPhone ? words : undefined,
		children: isPhone ? null : words,
	} );

	return (
		<div className="plume-draft-pane__actions">
			<Button
				className="plume-draft-pane__discard"
				variant="tertiary"
				disabled={ held }
				accessibleWhenDisabled
				onClick={ onDiscard }
				{ ...said( Trash2, __( 'Discard', 'plume' ) ) }
			/>
			{ previewUrl && (
				<Button
					variant="tertiary"
					href={ previewUrl }
					target="_blank"
					rel="noreferrer"
					{ ...said( Eye, __( 'Preview', 'plume' ) ) }
				/>
			) }
			{ editUrl && (
				<Button
					variant={ isPhone ? 'tertiary' : 'secondary' }
					href={ editUrl }
					target="_blank"
					rel="noreferrer"
					{ ...editProps }
					{ ...said( Pencil, __( 'Edit in the editor', 'plume' ) ) }
				/>
			) }
			<Button
				variant="primary"
				isBusy={ isSaving }
				disabled={ locked }
				accessibleWhenDisabled
				onClick={ onApply }
			>
				{ applyLabel }
			</Button>
		</div>
	);
}
