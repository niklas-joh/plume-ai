import { useId, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, TextControl } from '@wordpress/components';
import { NAME_LENGTH } from './designs';

/**
 * One adjustment, as a row of choices of which one is picked.
 *
 * @param {Object}   props
 * @param {string}   props.legend   What is being chosen.
 * @param {Array}    props.options  `{ value, label }` for each choice.
 * @param {string}   props.value    The choice in use.
 * @param {Function} props.onChange Called with the new value.
 * @return {ReactElement}
 */
function Segments( { legend, options, value, onChange } ) {
	const name = useId();

	return (
		<fieldset className="plume-adjust__group">
			<legend>{ legend }</legend>
			<div className="plume-adjust__segments">
				{ options.map( ( option ) => (
					<label key={ option.value } htmlFor={ name + option.value }>
						<input
							id={ name + option.value }
							type="radio"
							name={ name }
							checked={ value === option.value }
							onChange={ () => onChange( option.value ) }
						/>
						<span>{ option.label }</span>
					</label>
				) ) }
			</div>
		</fieldset>
	);
}

/**
 * The theme's colours a design can take as its brand colour.
 *
 * @param {Object}   props
 * @param {string}   props.own      The theme's own accent, as `#rrggbb`.
 * @param {Array}    props.colours  `{ slug, name, hex }` for each other choice.
 * @param {string}   props.value    Slug in use, empty for the theme's own.
 * @param {Function} props.onChange Called with the new slug.
 * @return {ReactElement}
 */
function Colours( { own, colours, value, onChange } ) {
	const name = useId();
	// A colour the theme no longer has is drawn as the theme's own.
	const inUse = colours.some( ( colour ) => colour.slug === value )
		? value
		: '';
	const options = [
		{ slug: '', name: __( 'Theme’s own colour', 'plume' ), hex: own },
		...colours,
	];

	return (
		<fieldset className="plume-adjust__group">
			<legend>
				{ __( 'Colour', 'plume' ) }{ ' ' }
				<span className="plume-adjust__hint">
					{ __( 'from your theme', 'plume' ) }
				</span>
			</legend>
			<div className="plume-adjust__colours">
				{ options.map( ( colour ) => (
					<label
						key={ colour.slug }
						htmlFor={ name + colour.slug }
						title={ colour.name }
					>
						<input
							id={ name + colour.slug }
							type="radio"
							name={ name }
							checked={ inUse === colour.slug }
							onChange={ () => onChange( colour.slug ) }
						/>
						<span style={ { backgroundColor: colour.hex } } />
						<span className="screen-reader-text">
							{ colour.name }
						</span>
					</label>
				) ) }
			</div>
		</fieldset>
	);
}

/**
 * The four adjustments to the design picked, and keeping the result as one of
 * the site's own designs.
 *
 * @example
 * <AdjustPanel design={ design } settings={ settings } onChange={ set } … />
 *
 * @param {Object}   props
 * @param {Object}   props.design   The design picked: `id`, `name` and `saved`.
 * @param {Object}   props.settings Its settings as adjusted.
 * @param {Object}   props.defaults What its look does for spacing and headings.
 * @param {string}   props.own      The theme's own accent.
 * @param {Array}    props.colours  The theme's other colours.
 * @param {string}   props.name     Name to save under.
 * @param {boolean}  props.isBusy   While something is being saved.
 * @param {Function} props.onChange Called with the changed setting and value.
 * @param {Function} props.onName   Called with the name as typed.
 * @param {Function} props.onSave   Saves: a new design, or changes to a saved one.
 * @param {Function} props.onCopy   Saves a saved design as a new one.
 * @param {Function} props.onDelete Deletes a saved design.
 * @return {ReactElement}
 */
