import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { ChevronDown } from 'lucide-react';
import './design-button.css';

/**
 * Names the design in use and opens the designer.
 *
 * @example
 * <DesignButton name="Clear" swatch="#3858e9" onClick={ open } />
 *
 * @param {Object}   props
 * @param {string}   props.name       The design's name.
 * @param {string}   props.swatch     Colour shown beside the name.
 * @param {boolean}  [props.disabled] While a choice is being saved.
 * @param {Function} props.onClick    Opens the designer.
 * @return {ReactElement}
 */
export default function DesignButton( {
	name,
	swatch,
	disabled = false,
	onClick,
} ) {
	return (
		<Button
			className="plume-design-button"
			onClick={ onClick }
			disabled={ disabled }
			accessibleWhenDisabled
			aria-haspopup="dialog"
			aria-label={ sprintf(
				/* translators: %s: name of a page design, such as Mosaic. */
				__( 'Design: %s. Change design', 'plume' ),
				name
			) }
		>
			<span
				className="plume-design-button__swatch"
				style={ { backgroundColor: swatch } }
				aria-hidden="true"
			/>
			<span className="plume-design-button__prefix">
				{ __( 'Design:', 'plume' ) }
			</span>
			<span className="plume-design-button__name">{ name }</span>
			<ChevronDown size={ 14 } strokeWidth={ 1.75 } aria-hidden="true" />
		</Button>
	);
}
