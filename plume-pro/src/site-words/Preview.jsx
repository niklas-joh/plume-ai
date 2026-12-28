import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import { DESKTOP, PHONE } from '../shared/frame';
import PageView from './PageView';

/**
 * A choice of two or three views, one pressed.
 *
 * @param {Object}   props
 * @param {string}   props.label       Name of the group.
 * @param {string[]} props.options     Pairs of value and text.
 * @param {string}   props.value       The pressed one.
 * @param {Function} props.onChange    Called with the value pressed.
 * @param {string}   [props.className] Further class.
 * @return {ReactElement} The buttons.
 */
export const Switch = ( {
	label,
	options,
	value,
	onChange,
	className = '',
} ) => (
	<div
		className={ `plume-words-switch ${ className }` }
		role="group"
		aria-label={ label }
	>
		{ options.map( ( [ name, text ] ) => (
			<Button
				key={ name }
				aria-pressed={ value === name }
				onClick={ () => onChange( name ) }
			>
				{ text }
			</Button>
		) ) }
	</div>
);

/**
 * The page where the chosen row stands, as it will be or as it is today.
 *
 * @example
 * <Preview base={ view.preview } row={ row } ticks={ [ 'n0' ] } words={ [ '3 Station Road' ] } />
 *
 * @param {Object}   props
 * @param {string}   props.base   Address of the preview, without page and ticks.
 * @param {Object}   props.row    The chosen row.
 * @param {string[]} props.ticks  Ticked places.
 * @param {string[]} props.words  The words they bring, the longest first.
 * @param {boolean}  [props.done] The change is made: only the page as it is now.
 * @return {ReactElement} The preview.
 */
export default function Preview( { base, row, ticks, words, done = false } ) {
	const [ when, setWhen ] = useState( 'new' );
	const [ device, setDevice ] = useState( () =>
		window.matchMedia?.( '(min-width: 861px)' ).matches
			? 'computer'
			: 'phone'
	);
	const today = done || 'today' === when;
	const query = today
		? 'plume_today=1'
		: `plume_on=${ encodeURIComponent( ticks.join( ',' ) ) }`;
	const url = `${ base }&plume_pro_site_words=${ encodeURIComponent(
		row.item
	) }&${ query }`;

	return (
		<section
			className="plume-words__preview"
			aria-label={ __( 'Preview', 'plume-pro' ) }
		>
			<div className="plume-words-bar">
				<h2>{ row.title }</h2>
				{ ! done && (
					<Switch
						label={ __( 'Version', 'plume-pro' ) }
						options={ [
							[ 'new', __( 'New', 'plume-pro' ) ],
							[ 'today', __( 'Today', 'plume-pro' ) ],
						] }
						value={ when }
						onChange={ setWhen }
					/>
				) }
				<Switch
					className="plume-words-switch--device"
					label={ __( 'Screen size', 'plume-pro' ) }
					options={ [
						[ 'computer', __( 'Computer', 'plume-pro' ) ],
						[ 'phone', __( 'Phone', 'plume-pro' ) ],
					] }
					value={ device }
					onChange={ setDevice }
				/>
			</div>
			<PageView
				key={ `${ url }|${ device }` }
				url={ url }
				title={ row.title }
				width={ 'computer' === device ? DESKTOP : PHONE }
				words={ today ? [] : words }
				spot={ row.spot }
			/>
		</section>
	);
}