export default function AdjustPanel( {
	design,
	settings,
	defaults,
	own,
	colours,
	name,
	isBusy,
	onChange,
	onName,
	onSave,
	onCopy,
	onDelete,
} ) {
	const [ isConfirming, setIsConfirming ] = useState( false );
	const unnamed = ! name.trim();

	// A value the look already has is written as no adjustment.
	const twoWay = ( key ) => ( {
		value: settings[ key ] || defaults[ key ],
		onChange: ( value ) =>
			onChange( key, value === defaults[ key ] ? '' : value ),
	} );

	return (
		<>
			<h2 className="plume-designer__heading">
				{ sprintf(
					/* translators: %s: name of a page design, such as Mosaic. */
					__( 'Adjust %s', 'plume' ),
					design.name
				) }
			</h2>
			{ colours.length > 0 && (
				<Colours
					own={ own }
					colours={ colours }
					value={ settings.colour }
					onChange={ ( value ) => onChange( 'colour', value ) }
				/>
			) }
			<Segments
				legend={ __( 'Corners', 'plume' ) }
				options={ [
					{ value: '', label: __( 'Usual', 'plume' ) },
					{ value: 'square', label: __( 'Square', 'plume' ) },
					{ value: 'soft', label: __( 'Soft', 'plume' ) },
					{ value: 'round', label: __( 'Round', 'plume' ) },
				] }
				value={ settings.corners }
				onChange={ ( value ) => onChange( 'corners', value ) }
			/>
			<Segments
				legend={ __( 'Spacing', 'plume' ) }
				options={ [
					{ value: 'compact', label: __( 'Compact', 'plume' ) },
					{ value: 'roomy', label: __( 'Roomy', 'plume' ) },
				] }
				{ ...twoWay( 'spacing' ) }
			/>
			<Segments
				legend={ __( 'Headings', 'plume' ) }
				options={ [
					{ value: 'regular', label: __( 'Regular', 'plume' ) },
					{ value: 'large', label: __( 'Large', 'plume' ) },
				] }
				{ ...twoWay( 'headings' ) }
			/>
			<div className="plume-adjust__save">
				<TextControl
					__next40pxDefaultSize
					label={
						design.saved
							? __( 'Name', 'plume' )
							: __( 'Save as my design', 'plume' )
					}
					value={ name }
					maxLength={ NAME_LENGTH }
					onChange={ onName }
				/>
				<Button
					__next40pxDefaultSize
					variant="secondary"
					disabled={ isBusy || unnamed }
					accessibleWhenDisabled
					onClick={ onSave }
				>
					{ design.saved
						? __( 'Save changes', 'plume' )
						: __( 'Save', 'plume' ) }
				</Button>
				{ design.saved && ! isConfirming && (
					<div className="plume-adjust__more">
						<Button
							__next40pxDefaultSize
							variant="tertiary"
							disabled={ isBusy || unnamed }
							accessibleWhenDisabled
							onClick={ onCopy }
						>
							{ __( 'Save as a new design', 'plume' ) }
						</Button>
						<Button
							__next40pxDefaultSize
							variant="tertiary"
							isDestructive
							disabled={ isBusy }
							accessibleWhenDisabled
							onClick={ () => setIsConfirming( true ) }
						>
							{ __( 'Delete', 'plume' ) }
						</Button>
					</div>
				) }
				{ design.saved && isConfirming && (
					<div
						className="plume-adjust__confirm"
						role="group"
						aria-label={ __( 'Delete this design?', 'plume' ) }
					>
						<p>
							{ sprintf(
								/* translators: %s: name of a saved page design. */
								__(
									'Delete “%s”? Pages already made keep how they look.',
									'plume'
								),
								design.name
							) }
						</p>
						<Button
							__next40pxDefaultSize
							variant="primary"
							isDestructive
							// The button just pressed has gone, so focus moves here.
							// eslint-disable-next-line jsx-a11y/no-autofocus
							autoFocus
							disabled={ isBusy }
							accessibleWhenDisabled
							onClick={ onDelete }
						>
							{ __( 'Delete design', 'plume' ) }
						</Button>
						<Button
							__next40pxDefaultSize
							variant="tertiary"
							onClick={ () => setIsConfirming( false ) }
						>
							{ __( 'Keep it', 'plume' ) }
						</Button>
					</div>
				) }
			</div>
		</>
	);
}
