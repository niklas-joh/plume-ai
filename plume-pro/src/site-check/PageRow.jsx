/* One page without a search description. */

import { useEffect, useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	CheckboxControl,
	Spinner,
	TextareaControl,
} from '@wordpress/components';
import { costOf } from './choices';

/**
 * A page: its name and "Write it", or, once opened, its field.
 *
 * @example
 * <PageRow page={ page } value={ { text: '', ticked: true } } open onOpen={ open } onType={ type } />
 *
 * @param {Object}   props
 * @param {Object}   props.page      The page.
 * @param {Object}   props.value     `text` and `ticked`.
 * @param {boolean}  props.open      Whether it is opened.
 * @param {boolean}  props.writable  Whether "Write it" is offered for it.
 * @param {number}   props.credits   Credits one description costs, 0 where none are used.
 * @param {boolean}  props.writing   Whether it is being written.
 * @param {string}   [props.error]   Why it was not written or saved.
 * @param {boolean}  props.disabled  Whether nothing may be changed now.
 * @param {Function} props.onOpen    Opens it, on a press.
 * @param {Function} props.onShow    Shows its preview, when its field takes the focus.
 * @param {Function} props.onType    Called with the new `text` and `ticked`.
 * @param {Function} props.onWrite   Called with whether to write another.
 * @param {Function} props.onLeave   Leaves it as it is.
 * @return {ReactElement} A list item.
 */
export default function PageRow( {
	page,
	value,
	open,
	writable,
	credits,
	writing,
	error,
	disabled,
	onOpen,
	onShow,
	onType,
	onWrite,
	onLeave,
} ) {
	const filled = !! value.text.trim();
	const cost = costOf( credits );
	const name = sprintf(
		/* translators: %s: page title. */
		__( 'Search description for %s', 'plume-pro' ),
		page.title
	);
	const row = useRef( null );
	const wrote = useRef( false );

	// What was just written is brought clear of the bar at the bottom.
	useEffect( () => {
		if ( ! writing && wrote.current ) {
			row.current?.scrollIntoView?.( { block: 'nearest' } );
		}
		wrote.current = writing;
	}, [ writing ] );

	return (
		// The title button and the field inside do the same for the keyboard. Focus alone does not open a
		// row, since closing another one would move the button somebody is pressing.
		// eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-noninteractive-element-interactions
		<li
			ref={ row }
			className={ `plume-words-row plume-check-page${
				open ? ' is-chosen' : ''
			}` }
			onClick={ onOpen }
		>
			<div className="plume-check-tick">
				{ filled && (
					<CheckboxControl
						__nextHasNoMarginBottom
						checked={ value.ticked }
						onChange={ ( ticked ) =>
							onType( { ...value, ticked } )
						}
						aria-label={ sprintf(
							/* translators: %s: page title. */
							__( 'Save the description for %s', 'plume-pro' ),
							page.title
						) }
					/>
				) }
			</div>
			<div className="plume-words-row__text">
				<div className="plume-check-page__head">
					<p className="plume-words-row__title">
						<Button variant="link">{ page.title }</Button>
					</p>
					{ writable && ! filled && ! writing && (
						<>
							{ cost && (
								<span className="plume-words__cost">
									{ cost }
								</span>
							) }
							<Button
								variant="secondary"
								disabled={ disabled }
								onClick={ ( event ) => {
									// Writing is not opening, so the excerpt is not filled in first.
									event.stopPropagation();
									onWrite( false );
								} }
								aria-label={ sprintf(
									/* translators: %s: page title. */
									__( 'Write it: %s', 'plume-pro' ),
									page.title
								) }
							>
								{ __( 'Write it', 'plume-pro' ) }
							</Button>
						</>
					) }
				</div>
				{ writing && (
					<p className="plume-words-busy">
						<Spinner />
						{ __( 'Writing…', 'plume-pro' ) }
					</p>
				) }
				{ error && (
					<p className="plume-check-warning" role="alert">
						{ error }
					</p>
				) }
				{ ( open || filled ) && ! writing && (
					<>
						<TextareaControl
							__nextHasNoMarginBottom
							className="plume-words-field"
							label={ name }
							hideLabelFromVision
							rows={ 4 }
							maxLength={ 500 }
							value={ value.text }
							onFocus={ onShow }
							onChange={ ( text ) =>
								onType( { text, ticked: true } )
							}
						/>
						<div className="plume-check-actions">
							{ writable && filled && (
								<>
									<Button
										variant="link"
										disabled={ disabled }
										onClick={ () => onWrite( true ) }
									>
										{ __( 'Write another', 'plume-pro' ) }
									</Button>
									{ cost && (
										<span className="plume-words__cost">
											{ cost }
										</span>
									) }
								</>
							) }
							{ !! page.edit && (
								<a href={ page.edit }>
									{ __( 'Open', 'plume-pro' ) }
								</a>
							) }
							<Button
								variant="link"
								onClick={ onLeave }
								aria-label={ sprintf(
									/* translators: %s: page title. */
									__( 'Leave it: %s', 'plume-pro' ),
									page.title
								) }
							>
								{ __( 'Leave it', 'plume-pro' ) }
							</Button>
						</div>
					</>
				) }
			</div>
		</li>
	);
}
