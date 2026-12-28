import { Fragment } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, CheckboxControl, VisuallyHidden } from '@wordpress/components';

/**
 * A sentence with the old words struck out and the new ones beside them, or as it stands today
 * where nothing is going to change it.
 *
 * @param {Object}   props
 * @param {Object[]} props.parts `{t}` for words that stay, `{o, n}` for words that change.
 * @param {boolean}  props.swap  Whether to show the change.
 * @return {ReactElement} The sentence.
 */
const Sentence = ( { parts, swap } ) =>
	parts.map( ( part, index ) =>
		undefined === part.o || ! swap ? (
			<Fragment key={ index }>{ part.t ?? part.o }</Fragment>
		) : (
			<Fragment key={ index }>
				<del>{ part.o }</del>{ ' ' }
				<VisuallyHidden as="span">
					{ __( 'becomes', 'plume-pro' ) }
				</VisuallyHidden>{ ' ' }
				<ins>{ part.n }</ins>
			</Fragment>
		)
	);

/**
 * One place where the old detail stands.
 *
 * @example
 * <Row row={ row } ticked onTick={ tick } chosen onChoose={ choose } />
 *
 * @param {Object}   props
 * @param {Object}   props.row      The row, as the view has it.
 * @param {boolean}  [props.ticked] Whether its box is ticked.
 * @param {Function} [props.onTick] Called with the new state. No box without it.
 * @param {string}   [props.label]  Name of the box, where it is not the title.
 * @param {boolean}  props.chosen   Whether the preview shows its page.
 * @param {Function} props.onChoose Called to show its page.
 * @return {ReactElement} A list item.
 */
export default function Row( {
	row,
	ticked = false,
	onTick,
	label,
	chosen,
	onChoose,
} ) {
	const heading = (
		<>
			<strong>{ row.title }</strong>
			{ row.note && (
				<span className="plume-words-row__note">{ row.note }</span>
			) }
		</>
	);
	const person = 'you' === row.group;

	return (
		// The box and the link inside do the same for the keyboard.
		// eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-noninteractive-element-interactions
		<li
			className={ `plume-words-row is-${ row.group }${
				chosen ? ' is-chosen' : ''
			}` }
			onClick={ onChoose }
			onFocus={ onChoose }
		>
			{ onTick && (
				<CheckboxControl
					__nextHasNoMarginBottom
					className={ person ? 'plume-words-row__round' : undefined }
					aria-label={ label ?? row.title }
					checked={ ticked }
					onChange={ onTick }
				/>
			) }
			<div className="plume-words-row__text">
				<p className="plume-words-row__title">{ heading }</p>
				{ !! row.parts.length && (
					<p>
						{ person && '“' }
						<Sentence
							parts={ row.parts }
							swap={
								'change' === row.group || ( ticked && ! person )
							}
						/>
						{ person && '”' }
					</p>
				) }
				{ row.reason && (
					<p className="plume-words-row__reason">{ row.reason }</p>
				) }
				{ row.rewritten && 'change' === row.group && (
					<p className="plume-words-row__reason">
						{ __( 'Rewritten', 'plume-pro' ) }
					</p>
				) }
			</div>
			{ person && row.url && (
				<Button
					variant="link"
					href={ row.url }
					target="_blank"
					rel="noreferrer"
				>
					{ __( 'Open', 'plume-pro' ) }
					<VisuallyHidden as="span">{ ` ${ row.title }` }</VisuallyHidden>
				</Button>
			) }
		</li>
	);
}
