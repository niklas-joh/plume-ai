import { Button, Notice } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * The foot of a settings tab: one button for everything changed above it.
 *
 * It stays in view while there is something to save, so nobody has to scroll to
 * the end of a long tab to find out.
 *
 * @param {Object}   props
 * @param {boolean}  props.dirty     Whether this tab has unsaved changes.
 * @param {boolean}  props.saving    Whether this tab is being saved.
 * @param {boolean}  [props.waiting] Whether a save of either tab is running.
 * @param {boolean}  props.failed    Whether the last save of this tab failed.
 * @param {boolean}  [props.blocked] Whether the changes cannot be saved as they are.
 * @param {Function} props.onSave    Saves the changes.
 * @return {ReactElement}
 *
 * @example
 * <SaveBar dirty saving={ false } failed={ false } onSave={ save } />
 */
export default function SaveBar( {
	dirty,
	saving,
	waiting = false,
	failed,
	blocked = false,
	onSave,
} ) {
	return (
		<div
			className={ `plume-save-bar${
				dirty ? ' plume-save-bar--dirty' : ''
			}` }
		>
			{ failed && dirty && (
				<Notice status="error" isDismissible={ false }>
					{ __(
						'Your changes could not be saved. They are still here, so you can try again.',
						'plume'
					) }
				</Notice>
			) }
			<Button
				variant="primary"
				isBusy={ saving }
				disabled={ ! dirty || waiting || blocked }
				accessibleWhenDisabled
				onClick={ onSave }
				__next40pxDefaultSize
			>
				{ __( 'Save changes', 'plume' ) }
			</Button>
			<span role="status">
				{ dirty ? __( 'You have unsaved changes.', 'plume' ) : '' }
			</span>
		</div>
	);
}
